#ifndef _GNU_SOURCE
#define _GNU_SOURCE
#endif
#include <jni.h>
#include <android/log.h>
#include <android/looper.h>
#include <android/native_window.h>
#include <android/native_window_jni.h>
#include <sys/eventfd.h>
#include <sys/timerfd.h>
#include <sys/stat.h>
#include <ftw.h>
#if MYPHP_ANDROID_STACK_PROBE
#include <pthread.h> // diagnostic builds only: query the existing stack
#endif
#include <stdio.h>
#include <stdlib.h>
#include <string.h>
#include <unistd.h>
#include <fcntl.h>
#include <errno.h>
#include <poll.h>
#include <stdatomic.h>
#include <stdint.h>
#include <sys/system_properties.h>

#include <main/php.h>
#include <sapi/embed/php_embed.h>
#include "../../../Native/app_image.h"
#include <Zend/zend.h>
#include "../../../Native/phone_embed.h"
#include "../../../Native/phone_lookup.h"

#define LOG_TAG "MyPHP"
#define LOGI(...) __android_log_print(ANDROID_LOG_INFO, LOG_TAG, __VA_ARGS__)
#define LOGW(...) __android_log_print(ANDROID_LOG_WARN, LOG_TAG, __VA_ARGS__)
#define LOGE(...) __android_log_print(ANDROID_LOG_ERROR, LOG_TAG, __VA_ARGS__)

// Event types between Java/C and PHP
enum MyphpEventType {
    MYPHP_EVENT_SURFACE_CREATED = 1,
    MYPHP_EVENT_SURFACE_CHANGED = 2,
    MYPHP_EVENT_SURFACE_DESTROYED = 3,
    MYPHP_EVENT_TOUCH = 4,
    MYPHP_EVENT_MAGNIFY = 5,
    MYPHP_EVENT_SIGNAL = 6,
    MYPHP_EVENT_IME_COMMIT = 7,
    MYPHP_EVENT_IME_COMPOSE = 8,
    MYPHP_EVENT_IME_DELETE = 9,
    MYPHP_EVENT_KEY = 10,
    MYPHP_EVENT_PAUSE = 11,
    MYPHP_EVENT_RESUME = 12,
    MYPHP_EVENT_CONFIGURATION = 13,
    MYPHP_EVENT_DIALOG_RESULT = 14,
    MYPHP_EVENT_WEB_MESSAGE = 15,
    MYPHP_EVENT_FILES_RESULT = 16,
    MYPHP_EVENT_BACK = 17,
    MYPHP_EVENT_ACCESS = 18, // an action of TalkBack: .time_ms the node, .action the AccessNode action, .width its index
    MYPHP_EVENT_STOP = 19,
    MYPHP_EVENT_MODAL = 20,
};

// Modal action in addition to PhoneModal's Java events: no replacement of the buffer producer.
enum { MYPHP_MODAL_RESIZE = 5 };

typedef struct {
    int32_t type;
    int32_t action;
    float x;
    float y;
    int32_t width;
    int32_t height;
    int64_t time_ms;
    int32_t insets[4];
    int32_t night_mode;
    int32_t keyboard;
    union { float font_scale; float factor; };
    int32_t reduce_motion;
    int32_t modal;
    char text[256];
} MyphpEvent;

static char g_files_dir[1024] = {0};
static char g_cache_dir[1024] = {0};
static char g_code_dir[1024] = {0}; // what this install compiled, kept between starts; empty where nothing is
static atomic_int g_php_stopping;
static JavaVM *g_vm = NULL;
static jobject g_activity_obj = NULL;
static jclass g_activity_class = NULL;

static ANativeWindow *g_native_window = NULL;
static ANativeWindow *g_modal_window = NULL;
static int g_modal_token;
static int g_surface_width = 0;
static int g_surface_height = 0;
static float g_density = 1.0f;

static jmethodID g_mid_post_frame;
static int g_post_frame;
static ALooper *g_looper;
static int g_wake = -1, g_timer = -1;
static atomic_int g_signal;
static jmethodID g_mid_decode;

// The UI thread owns the event queue. Only the eventfd is shared with
// system callbacks (Bluetooth and completed image jobs). Never drop a
// surface, IME or picker event because a fixed-size pipe was full.
static MyphpEvent *events;
static size_t head, tail, capacity;

static void phone_wake(void) {
    if (g_wake < 0) return;
    uint64_t one = 1;
    ssize_t n;
    do { n = write(g_wake, &one, sizeof(one)); } while (n < 0 && errno == EINTR);
    if (n < 0 && errno != EAGAIN) LOGE("UI wake: %s", strerror(errno));
}

static void phone_wake_ui(void) { phone_wake(); }

static void enqueue(MyphpEvent ev) {
    if (atomic_load(&g_php_stopping)) return;
    if (tail == capacity) {
        size_t count = capacity ? capacity * 2 : 16;
        MyphpEvent *grown = reallocarray(events, count, sizeof(*events));
        if (!grown) { LOGE("Out of memory queueing UI input"); abort(); }
        events = grown;
        capacity = count;
    }
    if (head == tail && ev.type != MYPHP_EVENT_SIGNAL) phone_wake();
    // Input queued for a retired controller must never reach its successor.
    if (ev.type != MYPHP_EVENT_MODAL) ev.modal = g_modal_token;
    events[tail++] = ev;
}

static void phone_schedule(int64_t delay_ns) {
    static int armed;
    if (!armed && delay_ns < 0) return;
    struct itimerspec spec = {0};
    if (delay_ns >= 0) {
        if (!delay_ns) delay_ns = 1; // zero disarms timerfd
        spec.it_value.tv_sec = delay_ns / 1000000000;
        spec.it_value.tv_nsec = delay_ns % 1000000000;
    }
    if (timerfd_settime(g_timer, 0, &spec, NULL) != 0) LOGE("UI timer: %s", strerror(errno));
    armed = delay_ns >= 0;
}

static size_t myphp_ub_write(const char *str, size_t str_length) {
    LOGI("%.*s", (int)str_length, str);
    return str_length;
}

static void myphp_log_message(const char *message, int syslog_type_int) {
    LOGE("%s", message);
}

// Public API for PHP FFI to query native state
ANativeWindow* myphp_modal_window(int token) {
    return token == g_modal_token ? g_modal_window : NULL;
}

// Dialog surface callbacks run on the Activity thread. PHP only consumes them on its next turn.
JNIEXPORT void JNICALL
Java_com_owner888_myphp_MyphpActivity_nativeModal(JNIEnv *env, jclass clazz, jint token, jint action,
    jobject surface, jint width, jint height, jint top, jint bottom, jint left, jint right, jint ime) {
    if (action == 0) { // Start an input generation before the first surface is created.
        g_modal_token = token;
    } else if (token != g_modal_token) {
        return;
    }
    if (action != 2) { // Insets alone do not replace the surface.
        ANativeWindow *next = surface ? ANativeWindow_fromSurface(env, surface) : NULL;
        // A height-only change can keep both the buffer producer and the EGL surface.
        if (action == 1 && next && next == g_modal_window) action = MYPHP_MODAL_RESIZE;
        if (g_modal_window) ANativeWindow_release(g_modal_window);
        g_modal_window = next;
    }
    if (action == 3 || action == 4) g_modal_token = 0;
    if (action == 0 || action == 4) return; // Begin or silent withdrawal.
    enqueue((MyphpEvent){.type = MYPHP_EVENT_MODAL, .modal = token, .action = action, .width = width,
        .height = height, .insets = {top, bottom, left, right}, .keyboard = ime});
}

ANativeWindow* myphp_get_native_window(void) {
    return g_native_window;
}

int myphp_get_surface_width(void) {
    return g_surface_width;
}

int myphp_get_surface_height(void) {
    return g_surface_height;
}

float myphp_get_density(void) {
    return g_density > 0.0f ? g_density : 1.0f;
}

int myphp_read_event(MyphpEvent *ev) {
    if (head == tail) return 0;
    *ev = events[head++];
    if (head == tail) head = tail = 0;
    return 1;
}

void myphp_signal_backend(void) {
    if (!atomic_exchange(&g_signal, 1)) phone_wake();
}

// PHP can invalidate from a Fiber. Defer the JNI call to the native stack.
// An invalidation during input delivery is consumed by the current draw;
// only requests still pending after the turn need another callback.
void myphp_frame_pending(int pending) {
    g_post_frame = pending;
}

static JNIEnv *get_jni_env(void);
static int clear_jni_exception(JNIEnv *env, const char *operation);

static void ui_turn(int64_t frame_ns, int socket_fd) {
    if (atomic_load(&g_php_stopping)) return;
    if (atomic_exchange(&g_signal, 0)) enqueue((MyphpEvent){.type = MYPHP_EVENT_SIGNAL});
    phone_turn(frame_ns, socket_fd);
    if (g_post_frame && !phone_busy && !atomic_load(&g_php_stopping)) {
        g_post_frame = 0;
        JNIEnv *env = get_jni_env();
        if (!env) {
            LOGE("Cannot post a frame outside the UI thread");
            return;
        }
        (*env)->CallStaticVoidMethod(env, g_activity_class, g_mid_post_frame);
        clear_jni_exception(env, "posting a frame");
    }
}

static int on_ready(int fd, int mask, void *data) {
    if (atomic_load(&g_php_stopping)) return 0;
    if (fd == g_wake || fd == g_timer) {
        uint64_t count;
        if (read(fd, &count, sizeof(count)) != sizeof(count)) return 1;
        fd = fd == g_timer ? -2 : -1;
    }
    ui_turn(0, fd);
    return 1;
}

int myphp_stream_fd(int id) {
    return phone_stream_fd(id);
}

int myphp_watch_socket(int fd, int mask) {
    if (!mask) {
        ALooper_removeFd(g_looper, fd);
        return 1;
    }
    int flags = (mask & 1 ? ALOOPER_EVENT_INPUT : 0) | (mask & 2 ? ALOOPER_EVENT_OUTPUT : 0);
    if (ALooper_addFd(g_looper, fd, ALOOPER_POLL_CALLBACK, flags, on_ready, NULL) < 0) {
        LOGE("Cannot watch socket %d", fd);
        return 0;
    }
    return 1;
}

JNIEXPORT void JNICALL
Java_com_owner888_myphp_MyphpActivity_nativeFrame(JNIEnv *env, jclass clazz, jlong frameTimeNanos) {
    ui_turn(frameTimeNanos, -1);
}

