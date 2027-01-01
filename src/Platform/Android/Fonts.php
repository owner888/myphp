<?php

declare(strict_types=1);

namespace MyPHP\Platform\Android;

use FFI;
use MyPHP\Native\{Android, Jni, Mem};
use MyPHP\Platform;
use MyPHP\Text\{Engine, Font};
use MyPHP\UI\DisplayList;

/**
 * Android system font shaping & rasterization (minSdk 31, TextRunShaper + Canvas.drawGlyphs).
 */
final class Fonts implements Platform\Fonts
{
    private float $scale = 1.0;
    private ?AndroidTextEngine $engine = null;
    /** @var array<string, Font> A resolved face at a size and style, shared by both shaping paths. */
    private array $fonts = [];
    /** @var array<int, array{int, float}> PHP font id => signed Android face handle and point size */
    private array $faces = [];
    /** @var array<string, true> glyphs with no ink (e.g. space gid=3), cached to avoid repeated JNI calls */
    private array $emptyGlyphs = [];
    private int $shapeCapacity = 4096;
    private int $pixelCapacity = 262144;
    private mixed $shapeBuf = null;
    private mixed $metricsBuf = null;
    private mixed $pixelsBuf = null;

    public function __construct(float $scale = 1.0)
    {
        $this->scale = $scale;
    }

    public function engine(): Engine
    {
        return $this->engine ??= new AndroidTextEngine($this);
    }

    public function scale(): float
    {
        return $this->scale;
    }

    public function setScale(float $scale): void
    {
        $this->scale = $scale;
    }

    public function positions(float $px): int
    {
        return 1;
    }

    public function baseline(float $y): float
    {
        return DisplayList::pixel($y); // as the edges around the text, or a label would leave them by a pixel now and then
    }

    public function isColor(int $fontId): bool
    {
        return ($this->faces[$fontId][0] ?? 0) < 0;
    }

    /** @internal Handle 0 describes the requested style, before TextRunShaper resolves the actual faces. */
    public function face(int $handle, float $size, int $style, float $ascent, float $descent): Font
    {
        $key = "$handle:$size:$style";
        if (isset($this->fonts[$key])) {
            return $this->fonts[$key];
        }
        $id = count($this->faces) + 1;
        $this->faces[$id] = [$handle, $size];
        return $this->fonts[$key] = new Font(
            size: $size, ascent: $ascent, descent: $descent, lineGap: 0.0, id: $id,
            underlineCenter: $size * 0.1, underlineThick: max(1.0, $size * 0.05),
            strikeCenter: -$ascent * 0.35, strikeThick: max(1.0, $size * 0.05),
        );
    }

    /** @internal Borrow until the next shape: header [advance, ascent, descent, count], then [gid, x, y, face]. */
    public function shapeBuffer(string $text, float $size, int $style): FFI\CData
    {
        $f = Android::ffi();
        // JNI NewStringUTF expects modified UTF-8, not PHP's four-byte emoji sequences.
        $utf16 = mb_convert_encoding($text, 'UTF-16LE', 'UTF-8');
        $units = intdiv(strlen($utf16), 2);
        do {
            $capacity = $this->shapeCapacity;
            $buf = $this->shapeBuf ??= $f->new("float[$capacity]");
            $n = $f->myphp_shape_utf16($utf16, $units, $size, $style, $buf, $capacity);
            if ($n > $capacity) {
                $this->shapeCapacity = $n;
                $this->shapeBuf = null;
            }
        } while ($n > $capacity);
        if ($n < 4 || $n !== 4 + 4 * (int) $buf[3]) {
            throw new TextFailure('Android shapeText returned invalid glyph data');
        }
        return $buf;
    }

