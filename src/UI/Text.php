<?php

declare(strict_types=1);

namespace MyPHP\UI;

use MyPHP\Native\Mem;
use MyPHP\Platform\Fonts;
use MyPHP\Text\{Layout, System};

/**
 * Shaped lines, cached by size and string, painted as glyph quads from the
 * atlas. A cache hit costs one array lookup per frame. Lines unused for
 * KEEP_FRAMES frames are dropped, so a list scrolled through a million
 * strings keeps only what it showed lately. When the frame fills the
 * glyph texture, more masks use the alpha channel of image slices.
 */
final class Text implements TextPainter
{
    // A retained row moves by fractional deltas. Use the layout solver's
    // 1e-9 pt precision at both glyph origins, before splitting off the
    // pixel phase: 35.99999999999999 must not select the preceding pixel.
    private const ORIGIN_DECIMALS = 9;
    private const KEEP_FRAMES = 30;
    private const SWEEP_EVERY = 15;
    /** The bytes of a glyph of a shaped line: its pen's x and y (float64s), its font's id (int64), its glyph and its UTF-16 index (uint32s). */
    private const GLYPH_BYTES = 32;

    /** @var array<string, array{key: string, w: float, h: float, ascent: float, n: int, glyphs: string, quads: array<string, string>, carets: ?array<int, float>, hot?: array<string, array<int, float>>, batch?: array, gen: int}> glyphs: the line's shaped glyphs, packed, their pens in device pixels; n: the positions within a pixel its glyphs take (Fonts::positions); quads, by the shade of the text painted and where in its pixel the line starts ("shade|phase", quads()): x y w h u v per glyph, float32s packed (a kilobyte a line, not nine), unpacked in hot while the line is in view; carets only once a field asked */
    private array $lines = [];
    /** @var array<string, array{0: int, 1: int}> bitmap offsets by glyph key, in device pixels */
    private array $offsets = [];
    /** @var list<Image> the pictures of color glyphs, in the order made */
    private array $colors = [];
    /** @var array<string, int> the index in $colors of each color glyph, by glyph key */
    private array $colorIndex = [];
    private int $gen = 0;
    /** @var array<string, int> masks in the image atlas and their last use */
    private array $spilled = [];
    private bool $full = false;
    /** How many times the atlas was rebuilt on rescaling; a diagnostic. */
    public int $resets = 0;
    /** @var array<string, array<string, true>> the lines whose quads draw from each slot of the atlas, by its key (place: made again when it goes) */
    private array $users = [];

    /** @var list<array> what this frame drew from the atlases, in order (drawnSince): ['l', line, shade, its quads' make], ['a', glyph atlas key, u, v], ['i', image key, u, v, page], ['p', picture key] */
    private array $drawn = [];
    /** How many times a line's quads were made: which make a line's quads drawn are. */
    private int $makes = 0;

    /** Set when an atlas was reset during a paint: quads painted before the reset point at slots that are gone, so paint again. */
    public bool $repaint = false;

    /** @var array<string, Image> SVGs drawn in their own colors, by SVG, size and color, and the frame each was last drawn */
    private array $pictures = [], $pictureUsed = [];
    /** @var array<string, true|string> the tiles of large paths' masks found empty, and those covered whole, by key: the shared mask's key (pathMask) */
    private array $emptyTiles = [], $sharedTiles = [];

    private System $system;

    public function __construct(
        private Fonts $ct,
        public Atlas $atlas,
        public ImageAtlas $images,
    ) {
        $this->system = new System($ct->engine());
    }

    public function textSystem(): System
    {
        return $this->system;
    }

    public function paintLayout(
        DisplayList $list,
        Layout $l,
        float $x,
        float $y,
        \Closure $colorAt,
        float $stroke = 0.0,
        float $blur = 0.0,
        bool $cutOut = false,
    ): void {
        $s = $this->ct->scale();
        $x = round($x, self::ORIGIN_DECIMALS);
        $stroke = round($stroke * 4) / 4; // the outlines of a few widths in the atlas, a quarter point apart
        $blur = round($blur * 8) / 8; // and blurs an eighth of a point apart
        foreach ($l->lines as $line) {
            $lastC = -2;
            $rgb = 0;
            $alpha = 1.0;
            $shade = 0;
            foreach ($line->glyphs as $g) {
                if ($g->object || $g->font === null) {
                    continue;
                }
                if ($g->cluster !== $lastC) {
                    [$rgb, $alpha] = $colorAt($g->cluster);
                    $lastC = $g->cluster;
                    $shade = self::shadeOf($rgb);
                }
                if ($alpha <= 0) {
                    continue; // clear: nothing to draw
                }
                // Placed as Core Graphics places it: at the position within its pixel left of the pen, on the whole pixel at or below the baseline.
                $pen = ($x + $g->x) * $s;
                $ix = floor($pen);
                $n = $this->ct->positions($g->size * $s);
                $glyph = $this->glyph(
                    $g->font->id,
                    $g->id,
                    $shade,
                    $stroke,
                    $blur,
                    $cutOut && $stroke > 0,
                    min((int) (($pen - $ix) * $n), $n - 1),
                    $n,
                );
                if ($glyph === null) {
                    continue; // no ink, as a space
                }
                [$slot, $color, $ox, $oy, $w, $h] = $glyph;
                if ($slot !== null) {
                    $this->drawn[] = ['a', $glyph[6], $slot['u'], $slot['v']];
                }
                $px = ($ix + $ox) / $s;
                $py = ($this->ct->baseline(($y + $g->y) * $s) - $oy - $h) / $s;
                if ($color !== null) {
                    $this->paintColor($list, $color, $px, $py, $alpha);
                } else {
                    $list->glyph($px, $py, $w / $s, $h / $s, $rgb, $alpha, $slot['u'], $slot['v']);
                }
            }
        }
    }