// JNI font shaping & rasterizing helpers
static jmethodID g_mid_shape = NULL;
static jmethodID g_mid_rasterize = NULL;
static jmethodID g_mid_show_keyboard = NULL;
static jmethodID g_mid_hide_keyboard = NULL;
static jmethodID g_mid_set_text_input_traits = NULL;
static jmethodID g_mid_clipboard_get = NULL;
static jmethodID g_mid_clipboard_set = NULL;
static jmethodID g_mid_open_url = NULL;
static jmethodID g_mid_keep_screen_on = NULL;
static jmethodID g_mid_perform_haptic_kind = NULL;
static jmethodID g_mid_show_alert_dialog = NULL;
static jmethodID g_mid_show_notification = NULL;
static jmethodID g_mid_pick_files = NULL;
static jmethodID g_mid_save_file = NULL;
static jmethodID g_mid_finish_activity = NULL;
static jmethodID g_mid_move_task_to_back = NULL;
static jmethodID g_mid_is_network_connected = NULL;
static jmethodID g_mid_create_web_view = NULL;
static jmethodID g_mid_main_web_view = NULL;
static jmethodID g_mid_destroy_web_view = NULL;
static jmethodID g_mid_load_url = NULL;
static jmethodID g_mid_load_html = NULL;
static jmethodID g_mid_eval_js = NULL;
static jmethodID g_mid_place_web_view = NULL;
static jmethodID g_mid_bt_req_perm = NULL;
static jmethodID g_mid_bt_start_pairing = NULL;
static jmethodID g_mid_bt_set_audio = NULL;
static jmethodID g_mid_bt_get_status = NULL;
static jmethodID g_mid_bt_scan_ble = NULL;
static jmethodID g_mid_bt_connect_l2cap = NULL;
static jmethodID g_mid_bt_disconnect = NULL;
static jmethodID g_mid_bt_is_connected = NULL;
static jmethodID g_mid_access_update = NULL;
static jmethodID g_mid_bt_send = NULL;
static jmethodID g_mid_bt_poll = NULL;
static jmethodID g_mid_bt_last_error = NULL;

static JNIEnv* get_jni_env(void) {
    // Raw FFI can bypass Jni::onMain. Refuse it before even asking ART for an environment.
    if (EG(current_fiber_context) != EG(main_fiber_context)) {
        LOGE("JNI rejected on a Fiber stack; call Jni::onMain");
        return NULL;
    }
    JNIEnv *env = NULL;
    if (g_vm) {
        (*g_vm)->GetEnv(g_vm, (void**)&env, JNI_VERSION_1_6);
    }
    return env;
}

#if MYPHP_ANDROID_STACK_PROBE
// Observe only the diagnostic build. ARM64's native stack grows toward its low address.
static const char *const stack_phases[] = {"other", "build", "toast", "layout", "paint"};
enum StackSample { STACK_PHASE, STACK_SHAPE, STACK_RASTER, STACK_EXCEPTION, STACK_SAMPLE_COUNT };
static const char *const stack_samples[] = {"boundary", "shapeText", "rasterizeGlyph", "exception"};
static _Thread_local uintptr_t stack_low, stack_high;
static _Thread_local size_t stack_min[sizeof stack_phases / sizeof stack_phases[0]][STACK_SAMPLE_COUNT];
static _Thread_local uint8_t stack_outside[sizeof stack_phases / sizeof stack_phases[0]][STACK_SAMPLE_COUNT];
static _Thread_local int stack_phase;

static void stack_probe_init(void) {
    pthread_attr_t attr;
    int rc = pthread_getattr_np(pthread_self(), &attr);
    if (rc != 0) {
        LOGW("Stack probe: pthread_getattr_np: %s", strerror(rc));
        return;
    }
    void *base;
    size_t size;
    rc = pthread_attr_getstack(&attr, &base, &size);
    pthread_attr_destroy(&attr);
    if (rc != 0) {
        LOGW("Stack probe: pthread_attr_getstack: %s", strerror(rc));
        return;
    }
    stack_low = (uintptr_t)base;
    stack_high = stack_low + size;
    for (size_t i = 0; i < sizeof stack_min / sizeof stack_min[0]; ++i) {
        for (size_t j = 0; j < STACK_SAMPLE_COUNT; ++j) stack_min[i][j] = SIZE_MAX;
    }
    LOGI("Stack probe: pthread_stack_bytes=%zu jit_requested=%d", size, MYPHP_ANDROID_JIT);
}

static void stack_probe_sample(enum StackSample sample) {
    if (stack_high == 0) return;
    uintptr_t here = (uintptr_t)&sample;
    size_t *min = &stack_min[stack_phase][sample];
    if (here < stack_low || here >= stack_high) {
        if (!stack_outside[stack_phase][sample] || sample == STACK_EXCEPTION) {
            LOGW("Stack probe: phase=%s sample=%s outside_pthread_stack=1", stack_phases[stack_phase], stack_samples[sample]);
            stack_outside[stack_phase][sample] = 1;
        }
        return;
    }
    size_t remaining = here - stack_low;
    if (remaining < *min || sample == STACK_EXCEPTION) {
        LOGI("Stack probe: phase=%s sample=%s remaining_bytes=%zu used_bytes=%zu", stack_phases[stack_phase],
            stack_samples[sample], remaining, stack_high - here);
        *min = remaining;
    }
}

void myphp_stack_probe_phase(const char *phase) {
    stack_phase = 0;
    for (size_t i = 1; i < sizeof stack_phases / sizeof stack_phases[0]; ++i) {
        if (strcmp(phase, stack_phases[i]) == 0) { stack_phase = (int)i; break; }
    }
    stack_probe_sample(STACK_PHASE);
}
#else
#define stack_probe_sample(sample) ((void)0)
#endif

// These bridges have no Java caller to receive an exception. Log it before clearing the JNI thread state.
static int clear_jni_exception(JNIEnv *env, const char *operation) {
    if (!(*env)->ExceptionCheck(env)) return 0;
    stack_probe_sample(STACK_EXCEPTION);
    LOGE("Java exception %s", operation);
    (*env)->ExceptionDescribe(env);
    (*env)->ExceptionClear(env);
    return 1;
}

int myphp_shape_utf16(const char *text, int units, float size, int style, float *out_buffer, int max_floats) {
    JNIEnv *env = get_jni_env();
    if (!env || !g_activity_class || !g_mid_shape) return 0;

    stack_probe_sample(STACK_SHAPE);
    clear_jni_exception(env, "pending before shapeText");
    jstring jstr = (*env)->NewString(env, (const jchar *)text, units);
    if (clear_jni_exception(env, "allocating the shapeText string") || !jstr) return 0;

    jfloatArray jarr = (jfloatArray)(*env)->CallStaticObjectMethod(env, g_activity_class, g_mid_shape, jstr, size, style);
    (*env)->DeleteLocalRef(env, jstr);
    if (clear_jni_exception(env, "in shapeText") || !jarr) return 0;

    jsize len = (*env)->GetArrayLength(env, jarr);
    // Report the required capacity instead of returning partial glyph records.
    if (len <= max_floats) (*env)->GetFloatArrayRegion(env, jarr, 0, len, out_buffer);
    (*env)->DeleteLocalRef(env, jarr);
    return clear_jni_exception(env, "reading the shapeText result") ? 0 : (int)len;
}

int myphp_rasterize_glyph(int glyph_id, float size, int face, int *out_metrics, uint8_t *out_pixels, int max_pixels) {
    JNIEnv *env = get_jni_env();
    if (!env || !g_activity_class || !g_mid_rasterize) {
        LOGE("myphp_rasterize_glyph missing env or method: env=%p class=%p mid=%p", env, g_activity_class, g_mid_rasterize);
        return -1;
    }

    stack_probe_sample(STACK_RASTER);
    clear_jni_exception(env, "pending before rasterizeGlyph");
    jintArray jmetrics = (*env)->NewIntArray(env, 4);
    if (clear_jni_exception(env, "allocating rasterizeGlyph metrics") || !jmetrics) return -1;

    jbyteArray jpix = (jbyteArray)(*env)->CallStaticObjectMethod(env, g_activity_class, g_mid_rasterize, glyph_id, size, face, jmetrics);
    if (clear_jni_exception(env, "in rasterizeGlyph")) {
        (*env)->DeleteLocalRef(env, jmetrics);
        return -1;
    }

    if (!jpix) { // Java returns null for a space (zero ink), not an exception.
        (*env)->DeleteLocalRef(env, jmetrics);
        return 0;
    }
    (*env)->GetIntArrayRegion(env, jmetrics, 0, 4, (jint*)out_metrics);
    (*env)->DeleteLocalRef(env, jmetrics);
    if (clear_jni_exception(env, "reading rasterizeGlyph metrics")) {
        (*env)->DeleteLocalRef(env, jpix);
        return -1;
    }

    jsize len = (*env)->GetArrayLength(env, jpix);
    if (len <= max_pixels) (*env)->GetByteArrayRegion(env, jpix, 0, len, (jbyte*)out_pixels);
    (*env)->DeleteLocalRef(env, jpix);
    return clear_jni_exception(env, "reading rasterizeGlyph pixels") ? -1 : (int)len;
}

void myphp_move_task_to_back(void) {
    JNIEnv *env = get_jni_env();
    if (!env || !g_activity_class || !g_mid_move_task_to_back) return;
    clear_jni_exception(env, "pending before backgroundTask");
    (*env)->CallStaticVoidMethod(env, g_activity_class, g_mid_move_task_to_back);
    clear_jni_exception(env, "in backgroundTask");
}

static void finish_php_process(JNIEnv *env) {
    if (env && g_activity_class && g_mid_finish_activity) {
        clear_jni_exception(env, "pending before finishActivity");
        (*env)->CallStaticVoidMethod(env, g_activity_class, g_mid_finish_activity);
        if (!clear_jni_exception(env, "in finishActivity")) return;
    }
    LOGE("Unable to finish the Android task after PHP ended; terminating the process");
    _exit(EXIT_FAILURE);
}

/* The INI the app runs with, as php_embed's defaults (ini_defaults, read as its configuration starts): ini_entries set
 * before php_embed_init are lost, as it sets them to its own HARDCODED_INI, and FFI was off ("FFI API is restricted by
 * the ffi.enable configuration directive") on a PHP whose php_embed.c was not patched. */
