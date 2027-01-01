<?php

declare(strict_types=1);

namespace MyPHP\Tests;

use MyPHP\Native\GlShadowCache;
use MyPHP\UI\{Affine, Atlas, DisplayList};

(function (): void {
    $page = new Atlas(32, 32, 0);
    check($page->pix === null && !$page->dirty, 'GPU-only shelves reserve no host pixels');
    $page->add('a', 32, 32, 0);
    same([], $page->evict(32, 32), 'never evict a live tile');
    $page->frame++;
    same(['a'], $page->evict(32, 32), 'reuse the ordinary shelf eviction rules');
    $page->add('b', 32, 32, 0);
    check(!$page->replace('b', 0), 'no bitmap copies to GPU-only shelves');
    $page->reset();
    check(!$page->dirty && !$page->contains('b'), 'reset needs no host upload');

    $ffi = \FFI::cdef();
    $list = new DisplayList($ffi->new('float[4096]'), 256, $ffi->new('float[256]'), 16);
    $cache = new GlShadowCache();
    $list->pixels = 3.5;
    $shadow = static function (float $y, int $color = 0, float $r = 16, float $sigma = 6, bool $inset = false) use ($list) {
        $list->boxShadow(20, $y, 178, 172, [$r, $r, $r, $r], $color, 0.2, $sigma, $inset,
            [20, $y - 4, 178, 172], [16, 16, 16, 16]);
    };
    $shadow(60);
    $split = $list->n;
    check($split > 2, 'exercise actual shadow bands');
    $list->rect(10, 0, 20, 30, 0xff0000);
    $shadow(280, 0xff00ff);
    $bytes = $list->copyOut(0, $list->n);
    same([], $cache->plan($list, 3.5), 'defer first use even with many bands');
    same([], $cache->runs, 'first use draws directly');
    same([[0, 0, 0, 749, 728]], $cache->plan($list, 3.5), 'one full-resolution mask for both tints and positions');
    same([[0, $split, GlShadowCache::RUN, 0, 0], [$split + 1, $split, GlShadowCache::RUN, 0, 0]], $cache->runs,
        'batch adjacent bands only, preserving the intervening draw');
    same($bytes, $list->copyOut(0, $list->n), 'retained display list is untouched');
    same([], $cache->plan($list, 3.5), 'warm frame needs no offscreen pass');
    same(2, count($cache->runs), 'two warm runs');
    $list->reset();
    $list->pixels = 3.5;
    $list->pushClip(0, 110, 300, 200);
    $shadow(80);
    $list->popClip();
    same([], $cache->plan($list, 3.5), 'changing just the clip can reuse the uncut mask');
    check($cache->runs !== [], 'a partial shadow still has its own clip');
    $list->reset();
    $list->pixels = 3.5;
    $shadow(60, r: 18);
    $shadow(280, sigma: 8);
    $cache->plan($list, 3.5);
    same([], $cache->runs, 'different radii and blur sizes miss');
    same(2, count($cache->plan($list, 3.5)), 'different kernels use distinct slots');
    $list->reset();
    $list->pixels = 3.5;
    $shadow(60, inset: true);
    $shadow(290, sigma: 0);
    $list->setWorld(Affine::translation(0, 5));
    $shadow(200);
    $list->setWorld(Affine::identity());
    $list->setMask(DisplayList::roundedMask(0, 0, 100, 100, [8, 8, 8, 8]));
    $shadow(90);
    $cache->plan($list, 3.5);
    $cache->plan($list, 3.5);
    same([], $cache->runs, 'inset, unblurred, transformed and masked shadows stay direct');
    $list->reset();
    $list->pixels = 3.5;
    $shadow(60);
    for ($i = 0; $i < $list->n; $i += 2) {
        $list->buf[$i * 16 + 1] += 0.25;
    }
    $cache->plan($list, 3.5);
    same([], $cache->runs, 'fractional translations cannot share a grid');
    $list->reset();
    $list->pixels = 2;
    $shadow(60);
    $cache->plan($list, 2);
    same([], $cache->runs, 'scale change cannot sample the old texture');
    same([[0, 0, 0, 428, 416]], $cache->plan($list, 2), 'reallocate at the new density');

    // The box edges are snapped; the three-sigma margin need not be.
    foreach ([2.0, 2.625, 2.75, 3.0, 3.5, 4.0] as $scale) {
        foreach ([5, 6, 8, 10, 1.5] as $sigma) {
            $list->reset();
            $list->pixels = $scale;
            $shadow(60, sigma: $sigma);
            $before = $list->copyOut(0, $list->n);
            $cache = new GlShadowCache();
            $label = "scale $scale sigma $sigma";
            same([], $cache->plan($list, $scale), "defer $label");
            $pad = (int) ceil(3 * $sigma * $scale);
            $w = (int) (round(198 * $scale) - round(20 * $scale)) + 2 * $pad;
            $h = (int) (round(232 * $scale) - round(60 * $scale)) + 2 * $pad;
            same([[0, 0, 0, $w, $h]], $cache->plan($list, $scale), "full mask $label");
            same($before, $list->copyOut(0, $list->n), "no geometry change $label");
            $list->reset();
            $list->pixels = $scale;
            $shadow(60 + 7 / $scale, 0x551122, sigma: $sigma);
            same([], $cache->plan($list, $scale), "no second bake $label");
            same([[0, $list->n, GlShadowCache::RUN, 0, 0]], $cache->runs, "translated bands $label");
        }
    }

    // At 2.75x a six-point sigma takes 49.5 pixels on either side. A box
    // 1949 pixels wide would fit only by sampling past the end of the page.
    foreach ([1948, 1949] as $width) {
        $list->reset();
        $list->pixels = 2.75;
        $list->boxShadow(0, 0, $width / 2.75, 100, [0, 0, 0, 0], 0, 0.2, 6, false,
            [0, 0, 0, 0], [0, 0, 0, 0]);
        $cache = new GlShadowCache();
        $cache->plan($list, 2.75);
        $tiles = $cache->plan($list, 2.75);
        same($width === 1948 ? [GlShadowCache::SIZE] : [], array_column($tiles, 3), "tile limit $width");
    }

    $list->reset();
    $list->pixels = 2.75;
    $shadow(60, sigma: 5);
    $cache = new GlShadowCache();
    $cache->plan($list, 2.75);
    $cache->plan($list, 2.75);
    for ($i = 0; $i < $list->n; $i += 2) {
        $list->buf[$i * 16 + 1] += 0.5 / 2.75;
    }
    $cache->plan($list, 2.75);
    same([], $cache->runs, 'a half-pixel translation cannot reuse a fractional-margin mask');
})();
