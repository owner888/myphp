<?php

// A drag region's press moves the window as Nook's WindowFrameInteractionView
// does (Native\WindowDrag): a click until the pointer goes 3 points, then the
// window server's drag, once; a double click that did not drag acts on its
// release; myphp never moves the window itself.
declare(strict_types=1);

namespace MyPHP\Tests;

use MyPHP\Native\WindowDrag as D;

// The region asks while the pointer is still: a click until it goes 3 points, then the window server's, once.
$d = new D();
$d->down(1, [100.0, 50.0]);
same(D::NONE, $d->arm(1, 1), 'a press is a click so far');
same([true, false], $d->dragged([101.0, 51.0]), 'within 3 points: still a click, the content not told');
same([true, true], $d->dragged([103.0, 50.0]), '3 points: the window server moves it');
same([true, false], $d->dragged([140.0, 70.0]), 'asked once');
same(false, $d->up(), 'a drag is no double click');
same(D::IDLE, $d->phase, 'the release ends it');

// A quick press and drag moved before the region asked: the window server's at once.
$d = new D();
$d->down(1, [100.0, 50.0]);
same([false, false], $d->dragged([120.0, 60.0]), 'drags before it is asked are the content\'s');
same(D::DRAG, $d->arm(1, 1), 'past 3 points: the window server moves it');

// A double click that did not drag acts on its release, not its press.
$d = new D();
$d->down(1, [100.0, 50.0]);
same(D::NONE, $d->arm(1, 2), 'the second press does nothing yet');
same([true, false], $d->dragged([101.0, 50.0]), 'a twitch');
same(true, $d->up(), 'the release does the double click\'s action');

// A second press that drags only moves the window: no zoom.
$d = new D();
$d->down(1, [100.0, 50.0]);
$d->arm(1, 2);
same([true, true], $d->dragged([110.0, 50.0]), 'the window server moves it');
same(false, $d->up(), 'no double click\'s action');

// Released before the region asked: a double click acts then, a single click does nothing.
$d = new D();
$d->down(1, [100.0, 50.0]);
$d->up();
same(D::DOUBLE, $d->arm(1, 2), 'a double click already released');
$d->down(1, [100.0, 50.0]);
$d->up();
same(D::NONE, $d->arm(1, 1), 'a click already released');

// Asked for the window pressed, while its press lasts.
$d = new D();
same(D::NONE, $d->arm(1, 1), 'no press');
$d->down(1, [100.0, 50.0]);
same(D::NONE, $d->arm(2, 1), 'another window');
same([false, false], $d->dragged([150.0, 50.0]), 'its drags the content\'s');

// Nook's doubleClickAction: AppleActionOnDoubleClick, else Minimize when AppleMiniaturizeOnDoubleClick, else Zoom.
same(
    ['Fill', 'None', 'Minimize', 'Zoom'],
    [
        D::doubleClickAction('Fill', true),
        D::doubleClickAction('None', false),
        D::doubleClickAction(null, true),
        D::doubleClickAction(null, false),
    ],
    'what a double click does',
);