    public function glyphCoverage(array $glyphs, float $x, float $y, int $w, int $h, float $scale): string
    {
        $x = round($x, self::ORIGIN_DECIMALS);
        $out = str_repeat("\0", $w * $h);
        foreach ($glyphs as $g) {
            if ($g->object || $g->font === null) {
                continue;
            }
            $pen = ($x + $g->x) * $scale;
            $ix = floor($pen);
            $n = $this->ct->positions($g->size * $scale);
            $b = $this->ct->rasterize($g->font->id, $g->id, $scale, dx: min((int) (($pen - $ix) * $n), $n - 1) / $n);
            if ($b === null) {
                continue; // no ink, as a space
            }
            $mask = \FFI::string($b['rows'], ($b['color'] ? 4 : 1) * $b['w'] * $b['h']);
            Mem::free($b['rows']);
            if ($b['color']) { // a color glyph covers as its alpha
                $mask = implode('', array_map(static fn(string $px): string => $px[3], str_split($mask, 4)));
            }
            // Placed as paintLayout places it: from the pixel the pen is in, the bitmap's bottom oy pixels below the baseline's pixel.
            $left = (int) $ix + $b['ox'];
            $top = (int) $this->ct->baseline(($y + $g->y) * $scale) - $b['oy'] - $b['h'];
            for ($r = max(0, -$top); $r < $b['h'] && ($top + $r) < $h; $r++) {
                $row = ($top + $r) * $w;
                for ($c = max(0, -$left); $c < $b['w'] && ($left + $c) < $w; $c++) {
                    $v = ord($mask[($r * $b['w']) + $c]);
                    if ($v > 0) {
                        $i = $row + $left + $c;
                        $o = ord($out[$i]);
                        $out[$i] = chr($o + intdiv(($v * (255 - $o)) + 127, 255)); // one glyph over another, as their quads blend
                    }
                }
            }
        }
        return $out;
    }

    /** The scale glyphs are rasterized at: when it changes, every glyph and line is made again. */
    public function rescale(float $scale): void
    {
        if ($scale === $this->ct->scale()) {
            return;
        }
        $this->ct->setScale($scale);
        $this->resets++;
        $this->spilled = $this->sharedTiles = $this->emptyTiles = [];
        $this->atlas->reset();
        $this->lines = [];
        $this->users = [];
        $this->offsets = [];
        $this->colors = [];
        $this->colorIndex = [];
        $this->repaint = true;
    }

    public function scale(): float
    {
        return $this->ct->scale();
    }

    /** The image atlas slot of $image, added to a page on first use; a page emptied for it has this frame painted again. */
    public function imageSlot(Image $image): array
    {
        $slot = $this->images->get($image->key);
        if ($slot !== null && $image->updated) { // new pixels in the old slot (Image::update)
            $this->images->replace($image->key, $image->address());
            $image->uploaded();
        }
        $image->updated = false;
        if ($slot === null) {
            [$slot, $emptied] = $this->images->add($image->key, $image->w, $image->h, $image->address());
            $image->uploaded();
            if ($emptied) {
                $this->repaint = true;
            }
        }
        $this->drawn[] = ['i', $image->key, $slot['u'], $slot['v'], $slot['page'], $image];
        return $slot;
    }

    public function iconQuad(SVG $svg, float $x, float $y, float $w, float $h, float $rotate = 0.0): ?array
    {
        $s = $this->ct->scale();
        $dx = DisplayList::pixel($x * $s) / $s;
        $dy = DisplayList::pixel($y * $s) / $s; // snapped to the device grid
        $pw = (int) round($w * $s);
        $ph = (int) round($h * $s);
        if ($pw <= 0 || $ph <= 0 || $pw >= $this->atlas->w || $ph >= $this->atlas->h) {
            return null;
        }
        // Turned by a sixteenth of a degree at the finest, in a mask as large as it then covers, around the same center.
        $rotate = fmod($rotate, 360);
        if ($rotate < 0) {
            $rotate += 360;
        }
        $rotate = round($rotate * 16) / 16;
        if ($rotate == 360) {
            $rotate = 0.0;
        }
        $cw = $pw;
        $ch = $ph;
        if ($rotate != 0) {
            $sin = abs(sin(($rotate * M_PI) / 180));
            $cos = abs(cos(($rotate * M_PI) / 180));
            $cw = (int) ceil(($pw * $cos) + ($ph * $sin)) + 2;
            $ch = (int) ceil(($pw * $sin) + ($ph * $cos)) + 2;
            $cw += ($cw - $pw) & 1;
            $ch += ($ch - $ph) & 1; // of the same parity, so that the center stays on the grid
            if ($cw >= $this->atlas->w || $ch >= $this->atlas->h) {
                return null;
            }
        }
        $key = "s{$svg->id}/{$pw}x{$ph}/$rotate";
        $slot = $this->maskSlot($key);
        if ($slot === null) {
            $mask = $rotate != 0
                ? $svg->doc->rotatedAlphaBytes($pw, $ph, $cw, $ch, $rotate)
                : $svg->doc->alphaBytes($pw, $ph);
            $rows = Mem::alloc($cw * $ch);
            \FFI::memcpy($rows, $mask, $cw * $ch);
            $slot = $this->place($key, $cw, $ch, Mem::addr($rows));
            Mem::free($rows);
            if ($slot === null) {
                return null;
            }
        }
        $this->drawn[] = ['a', $key, $slot['u'], $slot['v']];
        return [
            $dx - ((($cw - $pw) / 2) / $s),
            $dy - ((($ch - $ph) / 2) / $s),
            $cw / $s,
            $ch / $s,
            $slot['u'],
            $slot['v'],
        ];
    }

