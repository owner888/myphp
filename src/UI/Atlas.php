<?php

declare(strict_types=1);

namespace MyPHP\UI;

use FFI\CData;
use MyPHP\Native\Mem;
use RuntimeException;

/**
 * Packs bitmaps into one texture, shelf by shelf: 8-bit glyph coverage
 * ($bpp 1) or RGBA images ($bpp 4). The renderer uploads the rows that
 * changed whenever $dirty is set.
 *
 * Each bitmap can go again on its own (remove, evict): a shelf keeps the
 * gaps its bitmaps left, a bitmap going into a gap as wide in a shelf as
 * high (a little higher at most); a shelf left empty takes bitmaps of any
 * height, split to theirs, and joins the empty shelves beside it. Each
 * bitmap remembers the frame it was last asked for ($frame, set by its
 * owner each frame: get, mark; in that order, the least recent first), and
 * evict() frees the ones asked for least recently, never one of this
 * frame, whose quads may be in the frame's display list already: in the
 * shelves of the bitmap's height first, else the oldest run of shelves
 * high enough together, emptied into one.
 */
final class Atlas
{
    /** The image, w*h*bpp bytes, row-major from the top. GPU-only shelves (bpp 0) have no CPU copy. */
    public ?CData $pix = null;
    /** Whether something changed since the last upload, and the rows it spans: [first, past the last], so the renderer uploads those rows only. */
    public bool $dirty = false;
    public int $dirtyFrom = 0, $dirtyTo = 0;
    /** The frame now, set by the atlas's owner as each begins: what get() and mark() find is of it, evict() frees it not. */
    public int $frame = 0;
    /** How many bitmaps evict() freed in all: a diagnostic. */
    public int $evicted = 0;
    private int $base;
    /** @var list<array{y: int, h: int, gaps: list<array{0: int, 1: int}>, n: int}> the shelves from the top: their room, the gaps of it ([x, w]) and how many bitmaps they hold */
    private array $shelves = [];
    /** @var array<int, int> each shelf's index by its y, made again as shelves come and go */
    private array $at = [];
    /** Where the room below the shelves begins. */
    private int $top = 0;
    /** @var array<string, array{u: int, v: int, w: int, h: int}> */
    private array $slots = [];
    /** @var array<string, int> the frame each slot was last asked for, the least recent first */
    private array $used = [];
    /** @var array<int, array<string, true>> the slots of each shelf, by its y */
    private array $keys = [];

    public function __construct(
        public int $w = 2048,
        public int $h = 2048,
        public int $bpp = 1,
    ) {
        if ($bpp !== 0) {
            $this->pix = Mem::alloc($w * $h * $bpp);
            $this->base = Mem::addr($this->pix);
        }
        \MyPHP\MemoryTrace::$active?->track($this);
    }

    /** The slot of $key, now asked for; null when the atlas has it not. */
    public function get(string $key): ?array
    {
        $s = $this->slots[$key] ?? null;
        if ($s !== null && $this->used[$key] !== $this->frame) {
            unset($this->used[$key]);
            $this->used[$key] = $this->frame;
        } // the most recent, last
        return $s;
    }

    /** @internal Cache maintenance without pinning a slot for this frame. */
    public function contains(string $key): bool
    {
        return isset($this->slots[$key]);
    }

    /** Notes that slot $key is drawn from this frame, by what keeps its place (a line's quads). */
    public function mark(string $key): void
    {
        if (isset($this->slots[$key]) && $this->used[$key] !== $this->frame) {
            unset($this->used[$key]);
            $this->used[$key] = $this->frame;
        }
    }

    /** Forgets every bitmap; what used them must be added again. */
    public function reset(): void
    {
        // Newly exposed gutters must not sample a previous generation.
        if ($this->pix !== null) {
            \FFI::memset($this->pix, 0, $this->w * $this->h * $this->bpp);
            $this->touch(0, $this->h);
        }
        $this->slots = [];
        $this->used = [];
        $this->keys = [];
        $this->shelves = [];
        $this->at = [];
        $this->top = 0;
    }

    /** Rows $from to $to changed: widen what the next upload covers. */
    private function touch(int $from, int $to): void
    {
        if (!$this->dirty) {
            $this->dirtyFrom = $from;
            $this->dirtyTo = $to;
        } else {
            $this->dirtyFrom = min($this->dirtyFrom, $from);
            $this->dirtyTo = max($this->dirtyTo, $to);
        }
        $this->dirty = true;
    }

