// AImageDecoder (API 30+): oriented, top row first, premultiplied RGBA.
// The Java pool only receives a job holding its own encoded bytes, never PHP memory.
#include <android/imagedecoder.h>
#include <android/bitmap.h>
#include <math.h>
#include <pthread.h>
#include <stdatomic.h>
#include <stdint.h>
#include <stdlib.h>
#include <string.h>

enum { INLINE, FIBER, PREPARE };
typedef struct {
    int w, h, error;   // Read by Native\ImageDecoder. Prepared dimensions are immutable.
    _Atomic int state; // 0 pending, 1 done, 2 failed
    _Atomic int refs;  // caller plus any submitted pool callback
    void *pix;
    void *bytes;
    size_t len;
    int max, mode;
} myphp_image_job;

extern int submit_decode(void *job);

// At most one speculative job, including any abandoned or late pool callback.
// Never serialize ordinary or Fiber decodes behind it.
static atomic_flag preparing = ATOMIC_FLAG_INIT;
static pthread_mutex_t prepare_lock = PTHREAD_MUTEX_INITIALIZER;

static void release_job(myphp_image_job *job) {
    if (atomic_fetch_sub(&job->refs, 1) != 1) return;
    free(job->bytes);
    free(job->pix);
    if (job->mode == PREPARE) atomic_flag_clear(&preparing);
    free(job);
}

// NDK decoders must not cross threads. Check the requested conversion and
// reserve the output on the caller, then open a fresh decoder on the worker.
static int convert(myphp_image_job *job, int check_only) {
    AImageDecoder *d = NULL;
    int r = AImageDecoder_createFromBuffer(job->bytes, job->len, &d);
    if (r == ANDROID_IMAGE_DECODER_SUCCESS) {
        const AImageDecoderHeaderInfo *info = AImageDecoder_getHeaderInfo(d);
        int32_t w = AImageDecoderHeaderInfo_getWidth(info), h = AImageDecoderHeaderInfo_getHeight(info);
        double k = fmin(1.0, (double)job->max / (double)(w > h ? w : h));
        int32_t tw = (int32_t)lround(w * k), th = (int32_t)lround(h * k);
        if (tw < 1) tw = 1;
        if (th < 1) th = 1;
        r = AImageDecoder_setAndroidBitmapFormat(d, ANDROID_BITMAP_FORMAT_RGBA_8888);
        if (r == ANDROID_IMAGE_DECODER_SUCCESS && (tw != w || th != h)) r = AImageDecoder_setTargetSize(d, tw, th);
        if (r == ANDROID_IMAGE_DECODER_SUCCESS) {
            size_t stride = (size_t)tw * 4, size = stride * (size_t)th;
            if (job->pix == NULL) {
                job->w = tw;
                job->h = th;
                job->pix = malloc(size);
                if (job->pix == NULL) r = -100;
            } else if (job->w != tw || job->h != th) {
                r = ANDROID_IMAGE_DECODER_INVALID_SCALE;
            }
            if (r == ANDROID_IMAGE_DECODER_SUCCESS && !check_only)
                r = AImageDecoder_decodeImage(d, job->pix, stride, size);
        }
    }
    if (d != NULL) AImageDecoder_delete(d);
    return r;
}

static void run_job(myphp_image_job *job) {
    job->error = convert(job, 0);
    free(job->bytes);
    job->bytes = NULL;
    atomic_store(&job->state, job->error == ANDROID_IMAGE_DECODER_SUCCESS ? 1 : 2);
}

// If the pool hasn't started yet an early synchronous reader can do the
// work itself. If it has, wait only for the decoder, never a Looper turn.
static void run_prepared(myphp_image_job *job) {
    pthread_mutex_lock(&prepare_lock);
    if (job->bytes != NULL) run_job(job);
    pthread_mutex_unlock(&prepare_lock);
}

void decode_image(void *arg) {
    myphp_image_job *job = arg;
    if (job->mode == PREPARE) run_prepared(job);
    else if (atomic_load(&job->refs) > 1) run_job(job);
    release_job(job);
}

myphp_image_job *myphp_image_decode_start(const void *bytes, size_t len, int max, int mode) {
    myphp_image_job *job = calloc(1, sizeof *job);
    if (job == NULL) return NULL;
    if (mode == PREPARE && atomic_flag_test_and_set(&preparing)) { free(job); return NULL; }
    atomic_init(&job->refs, 1);
    atomic_init(&job->state, 0);
    job->mode = mode;
    job->bytes = malloc(len > 0 ? len : 1);
    if (job->bytes == NULL) { release_job(job); return NULL; }
    memcpy(job->bytes, bytes, len);
    job->len = len;
    job->max = max;
    if (mode == INLINE) {
        run_job(job);
        return job;
    }
    if (mode == PREPARE && convert(job, 1) != ANDROID_IMAGE_DECODER_SUCCESS) {
        release_job(job);
        return NULL;
    }
    atomic_fetch_add(&job->refs, 1);
    if (!submit_decode(job)) {
        release_job(job);
        release_job(job);
        return NULL;
    }
    return job;
}

int myphp_image_decode_state(myphp_image_job *job) {
    return atomic_load(&job->state);
}

// Transfer the allocation once. A failed decoder can have partial pixels.
void *myphp_image_decode_take(myphp_image_job *job) {
    if (job->mode == PREPARE && !atomic_load(&job->state)) run_prepared(job);
    if (atomic_load(&job->state) != 1) return NULL;
    void *pix = job->pix;
    job->pix = NULL;
    return pix;
}

void myphp_image_decode_free(myphp_image_job *job) {
    // A queued callback still needs its handle, not its input or output.
    // Never wait for a running worker on cancellation.
    if (job->mode == PREPARE && !atomic_load(&job->state) && pthread_mutex_trylock(&prepare_lock) == 0) {
        free(job->bytes);
        job->bytes = NULL;
        free(job->pix);
        job->pix = NULL;
        pthread_mutex_unlock(&prepare_lock);
    }
    release_job(job);
}
