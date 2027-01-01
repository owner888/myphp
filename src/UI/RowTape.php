<?php

declare(strict_types=1);

namespace MyPHP\UI;

/**
 * What a row of a list drew, drawn again where the list scrolled it to: Flutter's OffsetLayer, whose picture is not recorded
 * again as it moves. Only whole device pixels away, where each edge, glyph and shadow falls on the grid as it did, so that the
 * numbers are those painting it anew gives. It holds the row whole, each quad clipped only by what clips it inside the row:
 * the view's edges cut it as it is drawn.
 * @internal
 */
final class RowTape
{
    /** A tape is a copy of every quad of its row: one taller than the view, or of very many quads, is painted by what shows. */
    private const MAX_QUADS = 2048;
    /** A clip that cuts nothing above or below. */
    private const OPEN = [-1e6, 2e6];

    /**
     * @param string $quads as drawn with the row's top at $y, those without a clip of their own clipped by $clip
     * @param list<int> $at the floats that move with the row: tops of quads and of cutouts
     * @param list<float> $pixel the pixel each was on
     * @param list<float> $less what is taken off each after: the margin of a shadow's blur
     * @param list<int> $cutAt the tops of the clips quads have of their own
     * @param list<float> $cutFrom the pixels they begin on
     * @param list<float> $cutTo and end on
     * @param string $maps the entries of DisplayList::$xforms it drew through: rounded and other masks, of no map
     * @param list<float> $masks the pixels the masks begin on
     * @param list<int> $through the floats that name an entry
     * @param list<float> $kinds what they hold, the entries counted from the row's first
     * @param list<array> $drawn what it drew from the atlases (TextPainter::drawnSince)
     */
    private function __construct(
        private readonly array $as,
        private readonly float $y,
        private readonly string $quads,
        private readonly array $at,
        private readonly array $pixel,
        private readonly array $less,
        private readonly array $cutAt,
        private readonly array $cutFrom,
        private readonly array $cutTo,
        private readonly string $maps,
        private readonly array $masks,
        private readonly array $through,
        private readonly array $kinds,
        private readonly array $drawn,
    ) {}

    /** What must be as it was for a tape of $n to be drawn. */
    private static function as(Node $n, DisplayList $list, Theme $t): array
    {
        return [$n->x, $n->w, $n->h, $list->clip(), $list->opacity(), $list->pixels * $list->zoom, $t];
    }

    /** The clip to paint $n whole in, for of(); null for a row not to be taped. @return ?array{0: float, 1: float, 2: float, 3: float} */
    public static function open(Node $n, DisplayList $list): ?array
    {
        $clip = $list->clip();
        return $n->h > $clip[3] ? null : [$clip[0], self::OPEN[0], $clip[2], self::OPEN[1]];
    }

