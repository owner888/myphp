<?php

declare(strict_types=1);

namespace MyPHP\Tests;

use MyPHP\Native\Gl;
use MyPHP\UI\DisplayList;

(function (): void {
    $ffi = \FFI::cdef();
    $l = new DisplayList($ffi->new('float[512]'), 32, $ffi->new('float[64]'), 4);
    $plan = static fn() => Gl::backgroundFill($l, 1440, 3200, 3.5);
    same(null, $plan(), 'empty list');
    $l->pixels = 3.5;
    $l->pushClip(0, 0, 411, 914);
    $l->rect(0, 0, 411, 914, 0x123456);
    $l->rect(0, 0, 411, 914, 0xabcdef);
    $l->cull();
    $data = $l->copyOut(0, $l->n);
    same([1, 1439, 3199], $plan(), 'keep the uncovered right column and bottom row after culling');
    same($data, $l->copyOut(0, $l->n), 'redrawing the list still sees its background');
    foreach ([
        [0, 1, 'offset'], [1, 1, 'vertical offset'], [2, 33, 'fractional edge'],
        [3, 0, 'empty'], [7, 0.9, 'translucent'], [8, 3, 'rounded'], [9, 16, 'shader'],
        [9, 32, 'map or mask'], [12, 1, 'left clip'], [13, 1, 'top clip'],
        [14, 410, 'right clip'], [15, 913, 'bottom clip'],
    ] as [$field, $value, $why]) {
        $saved = $l->buf[16 + $field];
        $l->buf[16 + $field] = $value;
        same(null, $plan(), "do not clear: $why");
        $l->buf[16 + $field] = $saved;
    }
    same([1, 1400, 3199], Gl::backgroundFill($l, 1400, 3200, 3.5), 'clip width, leave bottom strip');
    same([1, 1439, 3100], Gl::backgroundFill($l, 1440, 3100, 3.5), 'clip height, leave right strip');
    same([1, 1400, 3100], Gl::backgroundFill($l, 1400, 3100, 3.5), 'clip both axes');
    same(null, Gl::backgroundFill($l, 0, 3200, 3.5), 'empty target');
    $l->holes[] = [1, 1];
    same(null, $plan(), 'holes remove color instead of painting it');
    $l->holes = [];
    $l->glass(1, 1, 100, 80, 8, 0, 0, 0, 4);
    same(null, $plan(), 'keep the backdrop path unchanged');
    $l->reset();
    // Android rounds the point viewport before the list snaps its edges back to pixels.
    $l->pixels = 2.75;
    $w = round(1080 / $l->pixels);
    $h = round(2340 / $l->pixels);
    $l->pushClip(0, 0, $w, $h);
    $l->rect(0, 0, $w, $h, 0x111111);
    $l->rect(0, 0, $w, $h, 0x222222);
    same(1, $l->cull(), 'the covered window fill goes first');
    same([1, 1081, 2340], Gl::backgroundFill($l, 1081, 2340, 2.75), 'rounded point width spans 1081 pixels');
    same([1, 1080, 2340], Gl::backgroundFill($l, 1080, 2340, 2.75), 'clear only the window');
    $l->buf[16 + 14] = 1079 / 2.75;
    same(null, Gl::backgroundFill($l, 1080, 2340, 2.75), 'a shorter clip cannot expose an extra pixel');
    $l->reset();
    $l->pixels = 3.6;
    $l->pushClip(0, 0, 400, 800);
    $l->rect(0, 0, 400, 800, 0x123456, 0.5);
    $l->rect(0, 0, 400, 800, 0x123456);
    same(null, $plan(), 'do not search past a visible first draw');
    $l->cull();
    same([1, 1440, 2880], Gl::backgroundFill($l, 1440, 3200, 3.6), 'match the shader float product');
})();
