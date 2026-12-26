<?php

declare(strict_types=1);

namespace MyPHP\Platform\Android;

use MyPHP\Native\Jni;
use MyPHP\Text\{Engine, Font, Glyph, Style};

/**
 * Text Engine for Android using minSdk 31 TextRunShaper & system fonts.
 */
final class AndroidTextEngine implements Engine
{
    /** @var array<string, array> */
    private array $shapeCache = [];

    public function __construct(
        private Fonts $fontsPlatform,
    ) {}

    public function register(string $data, string $family): void {}

    public function fontFamilies(): array
    {
        return [[], [['sans-serif', false], ['monospace', true]]];
    }

    private static function bits(Style $style): int
    {
        $weight = (int) max(100, min(900, round($style->weight() / 100) * 100));
        return ($weight >= 700 ? 1 : 0) | ($style->italic ? 2 : 0) | ($weight << 2);
    }

    public function font(Style $style): Font
    {
        $size = $style->fontSize();
        return $this->fontsPlatform->face(0, $size, self::bits($style), $size * 0.8, $size * 0.2);
    }

    public function outline(Font $font, int $glyph): array
    {
        return [];
    }

    /**
     * $runes in lines of at most $width points (Engine::shape), broken
     * where a line may break: after spaces and hyphens, beside CJK
     * characters, or inside a word too long for a line unless
     * $wholeWords; each line shaped whole by TextRunShaper. Not the reference implementation's.
     */
    public function shape(array $runes, Style $style, array $spans, float $width, bool $rtl, bool $wholeWords): array
    {
        if ($runes === [] || $width <= 0 || $this->widthOf($runes, $style, $rtl, $spans, 0) <= $width) {
            return $this->line($runes, $style, $rtl, $spans, 0);
        }
        $lines = [];
        $n = count($runes);
        $start = 0;
        while ($start < $n) {
            $end = $start; // the furthest break whose line fits
            for ($i = $start + 1; $i <= $n; $i++) {
                if ($i < $n && !self::breaksBefore($runes, $i)) {
                    continue;
                }
                if ($this->widthOf(self::trimmed(array_slice($runes, $start, $i - $start)), $style, $rtl, $spans, $start) > $width) {
                    break;
                }
                $end = $i;
            }
            if ($end === $start) { // a word longer than the line: overflowing it whole, or broken where it no longer fits
                $next = $start + 1; // the word's end
                while ($next < $n && !self::breaksBefore($runes, $next)) {
                    $next++;
                }
                $end = $start + 1;
                if ($wholeWords) {
                    $end = $next;
                } else {
                    while (
                        $end < $next
                        && $this->widthOf(array_slice($runes, $start, $end + 1 - $start), $style, $rtl, $spans, $start) <= $width
                    ) {
                        $end++;
                    }
                }
            }
            foreach ($this->line(array_slice($runes, $start, $end - $start), $style, $rtl, $spans, $start) as $l) {
                $l['start'] += $start;
                $l['end'] += $start;
                foreach ($l['runs'] as &$r) {
                    $r['start'] += $start;
                    $r['end'] += $start;
                    foreach ($r['glyphs'] as $g) {
                        $g->cluster += $start;
                    } // the paragraph's rune, as the Engine's lines give it
                }
                unset($r);
                $lines[] = $l;
            }
            $start = $end;
        }
        return $lines;
    }

    /** Whether a line may break before rune $i: after a space or a hyphen, or beside a CJK character (UAX #14's main cases). */
    private static function breaksBefore(array $runes, int $i): bool
    {
        $prev = $runes[$i - 1];
        $at = $runes[$i];
        if ($at === 0x20 || $at === 0x3000) {
            return false;
        } // spaces stay with the line before them
        if ($prev === 0x20 || $prev === 0x3000 || $prev === 0x2d || $prev === 0x2010) {
            return true;
        }
        return $prev === 0xfffc || $at === 0xfffc || self::cjk($prev) || self::cjk($at);
    }

    private static function cjk(int $r): bool
    {
        return (
            $r >= 0x2e80
            && $r <= 0x9fff
            || $r >= 0xac00
            && $r <= 0xd7af
            || $r >= 0xf900
            && $r <= 0xfaff
            || $r >= 0xff00
            && $r <= 0xffef
            || $r >= 0x20000
            && $r <= 0x2fa1f
        );
    }

    /** $runes without the spaces ending them, which hang past a line's end. */
    private static function trimmed(array $runes): array
    {
        while ($runes !== [] && (array_last($runes) === 0x20 || array_last($runes) === 0x3000)) {
            array_pop($runes);
        }
        return $runes;
    }

    /** How wide $runes are shaped on one line, in points. */
    private function widthOf(array $runes, Style $style, bool $rtl, array $spans, int $offset): float
    {
        $w = 0.0;
        foreach ($this->line($runes, $style, $rtl, $spans, $offset) as $l) {
            foreach ($l['runs'] as $r) {
                foreach ($r['glyphs'] as $g) {
                    $w = max($w, $g->x + $g->advance);
                }
            }
        }
        return $w;
    }

