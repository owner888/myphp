<?php

declare(strict_types=1);

namespace MyPHP\Native;

use MyPHP\UI\{Atlas, DisplayList};

/**
 * The GLES window's outer shadow masks. Keep the Gaussian only: the tint, clip
 * and the hole in it still belong to each individual draw.
 * @internal
 */
final class GlShadowCache
{
    /** One R32F page (16 MiB), within the GLES 3 minimum texture size limit. */
    public const SIZE = 2048;
    public const RUN = -2;
    private Atlas $atlas;
    private float $scale = 0;
    private \FFI\CData $snapped;
    /** @var array<string,true> shapes seen on the preceding draw */
    private array $seen = [];
    /** @var list<array{int,int,int,int,int}> start, count, RUN, atlas x, y */
    public private(set) array $runs = [];

    public function __construct()
    {
        $this->atlas = new Atlas(self::SIZE, self::SIZE, 0);
        $this->snapped = \FFI::cdef()->new('float[4]');
    }

    /**
     * Called after culling. No writes to the list or its retained records.
     * @return list<array{int,int,int,int,int}> new masks: source quad, x, y, width, height
     */
    public function plan(DisplayList $list, float $scale): array
    {
        $this->runs = [];
        if ($scale <= 0 || $list->pixels * $list->zoom !== $scale) {
            return [];
        }
        $atlas = $this->atlas;
        if ($this->scale !== $scale) {
            $atlas->reset();
            $this->seen = [];
            $this->scale = $scale;
        }
        ++$atlas->frame;
        $b = $list->buf;
        $tiles = $seen = [];
        $last = -1;
        $previous = null;
        $snap = $this->snapped;
        for ($i = 0; $i + 1 < $list->n; $i++) {
            $k = $i * 16;
            if ($b[$k + 9] != 15 || $b[$k + 11] != 0) {
                continue;
            }
            $sigma = $b[$k + 10];
            $pad = 3 * $sigma * $scale;
            if ($sigma <= 0 || round($pad) != $pad) {
                continue;
            }
            // Test the stored float against the snapped coordinate, not a tolerance.
            for ($j = 0; $j < 4; $j++) {
                $snap[$j] = round($b[$k + $j] * $scale) / $scale;
                if ($snap[$j] != $b[$k + $j]) {
                    continue 2;
                }
            }
            $w = (int) round($b[$k + 2] * $scale);
            $h = (int) round($b[$k + 3] * $scale);
            if ($w <= 2 * $pad || $h <= 2 * $pad || $w > self::SIZE || $h > self::SIZE) {
                continue;
            }
            // boxShadow() takes the largest of the four fitted radii.
            $corner = max($b[$k + 16], $b[$k + 17], $b[$k + 18], $b[$k + 19]);
            $key = pack('f4', $b[$k + 2], $b[$k + 3], $sigma, $corner);
            if ($key === $previous && $this->runs[$last][0] + $this->runs[$last][1] === $i) {
                $this->runs[$last][1] += 2;
                $i++;
                continue;
            }
            $seen[$key] = true;
            $slot = $atlas->get($key);
            if ($slot === null) {
                // A one-off shadow or an animated size should not fill the cache.
                if (!isset($this->seen[$key])) {
                    continue;
                }
                unset($this->seen[$key]); // try at most once per shape per frame
                $slot = $atlas->add($key, $w, $h, 0);
                if ($slot === null) {
                    $atlas->evict($w, $h);
                    $slot = $atlas->add($key, $w, $h, 0);
                    if ($slot === null) {
                        continue;
                    }
                }
                $tiles[] = [$i, $slot['u'], $slot['v'], $w, $h];
            }
            $this->runs[++$last] = [$i, 2, self::RUN, $slot['u'], $slot['v']];
            $previous = $key;
            $i++;
        }
        $this->seen = $seen;
        return $tiles;
    }
}
