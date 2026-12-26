package com.owner888.myphp;

import android.graphics.Bitmap;
import android.graphics.Canvas;
import android.graphics.Paint;
import android.graphics.RectF;
import android.graphics.Typeface;
import android.graphics.fonts.Font;
import android.graphics.fonts.FontVariationAxis;
import android.graphics.text.PositionedGlyphs;
import android.graphics.text.TextRunShaper;
import android.util.SparseArray;
import java.io.IOException;
import java.nio.ByteBuffer;
import java.nio.ByteOrder;
import java.util.ArrayList;
import java.util.HashMap;
import java.util.Map;

/** TextRunShaper and Canvas.drawGlyphs on the app thread. The native and PHP caches
 * keep face handles, not glyph-to-font guesses: glyph numbers are local to a font. */
final class PhoneText {
    private static final Paint shapePaint = new Paint(Paint.ANTI_ALIAS_FLAG | Paint.SUBPIXEL_TEXT_FLAG);
    private static final Paint ink = new Paint(Paint.ANTI_ALIAS_FLAG | Paint.SUBPIXEL_TEXT_FLAG);
    private static final Map<Font, SparseArray<Face>> faces = new HashMap<>();
    private static final ArrayList<Face> handles = new ArrayList<>();

    // System fonts can be collections. The table offsets in a TTC are file-relative.
    private static final class Face {
        final Font font;
        final boolean fakeBold;
        final int handle; // one-based, negative for a color font

        Face(Font source, int weight) {
            ByteBuffer data = source.getBuffer().duplicate().order(ByteOrder.BIG_ENDIAN);
            int start = data.getInt(0) == 0x74746366 ? data.getInt(12 + 4 * source.getTtcIndex()) : 0; // ttcf
            int tables = data.getShort(start + 4) & 0xffff;
            boolean color = false, variable = false;
            for (int i = 0; i < tables; i++) {
                int entry = start + 12 + i * 16;
                int tag = data.getInt(entry);
                if (tag == 0x43424454 || tag == 0x434f4c52 || tag == 0x73626978 || tag == 0x53564720) {
                    color = true; // CBDT, COLR, sbix, SVG
                } else if (tag == 0x66766172) { // fvar
                    int offset = data.getInt(entry + 8);
                    int axis = offset + (data.getShort(offset + 4) & 0xffff);
                    int count = data.getShort(offset + 8) & 0xffff;
                    int size = data.getShort(offset + 10) & 0xffff;
                    for (int j = 0; j < count; j++, axis += size) {
                        if (data.getInt(axis) == 0x77676874) variable = true; // wght
                    }
                }
            }
            Font selected = source;
            if (!color && variable && weight != source.getStyle().getWeight()) {
                // Keep any width, optical size and slant axes from the resolved face.
                ArrayList<FontVariationAxis> axes = new ArrayList<>();
                FontVariationAxis[] original = source.getAxes();
                if (original != null) {
                    for (FontVariationAxis axis : original) {
                        if (!axis.getTag().equals("wght")) axes.add(axis);
                    }
                }
                axes.add(new FontVariationAxis("wght", weight));
                try {
                    selected = new Font.Builder(source).setFontVariationSettings(
                        axes.toArray(new FontVariationAxis[0])).setWeight(weight).build();
                } catch (IOException e) {
                    throw new IllegalStateException("Cannot select Android font weight " + weight, e);
                }
            }
            font = selected;
            // Some system fallback families ship only a regular static CJK face.
            fakeBold = !color && !variable && weight >= 600 && font.getStyle().getWeight() < 600;
            handle = (handles.size() + 1) * (color ? -1 : 1);
            handles.add(this);
        }
    }

    private static Face resolve(Font font, int weight) {
        SparseArray<Face> weights = faces.get(font);
        if (weights == null) {
            weights = new SparseArray<>();
            faces.put(font, weights);
        }
        Face face = weights.get(weight);
        if (face == null) {
            face = new Face(font, weight);
            weights.put(weight, face);
        }
        return face;
    }

    static float[] shapeText(String text, float size, int style) {
        int weight = style >> 2;
        if (weight < 100) weight = (style & 1) != 0 ? 700 : 400;
        shapePaint.setTypeface(Typeface.create(Typeface.DEFAULT, weight, (style & 2) != 0));
        shapePaint.setTextSize(size);
        PositionedGlyphs glyphs = TextRunShaper.shapeTextRun(
            text, 0, text.length(), 0, text.length(), 0f, 0f, false, shapePaint);
        int count = glyphs.glyphCount();
        Paint.FontMetrics fm = shapePaint.getFontMetrics();
        float[] result = new float[4 + count * 4];
        result[0] = glyphs.getAdvance();
        result[1] = -fm.ascent;
        result[2] = fm.descent;
        result[3] = count;
        Font last = null;
        Face face = null;
        for (int i = 0; i < count; i++) {
            Font font = glyphs.getFont(i);
            if (font != last) {
                face = resolve(font, weight);
                last = font;
            }
            int at = 4 + i * 4;
            result[at] = glyphs.getGlyphId(i);
            result[at + 1] = glyphs.getGlyphX(i);
            result[at + 2] = glyphs.getGlyphY(i);
            result[at + 3] = face.handle;
        }
        return result;
    }

    static byte[] rasterizeGlyph(int glyphId, float size, int handle, int[] metrics) {
        Face face = handles.get(Math.abs(handle) - 1);
        if (face.handle != handle) throw new IllegalArgumentException("Invalid glyph face");
        ink.setTextSize(size);
        ink.setFakeBoldText(face.fakeBold);
        RectF bounds = new RectF();
        face.font.getGlyphBounds(glyphId, ink, bounds);
        if (bounds.isEmpty()) return null;

        // Snap outwards with a one-pixel gutter. The PHP baseline offset is y-up.
        int left = (int)Math.floor(bounds.left) - 1, top = (int)Math.floor(bounds.top) - 1;
        int width = (int)Math.ceil(bounds.right) + 1 - left;
        int height = (int)Math.ceil(bounds.bottom) + 1 - top;
        boolean color = handle < 0;
        Bitmap bitmap = Bitmap.createBitmap(width, height, color ? Bitmap.Config.ARGB_8888 : Bitmap.Config.ALPHA_8);
        try {
            new Canvas(bitmap).drawGlyphs(new int[]{glyphId}, 0, new float[]{-left, -top}, 0, 1, face.font, ink);
            // ARGB_8888's raw words are 0xAABBGGRR: premultiplied RGBA bytes on Android.
            int stride = bitmap.getRowBytes(), row = width * (color ? 4 : 1);
            byte[] pixels = new byte[bitmap.getByteCount()];
            bitmap.copyPixelsToBuffer(ByteBuffer.wrap(pixels));
            metrics[0] = width;
            metrics[1] = height;
            metrics[2] = left;
            metrics[3] = -top - height;
            if (stride == row) return pixels;
            byte[] packed = new byte[row * height];
            for (int y = 0; y < height; y++) System.arraycopy(pixels, y * stride, packed, y * row, row);
            return packed;
        } finally {
            bitmap.recycle();
        }
    }
}