    /**
     * Copies a w*h bitmap of bpp bytes per pixel (top row first) at integer
     * address $src into a free slot, of this frame; null when there is no
     * room for it (evict() makes some). A pixel apart from the others.
     * For GPU-only shelves, reserve space only; the renderer writes the full slot.
     * @return ?array{u: int, v: int, w: int, h: int}
     */
    public function add(string $key, int $w, int $h, int $src): ?array
    {
        if (isset($this->slots[$key])) {
            $this->remove($key);
        }
        $at = $this->room($w + 1, $h + 1, true);
        if ($at === null) {
            return null;
        }
        [$u, $v] = $at;
        if ($this->pix !== null) {
            $bpp = $this->bpp;
            for ($r = 0; $r < $h; $r++) {
                Mem::copy($this->base + (((($v + $r) * $this->w) + $u) * $bpp), $src + ($r * $w * $bpp), $w * $bpp);
            }
            $this->touch($v, $v + $h);
        }
        $this->used[$key] = $this->frame;
        $this->keys[$v][$key] = true;
        return $this->slots[$key] = ['u' => $u, 'v' => $v, 'w' => $w, 'h' => $h];
    }

    /** Frees slot $key: its pixels cleared (a neighbor's edge samples them), its room a gap of its shelf. */
    public function remove(string $key): void
    {
        $s = $this->slots[$key] ?? null;
        if ($s === null) {
            return;
        }
        unset($this->slots[$key], $this->used[$key], $this->keys[$s['v']][$key]);
        if ($this->pix !== null) {
            $bpp = $this->bpp;
            $zero = str_repeat("\0", $s['w'] * $bpp);
            for ($r = 0; $r < $s['h']; $r++) {
                Mem::write($this->base + (((($s['v'] + $r) * $this->w) + $s['u']) * $bpp), $zero);
            }
            $this->touch($s['v'], $s['v'] + $s['h']);
        }
        $i = $this->at[$s['v']] ?? throw new RuntimeException("atlas: no shelf at {$s['v']} for $key");
        [$x, $w] = [$s['u'], $s['w'] + 1];
        $gaps = $this->shelves[$i]['gaps'];
        $k = 0;
        $n = count($gaps);
        while ($k < $n && $gaps[$k][0] < $x) {
            $k++;
        } // where it goes among the gaps, by x
        if ($k > 0 && ($gaps[$k - 1][0] + $gaps[$k - 1][1]) === $x) { // joined to the gap before it
            $k--;
            $gaps[$k][1] += $w;
        } else {
            array_splice($gaps, $k, 0, [[$x, $w]]);
        }
        if (($k + 1) < count($gaps) && ($gaps[$k][0] + $gaps[$k][1]) === $gaps[$k + 1][0]) { // and to the gap after
            $gaps[$k][1] += $gaps[$k + 1][1];
            array_splice($gaps, $k + 1, 1);
        }
        $this->shelves[$i]['gaps'] = $gaps;
        if (--$this->shelves[$i]['n'] === 0) {
            $this->emptied($i);
        }
    }

