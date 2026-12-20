<?php

declare(strict_types=1);

namespace MyPHP\UI\Svg;

/**
 * A parsed SVG document drawn into pixels, as the reference implementation's internal/svg Doc: it
 * draws paths and the basic shapes, groups, nested svg elements, use and
 * symbol elements, transforms, fills and strokes (with joins, caps and
 * dashes) of colors, currentColor and linear and radial gradients,
 * opacity, clip paths and masks, and style sheets of simple selectors
 * (type, class and id). Text, embedded images, patterns, markers and
 * filters are not drawn.
 */
final class Doc
{
    private ?Node $root;
    /** The viewBox [x, y, w, h] and the preserveAspectRatio. */
    private array $view, $aspect;
    /** The document's size in pixels: its width and height, or those of its viewBox. */
    public readonly float $w, $h;
    /** Whether the color it is drawn with, for currentColor, changes what it draws. */
    public readonly bool $usesCurrentColor;

    public function __construct(string $data)
    {
        $c = new Compiler(Elem::parse($data));
        [$this->root, $this->view, $this->aspect, $this->w, $this->h] = $c->doc();
        $this->usesCurrentColor = $c->current;
    }

    /**
     * The document drawn in $w × $h pixels, fitting its viewBox in them as
     * its preserveAspectRatio says, or stretched to them with $stretch,
     * $current (r, g, b, a of 0..1) where it does not set the color
     * property: premultiplied RGBA, four ints of 0..255 a pixel, top row first.
     * @return list<int>
     */
    public function pixels(int $w, int $h, array $current = Style::BLACK, bool $stretch = false): array
    {
        return (
            $this->drawLayer(
                $w,
                $h,
                $current,
                Style::viewBoxTransform($this->view, $stretch ? [true, 0.5, 0.5, false] : $this->aspect, $w, $h),
            )?->toArray() ?? []
        );
    }

    /** The document drawn as premultiplied RGBA bytes (w * h * 4 bytes), without allocating a PHP int array. */
    public function pixelBytes(int $w, int $h, array $current = Style::BLACK, bool $stretch = false): string
    {
        return (
            $this->drawLayer(
                $w,
                $h,
                $current,
                Style::viewBoxTransform($this->view, $stretch ? [true, 0.5, 0.5, false] : $this->aspect, $w, $h),
            )?->bytes() ?? ''
        );
    }

    /**
     * Draws the document into a Mem-allocated buffer and returns ['w' => $w, 'h' => $h, 'pix' => CData, 'addr' => int],
     * for Image::decoded() so the CPU buffer can be released once uploaded to the GPU atlas.
     * @return array{w: int, h: int, pix: \FFI\CData, addr: int}
     */
    public function decodePixels(int $w, int $h, array $current = Style::BLACK, bool $stretch = false): array
    {
        $l = $this->drawLayer(
            $w,
            $h,
            $current,
            Style::viewBoxTransform($this->view, $stretch ? [true, 0.5, 0.5, false] : $this->aspect, $w, $h),
        );
        $n = max(4, $w * $h * 4);
        $pix = \MyPHP\Native\Mem::alloc($n);
        if ($l !== null) {
            \FFI::memcpy($pix, $l->pix, $w * $h * 4);
        }
        return ['w' => $w, 'h' => $h, 'pix' => $pix, 'addr' => \MyPHP\Native\Mem::addr($pix)];
    }

    /** The document's alpha coverage drawn as 1-byte-per-pixel mask bytes (w * h bytes). */
    public function alphaBytes(int $w, int $h): string
    {
        return (
            $this->drawLayer(
                $w,
                $h,
                Style::BLACK,
                Style::viewBoxTransform($this->view, $this->aspect, $w, $h),
            )?->alphaBytes() ?? ''
        );
    }

    /** The document drawn as pixels() does in a box $w × $h at the center of $cw × $ch pixels, turned by $degrees clockwise around it. @return list<int> */
    public function rotated(int $w, int $h, int $cw, int $ch, float $degrees, array $current = Style::BLACK): array
    {
        $m = Matrix::mul(
            Matrix::mul(Matrix::translate($cw / 2, $ch / 2), Matrix::rotation($degrees)),
            Matrix::translate(-$w / 2, -$h / 2),
        );
        return (
            $this->drawLayer(
                $cw,
                $ch,
                $current,
                Matrix::mul($m, Style::viewBoxTransform($this->view, $this->aspect, $w, $h)),
            )?->toArray() ?? []
        );
    }

    /** The document's rotated alpha coverage as 1-byte-per-pixel mask bytes (cw * ch bytes). */
    public function rotatedAlphaBytes(int $w, int $h, int $cw, int $ch, float $degrees): string
    {
        $m = Matrix::mul(
            Matrix::mul(Matrix::translate($cw / 2, $ch / 2), Matrix::rotation($degrees)),
            Matrix::translate(-$w / 2, -$h / 2),
        );
        return (
            $this->drawLayer(
                $cw,
                $ch,
                Style::BLACK,
                Matrix::mul($m, Style::viewBoxTransform($this->view, $this->aspect, $w, $h)),
            )?->alphaBytes() ?? ''
        );
    }

    private function drawLayer(int $w, int $h, array $current, array $m): ?Layer
    {
        if ($w <= 0 || $h <= 0) {
            return null;
        }
        $r = new Renderer($w, $h);
        $l = $r->layer();
        if ($this->root !== null) {
            $r->current = $current;
            $r->node($this->root, $m, $l, 1);
        }
        return $l;
    }
}
