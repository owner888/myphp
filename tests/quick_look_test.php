<?php

// Quick Look views (Context::quickLook, QuickLookView): where the window's
// system has one, the node paints a hole through the content and notes where
// for the window to place the system's view, with the file's path, the node's
// color and its opacity; the pointer goes to the view where its node takes it
// and to what is built over it elsewhere; the node keeps its place as the path
// changes. Where the system has none, the box is empty: no hole, no place.
declare(strict_types=1);

namespace MyPHP\Tests;

use MyPHP\UI\Context;

$node = null;
$show = true;
$fade = 1.0;
$path = '/tmp/report.pdf';
$taps = 0;
$view = function (Context $c) use (&$node, &$show, &$fade, &$path, &$taps): void {
    $c->column(0, 0, 1)->size(400, 300);
    if ($show) {
        $c->column(0, 0, 0)->absolute()->left(50)->top(40)->size(200, 120)->opacity($fade);
        $node = $c->quickLook($path)->grow(1)->background(0xe6e6e6);
        $c->end();
        $c
            ->box(40, 20, 0)
            ->absolute()
            ->left(60)
            ->top(50)
            ->background(0x000000)
            ->onClick(function () use (&$taps): void {
                $taps++;
            });
    }
    $c->end();
};
$h = new Headless($view, 400, 300);
$h->rt->quickLookViews = true;
$h->frame();
$list = $h->paint();
$p = $h->rt->previewPlaces[0] ?? null;
same([1, 1], [count($list->holes), count($h->rt->previewPlaces)], 'a hole, and a place for the system\'s view');
same(
    [[50.0, 40.0, 200.0, 120.0], [50.0, 40.0, 200.0, 120.0], '/tmp/report.pdf', [0xe6e6e6, 1.0], 1.0, $node->id],
    [
        $p['frame'] ?? null,
        $p['clip'] ?? null,
        $p['path'] ?? null,
        $p['color'] ?? null,
        $p['alpha'] ?? null,
        $p['id'] ?? null,
    ],
    'the node\'s box, the file, the node\'s color for around what it shows, its opacity',
);
same(
    [true, false, false],
    [$h->rt->previewAt(150.0, 120.0), $h->rt->previewAt(70.0, 55.0), $h->rt->previewAt(300.0, 250.0)],
    'the pointer goes to the preview where its node takes it: not where a button is built over it, nor outside it',
);
$h->click(70, 55);
same(1, $taps, 'what is built over the preview takes its own click');
$kept = $node->id;
$path = '/tmp/photo.png';
$fade = 0.5;
$h->frame();
$h->paint();
same(
    ['/tmp/photo.png', 0.5, $kept],
    [
        $h->rt->previewPlaces[0]['path'] ?? null,
        $h->rt->previewPlaces[0]['alpha'] ?? null,
        $h->rt->previewPlaces[0]['id'] ?? null,
    ],
    'another file in the same node: the view the window keeps for it shows that file; half faded, at half its opacity',
);
$show = false;
$h->frame();
$list = $h->paint();
same([[], []], [$list->holes, $h->rt->previewPlaces], 'not built: no hole, no place, so the window closes the view');

// The declarative view, among others.
$d = new Headless(
    fn() => \VStack(spacing: 0)(
        \Text('Report'),
        \QuickLookView('/tmp/report.pdf')->background(\Color::rgb(0xe6e6e6)),
    )->frame(width: 300, height: 200),
    400,
    300,
);
$d->rt->quickLookViews = true;
$d->frame();
$list = $d->paint();
$p = $d->rt->previewPlaces[0] ?? null;
same(
    ['/tmp/report.pdf', 300.0, [0xe6e6e6, 1.0], 1],
    [$p['path'] ?? null, $p['frame'][2] ?? null, $p['color'] ?? null, count($list->holes)],
    'QuickLookView: the room it is given under the text, its background the preview\'s',
);
check(($p['frame'][3] ?? 0.0) > 100.0 && ($p['frame'][3] ?? 0.0) < 200.0, 'it takes the height the text leaves');

// A system without the view: an empty box.
$none = new Headless($view, 400, 300);
$show = true;
$none->frame();
$list = $none->paint();
same(
    [[], [], null, false],
    [$list->holes, $none->rt->previewPlaces, $node->quickLook, $none->rt->previewAt(150.0, 120.0)],
    'no Quick Look view in the system: no hole, no place, nothing for the pointer',
);