    public function svgSlot(SVG $svg, int $w, int $h, int $current): array
    {
        $key = "p{$svg->id}/{$w}x{$h}/" . ($svg->doc->usesCurrentColor ? $current : ''); // the color matters only where currentColor is drawn
        $pic = $this->pictures[$key] ?? null;
        if ($pic === null) {
            $doc = $svg->doc;
            $rgba = [(($current >> 16) & 255) / 255, (($current >> 8) & 255) / 255, ($current & 255) / 255, 1.0];
            $pic = Image::decoded(static fn(): array => $doc->decodePixels($w, $h, $rgba, true));
            $this->pictures[$key] = $pic;
        }
        $this->pictureUsed[$key] = $this->gen;
        $this->drawn[] = ['p', $key];
        $slot = $this->imageSlot($pic);
        $pic->releasePixels(); // The atlas must take the first raster before we drop it.
        return $slot;
    }

    /** The side of a tile of a path's mask too large for the atlas, in device pixels. */
    public const PATH_TILE = 511;

    /**
     * The glyph quads of $path filled, or stroked $width points wide (round
     * joins and caps), from masks cached in the atlas by the shape, as
     * the reference implementation's drawPath: x, y, w, h in points and the slot's u, v each; none
     * for an empty path. The key covers the shape relative to the pixel
     * grid in quarters of a pixel, so a path looks the same wherever it is.
     * A mask the atlas cannot hold is drawn in tiles up to PATH_TILE a
     * side. Large fills also tile to share identical interiors. Each is a mask of the
     * whole path cut to the tile, so tiles meet as the pixels of one mask
     * do; those $visible(x, y, w, h) says do not show, and those the path
     * leaves empty, are not made, and those it covers whole share one.
     * @param ?\Closure(float, float, float, float): bool $visible
     * @return list<array{0: float, 1: float, 2: float, 3: float, 4: int, 5: int}>
     */
    public function pathQuad(Path $path, float $width, ?\Closure $visible = null): array
    {
        $b = $path->bounds();
        if ($b === null) {
            return [];
        }
        $s = $this->ct->scale();
        $hw = $path->reach($width); // past half the width where square caps and miters reach
        $x0 = floor(($b[0] - $hw) * $s) / $s;
        $y0 = floor(($b[1] - $hw) * $s) / $s; // on the device grid
        $w = (int) ceil(($b[2] + $hw - $x0) * $s) + 1;
        $h = (int) ceil(($b[3] + $hw - $y0) * $s) + 1;
        $key = "p$w,$h:" . (max($width, 0) / 2);
        if ($width > 0 && ($path->cap !== Path::CAP_ROUND || $path->join !== Path::JOIN_ROUND || $path->dash !== [])) {
            $key .=
                "|$path->cap,$path->join,"
                . ($path->join === Path::JOIN_MITER ? $path->miter : '')
                . '|'
                . implode(',', $path->dash);
            if ($path->dash !== []) { // where each subpath starts in the dashes, within one pattern, to a quarter of a pixel: an offset going around it again draws the same masks
                $total = array_sum($path->dash);
                foreach ($path->phases ?? [0.0] as $ph) {
                    $o = fmod($path->dashOffset + $ph, $total);
                    $key .= '@' . (int) round(($o < 0 ? $o + $total : $o) * $s * 4);
                }
            }
        }
        foreach ($path->cmds as $c) {
            $key .= chr($c[0]);
            $n = match ($c[0]) {
                Path::MOVE, Path::LINE => 1,
                Path::QUAD => 2,
                Path::CUBE => 3,
                default => 0,
            };
            for ($i = 0; $i < $n; $i++) {
                $key .= pack(
                    'VV',
                    (int) round(($c[1 + (2 * $i)] - $x0) * $s * 4) & 0xffffffff,
                    (int) round(($c[2 + (2 * $i)] - $y0) * $s * 4) & 0xffffffff,
                );
            }
        }
        $fits = $w < $this->atlas->w && $h < $this->atlas->h;
        if ($fits && min($w, $h) <= self::PATH_TILE) {
            $q = $this->pathMask($key, $path, $width, $x0, $y0, $w, $h);
            return $q === null ? [] : [$q];
        }
        // Smaller tiles on covers share their flat interiors and straight edges.
        $t = $fits ? self::PATH_TILE >> 1 : max(1, min(self::PATH_TILE, $this->atlas->w - 1, $this->atlas->h - 1));
        $quads = [];
        for ($ty = 0; $ty < $h; $ty += $t) {
            for ($tx = 0; $tx < $w; $tx += $t) {
                [$tw, $th] = [min($t, $w - $tx), min($t, $h - $ty)];
                $qx = $x0 + ($tx / $s);
                $qy = $y0 + ($ty / $s);
                if ($visible !== null && !$visible($qx, $qy, $tw / $s, $th / $s)) {
                    continue;
                }
                $q = $this->pathMask($key . "/$tx,$ty,$tw,$th", $path, $width, $qx, $qy, $tw, $th, true);
                if ($q !== null) {
                    $quads[] = $q;
                }
            }
        }
        return $quads;
    }