static void ini_default(HashTable *configuration_hash, const char *name, const char *value)
{
    zval v;
    ZVAL_NEW_STR(&v, zend_string_init(value, strlen(value), 1));
    zend_hash_str_update(configuration_hash, name, strlen(name), &v);
}

static void myphp_ini_defaults(HashTable *configuration_hash)
{
    /* opcache locks a file in the app's cache folder: a stock Android's SELinux policy denies the lock on the memfd opcache
     * uses by default (build-android-php.sh builds PHP without memfd_create), and there is no /tmp for it to fall back to */
    /* APK assets are extracted before PHP starts. Embed keeps one request, so the default two-second
     * file update protection would keep freshly extracted scripts out of OPcache for the entire request. */
    const char *const ini[][2] = {{"ffi.enable", "1"}, {"opcache.enable", "1"}, {"opcache.enable_cli", "1"}, {"opcache.lockfile_path", g_cache_dir}, {"opcache.file_update_protection", "0"}
#if MYPHP_ANDROID_JIT
        /* What is hot is counted from the start, and compiled once the first frame is there (Android::started): a quarter of a
         * start went into it. A PHP without scripts/php-opcache-jit.patch does not know opcache.jit_hold and compiles at once. */
        , {"opcache.jit_buffer_size", "64M"}, {"opcache.jit", "tracing"}, {"opcache.jit_hold", "1"}
#endif
    };
    for (size_t i = 0; i < sizeof ini / sizeof ini[0]; i++) ini_default(configuration_hash, ini[i][0], ini[i][1]);
    if (g_code_dir[0]) ini_default(configuration_hash, "opcache.file_cache", g_code_dir);
}

static int remove_kept(const char *path, const struct stat *st, int type, struct FTW *at) {
    return at->level > 0 ? remove(path) : 0;
}

/* Where what this install compiles is kept from one start to the next: PHP's bytecode (opcache.file_cache) and the shaders'
 * code (Shader::compile). Only a package with its files inside has it: what `myphp run` installs changes under the app. A
 * start that came to no first frame leaves .starting behind. It may have died of what was kept, which is thrown away. */
static void open_code_dir(void) {
    const uint8_t *image, *end;
    if (!myphp_app_image_find(&image, &end)) g_code_dir[0] = '\0';
    if (!g_code_dir[0]) return;
    char mark[sizeof g_code_dir + 16];
    snprintf(mark, sizeof mark, "%s/.starting", g_code_dir);
    if (mkdir(g_code_dir, 0700) == 0 || errno == EEXIST) {
        int fd = open(mark, O_CREAT | O_EXCL | O_WRONLY | O_CLOEXEC, 0600);
        if (fd < 0 && errno == EEXIST) {
            LOGW("The last start did not come to its first frame: compiling PHP anew");
            nftw(g_code_dir, remove_kept, 16, FTW_DEPTH | FTW_PHYS);
            fd = open(mark, O_CREAT | O_EXCL | O_WRONLY | O_CLOEXEC, 0600);
        }
        if (fd >= 0) {
            close(fd);
            setenv("MYPHP_CODE_DIR", g_code_dir, 1);
            return;
        }
    }
    LOGW("Keeping no compiled PHP: %s: %s", mark, strerror(errno));
    g_code_dir[0] = '\0';
}

/* The start is over (Android::started): what was kept did no harm. */
void myphp_started(void) {
    if (!g_code_dir[0]) return;
    char mark[sizeof g_code_dir + 16];
    snprintf(mark, sizeof mark, "%s/.starting", g_code_dir);
    if (unlink(mark) != 0) LOGW("Cannot delete %s: %s", mark, strerror(errno));
}

static void phone_shutdown(void) {
    atomic_store(&g_php_stopping, 1);
    JNIEnv *env = get_jni_env();
    php_embed_shutdown();
    finish_php_process(env);
}

static void start_php(void) {
#if MYPHP_ANDROID_STACK_PROBE
    stack_probe_init();
    setenv("MYPHP_ANDROID_STACK_PROBE_ACTIVE", "1", 1);
#endif
    setenv("HOME", g_files_dir, 1);
    setenv("TMPDIR", g_cache_dir, 1);
    setenv("XDG_CONFIG_HOME", g_files_dir, 1);
    setenv("XDG_CACHE_HOME", g_cache_dir, 1);
    setenv("XDG_DATA_HOME", g_files_dir, 1);
    char ca_file[1100];
    snprintf(ca_file, sizeof(ca_file), "%s/cacerts.pem", g_files_dir);
    setenv("SSL_CERT_FILE", ca_file, 1); // what libcurl.so's OpenSSL trusts: the system's certificates (MyphpActivity.writeCaCertificates)

    g_looper = ALooper_forThread();
    g_wake = eventfd(0, EFD_CLOEXEC | EFD_NONBLOCK);
    g_timer = timerfd_create(CLOCK_MONOTONIC, TFD_CLOEXEC | TFD_NONBLOCK);
    if (!g_looper || g_wake < 0 || g_timer < 0 ||
        ALooper_addFd(g_looper, g_wake, ALOOPER_POLL_CALLBACK, ALOOPER_EVENT_INPUT, on_ready, NULL) < 0 ||
        ALooper_addFd(g_looper, g_timer, ALOOPER_POLL_CALLBACK, ALOOPER_EVENT_INPUT, on_ready, NULL) < 0) {
        LOGE("Cannot register with the main Looper: %s", strerror(errno));
        atomic_store(&g_php_stopping, 1);
        finish_php_process(get_jni_env());
        return;
    }

    open_code_dir();
    php_embed_module.ub_write = myphp_ub_write;
    php_embed_module.log_message = myphp_log_message;
    php_embed_module.ini_defaults = myphp_ini_defaults;

    static char *argv[] = {"myphp", NULL};
    int argc = 1;

#if MYPHP_ANDROID_JIT
    LOGI("Android PHP JIT: tracing, 64M requested");
#endif
    LOGI("Initializing PHP Embed SAPI...");
    if (php_embed_init(argc, argv) != SUCCESS) {
        LOGE("Failed to initialize PHP embed");
        atomic_store(&g_php_stopping, 1);
        finish_php_process(get_jni_env());
        return;
    }
    LOGI("PHP Embed initialized successfully!");
    int has_app_image = myphp_app_image_mount(g_files_dir);
    if (has_app_image) {
        LOGI("Mounted native libapp.so image (%u entries)", g_app_img.count);
    }

    volatile int started = 0;
    zend_first_try {
        char init_code[2048];
        snprintf(init_code, sizeof(init_code),
            "putenv('MYPHP_PLATFORM=android');"
            "putenv('MYPHP_BUNDLE=%s');"
            "%s"
            "putenv('MYPHP_HOT_RELOAD=%s/.myphp-reload');" // where myphp run asks for a hot reload (ViewFile::hotReloadFile): beside app.php
            "ini_set('memory_limit', '512M'); require '%s/src/autoload.php';" // the framework the APK carries: an app needs no autoloader of its own, as on the desktop with Composer's
            // why PHP ended, in the log: the error that ended it (a fatal is written before the bailout, but not always through ub_write), an uncaught exception's trace
            "register_shutdown_function(function () { $e = error_get_last(); if ($e !== null && ($e['type'] & (E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR))) { error_log('[myphp] ' . $e['message'] . ' in ' . $e['file'] . ':' . $e['line']); } });"
            "$app = '%s/app.php';"
            "if (!%d && !file_exists($app)) { error_log('[myphp] no app.php at ' . $app); }"
            "try { require $app; } catch (\\Throwable $e) { error_log('[myphp] uncaught ' . get_class($e) . ': ' . $e->getMessage() . \"\\n\" . $e->getTraceAsString()); throw $e; }",
            g_files_dir, has_app_image ? "putenv('MYPHP_PRODUCTION=1');" : "", g_files_dir, g_files_dir, g_files_dir, has_app_image
        );

        LOGI("Executing app.php...");
        started = zend_eval_string(init_code, NULL, "myphp_bootstrap") == SUCCESS;
        if (EG(exception)) zend_exception_error(EG(exception), E_ERROR);
    } zend_catch {
        started = 0;
        LOGE("Uncaught PHP exception/bailout in bootstrap");
    } zend_end_try();

    if (started) phone_started();
    else phone_shutdown();
}

int submit_decode(void *job) {
    JNIEnv *env = get_jni_env();
    if (!env || !g_mid_decode) return 0;
    (*env)->CallStaticVoidMethod(env, g_activity_class, g_mid_decode, (jlong)(intptr_t)job);
    return !clear_jni_exception(env, "submitting image decode");
}

extern void decode_image(void *job);

JNIEXPORT void JNICALL
Java_com_owner888_myphp_MyphpActivity_nativeDecode(JNIEnv *env, jclass clazz, jlong job) {
    decode_image((void *)(intptr_t)job);
    phone_wake();
}

// JNI entry points
JNIEXPORT jint JNI_OnLoad(JavaVM *vm, void *reserved) {
    g_vm = vm;
    LOGI("libmyphp.so JNI_OnLoad");
    return JNI_VERSION_1_6;
}