    /** Use the same span styles when measuring candidate breaks and when drawing the final line. */
    private function line(array $runes, Style $style, bool $rtl, array $spans, int $offset): array
    {
        $n = count($runes);
        if (!$spans || !$n) {
            return $this->shaped($runes, $style, $rtl);
        }
        $start = 0;
        $pen = 0.0;
        $runs = [];
        foreach ($spans as $span) {
            $end = min($n, $span->end - $offset);
            if ($end <= $start) {
                continue;
            }
            $part = $span->style($style);
            if ($span->objectWidth > 0) {
                // U+FFFC is a box, not a character to measure in the fallback font.
                $glyphs = [];
                for ($i = $start; $i < $end; $i++) {
                    $glyphs[] = new Glyph(null, 0, $part->fontSize(), $pen, 0, $span->objectWidth, $i, 1, $rtl, true);
                    $pen += $span->objectWidth;
                }
                $runs[] = ['font' => null, 'start' => $start, 'end' => $end, 'glyphs' => $glyphs];
            } elseif ($end === $n && $start === 0) {
                return $this->shaped($runes, $part, $rtl);
            } else {
                $pen = $this->append($runs, $pen, $runes, $start, $end, $part, $rtl);
            }
            $start = $end;
            if ($start === $n) {
                break;
            }
        }
        if ($start < $n) {
            $this->append($runs, $pen, $runes, $start, $n, $style, $rtl);
        }
        return [['start' => 0, 'end' => $n, 'runs' => $runs]];
    }

    private function append(array &$runs, float $pen, array $runes, int $start, int $end, Style $style, bool $rtl): float
    {
        $next = $pen;
        $line = $this->shaped(array_slice($runes, $start, $end - $start), $style, $rtl)[0];
        foreach ($line['runs'] as $run) {
            $run['start'] += $start;
            $run['end'] += $start;
            foreach ($run['glyphs'] as $g) {
                $g->cluster += $start;
                $g->x += $pen;
                $next = max($next, $g->x + $g->advance);
            }
            $runs[] = $run;
        }
        return $next;
    }

    /** $runes shaped on one line, kept by their text and font (TextRunShaper). */
    private function shaped(array $runes, Style $style, bool $rtl): array
    {
        if (\Fiber::getCurrent() !== null) {
            $args = func_get_args();
            return Jni::onMain(fn() => $this->shaped(...$args));
        }
        if ($runes === []) {
            return [];
        }

        $text = '';
        foreach ($runes as $r) {
            $text .= mb_chr($r, 'UTF-8');
        }

        $font = $this->font($style);
        $size = $font->size;
        $fontStyle = self::bits($style);

        $cacheKey = "{$font->id}:" . ($rtl ? '1:' : '0:') . $text;
        if (isset($this->shapeCache[$cacheKey])) {
            return self::copied($this->shapeCache[$cacheKey]);
        }
        if (count($this->shapeCache) > 2048) {
            $this->shapeCache = array_slice($this->shapeCache, -1024, null, true);
        }

        $buf = $this->fontsPlatform->shapeBuffer($text, $size, $fontStyle);
        $count = (int) $buf[3];
        $n = count($runes);
        $runs = [];
        $last = null;
        $run = -1;
        for ($i = 0; $i < $count; $i++) {
            $at = 4 + $i * 4;
            $gid = (int) $buf[$at];
            $gx = (float) $buf[$at + 1];
            $gy = (float) $buf[$at + 2];
            $handle = (int) $buf[$at + 3];
            $nextX = $i + 1 < $count ? (float) $buf[$at + 5] : (float) $buf[0];
            $cluster = min($i, $n - 1);
            if ($handle !== $last) {
                if ($run >= 0) {
                    $runs[$run]['end'] = $cluster;
                }
                $last = $handle;
                $font = $this->fontsPlatform->face($handle, $size, $fontStyle, (float) $buf[1], (float) $buf[2]);
                $runs[++$run] = ['font' => $font, 'start' => $cluster, 'end' => $n, 'glyphs' => []];
            }
            $runs[$run]['glyphs'][] = new Glyph($font, $gid, $size, $gx, $gy, max(0.0, $nextX - $gx), $cluster, 0, $rtl);
        }
        return self::copied($this->shapeCache[$cacheKey] = [
            ['start' => 0, 'end' => $n, 'runs' => $runs],
        ]);
    }

    /**
     * The lines of the cache with glyphs of their own: Text\System lays a line out by moving its glyphs (onto its
     * baseline, from its start), so that the cache's, given again, would be moved again, the text sinking a baseline
     * at each layout (the tab bar's labels went from 8 to 16 points down). CoreText's and Pango's shape anew each time.
     * @param list<array{start: int, end: int, runs: list<array{glyphs: list<Glyph>}>}> $lines
     */
    private static function copied(array $lines): array
    {
        foreach ($lines as &$line) {
            foreach ($line['runs'] as &$run) {
                $run['glyphs'] = array_map(static fn(Glyph $g) => clone $g, $run['glyphs']);
            }
            unset($run);
        }
        unset($line);
        return $lines;
    }
}