    /** The quad of the mask $key of $path, $w × $h pixels from ($x0, $y0) in points, made and placed in the atlas once; null for a tile the path leaves empty. @return ?array{0: float, 1: float, 2: float, 3: float, 4: int, 5: int} */
    private function pathMask(string $key, Path $path, float $width, float $x0, float $y0, int $w, int $h, bool $tile = false): ?array
    {
        $s = $this->ct->scale();
        if (isset($this->emptyTiles[$key])) {
            return null;
        }
        $slot = $this->maskSlot($this->sharedTiles[$key] ?? $key);
        if ($slot === null) {
            $mask = Svg\Mask::of($path, $width, $s, $x0, $y0, $w, $h);
            if (strspn($mask, "\0") === strlen($mask)) {
                $this->emptyTiles[$key] = true;
                return null;
            }
            if ($tile) {
                $key = $this->sharedTiles[$key] = "tile:$w,$h:" . hash('xxh128', $mask, true);
            }
            $slot = $this->maskSlot($key);
            if ($slot === null) {
                $rows = Mem::alloc($w * $h);
                \FFI::memcpy($rows, $mask, $w * $h);
                $slot = $this->place($key, $w, $h, Mem::addr($rows));
                Mem::free($rows);
                if ($slot === null) {
                    return null;
                }
            }
        } else {
            $key = $this->sharedTiles[$key] ?? $key;
        }
        $this->drawn[] = ['a', $key, $slot['u'], $slot['v']];
        return [$x0, $y0, $slot['w'] / $s, $slot['h'] / $s, $slot['u'], $slot['v']];
    }

    /**
     * A glyph's bitmap: its mask's atlas slot, or, for a color glyph (an
     * emoji's), its picture, which the image atlas holds as the reference implementation's color
     * atlas; with its offsets and size in pixels; null without ink.
     * @return ?array{0: ?array{u: int, v: int, w: int, h: int}, 1: ?Image, 2: int, 3: int, 4: int, 5: int, 6?: string} 6: the mask's key
     */
    private function glyph(
        int $font,
        int $id,
        int $shade,
        float $stroke = 0.0,
        float $blur = 0.0,
        bool $cutOut = false,
        int $q = 0,
        int $n = 1,
    ): ?array {
        $base = $q === 0 ? "$font:$id" : "$font:$id/$q"; // drawn at position $q of the $n within a pixel (Fonts::positions)
        if ($stroke > 0 || $blur > 0) { // its outline (a mask of the glyph grown by it, the glyph cut out of it or not), or it blurred: unsmoothed, of no shade
            $key = "$base:o$stroke" . ($blur > 0 ? ":b$blur" : '') . ($cutOut ? ':c' : '');
            $slot = $this->maskSlot($key);
            $b = $slot !== null || isset($this->colorIndex[$base])
                ? null
                : $this->ct->rasterize($font, $id, null, -1, $stroke, $blur, $cutOut, $q / $n);
            if ($b !== null) {
                $slot = $this->place($key, $b['w'], $b['h'], $b['addr']);
                Mem::free($b['rows']);
                if ($slot === null) {
                    return null;
                }
                $this->offsets[$key] = [$b['ox'], $b['oy']];
            }
            if ($slot !== null) {
                [$ox, $oy] = $this->offsets[$key];
                return [$slot, null, $ox, $oy, $slot['w'], $slot['h'], $key];
            }
            if ($stroke > 0 || !$this->ct->isColor($font)) {
                return null; // no ink, or a color glyph's outline: it has none
            }

            // a color glyph blurred: it is its own picture, drawn as it is
        }
        if (isset($this->colorIndex[$base])) {
            $img = $this->colors[$this->colorIndex[$base]];
            [$ox, $oy] = $this->offsets[$base];
            return [null, $img, $ox, $oy, $img->w, $img->h];
        }
        $key = "$base:$shade"; // a mask for each shade of text, as font smoothing draws it
        $slot = $this->maskSlot($key);
        if ($slot === null) {
            $b = $this->ct->rasterize($font, $id, null, $shade, dx: $q / $n);
            if ($b === null) {
                return null;
            }
            if ($b['color']) {
                $img = Image::fromPixels($b['w'], $b['h'], \FFI::string($b['rows'], 4 * $b['w'] * $b['h']));
                Mem::free($b['rows']);
                $this->colorIndex[$base] = count($this->colors);
                $this->colors[] = $img;
                $this->offsets[$base] = [$b['ox'], $b['oy']];
                return [null, $img, $b['ox'], $b['oy'], $b['w'], $b['h']];
            }
            $slot = $this->place($key, $b['w'], $b['h'], $b['addr']);
            Mem::free($b['rows']);
            if ($slot === null) {
                return null;
            }
            $this->offsets[$key] = [$b['ox'], $b['oy']];
        }
        [$ox, $oy] = $this->offsets[$key];
        return [$slot, null, $ox, $oy, $slot['w'], $slot['h'], $key];
    }