    /**
     * Frees the bitmaps asked for least recently, none of this frame, until
     * a w*h one fits: first in the shelves of its height, one at a time,
     * looking at the shelf each left; else the run of shelves (and the
     * room below them) high enough for it whose most recent bitmap is the
     * oldest, the least high of those, emptied whole and joined. The keys
     * freed (none when it fits without, or when nothing would do: every
     * shelf drawn from this frame).
     * @return list<string>
     */
    public function evict(int $w, int $h): array
    {
        [$w, $h] = [$w + 1, $h + 1];
        if ($this->room($w, $h, false) !== null) {
            return [];
        }
        $gone = [];
        $tall = array_any($this->shelves, static fn(array $shelf): bool => $shelf['n'] > 0 && $shelf['h'] >= $h);
        if ($tall) { // the least recent first, a few: those of a shelf high enough freed, the shelf looked at
            foreach ($this->used as $k => $f) {
                if ($f >= $this->frame || count($gone) >= self::FEW) {
                    break;
                }
                $k = (string) $k;
                $y = $this->slots[$k]['v'];
                $high = $this->slots[$k]['h'] + 1;
                $this->remove($k);
                $gone[] = $k;
                if ((($this->keys[$y] ?? []) === [] || $this->gapAt($y, $w)) && $this->room($w, $h, false) !== null) { // a gap wide enough there now, or the shelf gone
                    $this->evicted += count($gone);
                    return $gone;
                }
            }
        }
        $newest = []; // the frame each shelf was last drawn from
        foreach ($this->shelves as $i => $shelf) {
            $f = -1;
            foreach ($this->keys[$shelf['y']] ?? [] as $k => $_) {
                $f = max($f, $this->used[$k]);
            }
            $newest[$i] = $f;
        }
        $best = null; // [first, last, its newest frame, its height]
        $count = count($this->shelves);
        for ($i = 0; $i < $count; $i++) {
            $f = -1;
            $sum = 0;
            for ($j = $i; $j < $count && $newest[$j] < $this->frame; $j++) {
                $f = max($f, $newest[$j]);
                $sum += $this->shelves[$j]['h'];
                $room = $j === ($count - 1) ? $this->h + 1 - $this->top : 0; // the last shelf has the room below it too
                if (($sum + $room) >= $h) {
                    if ($best === null || [$f, $sum] < [$best[2], $best[3]]) {
                        $best = [$i, $j, $f, $sum];
                    }
                    break;
                }
            }
        }
        if ($best !== null) {
            $run = array_slice($this->shelves, $best[0], $best[1] - $best[0] + 1);
            foreach ($run as $shelf) {
                foreach (array_keys($this->keys[$shelf['y']] ?? []) as $k) {
                    $this->remove((string) $k);
                    $gone[] = (string) $k;
                }
            }
        }
        $this->evicted += count($gone);
        return $gone;
    }

    /** How many bitmaps evict() frees one by one, the least recent first, before it empties a run of shelves instead. */
    private const FEW = 64;

    /** Whether the shelf at $y has a gap $w wide. */
    private function gapAt(int $y, int $w): bool
    {
        return array_any($this->shelves[$this->at[$y] ?? -1]['gaps'] ?? [], static fn(array $g): bool => $g[1] >= $w);
    }

    /** The shelves' indexes by their y, made again. */
    private function index(): void
    {
        $this->at = array_flip(array_column($this->shelves, 'y'));
    }

    /** How many bitmaps it holds. */
    public function count(): int
    {
        return count($this->slots);
    }