JNIEXPORT void JNICALL
Java_com_owner888_myphp_MyphpActivity_nativeInit(JNIEnv *env, jclass clazz, jstring filesDir, jstring cacheDir, jstring codeDir, jfloat density) {
    // An Activity created while quit is still finishing must not initialize another Embed SAPI.
    if (atomic_load(&g_php_stopping)) return;
    if (g_activity_class) {
        if (g_activity_obj) (*env)->DeleteGlobalRef(env, g_activity_obj);
        g_activity_obj = NULL;
        g_density = density;
        myphp_signal_backend();
        return;
    }

    const char *files_c = (*env)->GetStringUTFChars(env, filesDir, NULL);
    const char *cache_c = (*env)->GetStringUTFChars(env, cacheDir, NULL);
    const char *code_c = (*env)->GetStringUTFChars(env, codeDir, NULL);

    strncpy(g_files_dir, files_c, sizeof(g_files_dir) - 1);
    strncpy(g_cache_dir, cache_c, sizeof(g_cache_dir) - 1);
    strncpy(g_code_dir, code_c, sizeof(g_code_dir) - 1);
    g_density = density;

    (*env)->ReleaseStringUTFChars(env, filesDir, files_c);
    (*env)->ReleaseStringUTFChars(env, cacheDir, cache_c);
    (*env)->ReleaseStringUTFChars(env, codeDir, code_c);

    g_activity_class = (jclass)(*env)->NewGlobalRef(env, clazz);
    g_mid_post_frame = (*env)->GetStaticMethodID(env, clazz, "postFrame", "()V");
    if (!g_mid_post_frame) return; // Propagate the linkage error to the Activity.
    g_mid_shape = (*env)->GetStaticMethodID(env, clazz, "shapeText", "(Ljava/lang/String;FI)[F");
    g_mid_rasterize = (*env)->GetStaticMethodID(env, clazz, "rasterizeGlyph", "(IFI[I)[B");
    g_mid_show_keyboard = (*env)->GetStaticMethodID(env, clazz, "showSoftKeyboard", "()V");
    g_mid_hide_keyboard = (*env)->GetStaticMethodID(env, clazz, "hideSoftKeyboard", "()V");
    g_mid_set_text_input_traits = (*env)->GetStaticMethodID(env, clazz, "setTextInputTraits", "(II)V");
    g_mid_clipboard_get = (*env)->GetStaticMethodID(env, clazz, "getClipboardText", "()Ljava/lang/String;");
    g_mid_clipboard_set = (*env)->GetStaticMethodID(env, clazz, "setClipboardText", "(Ljava/lang/String;)V");
    g_mid_open_url = (*env)->GetStaticMethodID(env, clazz, "openUrl", "(Ljava/lang/String;)V");
    g_mid_keep_screen_on = (*env)->GetStaticMethodID(env, clazz, "setKeepScreenOn", "(Z)V");
    g_mid_perform_haptic_kind = (*env)->GetStaticMethodID(env, clazz, "performHaptic", "(I)V");
    g_mid_show_alert_dialog = (*env)->GetStaticMethodID(env, clazz, "showAlertDialog", "(Ljava/lang/String;Ljava/lang/String;[Ljava/lang/String;I)V");
    g_mid_show_notification = (*env)->GetStaticMethodID(env, clazz, "showNotification", "(Ljava/lang/String;Ljava/lang/String;I)V");
    g_mid_pick_files = (*env)->GetStaticMethodID(env, clazz, "pickFiles", "([Ljava/lang/String;ZZIID)V");
    g_mid_save_file = (*env)->GetStaticMethodID(env, clazz, "saveFile", "(Ljava/lang/String;Ljava/lang/String;I)V");
    g_mid_finish_activity = (*env)->GetStaticMethodID(env, clazz, "finishActivity", "()V");
    g_mid_move_task_to_back = (*env)->GetStaticMethodID(env, clazz, "backgroundTask", "()V");
    g_mid_is_network_connected = (*env)->GetStaticMethodID(env, clazz, "isNetworkConnected", "()Z");
    g_mid_create_web_view = (*env)->GetStaticMethodID(env, clazz, "createWebView", "(I)V");
    g_mid_main_web_view = (*env)->GetStaticMethodID(env, clazz, "setMainWebView", "(IZ)V");
    g_mid_destroy_web_view = (*env)->GetStaticMethodID(env, clazz, "destroyWebView", "(I)V");
    g_mid_load_url = (*env)->GetStaticMethodID(env, clazz, "loadUrl", "(ILjava/lang/String;)V");
    g_mid_load_html = (*env)->GetStaticMethodID(env, clazz, "loadHtml", "(ILjava/lang/String;Ljava/lang/String;)V");
    g_mid_eval_js = (*env)->GetStaticMethodID(env, clazz, "evalJs", "(ILjava/lang/String;)V");
    g_mid_place_web_view = (*env)->GetStaticMethodID(env, clazz, "placeWebView", "(IIIIIIIII)V");
    g_mid_bt_req_perm = (*env)->GetStaticMethodID(env, clazz, "btRequestPermissions", "()V");
    g_mid_bt_start_pairing = (*env)->GetStaticMethodID(env, clazz, "btStartPairing", "()V");
    g_mid_bt_set_audio = (*env)->GetStaticMethodID(env, clazz, "btSetAudioConnected", "(Ljava/lang/String;Z)V");
    g_mid_bt_get_status = (*env)->GetStaticMethodID(env, clazz, "btGetStatus", "()Ljava/lang/String;");
    g_mid_bt_scan_ble = (*env)->GetStaticMethodID(env, clazz, "btScanBle", "()[B");
    g_mid_bt_connect_l2cap = (*env)->GetStaticMethodID(env, clazz, "btConnectL2capSocket", "(Ljava/lang/Object;)Z");
    g_mid_bt_disconnect = (*env)->GetStaticMethodID(env, clazz, "btDisconnect", "()V");
    g_mid_bt_is_connected = (*env)->GetStaticMethodID(env, clazz, "btIsConnected", "()Z");
    g_mid_access_update = (*env)->GetStaticMethodID(env, clazz, "setAccessTree", "([B)V");
    g_mid_bt_send = (*env)->GetStaticMethodID(env, clazz, "btSend", "([B)Z");
    g_mid_bt_poll = (*env)->GetStaticMethodID(env, clazz, "btPoll", "()[B");
    g_mid_bt_last_error = (*env)->GetStaticMethodID(env, clazz, "btGetLastError", "()Ljava/lang/String;");

    g_mid_decode = (*env)->GetStaticMethodID(env, clazz, "submitDecode", "(J)V");
    start_php();
}

JNIEXPORT void JNICALL
Java_com_owner888_myphp_MyphpActivity_nativeSurfaceCreated(JNIEnv *env, jclass clazz, jobject surface) {
    if (g_native_window) {
        ANativeWindow_release(g_native_window);
        g_native_window = NULL;
    }
    if (surface) {
        g_native_window = ANativeWindow_fromSurface(env, surface);
        LOGI("nativeSurfaceCreated: ANativeWindow=%p", g_native_window);
    }
    MyphpEvent ev = {.type = MYPHP_EVENT_SURFACE_CREATED};
    enqueue(ev);
}

JNIEXPORT void JNICALL
Java_com_owner888_myphp_MyphpActivity_nativeSurfaceChanged(JNIEnv *env, jclass clazz, jobject surface, jint width, jint height) {
    g_surface_width = width;
    g_surface_height = height;
    if (surface) {
        if (g_native_window) {
            ANativeWindow_release(g_native_window);
        }
        g_native_window = ANativeWindow_fromSurface(env, surface);
    }
    LOGI("nativeSurfaceChanged: %dx%d, ANativeWindow=%p", width, height, g_native_window);

    MyphpEvent ev = {
        .type = MYPHP_EVENT_SURFACE_CHANGED,
        .width = width,
        .height = height
    };
    enqueue(ev);
}

JNIEXPORT void JNICALL
Java_com_owner888_myphp_MyphpActivity_nativeSurfaceDestroyed(JNIEnv *env, jclass clazz) {
    LOGI("nativeSurfaceDestroyed");
    MyphpEvent ev = {.type = MYPHP_EVENT_SURFACE_DESTROYED};
    enqueue(ev);
    if (g_native_window) {
        ANativeWindow_release(g_native_window);
        g_native_window = NULL;
    }
}

JNIEXPORT void JNICALL
Java_com_owner888_myphp_MyphpActivity_nativeTouchEvent(JNIEnv *env, jclass clazz, jint action, jfloat x, jfloat y, jlong timeMs) {
    MyphpEvent ev = {
        .type = MYPHP_EVENT_TOUCH,
        .action = action,
        .x = x,
        .y = y,
        .time_ms = timeMs
    };
    enqueue(ev);
}

JNIEXPORT void JNICALL
Java_com_owner888_myphp_MyphpActivity_nativeMagnify(JNIEnv *env, jclass clazz, jint phase,
                                                    jfloat x, jfloat y, jfloat factor, jlong timeMs) {
    enqueue((MyphpEvent){.type = MYPHP_EVENT_MAGNIFY, .action = phase, .x = x, .y = y,
                          .factor = factor, .time_ms = timeMs});
}

// What the field with the keyboard asks of it, as EditorInfo's inputType and imeOptions (Android\Window::editorInfo):
// the activity's view gives them to the keyboard, which restarts if it is up
void myphp_set_text_input_traits(int input_type, int ime_options) {
    JNIEnv *env = get_jni_env();
    if (env && g_activity_class && g_mid_set_text_input_traits) {
        (*env)->CallStaticVoidMethod(env, g_activity_class, g_mid_set_text_input_traits, (jint)input_type, (jint)ime_options);
    }
}

void myphp_show_keyboard(void) {
    JNIEnv *env = get_jni_env();
    if (env && g_activity_class && g_mid_show_keyboard) {
        (*env)->CallStaticVoidMethod(env, g_activity_class, g_mid_show_keyboard);
    }
}

void myphp_hide_keyboard(void) {
    JNIEnv *env = get_jni_env();
    if (env && g_activity_class && g_mid_hide_keyboard) {
        (*env)->CallStaticVoidMethod(env, g_activity_class, g_mid_hide_keyboard);
    }
}

JNIEXPORT void JNICALL
Java_com_owner888_myphp_MyphpActivity_nativeImeCommit(JNIEnv *env, jclass clazz, jstring jtext) {
    if (!jtext) return;
    const char *chars = (*env)->GetStringUTFChars(env, jtext, NULL);
    if (!chars) return;

    MyphpEvent ev = {.type = MYPHP_EVENT_IME_COMMIT};
    strncpy(ev.text, chars, sizeof(ev.text) - 1);
    (*env)->ReleaseStringUTFChars(env, jtext, chars);

    enqueue(ev);
}

JNIEXPORT void JNICALL
Java_com_owner888_myphp_MyphpActivity_nativeImeCompose(JNIEnv *env, jclass clazz, jstring jtext) {
    MyphpEvent ev = {.type = MYPHP_EVENT_IME_COMPOSE};
    if (jtext) {
        const char *chars = (*env)->GetStringUTFChars(env, jtext, NULL);
        if (chars) {
            strncpy(ev.text, chars, sizeof(ev.text) - 1);
            (*env)->ReleaseStringUTFChars(env, jtext, chars);
        }
    }
    enqueue(ev);
}

JNIEXPORT void JNICALL
Java_com_owner888_myphp_MyphpActivity_nativeImeDelete(JNIEnv *env, jclass clazz) {
    MyphpEvent ev = {.type = MYPHP_EVENT_IME_DELETE};
    enqueue(ev);
}