    /**
     * Puts the w*h bitmap at $src in the atlas as $key: where there is
     * room, else where the bitmaps drawn least recently were (Atlas::evict,
     * none this frame draws from: the cached lines' quads made again from
     * what is left), else in a free image slot.
     * @return ?array{u: int, v: int, w: int, h: int, page?: int}
     */
    private function place(string $key, int $w, int $h, int $src): ?array
    {
        $slot = $this->atlas->add($key, $w, $h, $src);
        if ($slot === null) {
            foreach ($this->atlas->evict($w, $h) as $k) { // the lines drawn from it made again from what is left
                unset($this->offsets[$k]);
                foreach ($this->users[$k] ?? [] as $line => $_) {
                    if (isset($this->lines[$line])) {
                        $this->lines[$line]['quads'] = [];
                        unset(
                            $this->lines[$line]['batch'],
                            $this->lines[$line]['hot'],
                            $this->lines[$line]['marked'],
                            $this->lines[$line]['made'],
                        );
                    }
                }
                unset($this->users[$k]);
            }
            $slot = $this->atlas->add($key, $w, $h, $src);
        }
        if ($slot !== null) {
            return $slot;
        }
        // Every remaining R8 slot is live. Repainting the same oversized
        // working set after reset would overwrite the first glyphs again.
        if ($w <= $this->images->w && $h <= $this->images->h) {
            static $rgba = null;
            $rgba ??= array_combine(array_map(chr(...), range(0, 255)),
                array_map(static fn(int $a) => "\0\0\0" . chr($a), range(0, 255)));
            $rows = Mem::alloc($w * $h * 4);
            try {
                \FFI::memcpy($rows, strtr(Mem::read($src, $w * $h), $rgba), $w * $h * 4);
                $image = $this->images->addMask("mask:$key", $w, $h, Mem::addr($rows));
            } finally {
                Mem::free($rows);
            }
            if ($image !== null) {
                return $this->spill($key, $image);
            }
        }
        if (!$this->full) {
            $this->full = true;
            \MyPHP\Logger::warn('All mask and image pages in use; skipping excess masks', 'UI');
        }
        $this->drawn[] = ['missing'];
        return null;
    }

    /** Normalized U in [0,1] is R8. From 2 onwards its integer part minus
     * two names an RGBA slice. The unused interval separates the samplers. */
    private function spill(string $key, array $slot): array
    {
        $this->spilled[$key] = $this->gen;
        $slot['u'] += ($slot['page'] + 2) * $this->atlas->w;
        return $slot;
    }

    private function maskSlot(string $key): ?array
    {
        if (isset($this->spilled[$key])) {
            if (($slot = $this->images->get("mask:$key")) !== null) {
                return $this->spill($key, $slot);
            }
            unset($this->spilled[$key], $this->offsets[$key]);
        }
        return $this->atlas->get($key);
    }

    /** A color glyph's picture with its top left at ($x, $y), at $alpha: in its own colors, as the reference implementation's. */
    private function paintColor(DisplayList $list, Image $img, float $x, float $y, float $alpha): void
    {
        $s = $this->ct->scale();
        $slot = $this->imageSlot($img);
        $list->image(
            $x,
            $y,
            $img->w / $s,
            $img->h / $s,
            $slot['u'],
            $slot['v'],
            $img->w,
            $img->h,
            $slot['page'],
            $alpha,
        );
    }

    /** Call once per frame: ages the cache and sweeps stale lines now and then. */
    public function beginFrame(): void
    {
        $this->full = false;
        $this->gen++;
        $this->drawn = [];
        $this->atlas->frame = $this->gen; // what this frame draws from stays
        $this->system->endFrame();
        $this->images->beginFrame();
        if (($this->gen % self::SWEEP_EVERY) === 0) {
            $limit = $this->gen - self::KEEP_FRAMES;
            $this->sharedTiles = array_filter($this->sharedTiles,
                fn(string $key) => isset($this->spilled[$key]) || $this->atlas->contains($key));
            $this->emptyTiles = [];
            foreach ($this->spilled as $k => $last) {
                if ($last < $limit) {
                    unset($this->spilled[$k], $this->offsets[$k]);
                }
            }
            foreach ($this->lines as $key => $l) {
                if ($l['gen'] < $limit) {
                    unset($this->lines[$key]);
                } elseif ($l['gen'] < ($this->gen - 1) && isset($l['hot'])) {
                    unset($this->lines[$key]['batch'], $this->lines[$key]['hot']); // out of view: the packed quads are enough until it shows again
                }
            }
            foreach ($this->users as $k => $lines) { // the lines gone let go of the slots they drew from
                $lines = array_intersect_key($lines, $this->lines);
                if ($lines === []) {
                    unset($this->users[$k]);
                } else {
                    $this->users[$k] = $lines;
                }
            }
            foreach ($this->pictureUsed as $key => $used) { // the pictures no frame drew for a while are forgotten
                if ($used < $limit) {
                    unset($this->pictures[$key], $this->pictureUsed[$key]);
                }
            }
        }
    }