    /**
     * The tape of what $n drew where it is, clipped by $open: the quads from $from on and the entries from $map on. Null when
     * they hold what does not move so: what is drawn through a map, or read by its index (glass, shaders).
     * @param array{0: float, 1: float, 2: float, 3: float} $open
     * @param list<array> $drawn
     */
    public static function of(Node $n, int $from, int $map, array $open, array $drawn, DisplayList $list, Theme $t): ?self
    {
        $count = $list->n - $from;
        if ($count > self::MAX_QUADS) {
            return null;
        }
        $s = $list->pixels * $list->zoom;
        $quads = $list->copyOut($from, $list->n);
        $clip = pack('g4', ...$list->clip());
        $open = pack('g4', ...$open);
        $f = $count === 0 ? [] : unpack('g*', $quads);
        $at = $pixel = $less = $cutAt = $cutFrom = $cutTo = $masks = $through = $kinds = [];
        $maps = $list->copyMaps($map);
        $x = $maps === '' ? [] : unpack('g*', $maps);
        for ($k = 1, $end = count($x); $k < $end; $k += 16) {
            if ([$x[$k], $x[$k + 1], $x[$k + 2], $x[$k + 3], $x[$k + 4], $x[$k + 5], $x[$k + 6], $x[$k + 7]] !== [1.0, 0.0, 0.0, 1.0, 0.0, 0.0, 0.0, 0.0]) {
                return null;
            }
            $masks[] = $x[$k + 9] * $s;
        }
        // Rounding a float32 back to the pixel it was made from; what is between two pixels stays there.
        $on = static fn(float $v): float => abs(($p = round($v * $s)) - ($v * $s)) < 1e-2 ? $p : $v * $s;
        for ($i = 0; $i < $count; $i++) {
            $k = ($i * 16) + 1; // unpack() counts from 1
            $kind = $f[$k + 9];
            if ($kind < 0.0) {
                continue; // the slot after a box's or a shadow's: nothing in it says where it is but a shadow's cutout, below
            }
            if ($kind >= DisplayList::KIND_STRIDE) {
                $entry = (int) ($kind / DisplayList::KIND_STRIDE);
                if ($entry < $map) {
                    return null;
                }
                $through[] = ($i * 16) + 9;
                $kinds[] = $kind - ($map * DisplayList::KIND_STRIDE);
                $kind -= $entry * DisplayList::KIND_STRIDE;
            }
            if ($kind > 15.0 || $kind === 5.0 || $kind === 7.0 || $kind === 8.0) {
                return null;
            }
            $margin = $kind === 15.0 && $f[$k + 11] === 0.0 ? 3.0 * $f[$k + 10] : 0.0; // an outer shadow's box is on the grid, its blur is not
            $at[] = ($i * 16) + 1;
            $pixel[] = $on($f[$k + 1] + $margin);
            $less[] = $margin;
            if ($kind === 15.0 && $f[$k + 22] > 0.0 && $f[$k + 23] > 0.0) {
                $at[] = ($i * 16) + 21;
                $pixel[] = $on($f[$k + 21]);
                $less[] = 0.0;
            }
            $own = substr($quads, ($i * 64) + 48, 16);
            if ($own === $open) {
                $quads = substr_replace($quads, $clip, ($i * 64) + 48, 16);
            } elseif ($own !== $clip) {
                $cutAt[] = ($i * 16) + 13;
                $cutFrom[] = $on($f[$k + 13]);
                $cutTo[] = $on($f[$k + 13] + $f[$k + 15]);
            }
        }
        return new self(
            self::as($n, $list, $t), $n->y, $quads, $at, $pixel, $less, $cutAt, $cutFrom, $cutTo, $maps, $masks, $through, $kinds, $drawn,
        );
    }

    /** Draws the row where $n is now; false when it is not as it was, or not whole pixels away. */
    public function draw(Node $n, DisplayList $list, TextPainter $text, Theme $t): bool
    {
        $s = $list->pixels * $list->zoom;
        $by = ($n->y - $this->y) * $s;
        $move = round($by);
        if (abs($by - $move) > 1e-3 || $this->as !== self::as($n, $list, $t) || !$text->drawnAgain($this->drawn)) {
            return false;
        }
        $from = $list->n * 16;
        $list->copyIn($this->quads);
        $b = $list->buf;
        foreach ($this->at as $i => $k) {
            $b[$from + $k] = (($this->pixel[$i] + $move) / $s) - $this->less[$i];
        }
        [, $top, , $h] = $list->clip();
        $bottom = $top + $h;
        foreach ($this->cutAt as $i => $k) {
            $y0 = max(($this->cutFrom[$i] + $move) / $s, $top);
            $b[$from + $k] = $y0;
            $b[$from + $k + 2] = max(0.0, min(($this->cutTo[$i] + $move) / $s, $bottom) - $y0);
        }
        if ($this->masks !== []) {
            $first = $list->pasteMaps($this->maps) * DisplayList::KIND_STRIDE;
            $x = $list->xforms;
            $k = ($first / 2) + 9; // KIND_STRIDE is two entries' floats
            foreach ($this->masks as $y) {
                $x[(int) $k] = ($y + $move) / $s;
                $k += 16;
            }
            foreach ($this->through as $i => $k) {
                $b[$from + $k] = $this->kinds[$i] + $first;
            }
        }
        return true;
    }
}