    /**
     * Room for a w*h bitmap (its pixel apart included): where it goes,
     * taken when $take; null for none. A gap of a shelf as high, or not
     * much higher; else a new shelf below them; else an empty shelf, split
     * to the bitmap's height.
     * @return ?array{0: int, 1: int}
     */
    private function room(int $w, int $h, bool $take): ?array
    {
        if ($w > ($this->w + 1) || $h > ($this->h + 1)) {
            return null;
        }
        $best = null;
        foreach ($this->shelves as $i => $shelf) { // the lowest shelf of room, not much higher than the bitmap
            if (
                $shelf['n'] === 0
                || $shelf['h'] < $h
                || $shelf['h'] > ((int) ceil($h * 1.25) + 4)
                || $best !== null && $shelf['h'] >= $this->shelves[$best[0]]['h']
            ) {
                continue;
            }
            foreach ($shelf['gaps'] as $g => [$gx, $gw]) {
                if ($gw >= $w) {
                    $best = [$i, $g];
                    break;
                } // the gaps reach a pixel past the edge, where the last bitmap's pixel apart is
            }
        }
        if ($best === null) {
            $sh = min(($h + 3) & ~3, $this->h + 1 - $this->top); // a new shelf, its height in steps of four (its last row of pixels apart may lie past the edge)
            if ($sh >= $h) {
                if (!$take) {
                    return [0, $this->top];
                }
                $this->shelves[] = ['y' => $this->top, 'h' => $sh, 'gaps' => [[0, $this->w + 1]], 'n' => 0];
                $this->at[$this->top] = count($this->shelves) - 1;
                $this->top += $sh;
                $best = [count($this->shelves) - 1, 0];
            } else {
                foreach ($this->shelves as $i => $shelf) { // an empty shelf of the room, the lowest
                    if (
                        $shelf['n'] === 0
                        && $shelf['h'] >= $h
                        && ($best === null || $shelf['h'] < $this->shelves[$best[0]]['h'])
                    ) {
                        $best = [$i, 0];
                    }
                }
                if ($best === null) { // under pressure: a gap of a shelf however much higher, the lowest
                    foreach ($this->shelves as $i => $shelf) {
                        if (
                            $shelf['n'] === 0
                            || $shelf['h'] < $h
                            || $best !== null && $shelf['h'] >= $this->shelves[$best[0]]['h']
                        ) {
                            continue;
                        }
                        foreach ($shelf['gaps'] as $g => [, $gw]) {
                            if ($gw >= $w) {
                                $best = [$i, $g];
                                break;
                            }
                        }
                    }
                    if ($best === null) {
                        return null;
                    }
                    [$i, $g] = $best;
                    [$gx, $gw] = $this->shelves[$i]['gaps'][$g];
                    if (!$take) {
                        return [$gx, $this->shelves[$i]['y']];
                    }
                    if ($gw > $w) {
                        $this->shelves[$i]['gaps'][$g] = [$gx + $w, $gw - $w];
                    } else {
                        array_splice($this->shelves[$i]['gaps'], $g, 1);
                    }
                    $this->shelves[$i]['n']++;
                    return [$gx, $this->shelves[$i]['y']];
                }
                if (!$take) {
                    return [0, $this->shelves[$best[0]]['y']];
                }
                $shelf = $this->shelves[$best[0]];
                $sh = min(($h + 3) & ~3, $shelf['h']);
                if (($shelf['h'] - $sh) >= 4) { // split: the rest an empty shelf of its own, below
                    array_splice($this->shelves, $best[0] + 1, 0, [[
                        'y' => $shelf['y'] + $sh,
                        'h' => $shelf['h'] - $sh,
                        'gaps' => [[0, $this->w + 1]],
                        'n' => 0,
                    ]]);
                    $this->shelves[$best[0]]['h'] = $sh;
                    $this->index();
                }
            }
        }
        [$i, $g] = $best;
        [$gx, $gw] = $this->shelves[$i]['gaps'][$g];
        if (!$take) {
            return [$gx, $this->shelves[$i]['y']];
        }
        if ($gw > $w) {
            $this->shelves[$i]['gaps'][$g] = [$gx + $w, $gw - $w];
        } else {
            array_splice($this->shelves[$i]['gaps'], $g, 1);
        }
        $this->shelves[$i]['n']++;
        return [$gx, $this->shelves[$i]['y']];
    }

    /** Shelf $i holds nothing now: all its width a gap, one with the empty shelves beside it, the room below the shelves again when it is the last. */
    private function emptied(int $i): void
    {
        $this->shelves[$i]['gaps'] = [[0, $this->w + 1]];
        if (($i + 1) < count($this->shelves) && $this->shelves[$i + 1]['n'] === 0) { // the empty shelf below joins it
            $this->shelves[$i]['h'] += $this->shelves[$i + 1]['h'];
            array_splice($this->shelves, $i + 1, 1);
        }
        if ($i > 0 && $this->shelves[$i - 1]['n'] === 0) { // and it the empty shelf above
            $this->shelves[$i - 1]['h'] += $this->shelves[$i]['h'];
            array_splice($this->shelves, $i, 1);
            $i--;
        }
        if ($i === (count($this->shelves) - 1)) { // the last: the room below the shelves
            $this->top = $this->shelves[$i]['y'];
            array_pop($this->shelves);
        }
        $this->index();
    }

    /** Copies the bitmap at $src, of the size it was added at, over the slot of $key, for the next upload; whether there was one. */
    public function replace(string $key, int $src): bool
    {
        $s = $this->slots[$key] ?? null;
        if ($s === null || $this->pix === null) {
            return false;
        }
        $bpp = $this->bpp;
        for ($r = 0; $r < $s['h']; $r++) {
            Mem::copy(
                $this->base + (((($s['v'] + $r) * $this->w) + $s['u']) * $bpp),
                $src + ($r * $s['w'] * $bpp),
                $s['w'] * $bpp,
            );
        }
        $this->touch($s['v'], $s['v'] + $s['h']);
        return true;
    }
}
