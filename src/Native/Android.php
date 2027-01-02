<?php

declare(strict_types=1);

namespace MyPHP\Native;

use FFI;

/**
 * FFI bridge to Android NDK and launcher primitives (EGL, ANativeWindow, frames, events).
 */
final class Android
{
    public const EVENT_SURFACE_CREATED = 1;
    public const EVENT_SURFACE_CHANGED = 2;
    public const EVENT_SURFACE_DESTROYED = 3;
    public const EVENT_TOUCH = 4;
    public const EVENT_MAGNIFY = 5;
    public const EVENT_SIGNAL = 6;
    public const EVENT_IME_COMMIT = 7;
    public const EVENT_IME_COMPOSE = 8;
    public const EVENT_IME_DELETE = 9;
    public const EVENT_KEY = 10;
    public const EVENT_PAUSE = 11;
    public const EVENT_RESUME = 12;
    public const EVENT_CONFIGURATION = 13;
    public const EVENT_DIALOG_RESULT = 14;
    public const EVENT_WEB_MESSAGE = 15;
    public const EVENT_FILES_RESULT = 16;
    public const EVENT_BACK = 17;
    /** An action of TalkBack on an element: time_ms its node, action the AccessNode action, width its index. */
    public const EVENT_ACCESS = 18;
    public const EVENT_STOP = 19;
    public const EVENT_MODAL = 20;

    // MotionEvent action constants
    public const ACTION_DOWN = 0;
    public const ACTION_UP = 1;
    public const ACTION_MOVE = 2;
    public const ACTION_CANCEL = 3;
    /** A point between two MOVEs, from the history of a batch: MyphpActivity's. */
    public const ACTION_HISTORY = -1;

    // EGL constants
    public const EGL_DEFAULT_DISPLAY = 0;
    public const EGL_NO_CONTEXT = 0;
    public const EGL_NO_SURFACE = 0;
    public const EGL_NO_DISPLAY = 0;
    public const EGL_FALSE = 0;
    public const EGL_TRUE = 1;
    public const EGL_SUCCESS = 0x3000;
    public const EGL_BUFFER_SIZE = 0x3020;
    public const EGL_RED_SIZE = 0x3024;
    public const EGL_GREEN_SIZE = 0x3023;
    public const EGL_BLUE_SIZE = 0x3022;
    public const EGL_ALPHA_SIZE = 0x3021;
    public const EGL_DEPTH_SIZE = 0x3025;
    public const EGL_STENCIL_SIZE = 0x3026;
    public const EGL_SURFACE_TYPE = 0x3033;
    public const EGL_WINDOW_BIT = 0x0004;
    public const EGL_RENDERABLE_TYPE = 0x3040;
    public const EGL_OPENGL_ES3_BIT = 0x00000040;
    public const EGL_NONE = 0x3038;
    public const EGL_CONTEXT_CLIENT_VERSION = 0x3098;

    private static ?FFI $f = null;
    private static ?FFI $egl = null;

