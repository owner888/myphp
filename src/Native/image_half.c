// One packed, premultiplied RGBA8 level. The caller owns both disjoint
// buffers, including the ceil(w/2) x ceil(h/2) output. No pointers escape.
#include <stddef.h>
#include <stdint.h>
#if defined(__ARM_NEON)
#include <arm_neon.h>
#endif

void myphp_image_half(const uint8_t *src, uint8_t *dst, size_t w, size_t h) {
    for (size_t y = 0; y < h; y += 2) {
        const uint8_t *a = src + 4 * w * y;
        const uint8_t *b = y + 1 < h ? a + 4 * w : a;
        size_t x = 0;
#if defined(__ARM_NEON)
        // Split even and odd pixels, not color channels. Widen before
        // adding all four samples; rounding two averages would bias ties.
        for (; x + 8 <= w; x += 8) {
            uint32x4x2_t top = vld2q_u32((const uint32_t *)(a + 4 * x));
            uint32x4x2_t bottom = vld2q_u32((const uint32_t *)(b + 4 * x));
            uint8x16_t tl = vreinterpretq_u8_u32(top.val[0]), tr = vreinterpretq_u8_u32(top.val[1]);
            uint8x16_t bl = vreinterpretq_u8_u32(bottom.val[0]), br = vreinterpretq_u8_u32(bottom.val[1]);
            uint16x8_t lo = vaddq_u16(vaddl_u8(vget_low_u8(tl), vget_low_u8(tr)),
                                     vaddl_u8(vget_low_u8(bl), vget_low_u8(br)));
            uint16x8_t hi = vaddq_u16(vaddl_high_u8(tl, tr), vaddl_high_u8(bl, br));
            vst1q_u8(dst, vrshrn_high_n_u16(vrshrn_n_u16(lo, 2), hi, 2));
            dst += 16;
        }
#endif
        // Repeat the last column on odd widths, just like the last row.
        for (; x < w; x += 2) {
            size_t left = 4 * x, right = x + 1 < w ? left + 4 : left;
            for (size_t i = 0; i < 4; i++) {
                *dst++ = (a[left + i] + a[right + i] + b[left + i] + b[right + i] + 2) >> 2;
            }
        }
    }
}
