<?php

declare(strict_types=1);

namespace MyPHP\Native;

use FFI;
use MyPHP\UI\DisplayList;

/**
 * What a window shows: the last list drawn into it, as it was painted. A frame that paints the same again is neither drawn
 * nor swapped, as Flutter's engine rasterizes nothing for a frame that brings no scene: a finger that went down a moment ago,
 * whose press does not show yet (Runtime::touchSettling), or moved less than a drag.
 * @internal
 */
final class GlShown
{
    private ?array $key = null;
    private ?FFI\CData $quads = null, $maps = null;

    /** The window lost its picture, or did not get it. */
    public function forget(): void
    {
        $this->key = null;
    }

    /**
     * Whether the window shows $list, drawn as $how tells (its size, scale and colors), already; else it is what it shows
     * from now. Called before the renderer reads the list: cull() and the shadows write into it.
     */
    public function shows(DisplayList $list, array $how): bool
    {
        foreach ($list->shaders as [$code, , , $images]) {
            // An image or what is behind the shader can change with no change to the list.
            if ($code->backdrop || array_any($images, static fn(mixed $image): bool => $image !== null)) {
                $this->key = null;
                return false;
            }
        }
        $key = [$how, $list->n, $list->transforms, $list->zoom, $list->glass, $list->holes, $list->shaders, $list->shaderRuns];
        $quads = $list->n * DisplayList::FLOATS_PER_RECT * 4;
        $maps = $list->transforms * DisplayList::FLOATS_PER_TRANSFORM * 4;
        if (
            $this->key === $key
            && ($quads === 0 || FFI::memcmp($this->quads, $list->buf, $quads) === 0)
            && FFI::memcmp($this->maps, $list->xforms, $maps) === 0
        ) {
            return true;
        }
        $this->key = $key;
        self::remember($this->quads, $list->buf, $quads);
        self::remember($this->maps, $list->xforms, $maps);
        return false;
    }

    private static function remember(?FFI\CData &$copy, FFI\CData $from, int $bytes): void
    {
        if ($bytes === 0) {
            return;
        }
        if ($copy === null || FFI::sizeof($copy) < $bytes) {
            $copy = FFI::cdef()->new('char[' . (2 * $bytes) . ']');
        }
        FFI::memcpy($copy, $from, $bytes);
    }
}