    public function drawnMark(): int
    {
        return count($this->drawn);
    }

    public function drawnSince(int $mark): array
    {
        $out = [];
        foreach (array_slice($this->drawn, $mark) as $d) {
            if ($d[0] === 'l') {
                $d[] = $this->lines[$d[1]]['made'][$d[2]] ?? 0;
            } // the make of its quads drawn
            $out[] = $d;
        }
        return $out;
    }

    public function drawnAgain(array $drawn): bool
    {
        foreach ($drawn as $d) {
            switch ($d[0]) {
                case 'l':
                    if (($this->lines[$d[1]]['made'][$d[2]] ?? -1) !== $d[3]) {
                        return false;
                    } // its quads made again since, or gone with a slot evicted
                    $this->lines[$d[1]]['gen'] = $this->gen;
                    $this->quads($d[1], $d[2]); // its slots kept for this frame, its quads hot
                    break;
                case 'missing':
                    return false;
                case 'a':
                    $slot = $this->maskSlot($d[1]);
                    if ($slot === null || $slot['u'] !== $d[2] || $slot['v'] !== $d[3]) {
                        return false;
                    }
                    $this->drawn[] = $d;
                    break;
                case 'i':
                    $slot = $this->images->get($d[1]);
                    if (
                        $slot === null
                        || $slot['u'] !== $d[2]
                        || $slot['v'] !== $d[3]
                        || $slot['page'] !== $d[4]
                        || $d[5]->updated
                    ) {
                        return false;
                    }
                    $this->drawn[] = $d;
                    break;
                case 'p':
                    if (!isset($this->pictures[$d[1]])) {
                        return false;
                    }
                    $this->pictureUsed[$d[1]] = $this->gen;
                    $this->drawn[] = $d;
                    break;
            }
        }
        return true;
    }

    /** How many glyph bitmaps the atlas holds: a diagnostic. */
    public function glyphCount(): int
    {
        return count($this->offsets);
    }

    public function lineCount(): int
    {
        return count($this->lines);
    }

    public function measure(string $text, float $size, int $style = 0): array
    {
        $l = $this->line($text, $size, $style);
        return [$l['w'], $l['h']];
    }

    public function minContentWidth(string $text, float $size, int $style = 0): float
    {
        return $this->line($text, $size, $style)['min'];
    }

    public function ascent(float $size, int $style = 0): float
    {
        return $this->line('X', $size, $style)['ascent'];
    }

    public function xForIndex(string $text, float $size, int $byte, int $style = 0): float
    {
        $carets = $this->carets($text, $size, $style);
        $u = TextState::utf16Index($text, $byte);
        // Inside a ligature or cluster there is no caret; use the nearest before.
        while ($u > 0 && !isset($carets[$u])) {
            $u--;
        }
        return $carets[$u] ?? 0.0;
    }

    public function indexForX(string $text, float $size, float $x, int $style = 0): int
    {
        $best = 0;
        $bestD = INF;
        foreach ($this->carets($text, $size, $style) as $u => $cx) {
            if (($d = abs($cx - $x)) < $bestD) {
                $bestD = $d;
                $best = $u;
            }
        }
        return TextState::byteIndex($text, $best);
    }

    /** Paints $text with its top-left corner at ($x, $y), in points. */
    public function paint(
        DisplayList $list,
        string $text,
        float $size,
        float $x,
        float $y,
        int $rgb,
        float $alpha = 1.0,
        int $style = 0,
    ): void {
        $l = $this->line($text, $size, $style);
        if ($l['glyphs'] === '') {
            return;
        }
        [$x, $baseline, $phase] = $this->origin($x, $y + $l['ascent']);
        $key = $l['key'];
        $v = self::shadeOf($rgb) . "|$phase";
        $q = $this->quads($key, $v); // mark the line and its slots even on a batch hit
        $from = $list->n;
        // One hot batch per line. Copying a single glyph costs more than
        // emitting it (seven values per glyph). Never cache a cold or spilled
        // run, or a mask, transform or gradient tied to this list's entries.
        $keep = count($q) > 7 && isset($l['hot'][$v]) && $rgb <= 0xffffff
            && $list->glyphGradient === null && !$list->transformed() && $list->mask() === null;
        if ($keep) {
            $batch = $l['batch'] ?? null;
            $opacity = $alpha * $list->opacity();
            $clip = $list->clip();
            if ($batch !== null && $batch[0] === $v && $batch[1] === $rgb && $batch[2] === $opacity && $batch[3] === $clip) {
                $list->copyIn($batch[4]);
                if (($counts = FrameCounters::$painting) !== null) {
                    $counts->glyphsReplayed += $list->n - $from;
                }
                // Recompute from the original offsets, not the previous
                // float32 positions: fractional scrolling must not drift.
                $b = $list->buf;
                $stride = DisplayList::FLOATS_PER_RECT;
                for ($k = $from * $stride, $i = 1, $end = $list->n * $stride; $k < $end; $k += $stride, $i += 7) {
                    $b[$k] = $x + $q[$i];
                    $b[$k + 1] = $baseline + $q[$i + 1];
                }
                return;
            }
        }
        for ($i = 1, $n = count($q); $i <= $n; $i += 7) {
            if ($q[$i + 4] < 0) { // a color glyph: v is its picture
                $keep = false;
                $this->paintColor($list, $this->colors[(int) $q[$i + 5]], $x + $q[$i], $baseline + $q[$i + 1], $alpha);
                continue;
            }
            $list->glyph(
                $x + $q[$i],
                $baseline + $q[$i + 1],
                $q[$i + 2],
                $q[$i + 3],
                $rgb,
                $alpha,
                (int) $q[$i + 4],
                (int) $q[$i + 5],
            );
        }
        if ($keep) {
            $this->lines[$key]['batch'] = [$v, $rgb, $opacity, $clip, $list->copyOut($from, $list->n)];
        }
    }