JNIEXPORT void JNICALL
Java_com_owner888_myphp_MyphpActivity_nativeKeyEvent(JNIEnv *env, jclass clazz, jint keyCode, jint action, jint metaState) {
    MyphpEvent ev = {
        .type = MYPHP_EVENT_KEY,
        .action = action,
        .width = keyCode,
        .height = metaState // for key events, Android KeyEvent's modifier mask
    };
    enqueue(ev);
}

JNIEXPORT void JNICALL
Java_com_owner888_myphp_MyphpActivity_nativePause(JNIEnv *env, jclass clazz) {
    LOGI("nativePause");
    MyphpEvent ev = {.type = MYPHP_EVENT_PAUSE};
    enqueue(ev);
}

JNIEXPORT void JNICALL
Java_com_owner888_myphp_MyphpActivity_nativeStop(JNIEnv *env, jclass clazz) {
    MyphpEvent ev = {.type = MYPHP_EVENT_STOP};
    enqueue(ev);
}

JNIEXPORT void JNICALL
Java_com_owner888_myphp_MyphpActivity_nativeResume(JNIEnv *env, jclass clazz) {
    LOGI("nativeResume");
    MyphpEvent ev = {.type = MYPHP_EVENT_RESUME};
    enqueue(ev);
}

JNIEXPORT void JNICALL
Java_com_owner888_myphp_MyphpActivity_nativeConfigurationChanged(JNIEnv *env, jclass clazz, jboolean isDark, jint insetTop, jint insetBottom, jint insetLeft, jint insetRight, jint keyboard, jfloat fontScale, jboolean reduceMotion) {
    LOGI("nativeConfigurationChanged: dark=%d insets=[%d, %d, %d, %d] keyboard=%d fontScale=%.2f reduceMotion=%d", isDark, insetTop, insetBottom, insetLeft, insetRight, keyboard, fontScale, reduceMotion);
    MyphpEvent ev = {
        .type = MYPHP_EVENT_CONFIGURATION,
        .night_mode = isDark ? 1 : 0,
        .insets = {insetTop, insetBottom, insetLeft, insetRight},
        .keyboard = keyboard,
        .font_scale = fontScale,
        .reduce_motion = reduceMotion ? 1 : 0
    };
    enqueue(ev);
}

int myphp_clipboard_get_text(char *out, int max_len) {
    if (!out || max_len <= 0) return 0;
    out[0] = 0;
    JNIEnv *env = get_jni_env();
    if (!env || !g_activity_class || !g_mid_clipboard_get) return 0;

    jstring jtext = (jstring)(*env)->CallStaticObjectMethod(env, g_activity_class, g_mid_clipboard_get);
    if (!jtext) return 0;

    const char *chars = (*env)->GetStringUTFChars(env, jtext, NULL);
    if (!chars) {
        (*env)->DeleteLocalRef(env, jtext);
        return 0;
    }

    strncpy(out, chars, max_len - 1);
    out[max_len - 1] = 0;
    int len = (int)strlen(out);

    (*env)->ReleaseStringUTFChars(env, jtext, chars);
    (*env)->DeleteLocalRef(env, jtext);
    return len;
}

void myphp_clipboard_set_text(const char *text) {
    if (!text) return;
    JNIEnv *env = get_jni_env();
    if (!env || !g_activity_class || !g_mid_clipboard_set) return;

    jstring jtext = (*env)->NewStringUTF(env, text);
    (*env)->CallStaticVoidMethod(env, g_activity_class, g_mid_clipboard_set, jtext);
    (*env)->DeleteLocalRef(env, jtext);
}

void myphp_open_url(const char *url) {
    if (!url) return;
    JNIEnv *env = get_jni_env();
    if (!env || !g_activity_class || !g_mid_open_url) return;

    jstring jurl = (*env)->NewStringUTF(env, url);
    (*env)->CallStaticVoidMethod(env, g_activity_class, g_mid_open_url, jurl);
    (*env)->DeleteLocalRef(env, jurl);
}

void myphp_set_keep_screen_on(int on) {
    JNIEnv *env = get_jni_env();
    if (!env || !g_activity_class || !g_mid_keep_screen_on) return;
    (*env)->CallStaticVoidMethod(env, g_activity_class, g_mid_keep_screen_on, (jboolean)(on ? JNI_TRUE : JNI_FALSE));
}

// A line of the app's log (MyPHP\Logger) into logcat under MyPHP at its level: verbose, debug, info, warning,
// error, fault as fatal.
void myphp_android_log(int level, const char *message) {
    static const int prio[] = {ANDROID_LOG_VERBOSE, ANDROID_LOG_DEBUG, ANDROID_LOG_INFO, ANDROID_LOG_WARN, ANDROID_LOG_ERROR, ANDROID_LOG_FATAL};
    __android_log_write(prio[level < 0 ? 0 : (level > 5 ? 5 : level)], LOG_TAG, message);
}

// Plays one of View.HapticFeedbackConstants (Platform\Android\Shell::CONSTANTS) on the surface view.
void myphp_perform_haptic_kind(int constant) {
    JNIEnv *env = get_jni_env();
    if (!env || !g_activity_class || !g_mid_perform_haptic_kind) return;
    (*env)->CallStaticVoidMethod(env, g_activity_class, g_mid_perform_haptic_kind, (jint)constant);
}

void myphp_show_alert_dialog(const char *title, const char *message, const char **buttons, int button_count, int callback_id) {
    JNIEnv *env = get_jni_env();
    if (!env || !g_activity_class || !g_mid_show_alert_dialog) return;

    jstring jtitle = title ? (*env)->NewStringUTF(env, title) : NULL;
    jstring jmsg = message ? (*env)->NewStringUTF(env, message) : NULL;

    jclass string_cls = (*env)->FindClass(env, "java/lang/String");
    jobjectArray jbtns = NULL;
    if (buttons && button_count > 0 && string_cls) {
        jbtns = (*env)->NewObjectArray(env, button_count, string_cls, NULL);
        for (int i = 0; i < button_count; i++) {
            if (buttons[i]) {
                jstring bstr = (*env)->NewStringUTF(env, buttons[i]);
                (*env)->SetObjectArrayElement(env, jbtns, i, bstr);
                (*env)->DeleteLocalRef(env, bstr);
            }
        }
    }

    (*env)->CallStaticVoidMethod(env, g_activity_class, g_mid_show_alert_dialog, jtitle, jmsg, jbtns, callback_id);

    if (jtitle) (*env)->DeleteLocalRef(env, jtitle);
    if (jmsg) (*env)->DeleteLocalRef(env, jmsg);
    if (jbtns) (*env)->DeleteLocalRef(env, jbtns);
    if (string_cls) (*env)->DeleteLocalRef(env, string_cls);
}

JNIEXPORT void JNICALL
Java_com_owner888_myphp_MyphpActivity_nativeDialogResult(JNIEnv *env, jclass clazz, jint callbackId, jint buttonIndex) {
    LOGI("nativeDialogResult: callbackId=%d buttonIndex=%d", callbackId, buttonIndex);
    MyphpEvent ev = {
        .type = MYPHP_EVENT_DIALOG_RESULT,
        .action = buttonIndex,
        .width = callbackId
    };
    enqueue(ev);
}

// Dialog::open / Dialog::save: MyphpActivity.pickFiles / saveFile answer through nativeFilesResult,
// kept here by callback id (the paths can be long, the event's text cannot) until PHP takes them.
#define MAX_FILES_RESULTS 8
static struct { int callback_id; char *paths; } g_files_results[MAX_FILES_RESULTS];

void myphp_pick_files(const char **mime_types, int mime_count, int multiple, int photos, int callback_id, int max_dimension, double quality) {
    JNIEnv *env = get_jni_env();
    if (!env || !g_activity_class || !g_mid_pick_files) return;
    jclass string_cls = (*env)->FindClass(env, "java/lang/String");
    jobjectArray jtypes = (*env)->NewObjectArray(env, mime_count, string_cls, NULL);
    for (int i = 0; i < mime_count; i++) {
        jstring s = (*env)->NewStringUTF(env, mime_types[i]);
        (*env)->SetObjectArrayElement(env, jtypes, i, s);
        (*env)->DeleteLocalRef(env, s);
    }
    (*env)->CallStaticVoidMethod(env, g_activity_class, g_mid_pick_files, jtypes, (jboolean)(multiple ? JNI_TRUE : JNI_FALSE), (jboolean)(photos ? JNI_TRUE : JNI_FALSE), callback_id, max_dimension, quality);
    (*env)->DeleteLocalRef(env, jtypes);
    (*env)->DeleteLocalRef(env, string_cls);
}

void myphp_save_file(const char *mime_type, const char *name, int callback_id) {
    JNIEnv *env = get_jni_env();
    if (!env || !g_activity_class || !g_mid_save_file) return;
    jstring jmime = (*env)->NewStringUTF(env, mime_type ? mime_type : "");
    jstring jname = (*env)->NewStringUTF(env, name ? name : "");
    (*env)->CallStaticVoidMethod(env, g_activity_class, g_mid_save_file, jmime, jname, callback_id);
    (*env)->DeleteLocalRef(env, jmime);
    (*env)->DeleteLocalRef(env, jname);
}

JNIEXPORT void JNICALL
Java_com_owner888_myphp_MyphpActivity_nativeFilesResult(JNIEnv *env, jclass clazz, jint callbackId, jstring jpaths) {
    const char *chars = jpaths ? (*env)->GetStringUTFChars(env, jpaths, NULL) : "";
    for (int i = 0; i < MAX_FILES_RESULTS; i++) {
        if (g_files_results[i].paths == NULL) {
            g_files_results[i].callback_id = callbackId;
            g_files_results[i].paths = strdup(chars);
            break;
        }
    }
    if (jpaths) (*env)->ReleaseStringUTFChars(env, jpaths, chars);
    MyphpEvent ev = { .type = MYPHP_EVENT_FILES_RESULT, .width = callbackId };
    enqueue(ev);
}

// The paths of callback_id into out (NUL-terminated, truncated to max_len), their length; -1 when none yet.
int myphp_take_files_result(int callback_id, char *out, int max_len) {
    int len = -1;
    for (int i = 0; i < MAX_FILES_RESULTS; i++) {
        if (g_files_results[i].paths != NULL && g_files_results[i].callback_id == callback_id) {
            len = (int)strlen(g_files_results[i].paths);
            if (out && max_len > 0) {
                strncpy(out, g_files_results[i].paths, max_len - 1);
                out[max_len - 1] = 0;
            }
            free(g_files_results[i].paths);
            g_files_results[i].paths = NULL;
            break;
        }
    }
    return len;
}

