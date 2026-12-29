// Host-only NDK double. The queue is driven by the test; the job itself is production code.
#include <stdint.h>
#include <stdlib.h>
#include <string.h>

#define ANDROID_IMAGE_DECODER_SUCCESS 0
#define ANDROID_IMAGE_DECODER_INVALID_SCALE -4
#define ANDROID_BITMAP_FORMAT_RGBA_8888 1
typedef struct { int w, h, fail; } AImageDecoder;
typedef AImageDecoder AImageDecoderHeaderInfo;

static int calls, reject, fail;
static void *pending;

static int AImageDecoder_createFromBuffer(const void *data, size_t len, AImageDecoder **out) {
    const unsigned char *b = data;
    if (len != 50 || b[20] != 47) return -6;
    AImageDecoder *d = malloc(sizeof *d);
    *d = (AImageDecoder){9, 6, b[25] == 0};
    *out = d;
    return 0;
}
static AImageDecoder *AImageDecoder_getHeaderInfo(AImageDecoder *d) { return d; }
static int AImageDecoderHeaderInfo_getWidth(const AImageDecoder *d) { return d->w; }
static int AImageDecoderHeaderInfo_getHeight(const AImageDecoder *d) { return d->h; }
static int AImageDecoder_setAndroidBitmapFormat(AImageDecoder *d, int format) { return !d || format != 1; }
static int AImageDecoder_setTargetSize(AImageDecoder *d, int w, int h) {
    d->w = w;
    d->h = h;
    return w == 1 ? ANDROID_IMAGE_DECODER_INVALID_SCALE : 0;
}
static int AImageDecoder_decodeImage(AImageDecoder *d, void *pix, size_t stride, size_t size) {
    calls++;
    if (stride != (size_t)d->w * 4 || size != stride * d->h) abort();
    memset(pix, d->w, size);
    return d->fail || fail ? -2 : 0;
}
static void AImageDecoder_delete(AImageDecoder *d) { free(d); }

#include "image_decoder.c"

int submit_decode(void *job) {
    if (pending || reject) return 0;
    pending = job;
    return 1;
}
int test_complete(void) {
    if (!pending) return 0;
    decode_image(pending);
    pending = NULL;
    return 1;
}
void test_reject(int value) { reject = value; }
void test_fail(int value) { fail = value; }
int test_calls(void) { return calls; }