    public function paintRuns(
        DisplayList $list,
        string $text,
        float $size,
        float $x,
        float $y,
        int $style,
        \Closure $colorAt,
    ): void {
        $l = $this->line($text, $size, $style);
        if ($l['glyphs'] === '') {
            return;
        }
        [$x, $baseline, $phase] = $this->origin($x, $y + $l['ascent']);
        $bytes = null; // the byte each UTF-16 index starts at, for text beyond ASCII
        if (preg_match('/[\x80-\xFF]/', $text) === 1) {
            $bytes = [];
            $b = 0;
            foreach (mb_str_split($text, 1, 'UTF-8') as $r) {
                $bytes[] = $b;
                if (strlen($r) === 4) {
                    $bytes[] = $b;
                }
                $b += strlen($r);
            }
            $bytes[] = $b;
        }
        $key = $l['key'];
        $q = $this->quads($key, "0|$phase"); // the glyphs are alike in every shade's quads: the indexes are read from these
        $qs = [];
        $lastU = -1;
        $rgb = 0;
        $alpha = 1.0;
        $shown = $q;
        for ($i = 1, $n = count($q); $i <= $n; $i += 7) {
            $u = (int) $q[$i + 6];
            if ($u !== $lastU) {
                [$rgb, $alpha] = $colorAt($bytes === null ? $u : $bytes[$u]);
                $lastU = $u;
                $shade = self::shadeOf($rgb);
                $shown = $qs[$shade] ??= $shade === 0 ? $q : $this->quads($key, "$shade|$phase");
            }
            if ($shown[$i + 4] < 0) {
                $this->paintColor(
                    $list,
                    $this->colors[(int) $shown[$i + 5]],
                    $x + $shown[$i],
                    $baseline + $shown[$i + 1],
                    $alpha,
                );
                continue;
            }
            $list->glyph(
                $x + $shown[$i],
                $baseline + $shown[$i + 1],
                $shown[$i + 2],
                $shown[$i + 3],
                $rgb,
                $alpha,
                (int) $shown[$i + 4],
                (int) $shown[$i + 5],
            );
        }
    }

    /**
     * Where a line drawn from ($x, $baseline) in points goes, as Core
     * Graphics places it: from the left of the pixel $x is in, $phase
     * pixels left of $x, which its quads are made for, on the whole pixel
     * at or below the baseline (Fonts::baseline). @return array{0: float, 1: float, 2: float}
     */
    private function origin(float $x, float $baseline): array
    {
        $s = $this->ct->scale();
        $pen = round($x, self::ORIGIN_DECIMALS) * $s;
        $ix = floor($pen);
        return [$ix / $s, $this->ct->baseline($baseline * $s) / $s, $pen - $ix];
    }