void myphp_show_notification(const char *title, const char *body, int id) {
    JNIEnv *env = get_jni_env();
    if (!env || !g_activity_class || !g_mid_show_notification) return;

    jstring jtitle = title ? (*env)->NewStringUTF(env, title) : NULL;
    jstring jbody = body ? (*env)->NewStringUTF(env, body) : NULL;

    (*env)->CallStaticVoidMethod(env, g_activity_class, g_mid_show_notification, jtitle, jbody, id);

    if (jtitle) (*env)->DeleteLocalRef(env, jtitle);
    if (jbody) (*env)->DeleteLocalRef(env, jbody);
}

int myphp_is_network_connected(void) {
    JNIEnv *env = get_jni_env();
    if (!env || !g_activity_class || !g_mid_is_network_connected) return 0;
    jboolean conn = (*env)->CallStaticBooleanMethod(env, g_activity_class, g_mid_is_network_connected);
    return conn ? 1 : 0;
}

void myphp_create_web_view(int page_id) {
    JNIEnv *env = get_jni_env();
    if (!env || !g_activity_class || !g_mid_create_web_view) return;
    (*env)->CallStaticVoidMethod(env, g_activity_class, g_mid_create_web_view, page_id);
}

void myphp_destroy_web_view(int page_id) {
    JNIEnv *env = get_jni_env();
    if (!env || !g_activity_class || !g_mid_destroy_web_view) return;
    (*env)->CallStaticVoidMethod(env, g_activity_class, g_mid_destroy_web_view, page_id);
}

void myphp_load_url(int page_id, const char *url) {
    if (!url) return;
    JNIEnv *env = get_jni_env();
    if (!env || !g_activity_class || !g_mid_load_url) return;
    jstring jurl = (*env)->NewStringUTF(env, url);
    (*env)->CallStaticVoidMethod(env, g_activity_class, g_mid_load_url, page_id, jurl);
    (*env)->DeleteLocalRef(env, jurl);
}

void myphp_load_html(int page_id, const char *html, const char *base_url) {
    if (!html) return;
    JNIEnv *env = get_jni_env();
    if (!env || !g_activity_class || !g_mid_load_html) return;
    jstring jhtml = (*env)->NewStringUTF(env, html);
    jstring jbase = base_url ? (*env)->NewStringUTF(env, base_url) : NULL;
    (*env)->CallStaticVoidMethod(env, g_activity_class, g_mid_load_html, page_id, jhtml, jbase);
    (*env)->DeleteLocalRef(env, jhtml);
    if (jbase) (*env)->DeleteLocalRef(env, jbase);
}

void myphp_eval_js(int page_id, const char *script) {
    if (!script) return;
    JNIEnv *env = get_jni_env();
    if (!env || !g_activity_class || !g_mid_eval_js) return;
    jstring jscript = (*env)->NewStringUTF(env, script);
    (*env)->CallStaticVoidMethod(env, g_activity_class, g_mid_eval_js, page_id, jscript);
    (*env)->DeleteLocalRef(env, jscript);
}

void myphp_main_web_view(int page_id, int visible) {
    JNIEnv *env = get_jni_env();
    if (!env || !g_activity_class || !g_mid_main_web_view) return;
    (*env)->CallStaticVoidMethod(env, g_activity_class, g_mid_main_web_view, page_id, (jboolean)(visible ? JNI_TRUE : JNI_FALSE));
}

void myphp_place_web_view(int page_id, int x, int y, int w, int h, int cx, int cy, int cw, int ch) {
    JNIEnv *env = get_jni_env();
    if (!env || !g_activity_class || !g_mid_place_web_view) return;
    (*env)->CallStaticVoidMethod(env, g_activity_class, g_mid_place_web_view, page_id, x, y, w, h, cx, cy, cw, ch);
}

// A page's messages, whole (the event's text could not hold one): strdup'ed in a list, in order, one
// event each; PHP takes the next with myphp_take_web_message and frees it. Nothing is dropped.
typedef struct MyphpWebMsg { char *msg; struct MyphpWebMsg *next; } MyphpWebMsg;
static MyphpWebMsg *g_web_msg_first = NULL, *g_web_msg_last = NULL;

JNIEXPORT void JNICALL
Java_com_owner888_myphp_MyphpActivity_nativeOnWebMessage(JNIEnv *env, jclass clazz, jint pageId, jstring jmsg) {
    if (!jmsg) return;
    const char *chars = (*env)->GetStringUTFChars(env, jmsg, NULL);
    if (!chars) return;
    MyphpWebMsg *m = malloc(sizeof(MyphpWebMsg));
    m->msg = strdup(chars);
    m->next = NULL;
    (*env)->ReleaseStringUTFChars(env, jmsg, chars);
    if (g_web_msg_last) g_web_msg_last->next = m; else g_web_msg_first = m;
    g_web_msg_last = m;
    MyphpEvent ev = { .type = MYPHP_EVENT_WEB_MESSAGE, .action = pageId };
    enqueue(ev);
}

char *myphp_take_web_message(void) {
    char *msg = NULL;
    MyphpWebMsg *m = g_web_msg_first;
    if (m) {
        g_web_msg_first = m->next;
        if (!g_web_msg_first) g_web_msg_last = NULL;
        msg = m->msg;
        free(m);
    }
    return msg;
}

void myphp_free_web_message(char *msg) {
    free(msg);
}

JNIEXPORT void JNICALL
Java_com_owner888_myphp_MyphpActivity_nativeBack(JNIEnv *env, jclass clazz) {
    MyphpEvent ev = { .type = MYPHP_EVENT_BACK };
    enqueue(ev);
}

JNIEXPORT void JNICALL
Java_com_owner888_myphp_MyphpActivity_nativeSignal(JNIEnv *env, jclass clazz) {
    myphp_signal_backend();
}

// ---- Accessibility: TalkBack reads PHP's frames (MyphpAccess.java) ----------
// 1 once a screen reader asked (which may be before PHP's loop runs), 2 once PHP was told (myphp_take_access_on).
static volatile int g_access_on = 0;

JNIEXPORT void JNICALL
Java_com_owner888_myphp_MyphpActivity_nativeAccessOn(JNIEnv *env, jclass clazz) {
    if (g_access_on == 0) { g_access_on = 1; }
    myphp_signal_backend();
}

JNIEXPORT void JNICALL
Java_com_owner888_myphp_MyphpActivity_nativeAccessAction(JNIEnv *env, jclass clazz, jlong node, jint action, jint index) {
    MyphpEvent ev = {.type = MYPHP_EVENT_ACCESS, .action = action, .width = index, .time_ms = node};
    enqueue(ev);
}

// 1 once, when a screen reader asked: PHP describes its frames from then on.
int myphp_take_access_on(void) {
    if (g_access_on == 1) { g_access_on = 2; return 1; }
    return 0;
}

// The elements of the frame, as JSON (UI\AccessElements::encode), to MyphpAccess: bytes, as its UTF-8 is not JNI's.
void myphp_access_update(const char *json) {
    if (!json) return;
    JNIEnv *env = get_jni_env();
    if (!env || !g_activity_class || !g_mid_access_update) return;
    jsize n = (jsize)strlen(json);
    jbyteArray bytes = (*env)->NewByteArray(env, n);
    (*env)->SetByteArrayRegion(env, bytes, 0, n, (const jbyte *)json);
    (*env)->CallStaticVoidMethod(env, g_activity_class, g_mid_access_update, bytes);
    (*env)->DeleteLocalRef(env, bytes);
}

// Probes which BluetoothSocket L2CAP constructor signature exists in ART via JNI.
// Availability depends on the OS; do not assume access to non-SDK constructors.
static const char* probe_l2cap_ctor_from_c(JNIEnv *env) {
    jclass sockCls = (*env)->FindClass(env, "android/bluetooth/BluetoothSocket");
    if (!sockCls) {
        if ((*env)->ExceptionCheck(env)) (*env)->ExceptionClear(env);
        return "missing_class";
    }

    static const struct {
        const char *name;
        const char *sig;
    } specs[] = {
        {"A16QPR3_A17(Adapter,Device,type,auth,enc,psm,uuid)", "(Landroid/bluetooth/BluetoothAdapter;Landroid/bluetooth/BluetoothDevice;IZZILandroid/os/ParcelUuid;)V"},
        {"A15_16(Device,type,auth,enc,psm,uuid)", "(Landroid/bluetooth/BluetoothDevice;IZZILandroid/os/ParcelUuid;)V"},
        {"A14(Device,type,fd,auth,enc,psm,uuid)", "(Landroid/bluetooth/BluetoothDevice;IIZZILandroid/os/ParcelUuid;)V"},
        {"A12_13(type,fd,auth,enc,Device,psm,uuid)", "(IIZZLandroid/bluetooth/BluetoothDevice;ILandroid/os/ParcelUuid;)V"},
        {"Legacy(type,auth,enc,Device,psm,uuid)", "(IZZLandroid/bluetooth/BluetoothDevice;ILandroid/os/ParcelUuid;)V"},
    };

    for (size_t i = 0; i < sizeof(specs) / sizeof(specs[0]); i++) {
        jmethodID mid = (*env)->GetMethodID(env, sockCls, "<init>", specs[i].sig);
        if ((*env)->ExceptionCheck(env)) (*env)->ExceptionClear(env);
        if (mid) {
            (*env)->DeleteLocalRef(env, sockCls);
            return specs[i].name;
        }
    }

    (*env)->DeleteLocalRef(env, sockCls);
    return "blocked_by_hidden_api";
}

