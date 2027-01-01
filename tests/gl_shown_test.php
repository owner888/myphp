<?php

declare(strict_types=1);

namespace MyPHP\Tests;

use MyPHP\Native\GlShown;
use MyPHP\UI\{Affine, DisplayList, Theme};

// Frames that paint what the window shows already are not submitted on Android.
(function (): void {
    $ffi = \FFI::cdef();
    $make = static fn(): DisplayList => new DisplayList($ffi->new('float[4096]'), 256, $ffi->new('float[256]'), 16);
    $paint = static function (DisplayList $l, float $y = 20, int $rgb = 0x336699, float $turn = 0): DisplayList {
        $l->reset();
        $l->pixels = 3.5;
        $l->pushClip(0, 0, 300, 600);
        $l->rect(0, 0, 300, 600, 0xffffff);
        $l->rect(10, $y, 50, 30, $rgb);
        $l->setWorld(Affine::rotation($turn));
        $l->glyph(12, 30, 8, 12, 0, 1.0, 4, 5);
        $l->setWorld(Affine::identity());
        return $l;
    };
    [$a, $b] = [$make(), $make()]; // the two lists a renderer draws from by turns
    $how = [1, 1440, 3200, 3.5, [0.0, 0.0, 0.0, 1.0], 3.5, 0.0];
    $shown = new GlShown();
    check(!$shown->shows($paint($a), $how), 'a window without a picture shows nothing');
    check($shown->shows($paint($b), $how), 'the same from the other list');
    $b->buf[9] = -1.0; // cull(), and the places of the shadows, write into a list once it is taken
    check($shown->shows($paint($a), $how), 'what the renderer does with a list after is not compared');
    foreach ([
        'a move of a pixel' => fn() => $shown->shows($paint($a, 20 + 1 / 3.5), $how),
        'a color' => fn() => $shown->shows($paint($a, rgb: 0x336698), $how),
        'a map' => fn() => $shown->shows($paint($a, turn: 3), $how),
        'the size of the window' => fn() => $shown->shows($paint($a), [1, 1440, 3100, ...array_slice($how, 3)]),
        'the window of a sheet' => fn() => $shown->shows($paint($a), [2, ...array_slice($how, 1)]),
        'dark mode' => fn() => $shown->shows($paint($a), [...array_slice($how, 0, 6), 1.0]),
        'one more quad' => function () use ($shown, $paint, $a, $how): bool {
            $paint($a)->rect(0, 0, 5, 5, 0);
            return $shown->shows($a, $how);
        },
        'a hole' => function () use ($shown, $paint, $a, $how): bool {
            $paint($a)->holes[] = [1, 1];
            return $shown->shows($a, $how);
        },
    ] as $what => $drawn) {
        $shown->shows($paint($b), $how);
        check($shown->shows($paint($b), $how), "before $what");
        check(!$drawn(), "$what is drawn");
    }
    $shown->shows($paint($b), $how);
    $shown->forget();
    check(!$shown->shows($paint($b), $how), 'a new surface, or a swap that failed, has no picture');

    // What a shader reads can change with the list as it was.
    $code = (object) ['backdrop' => false];
    $shade = static function (array $images, bool $backdrop = false) use ($paint, $b, $shown, $how, $code): bool {
        $code->backdrop = $backdrop;
        $paint($b)->shaders = [[$code, 'uniforms', null, $images]];
        return $shown->shows($b, $how);
    };
    $shade([null, null]);
    check($shade([null, null]), 'a shader of uniforms alone');
    $shade([new \stdClass()]);
    check(!$shade([new \stdClass()]), 'a shader of an image');
    $shade([null], true);
    check(!$shade([null], true), 'a shader of its backdrop');

    // What opens over the page waits for its picture, and a frame left out has one: the page does not change under a dialog.
    $window = file_get_contents(__DIR__ . '/../src/Platform/Android/Window.php');
    check(
        preg_match('/\$ret = \$shows;.*?if \(!\$shows\) \{.*?\$ret = \$egl->eglSwapBuffers\(.*?\$this->alert === null && \$ret.*?\$task\?->shown && .*?&& \$ret\)/s', $window) === 1,
        'dialogs and sheets open over a frame that was not drawn again',
    );

    // Why it matters: a press waits 0.1 s to show (UIScrollView's delaysContentTouches), yet a touch asks for a frame at once.
    $h = new Headless(static fn() => Button('Row', action: static fn() => null)->buttonStyle(\ButtonStyle::borderedProminent)
        ->frame(width: 200, height: 60), 320, 320);
    $h->rt->touch = $h->rt->touchMode = $h->paints = true;
    $h->theme = Theme::phone(false);
    $h->frame(3);
    $shown = new GlShown();
    $shown->shows($h->painted(), $how);
    $h->input->mouse(160, 160);
    $h->input->push(['down', 160.0, 160.0, 0, 1, 0, hrtime(true)]);
    $h->rt->flashTouch($h->rt->pressTarget(160, 160), 2.0);
    $h->frame(1);
    check($shown->shows($h->painted(), $how), 'the frame of a touch shows nothing new');
    usleep(110_000);
    $h->frame(2);
    check(!$shown->shows($h->painted(), $how), 'the press shows once the touch has settled');
})();
