<?php

declare(strict_types=1);

namespace MyPHP\Tests;

use MyPHP\Native\GlBackdrop;
use MyPHP\UI\Affine;
use MyPHP\UI\DisplayList;

(function (): void {
    $ffi = \FFI::cdef();
    $l = new DisplayList($ffi->new('float[1024]'), 64, $ffi->new('float[256]'), 16);
    $pane = static fn(float $x, float $sigma = 5.88) => $l->glass($x, 900, 216, 56, 28, 0, 0, 0, $sigma);
    $plan = static fn(bool $up = true) => GlBackdrop::passes($l, 1440, 3200, 3, $up);
    $l->rect(0, 0, 480, 1067, 0x122335);
    $pane(16);
    $l->rect(46, 920, 40, 16, 0xffffff); // a label on the first pane
    $pane(240);
    same(1, count($plan()), 'two nearby capsules and their independent labels share one GL split');
    same(1, count($plan(false)), 'readback checks intervening writes in top-down coordinates');
    $cache = new GlBackdrop();
    $hit = static fn(float $dark = 0.0, float $clear = 0.0) => $cache->reuse(
        $l,
        $plan(),
        [480, 3200 / 3, 3, 1, 3200],
        [$clear, 0, 0, 1],
        3,
        $dark,
    );
    check(!$hit() && $hit(), 'the first draw prepares the backdrop; a repeated draw reads it');
    $l->buf[16 + 4] = 0.25; // first pane tint
    $l->buf[48] += 2; // label moves on the first pane
    check($hit(), 'neither a tint nor a foreground animation under the same plan changes the shared source');
    $l->buf[4] = 0.5;
    check(!$hit() && $hit(), 'background colors invalidate the stored bytes');
    $l->buf[1] = -8;
    check(!$hit(), 'scrolling invalidates the backdrop');
    check(!$hit(1) && !$hit(1, 1), 'appearance and clear color invalidate it too');
    $cache->forget();
    check(!$hit(1, 1), 'an atlas upload or canvas render can replace pixels behind identical quads');
    $l->buf[48] = 245; // label covers the source of the second pane
    same(2, count($plan()), 'intervening drawing in the next copy forces a split');
    check(!$hit() && $hit(), 'separate disjoint regions survive together');
    $l->buf[48] += 2;
    check(!$hit(), 'the last split depends on intervening writes');
    foreach ([18, 235, 500] as $x) {
        $l->reset();
        $pane(16);
        $pane($x);
        same(
            $x === 500 ? 1 : 2,
            count($plan()),
            "overlap and kernel margins are protected; off-screen panes skipped ($x)",
        );
    }
    $l->reset();
    $pane(16);
    $pane(18);
    check(!$hit() && !$hit(), 'overlapping vertical passes overwrite one another and cannot be reused');
    $l->reset();
    $pane(16);
    $pane(240, 6);
    same(2, count($plan()), 'different sigma means different filters');
    $l->reset();
    $pane(16);
    $pane(260);
    same(2, count($plan()), 'do not copy a gap larger than the saved margins');
    $l->reset();
    $l->setWorld(Affine::translation(10, 0));
    $l->rect(0, 0, 80, 90, 0x123456);
    $l->setWorld(Affine::identity());
    $pane(16);
    check(!$hit() && $hit(), 'a steady transform is reusable');
    $l->xforms[DisplayList::FLOATS_PER_TRANSFORM + 4] += 10;
    check(!$hit(), 'the same quad translated through a changed transform is not');
    $l->shader(0, 0, 10, 10, 0, 0);
    check(!$hit() && !$hit(), 'mutable custom shader inputs are not cached');
    $l->reset();
    $pane(16);
    check(!$hit() && $hit(), 'a clear-only background needs no quad bytes');
})();