// Instantiates BluetoothSocket for Classic L2CAP (type = 3)
static jobject create_l2cap_socket_from_c(JNIEnv *env, const char *mac, jint psm) {
    jclass adapterCls = (*env)->FindClass(env, "android/bluetooth/BluetoothAdapter");
    jclass sockCls = (*env)->FindClass(env, "android/bluetooth/BluetoothSocket");
    jclass uuidCls = (*env)->FindClass(env, "android/os/ParcelUuid");
    if (!adapterCls || !sockCls || !uuidCls) {
        if ((*env)->ExceptionCheck(env)) (*env)->ExceptionClear(env);
        return NULL;
    }

    jmethodID getDefMid = (*env)->GetStaticMethodID(env, adapterCls, "getDefaultAdapter", "()Landroid/bluetooth/BluetoothAdapter;");
    jobject adapter = getDefMid ? (*env)->CallStaticObjectMethod(env, adapterCls, getDefMid) : NULL;
    if (!adapter) {
        if ((*env)->ExceptionCheck(env)) (*env)->ExceptionClear(env);
        return NULL;
    }

    jmethodID getDevMid = (*env)->GetMethodID(env, adapterCls, "getRemoteDevice", "(Ljava/lang/String;)Landroid/bluetooth/BluetoothDevice;");
    jstring jmac = (*env)->NewStringUTF(env, mac);
    jobject device = getDevMid ? (*env)->CallObjectMethod(env, adapter, getDevMid, jmac) : NULL;
    (*env)->DeleteLocalRef(env, jmac);
    if (!device) {
        if ((*env)->ExceptionCheck(env)) (*env)->ExceptionClear(env);
        return NULL;
    }

    jmethodID fromStrMid = (*env)->GetStaticMethodID(env, uuidCls, "fromString", "(Ljava/lang/String;)Landroid/os/ParcelUuid;");
    jstring juuidStr = (*env)->NewStringUTF(env, "74ec2172-0bad-4d01-8f77-997b2be0722a");
    jobject uuid = fromStrMid ? (*env)->CallStaticObjectMethod(env, uuidCls, fromStrMid, juuidStr) : NULL;
    (*env)->DeleteLocalRef(env, juuidStr);

    const jint TYPE_L2CAP = 3;
    jobject sock = NULL;

    // 1. Android 16 QPR3 / Android 17 signature
    jmethodID mid1 = (*env)->GetMethodID(env, sockCls, "<init>",
        "(Landroid/bluetooth/BluetoothAdapter;Landroid/bluetooth/BluetoothDevice;IZZILandroid/os/ParcelUuid;)V");
    if ((*env)->ExceptionCheck(env)) (*env)->ExceptionClear(env);
    if (mid1) {
        sock = (*env)->NewObject(env, sockCls, mid1, adapter, device, TYPE_L2CAP, JNI_TRUE, JNI_TRUE, psm, uuid);
        if ((*env)->ExceptionCheck(env)) { (*env)->ExceptionClear(env); sock = NULL; }
        return sock;
    }

    // 2. Android 15-16 signature
    jmethodID mid2 = (*env)->GetMethodID(env, sockCls, "<init>",
        "(Landroid/bluetooth/BluetoothDevice;IZZILandroid/os/ParcelUuid;)V");
    if ((*env)->ExceptionCheck(env)) (*env)->ExceptionClear(env);
    if (mid2) {
        sock = (*env)->NewObject(env, sockCls, mid2, device, TYPE_L2CAP, JNI_TRUE, JNI_TRUE, psm, uuid);
        if ((*env)->ExceptionCheck(env)) { (*env)->ExceptionClear(env); sock = NULL; }
        return sock;
    }

    // 3. Android 14 signature
    jmethodID mid3 = (*env)->GetMethodID(env, sockCls, "<init>",
        "(Landroid/bluetooth/BluetoothDevice;IIZZILandroid/os/ParcelUuid;)V");
    if ((*env)->ExceptionCheck(env)) (*env)->ExceptionClear(env);
    if (mid3) {
        sock = (*env)->NewObject(env, sockCls, mid3, device, TYPE_L2CAP, 1, JNI_TRUE, JNI_TRUE, psm, uuid);
        if ((*env)->ExceptionCheck(env)) { (*env)->ExceptionClear(env); sock = NULL; }
        return sock;
    }

    // 4. Android 12-13 signature
    jmethodID mid4 = (*env)->GetMethodID(env, sockCls, "<init>",
        "(IIZZLandroid/bluetooth/BluetoothDevice;ILandroid/os/ParcelUuid;)V");
    if ((*env)->ExceptionCheck(env)) (*env)->ExceptionClear(env);
    if (mid4) {
        sock = (*env)->NewObject(env, sockCls, mid4, TYPE_L2CAP, 1, JNI_TRUE, JNI_TRUE, device, psm, uuid);
        if ((*env)->ExceptionCheck(env)) { (*env)->ExceptionClear(env); sock = NULL; }
        return sock;
    }

    // 5. Legacy signature
    jmethodID mid5 = (*env)->GetMethodID(env, sockCls, "<init>",
        "(IZZLandroid/bluetooth/BluetoothDevice;ILandroid/os/ParcelUuid;)V");
    if ((*env)->ExceptionCheck(env)) (*env)->ExceptionClear(env);
    if (mid5) {
        sock = (*env)->NewObject(env, sockCls, mid5, TYPE_L2CAP, JNI_TRUE, JNI_TRUE, device, psm, uuid);
        if ((*env)->ExceptionCheck(env)) { (*env)->ExceptionClear(env); sock = NULL; }
    }
    return sock;
}

void myphp_bt_request_permissions(void) {
    JNIEnv *env = get_jni_env();
    if (!env || !g_activity_class || !g_mid_bt_req_perm) return;
    (*env)->CallStaticVoidMethod(env, g_activity_class, g_mid_bt_req_perm);
}

void myphp_bt_start_pairing(void) {
    JNIEnv *env = get_jni_env();
    if (!env || !g_activity_class || !g_mid_bt_start_pairing) return;
    (*env)->CallStaticVoidMethod(env, g_activity_class, g_mid_bt_start_pairing);
}

void myphp_bt_set_audio_connected(const char *mac, int connect) {
    if (!mac) return;
    JNIEnv *env = get_jni_env();
    if (!env || !g_activity_class || !g_mid_bt_set_audio) return;
    jstring jmac = (*env)->NewStringUTF(env, mac);
    (*env)->CallStaticVoidMethod(env, g_activity_class, g_mid_bt_set_audio, jmac, (jboolean)(connect ? JNI_TRUE : JNI_FALSE));
    (*env)->DeleteLocalRef(env, jmac);
}

int myphp_bt_get_status(char *out, int max_len) {
    if (!out || max_len <= 0) return 0;
    out[0] = 0;
    JNIEnv *env = get_jni_env();
    if (!env || !g_activity_class || !g_mid_bt_get_status) return 0;

    // Probe BluetoothSocket constructor
    const char *ctor_sig = probe_l2cap_ctor_from_c(env);
    char vendor_id[PROP_VALUE_MAX] = {0};
    __system_property_get("bluetooth.device_id.vendor_id", vendor_id);

    jstring jstr = (jstring)(*env)->CallStaticObjectMethod(env, g_activity_class, g_mid_bt_get_status);
    if (!jstr) return 0;
    const char *chars = (*env)->GetStringUTFChars(env, jstr, NULL);
    if (!chars) {
        (*env)->DeleteLocalRef(env, jstr);
        return 0;
    }
    snprintf(out, max_len, "ctor=%s|vendorId=%s|%s", ctor_sig, vendor_id, chars);
    int len = (int)strlen(out);
    (*env)->ReleaseStringUTFChars(env, jstr, chars);
    (*env)->DeleteLocalRef(env, jstr);
    return len;
}

int myphp_bt_scan_ble(uint8_t *out, int max_len) {
    if (!out || max_len <= 0) return 0;
    JNIEnv *env = get_jni_env();
    if (!env || !g_activity_class || !g_mid_bt_scan_ble) return 0;

    jbyteArray jarr = (jbyteArray)(*env)->CallStaticObjectMethod(env, g_activity_class, g_mid_bt_scan_ble);
    if (!jarr) return 0;
    jsize len = (*env)->GetArrayLength(env, jarr);
    if (len > max_len) len = max_len;
    (*env)->GetByteArrayRegion(env, jarr, 0, len, (jbyte*)out);
    (*env)->DeleteLocalRef(env, jarr);
    return (int)len;
}

int myphp_bt_connect_l2cap(const char *mac, int psm, char *err_out, int err_max) {
    if (err_out && err_max > 0) err_out[0] = 0;
    if (!mac) return 0;
    JNIEnv *env = get_jni_env();
    if (!env || !g_activity_class || !g_mid_bt_connect_l2cap) return 0;

    // Instantiate BluetoothSocket
    jobject sock = create_l2cap_socket_from_c(env, mac, psm);
    if (!sock) {
        if (err_out && err_max > 0) {
            snprintf(err_out, err_max, "Failed to instantiate BluetoothSocket for L2CAP PSM %d from JNI", psm);
        }
        return 0;
    }

    jboolean ok = (*env)->CallStaticBooleanMethod(env, g_activity_class, g_mid_bt_connect_l2cap, sock);
    (*env)->DeleteLocalRef(env, sock);

    if (!ok && err_out && err_max > 0 && g_mid_bt_last_error) {
        jstring jerr = (jstring)(*env)->CallStaticObjectMethod(env, g_activity_class, g_mid_bt_last_error);
        if (jerr) {
            const char *chars = (*env)->GetStringUTFChars(env, jerr, NULL);
            if (chars) {
                strncpy(err_out, chars, err_max - 1);
                err_out[err_max - 1] = 0;
                (*env)->ReleaseStringUTFChars(env, jerr, chars);
            }
            (*env)->DeleteLocalRef(env, jerr);
        }
    }
    return ok ? 1 : 0;
}

void myphp_bt_disconnect(void) {
    JNIEnv *env = get_jni_env();
    if (!env || !g_activity_class || !g_mid_bt_disconnect) return;
    (*env)->CallStaticVoidMethod(env, g_activity_class, g_mid_bt_disconnect);
}

int myphp_bt_is_connected(void) {
    JNIEnv *env = get_jni_env();
    if (!env || !g_activity_class || !g_mid_bt_is_connected) return 0;
    jboolean ok = (*env)->CallStaticBooleanMethod(env, g_activity_class, g_mid_bt_is_connected);
    return ok ? 1 : 0;
}

int myphp_bt_send(const uint8_t *data, int len) {
    if (!data || len <= 0) return 0;
    JNIEnv *env = get_jni_env();
    if (!env || !g_activity_class || !g_mid_bt_send) return 0;

    jbyteArray jarr = (*env)->NewByteArray(env, len);
    if (!jarr) return 0;
    (*env)->SetByteArrayRegion(env, jarr, 0, len, (const jbyte*)data);
    jboolean ok = (*env)->CallStaticBooleanMethod(env, g_activity_class, g_mid_bt_send, jarr);
    (*env)->DeleteLocalRef(env, jarr);
    return ok ? 1 : 0;
}