    /**
     * The quads of line $key for text of a shade, from the left of a pixel
     * its start is a phase into ($v: "shade|phase", origin()), unpacked
     * (1-based): x, y, w, h, u, v and the UTF-16 index of each glyph, in
     * its bitmap for the shade at the position in its pixel its pen is at
     * (Fonts::positions); packed with the line, unpacked while the line
     * is in view.
     * @return array<int, float>
     */
    private function quads(string $key, string $v): array
    {
        $this->drawn[] = ['l', $key, $v];
        if (($this->lines[$key]['marked'][$v] ?? -1) !== $this->gen && isset($this->lines[$key]['slots'][$v])) { // its glyphs drawn from this frame: kept in the atlas (Atlas::evict)
            foreach ($this->lines[$key]['slots'][$v] as $k) {
                $this->atlas->mark($k);
            }
            $this->lines[$key]['marked'][$v] = $this->gen;
        }
        if (isset($this->lines[$key]['hot'][$v])) {
            return $this->lines[$key]['hot'][$v];
        }
        $packed = $this->lines[$key]['quads'][$v] ?? null;
        if ($packed === null) {
            $s = $this->ct->scale();
            [$shade, $phase] = explode('|', $v);
            $shade = (int) $shade;
            $phase = (float) $phase;
            $n = $this->lines[$key]['n'];
            $packed = '';
            $slots = [];
            $spill = false;
            foreach (str_split($this->lines[$key]['glyphs'], self::GLYPH_BYTES) as $g) {
                ['x' => $px, 'y' => $py, 'font' => $font, 'id' => $id, 'index' => $index] = unpack(
                    'ex/ey/qfont/Vid/Vindex',
                    $g,
                );
                $pen = $phase + $px;
                $ix = floor($pen);
                $q = min((int) (($pen - $ix) * $n), $n - 1);
                $glyph = $this->glyph($font, $id, $shade, q: $q, n: $n);
                if ($glyph === null) {
                    continue;
                } // no ink, as a space, in every shade
                [$slot, $color, $ox, $oy, $w, $h] = $glyph;
                if ($color === null) {
                    $slots[$glyph[6]] = true;
                    $spill = $spill || isset($slot['page']);
                }
                [$u, $uv] = $color === null
                    ? [$slot['u'], $slot['v']]
                    : [-1, $this->colorIndex[$q === 0 ? "$font:$id" : "$font:$id/$q"]]; // a color glyph's u is -1, its v the index of its picture
                $packed .= pack('g7', ($ix + $ox) / $s, ($py - $oy - $h) / $s, $w / $s, $h / $s, $u, $uv, $index);
            }
            if ($spill || $this->full) { // image slots are validated by key, not pinned by packed lines
                return unpack('g*', $packed) ?: [];
            }
            $this->lines[$key]['quads'][$v] = $packed;
            $this->lines[$key]['made'][$v] = ++$this->makes;
            $this->lines[$key]['slots'][$v] = array_keys($slots);
            foreach ($slots as $k => $_) {
                $this->users[$k][$key] = true;
            }
            $this->lines[$key]['marked'][$v] = $this->gen;
        }
        return $this->lines[$key]['hot'][$v] = $packed === '' ? [] : unpack('g*', $packed);
    }

    private function line(string $text, float $size, int $style = 0): array
    {
        $key = "$size:$style\0$text";
        if (!isset($this->lines[$key])) {
            $this->lines[$key] = $this->shape($text, $size, $style);
        }
        $l = &$this->lines[$key];
        $l['gen'] = $this->gen;
        return $l;
    }

    /** The carets of $text at $size: the x of the caret before each UTF-16 index at a glyph boundary; kept with the line once a field asks (most lines are never edited). @return array<int, float> */
    private function carets(string $text, float $size, int $style = 0): array
    {
        $key = "$size:$style\0$text";
        if (!isset($this->lines[$key]['carets'])) {
            $this->lines[$key] = $this->shape($text, $size, $style, true);
        }
        $l = &$this->lines[$key];
        $l['gen'] = $this->gen;
        return $l['carets'];
    }

    private function shape(string $text, float $size, int $style, bool $carets = false): array
    {
        $s = $this->ct->scale();
        $shaped = $this->ct->shape($text, $size, $style);
        $glyphs = '';
        foreach ($shaped['glyphs'] as $g) {
            $glyphs .= pack('eeqVV', $g['x'] * $s, round(-$g['y'] * $s), $g['font'], $g['glyph'], $g['index']); // in device pixels, the pen where it is: placed as painted (quads)
        }
        return [
            'key' => "$size:$style\0$text",
            'w' => $shaped['width'],
            'min' => self::minOf($text, $shaped['carets']),
            'h' => $shaped['ascent'] + $shaped['descent'],
            'ascent' => $shaped['ascent'],
            'n' => $this->ct->positions($size * $s),
            'glyphs' => $glyphs,
            'quads' => [],
            'carets' => $carets ? $shaped['carets'] : null,
            'gen' => $this->gen,
        ];
    }

    /** The min-content width of a shaped line, by its carets (UTF-16 indexes to x): the pen before each rune, a rune inside a cluster at the cluster's. @param array<int, float> $carets */
    private static function minOf(string $text, array $carets): float
    {
        $runes = \MyPHP\Text\System::runes($text);
        $x = [];
        $u = 0;
        $last = 0.0;
        foreach ($runes as $i => $r) {
            $last = $carets[$u] ?? $last;
            $x[$i] = $last;
            $u += $r >= 0x10000 ? 2 : 1;
        }
        $x[count($runes)] = $carets[$u] ?? $last;
        return \MyPHP\Text\LineBreaks::widest($runes, $x);
    }

    /**
     * The shade of text of $rgb: its relative luminance
     * rounded to a quarter, at most 3/4, by which Core Text's font
     * smoothing emboldens it, the lighter the more.
     */
    public static function shadeOf(int $rgb): int
    {
        static $linear = null;
        $linear ??= array_map(
            static function (int $i): float {
                $v = $i / 255;
                return $v <= 0.04045 ? $v / 12.92 : (($v + 0.055) / 1.055) ** 2.4;
            },
            range(0, 255),
        );
        $y =
            (0.2126 * $linear[($rgb >> 16) & 255])
            + (0.7152 * $linear[($rgb >> 8) & 255])
            + (0.0722 * $linear[$rgb & 255]);
        return (int) min(($y * 4) + 0.5, 3);
    }
}
