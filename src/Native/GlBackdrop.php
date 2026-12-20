<?php

declare(strict_types=1);

namespace MyPHP\Native;

use FFI;
use MyPHP\UI\DisplayList;

/** @internal The GL window's one backdrop texture: which panes can share a pass, and which pixels survive to the next frame. */
final class GlBackdrop
{
    private ?array $key = null;
    private ?FFI\CData $quads = null, $maps = null;

    /** @return list<array{int, float, array}> first quad, sigma and Gl::backdropArea for each pass, in painter's order */
    public static function passes(DisplayList $list, int $pw, int $ph, float $scale, bool $bottomUp): array
    {
        $passes = [];
        foreach ($list->glass as [$at, $sigma]) {
            $area = Gl::backdropArea($list, $at, $sigma, $pw, $ph, $scale, $bottomUp);
            if ($area === null) {
                continue;
            }
            $last = array_key_last($passes);
            if ($last !== null && $passes[$last][1] === $sigma) {
                [$first, , $prior] = $passes[$last];
                $copy = self::union($prior[0], $area[0]);
                // Never turn a pair of distant controls into a screen-sized copy. Moving the second
                // read earlier is safe only if nothing since the first read touches its entire halo.
                if (
                    ($copy[2] * $copy[3]) <= (($prior[0][2] * $prior[0][3]) + ($area[0][2] * $area[0][3]))
                    && self::untouched($list, $first, $at, $area[0], $scale, $bottomUp, $ph)
                ) {
                    $passes[$last][2] = [$copy, self::union($prior[1], $area[1]), self::union($prior[2], $area[2])];
                    continue;
                }
            }
            $passes[] = [$at, $sigma, $area];
        }
        return $passes;
    }

    private static function union(array $a, array $b): array
    {
        $x = min($a[0], $b[0]);
        $y = min($a[1], $b[1]);
        return [$x, $y, max($a[0] + $a[2], $b[0] + $b[2]) - $x, max($a[1] + $a[3], $b[1] + $b[3]) - $y];
    }

    private static function untouched(
        DisplayList $list,
        int $first,
        int $at,
        array $copy,
        float $scale,
        bool $bottomUp,
        int $ph,
    ): bool {
        [$x, $y, $w, $h] = $copy;
        if ($bottomUp) {
            $y = $ph - $y - $h;
        }
        $b = $list->buf;
        for ($q = $first; $q < $at; ++$q) {
            $k = $q * DisplayList::FLOATS_PER_RECT;
            $kind = $b[$k + 9];
            if ($kind < 0) {
                continue;
            } // continuation slot or culled
            if ($kind >= DisplayList::KIND_SHADER) {
                return false;
            } // includes transforms and masks
            if (
                ($b[$k] * $scale) < ($x + $w)
                && (($b[$k] + $b[$k + 2]) * $scale) > $x
                && ($b[$k + 1] * $scale) < ($y + $h)
                && (($b[$k + 1] + $b[$k + 3]) * $scale) > $y
            ) {
                return false;
            }
        }
        return true;
    }

    /** Atlas or canvas pixels can change without changing any quad. */
    public function forget(): void
    {
        $this->key = null;
    }

    /**
     * On a miss remember exactly the input of the passes about to run. On a hit the quads at
     * and after the final split can change freely: they only read the saved blur. Custom shaders
     * may read the snapshot or mutable textures. Overlapping writes destroy earlier blur results.
     */
    public function reuse(
        DisplayList $list,
        array $passes,
        array $target,
        array $clear,
        float $atlasScale,
        float $dark,
    ): bool {
        if ($list->shaderRuns !== [] || $passes === []) {
            $this->forget();
            return false;
        }
        $bounds = null;
        foreach ($passes as [$at, , $area]) {
            $r = $area[2];
            if (
                $bounds !== null
                && $r[0] < ($bounds[0] + $bounds[2])
                && ($r[0] + $r[2]) > $bounds[0]
                && $r[1] < ($bounds[1] + $bounds[3])
                && ($r[1] + $r[3]) > $bounds[1]
            ) {
                $this->forget();
                return false;
            }
            $bounds = $bounds === null ? $r : self::union($bounds, $r);
        }
        $key = [$target, $clear, $atlasScale, $dark, $passes, $list->glass, $list->holes, $list->transforms];
        $bytes = $at * DisplayList::FLOATS_PER_RECT * 4;
        $maps = $list->transforms * DisplayList::FLOATS_PER_TRANSFORM * 4;
        if (
            $this->key === $key
            && FFI::memcmp($this->maps, $list->xforms, $maps) === 0
            && ($bytes === 0 || FFI::memcmp($this->quads, $list->buf, $bytes) === 0)
        ) {
            return true;
        }
        $this->key = $key;
        self::remember($this->maps, $list->xforms, $maps);
        if ($bytes > 0) {
            self::remember($this->quads, $list->buf, $bytes);
        }
        return false;
    }

    private static function remember(?FFI\CData &$dest, FFI\CData $src, int $bytes): void
    {
        if ($dest === null || FFI::sizeof($dest) < $bytes) {
            $dest = FFI::cdef()->new("char[$bytes]");
        }
        FFI::memcpy($dest, $src, $bytes);
    }
}
