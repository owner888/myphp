<?php

declare(strict_types=1);

namespace MyPHP\Tests;

use MyPHP\Native\{Gl, GlShader, GlShadowCache};
use MyPHP\UI\{Affine, DisplayList};

// Which program draws each quad on a phone. The pixels of the programs are compared on a GPU, not here.
(function (): void {
    $ffi = \FFI::cdef();
    $l = new DisplayList($ffi->new('float[65536]'), 4096, $ffi->new('float[1024]'), 64);
    $l->pixels = 3.5;
    $runs = static fn(int $from = 0, ?int $count = null): array => Gl::programRuns($l, $from, $count ?? ($l->n - $from));
    same([], $runs(), 'nothing to draw');
    $l->rect(0, 0, 100, 50, 0x336699);
    $l->rect(4, 4, 30, 20, 0xffffff, 0.5, 8);
    $l->glyph(10, 10, 8, 12, 0, 1.0, 40, 60);
    $l->image(0, 60, 100, 80, 0, 0, 200, 160, 0);
    $l->image(0, 60, 100, 80, 0, 0, 200, 160, 0, radius: 12);
    $l->image(0, 60, 100, 80, 0, 0, 200, 160, 0, gray: true);
    $l->image(0, 60, 100, 80, 0, 0, 200, 160, 0, tint: 0x112233);
    $l->gradient(0, 150, 100, 40, 0, 0.0, 0.6, 6);
    $plain = $l->n;
    same([[0, $plain, Gl::PLAIN]], $runs(), 'fills, glyphs, images and fades take one draw');

    $at = $l->n;
    $l->box(0, 200, 90, 40, [8, 8, 8, 8], 0xffffff, 1.0, [1, 1, 1, 1], 0x888888, 1.0);
    $box = $l->n - $at;
    check($box > 1, 'a box takes the slots after it');
    $l->glyph(10, 210, 8, 12, 0, 1.0, 40, 60);
    $after = $l->n - $at - $box;
    same([[0, $plain, Gl::PLAIN], [$at, $box, Gl::BOXES], [$at + $box, $after, Gl::PLAIN]], $runs(), 'a box and its slots, in painter\'s order');
    same([[3, 2, Gl::PLAIN]], $runs(3, 2), 'a part of the list, by its indexes');

    $l->reset();
    $l->pixels = 3.5;
    $l->setWorld(Affine::translation(3, 4));
    $l->rect(0, 0, 10, 10, 0xff0000);
    $l->setWorld(Affine::identity());
    $l->setMask(DisplayList::roundedMask(0, 0, 50, 50, [8, 8, 8, 8]));
    $l->glyph(1, 1, 8, 8, 0, 1.0, 0, 0);
    $l->box(0, 0, 50, 50, [0, 0, 0, 0], 0x00ff00, 1.0);
    $masked = $l->n;
    $l->setMask(null);
    $l->ring(0, 0, 40, 40, 0, 1.0, 4, 1);
    $l->image(0, 60, 10, 10, 0, 0, 20, 20, 0, pixelated: true);
    same(
        [[0, 1, Gl::PLAIN], [1, 1, Gl::ANY], [2, $masked - 2, Gl::BOXES], [$masked, $l->n - $masked, Gl::ANY]],
        $runs(),
        'a map alone stays plain; a mask, a ring and hard pixels need the program of every kind',
    );

    // Whatever the order: every quad that shows is drawn once, by a program that knows it, in the same order.
    mt_srand(11);
    for ($round = 0; $round < 60; $round++) {
        $l->reset();
        $l->pixels = 2.75;
        for ($i = 0, $n = mt_rand(1, 60); $i < $n; $i++) {
            match (mt_rand(0, 5)) {
                0 => $l->rect(mt_rand(0, 300), mt_rand(0, 600), 20, 20, 0x223344, 1.0, mt_rand(0, 9)),
                1 => $l->glyph(mt_rand(0, 300), 5, 8, 8, 0, 1.0, 0, 0),
                2 => $l->box(0, 0, 30, 30, [4, 4, 4, 4], 0xffffff, 1.0, [1, 1, 1, 1], 0, 1.0),
                3 => $l->ring(0, 0, 40, 40, 0, 1.0, 4, 1),
                4 => $l->image(0, 0, 9, 9, 0, 0, 9, 9, 0, radius: mt_rand(0, 4)),
                5 => $l->boxShadow(0, 0, 30, 30, [4, 4, 4, 4], 0, 0.2, 4, false, [0, 0, 30, 30], [4, 4, 4, 4]),
            };
        }
        for ($i = 0; $i < $l->n; $i += 7) {
            $l->buf[($i * 16) + 9] = -1.0; // cull()'s
        }
        $next = 0;
        $last = null;
        foreach ($runs() as [$from, $count, $program]) {
            for (; $next < $from; $next++) {
                if ($l->buf[($next * 16) + 9] >= 0) {
                    check(false, "quad $next of round $round is left out");
                }
            }
            for ($i = $from; $i < $from + $count; $i++) {
                $kind = $l->buf[($i * 16) + 9];
                $want = $kind < 0 ? $program : ($kind == 14 ? Gl::BOXES : (in_array($kind, [0.0, 1.0, 2.0, 6.0, 12.0], true) ? Gl::PLAIN : Gl::ANY));
                if ($want !== $program) {
                    check(false, "kind $kind of round $round drawn by program $program");
                }
            }
            check($program !== $last, 'neighbours of one program share a draw');
            [$next, $last] = [$from + $count, $program];
        }
        for (; $next < $l->n; $next++) {
            check($l->buf[($next * 16) + 9] < 0, "quad $next of round $round comes after the last run");
        }
    }

    // The small programs read the list as the large one does, on a GPU without texture buffers too.
    $android = getenv('MYPHP_PLATFORM');
    putenv('MYPHP_PLATFORM=android');
    try {
        foreach (['PLAIN_VERTEX', 'PLAIN_FRAGMENT'] as $name) {
            $src = GlShader::adapt(GlShader::COMMON . "\n" . constant(GlShader::class . '::' . $name), "#version 300 es\n");
            check(str_starts_with($src, "#version 300 es\n") && !str_contains($src, 'samplerBuffer'), "$name on GLSL ES 3.00");
            same(1, substr_count($src, 'void main()'), "$name has one main");
        }
    } finally {
        putenv($android === false ? 'MYPHP_PLATFORM' : "MYPHP_PLATFORM=$android");
    }

    // A cutout whose corners differ is left to the program that bakes the shadows.
    $l->reset();
    $l->pixels = 3.5;
    $cast = static fn(float $y, array $cut) => $l->boxShadow(20, $y, 178, 172, [16, 16, 16, 16], 0, 0.2, 6, false, [20, $y - 4, 178, 172], $cut);
    $cast(60, [16, 16, 16, 16]);
    $even = $l->n;
    $cast(260, [16, 16, 4, 16]);
    $odd = $l->n;
    $cast(460, [0, 0, 0, 0]);
    $cache = new GlShadowCache();
    $cache->plan($l, 3.5);
    $cache->plan($l, 3.5);
    same(
        [[0, $even, GlShadowCache::RUN], [$even, $odd - $even, GlShadowCache::CORNERS], [$odd, $l->n - $odd, GlShadowCache::RUN]],
        array_map(static fn(array $r): array => array_slice($r, 0, 3), $cache->runs),
        'one mask, and a run for each kind of cutout',
    );
})();