    public function shape(string $text, float $size, int $style = 0): array
    {
        if (\Fiber::getCurrent() !== null) {
            $args = func_get_args();
            return Jni::onMain(fn() => $this->shape(...$args));
        }
        if ($text === '') {
            return ['width' => 0.0, 'ascent' => 0.0, 'descent' => 0.0, 'glyphs' => [], 'carets' => [0.0]];
        }

        // Android's JNI text ABI packs weight at bit 2 (not the UI style's bit 3).
        $style = ($style & 3) | (\MyPHP\UI\Font::weight($style) << 2);
        $buf = $this->shapeBuffer($text, $size, $style);
        $width = (float) $buf[0];
        $ascent = (float) $buf[1];
        $descent = (float) $buf[2];
        $count = (int) $buf[3];

        // Map each rune to its UTF-16 code unit index
        $u16 = [];
        $u = 0;
        $runes = \MyPHP\Text\System::runes($text);
        foreach ($runes as $r) {
            $u16[] = $u;
            $u += $r >= 0x10000 ? 2 : 1;
        }
        $totalU16 = $u;

        $glyphs = [];
        $carets = [0 => 0.0];

        $last = null;
        for ($i = 0; $i < $count; $i++) {
            $at = 4 + $i * 4;
            $gid = (int) $buf[$at];
            $x = (float) $buf[$at + 1];
            $y = (float) $buf[$at + 2];
            $handle = (int) $buf[$at + 3];
            if ($handle !== $last) {
                $fontId = $this->face($handle, $size, $style, $ascent, $descent)->id;
                $last = $handle;
            }
            $uIdx = $u16[$i] ?? $i;
            $glyphs[] = ['font' => $fontId, 'glyph' => $gid, 'x' => $x, 'y' => $y, 'index' => $uIdx];
            $carets[$uIdx] = $x;
        }

        $carets[$totalU16] = $width;

        return [
            'width' => $width,
            'ascent' => $ascent,
            'descent' => $descent,
            'glyphs' => $glyphs,
            'carets' => $carets,
        ];
    }

    public function rasterize(
        int $fontId,
        int $glyph,
        ?float $scale = null,
        int $shade = -1,
        float $stroke = 0.0,
        float $blur = 0.0,
        bool $cutOut = false,
        float $dx = 0.0,
    ): ?array {
        if (\Fiber::getCurrent() !== null) {
            $args = func_get_args();
            return Jni::onMain(fn() => $this->rasterize(...$args));
        }
        $emptyKey = "$fontId:$glyph";
        if (isset($this->emptyGlyphs[$emptyKey])) {
            return null;
        }

        [$handle, $size] = $this->faces[$fontId] ?? throw new TextFailure('Unknown Android font');
        if ($handle === 0) {
            throw new TextFailure('Android glyph has no resolved font');
        }
        if ($handle < 0 && ($stroke > 0 || $blur > 0)) {
            return null; // no mask for a color glyph; Text draws the unmodified image for blur
        }
        $targetPx = $size * ($scale ?? $this->scale);
        $f = Android::ffi();
        $metrics = $this->metricsBuf ??= $f->new('int[4]');
        do {
            $capacity = $this->pixelCapacity;
            $pixels = $this->pixelsBuf ??= $f->new("uint8_t[$capacity]");
            $len = $f->myphp_rasterize_glyph($glyph, $targetPx, $handle, $metrics, $pixels, $capacity);
            if ($len > $capacity) {
                $this->pixelCapacity = $len;
                $this->pixelsBuf = null;
            }
        } while ($len > $capacity);
        if ($len < 0) {
            throw new TextFailure('Android rasterizeGlyph failed');
        }
        $w = (int) $metrics[0];
        $h = (int) $metrics[1];
        $ox = (int) $metrics[2];
        $oy = (int) $metrics[3];

        if ($len === 0) {
            $this->emptyGlyphs[$emptyKey] = true;
            return null;
        }

        if ($w <= 0 || $h <= 0 || $len !== $w * $h * ($handle < 0 ? 4 : 1)) {
            throw new TextFailure('Invalid Android glyph bitmap size');
        }
        $rows = Mem::alloc($len);
        FFI::memcpy($rows, $pixels, $len);

        return [
            'w' => $w,
            'h' => $h,
            'ox' => $ox,
            'oy' => $oy,
            'rows' => $rows,
            'addr' => Mem::addr($rows),
            'color' => $handle < 0,
        ];
    }
}