    public static function ffi(): FFI
    {
        return self::$f ??= FFI::cdef('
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

            void* myphp_get_native_window(void);
            void* myphp_modal_window(int token);
            int myphp_get_surface_width(void);
            int myphp_get_surface_height(void);
            float myphp_get_density(void);
            int myphp_read_event(MyphpEvent *ev);
            int myphp_stream_fd(int id);
            int myphp_watch_socket(int fd, int mask);
            void myphp_signal_backend(void);
            void myphp_frame_pending(int pending);
            void myphp_started(void);
            typedef struct myphp_lookup myphp_lookup;
            myphp_lookup *myphp_lookup_start(const char *host);
            int myphp_lookup_done(myphp_lookup *job);
            const char *myphp_lookup_error(myphp_lookup *job);
            void myphp_lookup_free(myphp_lookup *job);
            void myphp_move_task_to_back(void);
            void myphp_set_text_input_traits(int input_type, int ime_options);
            void myphp_show_keyboard(void);
            void myphp_hide_keyboard(void);
            int myphp_clipboard_get_text(char *out, int max_len);
            void myphp_clipboard_set_text(const char *text);
            void myphp_open_url(const char *url);
            void myphp_set_keep_screen_on(int on);
            void myphp_perform_haptic_kind(int constant);
            void myphp_android_log(int level, const char *message);
            void myphp_show_alert_dialog(const char *title, const char *message, const char **buttons, int button_count, int callback_id);
            void myphp_show_notification(const char *title, const char *body, int id);
            void myphp_pick_files(const char **mime_types, int mime_count, int multiple, int photos, int callback_id, int max_dimension, double quality);
            void myphp_save_file(const char *mime_type, const char *name, int callback_id);
            int myphp_take_files_result(int callback_id, char *out, int max_len);
            char *myphp_take_web_message(void);
            int myphp_take_access_on(void);
            void myphp_access_update(const char *json);
            void myphp_free_web_message(char *msg);
            int myphp_is_network_connected(void);
            void myphp_create_web_view(int page_id);
            void myphp_main_web_view(int page_id, int visible);
            void myphp_destroy_web_view(int page_id);
            void myphp_load_url(int page_id, const char *url);
            void myphp_load_html(int page_id, const char *html, const char *base_url);
            void myphp_eval_js(int page_id, const char *script);
            void myphp_place_web_view(int page_id, int x, int y, int w, int h, int cx, int cy, int cw, int ch);
            int myphp_shape_utf16(const char *text, int units, float size, int style, float *out_buffer, int max_floats);
            int myphp_rasterize_glyph(int glyph_id, float size, int face, int *out_metrics, uint8_t *out_pixels, int max_pixels);
            void myphp_bt_request_permissions(void);
            void myphp_bt_start_pairing(void);
            void myphp_bt_set_audio_connected(const char *mac, int connect);
            int myphp_bt_get_status(char *out, int max_len);
            int myphp_bt_scan_ble(uint8_t *out, int max_len);
            int myphp_bt_connect_l2cap(const char *mac, int psm, char *err_out, int err_max);
            void myphp_bt_disconnect(void);
            int myphp_bt_is_connected(void);
            int myphp_bt_send(const uint8_t *data, int len);
            int myphp_bt_poll(uint8_t *out, int max_len);
        ', 'libmyphp.so');
    }

    private static bool $started = false;

    /**
     * The first frame is there, or the app has none to show: what its start put off is done now. The JIT compiles from
     * here on what was hot meanwhile (opcache.jit_hold, of scripts/php-opcache-jit.patch), and the launcher learns that
     * the code it kept from earlier starts did no harm. The log tells how the JIT does.
     */
    public static function started(): void
    {
        if (self::$started) {
            return;
        }
        self::$started = true;
        self::ffi()->myphp_started();
        ini_set('opcache.jit_hold', '0'); // a PHP that does not know it never held its JIT back
        $jit = opcache_get_status(false)['jit'] ?? null;
        if ($jit === null || !$jit['enabled']) {
            return;
        }
        $start = hrtime(true);
        $sum = 0;
        for ($i = 0; $i < 20000; ++$i) {
            $sum += $i & 7;
        }
        echo '[myphp] Android JIT status: ' . json_encode(['jit' => $jit, 'sum' => $sum, 'elapsed_ms' => (hrtime(true) - $start) / 1e6]) . PHP_EOL;
        $sum === 70000 || throw new \RuntimeException('The JIT of this phone calculates wrong');
    }

    public static function egl(): FFI
    {
        return self::$egl ??= FFI::cdef('
            typedef int EGLint;
            typedef unsigned int EGLBoolean;
            typedef unsigned int EGLenum;
            typedef void *EGLConfig;
            typedef void *EGLContext;
            typedef void *EGLDisplay;
            typedef void *EGLSurface;
            typedef void *EGLNativeDisplayType;
            typedef void *EGLNativeWindowType;
            typedef EGLBoolean (*MyphpEglNextFrameId)(EGLDisplay, EGLSurface, uint64_t *);
            typedef EGLBoolean (*MyphpEglFrameTimestamps)(EGLDisplay, EGLSurface, uint64_t, EGLint, const EGLint *, int64_t *);
            typedef EGLBoolean (*MyphpEglTimestampSupported)(EGLDisplay, EGLSurface, EGLint);

            const char *eglQueryString(EGLDisplay dpy, EGLint name);
            void *eglGetProcAddress(const char *name);
            EGLBoolean eglSurfaceAttrib(EGLDisplay dpy, EGLSurface surface, EGLint attribute, EGLint value);
            EGLDisplay eglGetDisplay(EGLNativeDisplayType display_id);
            EGLBoolean eglInitialize(EGLDisplay dpy, EGLint *major, EGLint *minor);
            EGLBoolean eglChooseConfig(EGLDisplay dpy, const EGLint *attrib_list, EGLConfig *configs, EGLint config_size, EGLint *num_config);
            EGLContext eglCreateContext(EGLDisplay dpy, EGLConfig config, EGLContext share_context, const EGLint *attrib_list);
            EGLSurface eglCreateWindowSurface(EGLDisplay dpy, EGLConfig config, EGLNativeWindowType win, const EGLint *attrib_list);
            EGLBoolean eglMakeCurrent(EGLDisplay dpy, EGLSurface draw, EGLSurface read, EGLContext ctx);
            EGLBoolean eglSwapBuffers(EGLDisplay dpy, EGLSurface surface);
            EGLBoolean eglDestroySurface(EGLDisplay dpy, EGLSurface surface);
            EGLBoolean eglDestroyContext(EGLDisplay dpy, EGLContext ctx);
            EGLBoolean eglTerminate(EGLDisplay dpy);
            EGLint eglGetError(void);
        ', 'libEGL.so');
    }
}