int myphp_bt_poll(uint8_t *out, int max_len) {
    if (!out || max_len <= 0) return 0;
    JNIEnv *env = get_jni_env();
    if (!env || !g_activity_class || !g_mid_bt_poll) return 0;

    jbyteArray jarr = (jbyteArray)(*env)->CallStaticObjectMethod(env, g_activity_class, g_mid_bt_poll);
    if (!jarr) return 0;
    jsize len = (*env)->GetArrayLength(env, jarr);
    if (len > max_len) len = max_len;
    (*env)->GetByteArrayRegion(env, jarr, 0, len, (jbyte*)out);
    (*env)->DeleteLocalRef(env, jarr);
    return (int)len;
}

// ============================================================================
// Direct JNI Bridge for PHP ext-ffi & JNIgen (Flutter 3.50-style direct interop)
// Allows calling ANY Android Java/Kotlin class, constructor, method or field
// directly and synchronously from PHP without writing C glue per method!
// ============================================================================

void* myphp_jni_env(void) {
    return (void*)get_jni_env();
}

void* myphp_jni_activity(void) {
    if (g_activity_obj) return (void*)g_activity_obj;
    JNIEnv *env = get_jni_env();
    if (!env || !g_activity_class) return NULL;
    jfieldID fid = (*env)->GetStaticFieldID(env, g_activity_class, "sInstance", "Lcom/owner888/myphp/MyphpActivity;");
    if ((*env)->ExceptionCheck(env) || !fid) {
        (*env)->ExceptionClear(env);
        return NULL;
    }
    jobject local = (*env)->GetStaticObjectField(env, g_activity_class, fid);
    if (!local) return NULL;
    g_activity_obj = (*env)->NewGlobalRef(env, local);
    (*env)->DeleteLocalRef(env, local);
    return (void*)g_activity_obj;
}

/* A class of the app's own dex, by the class loader of the activity's class (a slash-separated name). */
static jclass find_app_class(JNIEnv *env, const char *name) {
    if (!g_activity_class) return NULL;
    jclass classClass = (*env)->FindClass(env, "java/lang/Class");
    jclass loaderClass = (*env)->FindClass(env, "java/lang/ClassLoader");
    jmethodID getLoader = (*env)->GetMethodID(env, classClass, "getClassLoader", "()Ljava/lang/ClassLoader;");
    jmethodID loadClass = (*env)->GetMethodID(env, loaderClass, "loadClass", "(Ljava/lang/String;)Ljava/lang/Class;");
    jobject loader = (*env)->CallObjectMethod(env, (jobject)g_activity_class, getLoader);
    jclass found = NULL;
    if (loader) {
        char dotted[256];
        size_t i = 0;
        for (; name[i] && i < sizeof(dotted) - 1; i++) dotted[i] = name[i] == '/' ? '.' : name[i];
        dotted[i] = 0;
        jstring jname = (*env)->NewStringUTF(env, dotted);
        found = (jclass)(*env)->CallObjectMethod(env, loader, loadClass, jname);
        if ((*env)->ExceptionCheck(env)) {
            (*env)->ExceptionClear(env);
            found = NULL;
        }
        (*env)->DeleteLocalRef(env, jname);
        (*env)->DeleteLocalRef(env, loader);
    }
    (*env)->DeleteLocalRef(env, classClass);
    (*env)->DeleteLocalRef(env, loaderClass);
    return found;
}

void* myphp_jni_find_class(const char *name) {
    JNIEnv *env = get_jni_env();
    if (!env || !name) return NULL;
    if (g_activity_class && strcmp(name, "com/owner888/myphp/MyphpActivity") == 0) {
        return (void*)g_activity_class;
    }
    jclass local = (*env)->FindClass(env, name);
    if ((*env)->ExceptionCheck(env) || !local) {
        (*env)->ExceptionClear(env);
        local = find_app_class(env, name); // use the Activity class loader for a project's android/java classes
        if (!local) return NULL;
    }
    jclass global = (jclass)(*env)->NewGlobalRef(env, local);
    (*env)->DeleteLocalRef(env, local);
    return (void*)global;
}

void* myphp_jni_get_method(void *cls, const char *name, const char *sig, int is_static) {
    JNIEnv *env = get_jni_env();
    if (!env || !cls || !name || !sig) return NULL;
    jmethodID mid = is_static
        ? (*env)->GetStaticMethodID(env, (jclass)cls, name, sig)
        : (*env)->GetMethodID(env, (jclass)cls, name, sig);
    if ((*env)->ExceptionCheck(env)) {
        (*env)->ExceptionClear(env);
        return NULL;
    }
    return (void*)mid;
}

void* myphp_jni_get_field(void *cls, const char *name, const char *sig, int is_static) {
    JNIEnv *env = get_jni_env();
    if (!env || !cls || !name || !sig) return NULL;
    jfieldID fid = is_static
        ? (*env)->GetStaticFieldID(env, (jclass)cls, name, sig)
        : (*env)->GetFieldID(env, (jclass)cls, name, sig);
    if ((*env)->ExceptionCheck(env)) {
        (*env)->ExceptionClear(env);
        return NULL;
    }
    return (void*)fid;
}

void* myphp_jni_new_string(const char *utf8) {
    JNIEnv *env = get_jni_env();
    if (!env || !utf8) return NULL;
    jstring local = (*env)->NewStringUTF(env, utf8);
    if (!local) return NULL;
    jobject global = (*env)->NewGlobalRef(env, local);
    (*env)->DeleteLocalRef(env, local);
    return (void*)global;
}

int myphp_jni_get_string(void *jstr, char *out, int max_len) {
    JNIEnv *env = get_jni_env();
    if (!env || !jstr || !out || max_len <= 0) return 0;
    const char *chars = (*env)->GetStringUTFChars(env, (jstring)jstr, NULL);
    if (!chars) return 0;
    int len = (int)strlen(chars);
    if (len >= max_len) len = max_len - 1;
    memcpy(out, chars, len);
    out[len] = '\0';
    (*env)->ReleaseStringUTFChars(env, (jstring)jstr, chars);
    return len;
}

void myphp_jni_delete_ref(void *global_ref) {
    JNIEnv *env = get_jni_env();
    if (env && global_ref) {
        (*env)->DeleteGlobalRef(env, (jobject)global_ref);
    }
}

void* myphp_jni_new_object(void *cls, void *ctor_mid, const jvalue *args) {
    JNIEnv *env = get_jni_env();
    if (!env || !cls || !ctor_mid) return NULL;
    jobject local = (*env)->NewObjectA(env, (jclass)cls, (jmethodID)ctor_mid, args);
    if ((*env)->ExceptionCheck(env) || !local) {
        (*env)->ExceptionClear(env);
        return NULL;
    }
    jobject global = (*env)->NewGlobalRef(env, local);
    (*env)->DeleteLocalRef(env, local);
    return (void*)global;
}

int64_t myphp_jni_call_long(void *target, void *mid, int is_static, char ret_type, const jvalue *args) {
    JNIEnv *env = get_jni_env();
    if (!env || !target || !mid) return 0;
    int64_t res = 0;
    switch (ret_type) {
        case 'V':
            if (is_static) (*env)->CallStaticVoidMethodA(env, (jclass)target, (jmethodID)mid, args);
            else           (*env)->CallVoidMethodA(env, (jobject)target, (jmethodID)mid, args);
            break;
        case 'Z':
            res = is_static ? (*env)->CallStaticBooleanMethodA(env, (jclass)target, (jmethodID)mid, args)
                            : (*env)->CallBooleanMethodA(env, (jobject)target, (jmethodID)mid, args);
            break;
        case 'B':
            res = is_static ? (*env)->CallStaticByteMethodA(env, (jclass)target, (jmethodID)mid, args)
                            : (*env)->CallByteMethodA(env, (jobject)target, (jmethodID)mid, args);
            break;
        case 'S':
            res = is_static ? (*env)->CallStaticShortMethodA(env, (jclass)target, (jmethodID)mid, args)
                            : (*env)->CallShortMethodA(env, (jobject)target, (jmethodID)mid, args);
            break;
        case 'I':
            res = is_static ? (*env)->CallStaticIntMethodA(env, (jclass)target, (jmethodID)mid, args)
                            : (*env)->CallIntMethodA(env, (jobject)target, (jmethodID)mid, args);
            break;
        case 'J':
            res = is_static ? (*env)->CallStaticLongMethodA(env, (jclass)target, (jmethodID)mid, args)
                            : (*env)->CallLongMethodA(env, (jobject)target, (jmethodID)mid, args);
            break;
    }
    if ((*env)->ExceptionCheck(env)) {
        (*env)->ExceptionClear(env);
        return 0;
    }
    return res;
}

double myphp_jni_call_double(void *target, void *mid, int is_static, char ret_type, const jvalue *args) {
    JNIEnv *env = get_jni_env();
    if (!env || !target || !mid) return 0.0;
    double res = 0.0;
    if (ret_type == 'F') {
        res = is_static ? (double)(*env)->CallStaticFloatMethodA(env, (jclass)target, (jmethodID)mid, args)
                        : (double)(*env)->CallFloatMethodA(env, (jobject)target, (jmethodID)mid, args);
    } else {
        res = is_static ? (*env)->CallStaticDoubleMethodA(env, (jclass)target, (jmethodID)mid, args)
                        : (*env)->CallDoubleMethodA(env, (jobject)target, (jmethodID)mid, args);
    }
    if ((*env)->ExceptionCheck(env)) {
        (*env)->ExceptionClear(env);
        return 0.0;
    }
    return res;
}

void* myphp_jni_call_object(void *target, void *mid, int is_static, const jvalue *args) {
    JNIEnv *env = get_jni_env();
    if (!env || !target || !mid) return NULL;
    jobject local = is_static
        ? (*env)->CallStaticObjectMethodA(env, (jclass)target, (jmethodID)mid, args)
        : (*env)->CallObjectMethodA(env, (jobject)target, (jmethodID)mid, args);
    if ((*env)->ExceptionCheck(env) || !local) {
        (*env)->ExceptionClear(env);
        return NULL;
    }
    jobject global = (*env)->NewGlobalRef(env, local);
    (*env)->DeleteLocalRef(env, local);
    return (void*)global;
}

