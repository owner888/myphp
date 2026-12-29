<?php

// The widgets of a phone (ContextMobile, not the reference implementation's): the safe area and
// the keyboard a safeArea keeps out of; iOS 26's tab bar, a capsule over
// the safe area's bottom; a navigation bar 44 high under its top with the
// router's way back; a sheet rising from the bottom that Escape and a tap
// outside close; an action sheet; inset grouped sections and cells; swipe
// actions; the interactive pop gesture; pull to refresh; large titles.
declare(strict_types=1);

namespace MyPHP\Tests;

use MyPHP\UI\{Context, Node, Router, SVG};

$icon = SVG::parse(
    '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24"><rect x="2" y="2" width="20" height="20"/></svg>',
);

// safeArea: padded by the insets, the keyboard taking the bottom's place when higher.
$inner = null;
$h = new Headless(
    function (Context $c) use (&$inner): void {
        $c->safeArea = [50.0, 0.0, 34.0, 0.0];
        $c->safeArea(function () use ($c, &$inner): void {
            $inner = $c->column(0, 0, 1)->alignSelf(Node::STRETCH);
            $c->text('inside');
            $c->end();
        });
    },
    390,
    844,
);
$h->frame();
same(
    [0.0, 50.0, 390.0, 760.0],
    $h->rect($inner),
    'safeArea keeps the content below the status bar and above the home indicator',
);
$h = new Headless(
    function (Context $c) use (&$inner): void {
        $c->safeArea = [50.0, 0.0, 34.0, 0.0];
        $c->keyboard = 300.0;
        $c->safeArea(function () use ($c, &$inner): void {
            $inner = $c->column(0, 0, 1)->alignSelf(Node::STRETCH);
            $c->text('inside');
            $c->end();
        });
    },
    390,
    844,
);
$h->frame();
same([0.0, 50.0, 390.0, 494.0], $h->rect($inner), 'the keyboard up, the content ends above it');

// A window's root view on a phone (Content::render): inside the safe area, as SwiftUI lays it; a NavigationStack keeps out of it itself, its bar reaching into it.
$phone = fn(\Closure $view, float $keyboard = 0.0) => new Headless(
    function (Context $c) use ($view, $keyboard): void {
        $c->windowSafeArea = $c->safeArea = [50.0, 0.0, 34.0, 0.0];
        $c->keyboard = $keyboard;
        \MyPHP\UI\Content::render($view, $c);
    },
    390,
    844,
);
$h = $phone(fn() => \VStack(alignment: \HorizontalAlignment::leading)(\Text('Top'))
    ->frame(maxWidth: INF, maxHeight: INF, alignment: \Alignment::topLeading));
$h->frame();
same(
    [0.0, 50.0],
    array_slice($h->rect($h->byText('Top')), 0, 2),
    'a root view filling the window starts below the status bar',
);
$h = $phone(fn() => \Text('Middle'));
$h->frame();
$r = $h->rect($h->byText('Middle'));
same(50.0 + ((844.0 - 50.0 - 34.0) / 2), $r[1] + ($r[3] / 2), 'a small one in the middle of the safe area');
$h = $phone(fn() => \VStack()(\Spacer(), \Text('Bottom'))->frame(maxHeight: INF), 300.0);
$h->frame();
$r = $h->rect($h->byText('Bottom'));
same(844.0 - 300.0, $r[1] + $r[3], 'the keyboard up, it ends above it');
$h = $phone(fn() => \NavigationStack()(\Text('Page')->navigationTitle('Title')));
$h->frame();
check(
    $h->rect($h->byText('Title'))[1] < (50.0 + 44.0),
    'a NavigationStack at the root: its bar under the status bar, not a safe area lower: '
        . json_encode($h->rect($h->byText('Title'))),
);

// tabBar: a capsule in a band 8 + 56 + the safe area's bottom high, the items sharing its width; a tap chooses, changed() reports it.
$index = 0;
$changed = 0;
$bar = null;
$h = new Headless(
    function (Context $c) use (&$index, &$changed, &$bar, $icon): void {
        $c->safeArea = [0.0, 0.0, 34.0, 0.0];
        $c->column(0, 0, 1)->fill();
        $c->text('page ' . $index);
        $c->spacer();
        $bar = $c->tabBar([[$icon, 'Home'], [$icon, 'Search'], [$icon, 'Me']], $index);
        if ($c->changed($bar)) {
            $changed++;
        }
        $c->end();
    },
    390,
    844,
);
$h->frame();
$r = $h->rect($bar);
same([0.0, 746.0, 390.0, 98.0], $r, 'the tab bar\'s band: the full width, 8 + 56 + 34 high at the bottom');
$ri = $h->rect($h->byText('Search'));
$rm = $h->rect($h->byText('Me'));
closeFloat(195.0, $ri[0] + ($ri[2] / 2), 'the three items share the width: the second centers in the middle');
closeFloat(
    311.67,
    $rm[0] + ($rm[2] / 2),
    'the third in the last third of the capsule, 16 in from the sides and padded 4',
);
$h->clickText('Search');
same([1, 1], [$index, $changed], 'a tap chooses the tab and changed() reports it');
check($h->byText('page 1') !== null, 'the page follows the choice');
$h->clickText('Search');
same(1, $changed, 'the tab chosen again changes nothing');

// navigationBar: 44 high under the safe area's top, the title; with a router that can go back, the previous page's title leads and goes back.
$router = new Router('/home');
$nav = null;
$h = new Headless(
    function (Context $c) use (&$router, &$nav): void {
        $c->safeArea = [50.0, 0.0, 0.0, 0.0];
        $c->column(0, 0, 1)->fill();
        $nav = $c->navigationBar($router->title(), $router, function () use ($c): void {
            $c->text('Edit', 17, $c->theme->accent);
        });
        $router->view($c, function (\MyPHP\UI\Route $r) use ($c): void {
            if ($r->match('/home')) {
                $r->title('Home');
                $c->text('the home');
            } elseif ($r->match('/note')) {
                $r->title('Note');
                $c->text('the note');
            }
        });
        $c->end();
    },
    390,
    844,
);
$h->rt->touch = true;
$h->frame();
$r = $h->rect($nav);
same([0.0, 0.0, 390.0, 94.0], $r, 'the navigation bar: 44 + 50 high at the top');
check($h->byText('Home') !== null && $h->byText('Edit') !== null, 'the title and the trailing item show');
check($h->byLabel('Back') === null, 'no way back at the first page');
$router->push('/note');
$h->frame();
check(
    $h->byText('Note') !== null && $h->byLabel('Back') !== null && $h->byText('Home') === null,
    'pushed: the title, and the way back a chevron alone, as iOS 26\'s',
);
same([44.0, 44.0], array_slice($h->rect($h->byLabel('Back')), 2), 'the way back is a 44-point circle');
$rt = $h->rect($h->byText('Note'));
closeFloat(195.0, $rt[0] + ($rt[2] / 2), 'the title centers in the bar');
$h->clickOn($h->byLabel('Back'));
$h->frame();
check(!$router->canGoBack() && $h->byText('the note') === null, 'a tap on the way back goes back');
$h->rt->touch = false;
$router->push('/note');
$h->frame(2);
same(
    [32.0, 32.0],
    array_slice($h->rect($h->byLabel('Back')), 2),
    'not touched (a Mac, a PC), the bar is a window\'s toolbar: the way back 32 high',
);
same(52.0 + 50.0, $h->rect($nav)[3], 'and the bar 52 high under the safe area');
$router->back();
$h->frame(2);

// sheet: rises from the bottom, keeps out of the safe area's bottom; Escape and a tap outside close it, dismissed() reports.
$open = false;
$dismissed = 0;
$panelText = null;
$h = poseTester(
    function (Context $c) use (&$open, &$dismissed, &$panelText): void {
        $c->windowSafeArea = $c->safeArea = [0.0, 0.0, 34.0, 0.0];
        if ($c->clicked($c->button('Show'))) {
            $open = true;
        }
        $s = $c->sheet($open, function () use ($c, &$panelText): void {
            $panelText = $c->text('in the sheet');
        });
        if ($s !== null && $c->dismissed($s)) {
            $dismissed++;
        }
    },
    $now,
    390,
    844,
);
$h->clickText('Show');
$now += 1_000_000_000;
$h->frame();
check($open && $h->byText('in the sheet') !== null, 'the sheet shows');
$r = $h->rect($panelText);
closeFloat(16.0 + 34.0, 844 - $r[1] - $r[3], 'its content ends 16 above the safe area');
$h->escape();
same([false, 1], [$open, $dismissed], 'Escape closes it, dismissed() reports');
$h->clickText('Show');
$now += 1_000_000_000;
$h->frame();
$h->click(195, 100);
same([false, 2], [$open, $dismissed], 'a tap outside closes it');

// actionSheet: the actions, a destructive one in the danger color, the cancel button; what a tap returns.
$open = false;
$got = [];
$h = poseTester(
    function (Context $c) use (&$open, &$got): void {
        if ($c->clicked($c->button('More'))) {
            $open = true;
        }
        $r = $c->actionSheet($open, 'Note', ['Share', 'Rename', '!Delete']);
        if ($r !== -1) {
            $got[] = $r;
        }
    },
    $now,
    390,
    844,
);
$h->clickText('More');
$now += 1_000_000_000;
$h->frame();
check(
    $open && $h->byText('Share') !== null && $h->byText('Delete') !== null && $h->byText('Cancel') !== null,
    'the action sheet shows its actions and Cancel',
);
same($h->theme->danger, $h->byText('Delete')->fg, 'a "!" action is destructive, in the danger color');
$list = $h->paint();
foreach ([[1.0, 1.0], [2.0, 1.0], [3.0, 1.0], [2.625, 1.25]] as [$pixels, $zoom]) {
    $h->rt->zoom = $zoom;
    $h->frame();
    $list->reset();
    $list->pixels = $pixels;
    $list->zoom = $h->rt->frameZoom;
    \MyPHP\UI\Painter::paint($h->root, $list, $h->metrics, $h->theme, $h->rt);
    $separatorHeights = [];
    for ($i = 0; $i < $list->n * 16; $i += 16) {
        $rgb = ((int) round($list->buf[$i + 4] * 255) << 16)
            | ((int) round($list->buf[$i + 5] * 255) << 8)
            | (int) round($list->buf[$i + 6] * 255);
        if ($rgb === $h->theme->border && $list->buf[$i + 2] > 300 / $zoom) {
            $separatorHeights[] = round($list->buf[$i + 3] * $pixels * $zoom, 5);
        }
    }
    same([1.0, 1.0, 1.0], $separatorHeights, "action sheet: one pixel after the title and between choices at {$pixels}x / zoom $zoom");
}
$h->rt->zoom = 1.0;
$h->frame();
$h->clickText('Rename');
same([1], $got, 'the action tapped is returned, and the sheet closes');
check(!$open && $h->byText('Share') === null, 'closed');
$h->clickText('More');
$now += 1_000_000_000;
$h->frame();
$h->clickText('Cancel');
same([1, Context::SHEET_DISMISSED], $got, 'Cancel returns SHEET_DISMISSED');
$h->clickText('More');
$now += 1_000_000_000;
$h->frame();
$h->escape();
same([1, Context::SHEET_DISMISSED, Context::SHEET_DISMISSED], $got, 'so does Escape');

// tabView: the tabs across the bottom on a phone, across the top on a tablet upright, a sidebar on its side and on the desktop; the page follows.
foreach ([
    [390,  844,  true,  Context::TABS_BOTTOM],
    [820,  1180, true,  Context::TABS_TOP],
    [1180, 820,  true,  Context::TABS_SIDEBAR],
    [1000, 700,  false, Context::TABS_SIDEBAR],
    [932,  430,  true,  Context::TABS_BOTTOM],
] as [$w, $hh, $touch, $want]) {
    $tab = 0;
    $where = '';
    $changed = 0;
    $h = new Headless(
        function (Context $c) use (&$tab, &$where, &$changed, $icon): void {
            $v = $c->tabView([[$icon, 'Home'], [$icon, 'Search'], [$icon, 'Me']], $tab, function (
                int $i,
                string $placement,
            ) use ($c, &$where): void {
                $where = $placement;
                $c->text("page $i");
            });
            if ($c->changed($v)) {
                $changed++;
            }
        },
        $w,
        $hh,
    );
    $h->rt->touch = $touch;
    $h->frame();
    same($want, $where, "{$w}x{$hh}" . ($touch ? ' touch' : ' mouse') . ": the tabs go $want");
    check($h->byText('page 0') !== null, 'the first page shows');
    $h->clickText('Search');
    $h->frame();
    same([1, 1], [$tab, $changed], "$want: a tap on a tab chooses it and changed() reports");
    check($h->byText('page 1') !== null, 'the page follows');
}

// tabView + navigationBar + safeArea: the bars take the top and bottom safe areas, so safeArea() inside starts right under the navigationBar and ends right above the tabBar, and the Route's title shows in the first frame.
$tab = 0;
$router = new Router('/home');
$body = null;
$h = new Headless(
    function (Context $c) use (&$tab, $router, &$body, $icon): void {
        $c->safeArea = [50.0, 0.0, 34.0, 0.0];
        $c->tabView([[$icon, 'Home'], [$icon, 'Me']], $tab, function () use ($c, $router, &$body): void {
            $c->navigationBar($router->title(), $router);
            $c->safeArea(function () use ($c, $router, &$body): void {
                $router->view($c, function (\MyPHP\UI\Route $r) use ($c, &$body): void {
                    if ($r->match('/home')) {
                        $r->title('First Title');
                        $body = $c->column(0, 0, 1)->alignSelf(Node::STRETCH);
                        $c->text('body');
                        $c->end();
                    }
                });
            });
        });
    },
    390,
    844,
);
$h->rt->touch = true;
$h->frame();
check($h->byText('First Title') !== null, 'the Route title shows in the navigationBar on the first frame');
same(
    [0.0, 94.0, 390.0, 652.0],
    $h->rect($body),
    'safeArea inside tabView + navigationBar does not double-count top or bottom insets: the bar 94, the tab bar\'s band 98',
);

// section and cell: the inset grouped list — the group 16 in from the sides, rounded as the theme's groups, the header as written above it, the footer below; cells 44 high, padded 16, clicked() reports a tap.
$section = $group = $cell = $plain = null;
$opened = 0;
$h = new Headless(
    function (Context $c) use (&$section, &$group, &$cell, &$plain, &$opened): void {
        $c->scroll(0, 0, 1)->fill();
        $section = $c->section(
            'General',
            function () use ($c, &$cell, &$plain): void {
                $cell = $c->cell('Language', 'English', true);
                $plain = $c->cell('About');
            },
            'The language of the app.',
        );
        $c->end();
        if ($c->clicked($cell)) {
            $opened++;
        }
    },
    390,
    844,
);
$h->rt->touch = true;
$h->frame();
$h->paint(); // the separators drawn over the group
$r = $h->rect($section);
same([0.0, 0.0, 390.0], [$r[0], $r[1], $r[2]], 'a section stretches across its parent');
check($h->byText('General') !== null, 'the header shows as written, as iOS 26\'s: ' . json_encode($h->texts()));
check($h->byText('The language of the app.') !== null, 'the footer shows');
$rc = $h->rect($cell);
$rp = $h->rect($plain);
same([16.0, 358.0, 44.0], [$rc[0], $rc[2], $rc[3]], 'a cell is 44 high across the group, 16 in from the sides');
same($rc[1] + 44.0, $rp[1], 'the cells follow each other without a gap');
$rt = $h->rect($h->byText('Language'));
$rd = $h->rect($h->byText('English'));
same(32.0, $rt[0], 'the title starts 16 in from the group');
check(
    $rd[0] > ($rt[0] + $rt[2]) && ($rd[0] + $rd[2]) < (390.0 - 16.0 - 16.0),
    'the detail sits at the end, before the chevron: ' . json_encode($rd),
);
$h->clickText('Language');
same(1, $opened, 'a tap on the cell reports clicked()');

// swipeActions: the content dragged toward the start uncovers the actions at its end; let go past half their width it stays open, a tap on an action reports its index and closes it; a flick opens it; a full swipe performs the first; a tap on the open row closes it.
$action = -1;
$chosen = [];
$swipe = null;
$taps = 0;
$now = 0;
$h = poseTester(
    function (Context $c) use (&$action, &$chosen, &$swipe, &$taps): void {
        $c->column(0, 0, 1)->fill();
        $swipe = $c->key('row')->swipeActions(
            $action,
            function () use ($c): void {
                $c->text('Milk')->padding(11, 16);
            },
            'Flag',
            '!Delete',
        );
        if ($action >= 0) {
            $chosen[] = $action;
        } // read in the pass that reports it, as an app acts on it
        if ($c->clicked($swipe)) {
            $taps++;
        }
        $c->end();
    },
    $now,
    390,
    844,
);
$h->rt->touch = true;
check($h->byText('Delete') === null, 'closed, no action shows');
$rec = $h->rt->dragRecs[$swipe->id];
// a slow drag of 100 points to the left, let go: past half the buttons' width, it rests open
$h->hover(300, 20);
$h->press(300, 20);
foreach ([290, 270, 250, 230, 210, 200] as $x) {
    $now += 10_000_000;
    $h->drag($x, 20);
}
$now += 200_000_000;
$h->release(200, 20);
$now += 2_000_000_000;
$h->frame();
$total = -$rec->own[0];
check(
    $total >= 148.0 && $total < 195.0,
    "let go 100 points in, the row rests open at the buttons' width, two actions 74 points at least each: $total",
);
check($taps === 0, 'the swipe was no tap');
$del = $h->byText('Delete');
$flag = $h->byText('Flag');
check($del !== null && $flag !== null, 'open, both actions show: ' . json_encode($h->texts()));
$rd = $h->rect($del);
$rf = $h->rect($flag);
check(
    $rf[0] < $rd[0] && ($rd[0] + $rd[2]) <= (390.0 + 1),
    'Flag, the first, is nearest the content, Delete at the end',
);
$h->clickText('Delete');
same([1], $chosen, 'a tap on Delete reports its index');
$now += 2_000_000_000;
$h->frame();
same(0.0, $rec->own[0], 'and the row closes');
check($h->byText('Delete') === null, 'closed again, the actions are gone');
// a quick flick of 40 points, half a button: its throw carries past the row's half, yet it only opens, the full swipe being where the finger let go (as UIKit's)
$h->hover(300, 20);
$h->press(300, 20);
foreach ([290, 275, 260] as $x) {
    $now += 8_000_000;
    $h->drag($x, 20);
}
$now += 8_000_000;
$h->release(260, 20);
$now += 2_000_000_000;
$h->frame();
same([[1], -$total], [$chosen, $rec->own[0]], 'a flick opens the row, no action performed');
$h->click(100, 20);
$now += 2_000_000_000;
$h->frame();
// a full swipe: past half the row, let go, performs the first action
$h->hover(380, 20);
$h->press(380, 20);
foreach ([370, 340, 300, 260, 220, 180, 150] as $x) {
    $now += 10_000_000;
    $h->drag($x, 20);
}
$now += 200_000_000;
$h->release(150, 20);
same([1], $chosen, 'let go past half the row, it first slides out');
$now += 2_000_000_000;
$h->frame();
same([1, 0], $chosen, 'swiped 230 points, past half the row and slid out, the first action is performed');
same(0.0, $rec->own[0], 'and the row closes again (Flag is no destructive action: it slides back)');
$now += 2_000_000_000;
$h->frame();
// a tap on a closed row is the row's click
$h->click(100, 20);
same(1, $taps, 'a tap on the closed row is its click');
// a tap on an open row closes it, and is not the row's click
$h->hover(300, 20);
$h->press(300, 20);
foreach ([290, 270, 250, 230, 210, 200] as $x) {
    $now += 10_000_000;
    $h->drag($x, 20);
}
$now += 200_000_000;
$h->release(200, 20);
$now += 2_000_000_000;
$h->frame();
same(-$total, $rec->own[0], 'open again');
$h->click(100, 20);
$now += 2_000_000_000;
$h->frame();
same(0.0, $rec->own[0], 'a tap on the open row closes it');
same(1, $taps, 'and is not the row\'s click');

// The interactive pop gesture: a finger at the page's start edge drags the page sideways, the page before showing under it; let go past a third of the width the router goes back at once, let go before it the page comes back.
$router = new Router('/home');
$now = 0;
$leaving = [];
$h = poseTester(
    function (Context $c) use ($router, &$leaving): void {
        $c->column(0, 0, 1)->fill();
        $router->view($c, function (\MyPHP\UI\Route $r) use ($c): void {
            if ($r->match('/home')) {
                $r->title('Home');
                $c->text('the home');
            } elseif ($r->match('/note')) {
                $r->title('Note');
                $c->text('the note');
            }
        });
        $c->end();
    },
    $now,
    390,
    844,
);
$h->rt->touch = true;
$router->push('/note');
$h->frame(); // the push starts the slide
$now += 2_000_000_000;
$h->frame();
check($h->byText('the note') !== null && $h->byText('the home') === null, 'the note shows alone');
// What the edge is dragged along is known from the frame before the finger's, with no press yet: a touch screen asks it at the first touch, as a move can come before the frame that takes the down
same(Node::HORIZONTAL, $h->rt->dragAxesAt(10, 300), 'the start edge is dragged sideways, known before any press');
same(0, $h->rt->dragAxesAt(200, 300), 'the page away from the edge is not dragged');
// a short drag from the edge, let go: the page comes back
$h->hover(10, 300);
$h->press(10, 300);
foreach ([20, 40, 60] as $x) {
    $now += 10_000_000;
    $h->drag($x, 300);
}
$under = function (Node $n) use (&$under): bool {
    if ($n->text === 'the home') {
        return true;
    }
    foreach ($n->kids as $k) {
        if ($under($k)) {
            return true;
        }
    }
    return false;
}; // the page under is inert: texts() leaves it out
check($under($h->root), 'dragged from the edge, the page before shows under the page, which moved with the finger');
$rn = $h->rect($h->byText('the note'));
check($rn[0] >= 50.0, 'the page moved 50 points with the finger: ' . json_encode($rn));
$now += 300_000_000;
$h->release(60, 300);
$now += 2_000_000_000;
$h->frame();
check(
    $router->canGoBack() && $h->byText('the note') !== null && $h->byText('the home') === null,
    'let go at 50, before a third of the width, the page comes back',
);
// a long drag, let go: the router goes back, at once
$h->hover(10, 300);
$h->press(10, 300);
foreach ([30, 80, 130, 180, 230] as $x) {
    $now += 10_000_000;
    $h->drag($x, 300);
}
$now += 300_000_000;
$h->release(230, 300);
$now += 2_000_000_000;
$h->frame();
check(
    !$router->canGoBack() && $h->byText('the home') !== null && $h->byText('the note') === null,
    'let go at 220, past a third, the router went back: ' . json_encode($h->texts()),
);

// refreshable: a finger dragging down at the top pulls the content rubber-banded; let go far enough, $refreshing turns true and the content rests 60 down until the app is done; not far enough, it goes back.
$state = new \MyPHP\UI\ScrollState();
$refreshing = false;
$starts = 0;
$first = null;
$now = 0;
$h = poseTester(
    function (Context $c) use ($state, &$refreshing, &$starts, &$first): void {
        $c->column(0, 0, 1)->fill();
        $list = $c->refreshable($state, $refreshing, function () use ($c, &$first): void {
            for ($i = 0; $i < 40; $i++) {
                $n = $c->text("row $i")->padding(12, 16);
                if ($i === 0) {
                    $first = $n;
                }
            }
        });
        if ($c->changed($list)) {
            $starts++;
        }
        $c->end();
    },
    $now,
    390,
    844,
);
$h->rt->touch = true;
$at = function () use (&$first): float {
    return $first->y + $first->world->y;
}; // the row's displayed top, including its own transform
$top = $at();
$pull = function (float $by) use ($h, &$now): void { // a finger's drag down by $by, in steps, then lifted
    for ($d = 0; $d < $by; $d += 20) {
        $now += 16_000_000;
        $h->input->push(['scroll', 200, 300, 0, 20, true, false]);
        $h->frame();
    }
};
$pull(60);
check($at() > $top && $at() < ($top + 60), 'pulled 60 points, the content follows rubber-banded: ' . ($at() - $top));
$h->input->push(['scrollEnd', 200, 300]);
$h->frame();
$now += 2_000_000_000;
$h->frame();
same([false, 0], [$refreshing, $starts], 'let go before 60 points showed, no refresh');
closeFloat($top, $at(), 'and the content goes back');
$pull(200);
$h->input->push(['scrollEnd', 200, 300]);
$h->frame();
same([true, 1], [$refreshing, $starts], 'pulled 200 points, let go: refreshing, changed() reports it');
$now += 2_000_000_000;
$h->frame();
closeFloat($top + 60, $at(), 'the content rests 60 down while it refreshes');
$refreshing = false;
$h->frame();
$now += 2_000_000_000;
$h->frame();
closeFloat($top, $at(), 'done, it goes back up');
$now += 16_000_000;
$h->input->push(['scroll', 200, 300, 0, -100, true, false]);
$h->frame();
check($state->y > 0 && $state->pull == 0.0, 'a drag up scrolls the content as any scroll');

// largeTitle: the bar's title shows only once the large title scrolled under it.
$state = new \MyPHP\UI\ScrollState();
$inline = null;
$h = new Headless(
    function (Context $c) use ($state): void {
        $c->column(0, 0, 1)->fill();
        $c->navigationBar('Mail', null, null, $state);
        $c->column(0, 0, 1)->alignSelf(Node::STRETCH)->scroll($state);
        $c->largeTitle('Mail');
        for ($i = 0; $i < 40; $i++) {
            $c->text("mail $i")->padding(12, 16);
        }
        $c->end();
        $c->end();
    },
    390,
    844,
);
$h->frame();
$find = function (Node $n, array &$out) use (&$find): void {
    if (($n->kind === Node::RICH ? $n->plainText() : $n->text) === 'Mail') {
        $out[] = $n;
    }
    foreach ($n->kids as $k) {
        $find($k, $out);
    }
};
$out = [];
$find($h->root, $out);
same(2, count($out), 'two titles: the bar\'s and the large one');
same(
    [0.0, 34.0],
    [$out[0]->opacity, $out[1]->fontSize],
    'at the top the bar\'s title is hidden, the large one 34 points',
);
$state->y = 60;
$h->frame();
$out = [];
$find($h->root, $out);
same(1.0, $out[0]->opacity, 'scrolled past it, the bar\'s title shows');

// A window whose system draws its materials over its view (iOS: Runtime::$overLayer): the tab bar's glass leaves no hole in the view, which shows the page under it for the material to blur; the glass's node and what it holds paint in the view over it, which records where the material goes.
$icon2 = SVG::parse(
    '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24"><rect x="2" y="2" width="20" height="20"/></svg>',
);
$tab = 0;
$h = new Headless(
    function (Context $c) use (&$tab, $icon2): void {
        $c->safeArea = [0.0, 0.0, 34.0, 0.0];
        $c->column(0, 0, 1)->fill();
        $c->text('page')->grow(1);
        $c->tabBar([[$icon2, 'Home'], [$icon2, 'Me']], $tab);
        $c->end();
    },
    390,
    844,
);
$h->rt->overLayer = true;
$h->rt->underLayer = false;
$h->frame();
$h->rt->materialPlaces = [];
$h->rt->overPaints = [];
$list = $h->paint();
same(1, count($h->rt->overPaints), 'the glass\'s node is left to the view over the materials');
same([[], []], [$list->holes, $h->rt->materialPlaces], 'no hole in the view, and no material placed yet');
$ffi = \FFI::cdef();
$over = new \MyPHP\UI\DisplayList(
    $ffi->new('float[' . (65536 * \MyPHP\UI\DisplayList::FLOATS_PER_RECT) . ']'),
    65536,
    $ffi->new('float[' . (4096 * \MyPHP\UI\DisplayList::FLOATS_PER_TRANSFORM) . ']'),
    4096,
);
$over->pathQuad = fn(\MyPHP\UI\Path $p, float $w, ?\Closure $visible = null) => (
    ($b = $p->bounds()) === null ? [] : [[$b[0], $b[1], $b[2] - $b[0], $b[3] - $b[1], 0, 0]]
);
$over->pushClip(0, 0, 390, 844);
$h->rt->paintingOver = true;
foreach ($h->rt->overPaints as $o) {
    \MyPHP\UI\Painter::paint($o['node'], $over, $h->metrics, $h->theme, $h->rt);
}
$h->rt->paintingOver = false;
same(1, count($h->rt->materialPlaces), 'painted over the materials, the node places its glass');
$p = $h->rt->materialPlaces[0];
same(['glass', 28.0], [$p['material'], $p['radius']], 'glass, rounded as the capsule');
same([], $over->holes, 'and the view over them has no hole either');
check($over->n > 0, 'the tabs\' icons and labels paint in the view over the glass');

// A window's root view keeps to the safe area, its background reaching on to the window's edges where the view
// touches it, as SwiftUI's background(_:ignoresSafeAreaEdges:); ignoresSafeArea() takes the view itself there.
require_once __DIR__ . '/../src/UI/Declarative/functions.php';
$phone = function (\Closure $body, float $keyboard = 0.0): Headless {
    $h = new Headless(
        function (Context $c) use ($body, $keyboard): void {
            $c->windowSafeArea = $c->safeArea = [59.0, 0.0, 34.0, 0.0];
            $c->keyboard = $keyboard;
            \MyPHP\UI\Content::render($body, $c);
        },
        393,
        852,
    );
    $h->frame(2);
    return $h;
};
/** The quads of $h's frame filled with $rgb: [x, y, w, h] each. */
$filled = function (Headless $h, int $rgb): array {
    $list = $h->paint();
    $out = [];
    $want = [(($rgb >> 16) & 255) / 255, (($rgb >> 8) & 255) / 255, ($rgb & 255) / 255];
    for ($i = 0; $i < $list->n; $i++) {
        $q = [];
        for ($j = 0; $j < 8; $j++) {
            $q[] = $list->buf[($i * 16) + $j];
        }
        if ((abs($q[4] - $want[0]) + abs($q[5] - $want[1]) + abs($q[6] - $want[2])) < 0.01 && $q[7] > 0) {
            $out[] = array_slice($q, 0, 4);
        }
    }
    return $out;
};
$h = $phone(fn() => VStack()(Text('Page')->accessibilityLabel('page'))
    ->frame(maxWidth: INF, maxHeight: INF)
    ->background(\Color::rgb(0x123456)));
same(
    [[0.0, 0.0, 393.0, 852.0], true],
    [$filled($h, 0x123456)[0] ?? null, $h->rect($h->byLabel('page'))[1] >= 59.0],
    'a page\'s background fills the window, its content in the safe area',
);
$h = $phone(fn() => VStack()(Text('Page'))
    ->frame(maxWidth: INF, maxHeight: INF)
    ->background(\Color::rgb(0x123456), ignoresSafeAreaEdges: \Edge::top));
same([0.0, 0.0, 393.0, 818.0], $filled($h, 0x123456)[0] ?? null, 'on the sides it names only');
$h = $phone(fn() => VStack()(Text('Page'))
    ->frame(maxWidth: INF, maxHeight: INF)
    ->background(\Color::rgb(0x123456), ignoresSafeAreaEdges: null));
same([0.0, 59.0, 393.0, 759.0], $filled($h, 0x123456)[0] ?? null, 'on none: the safe area\'s');
$h = $phone(fn() => Text('Small')->padding(10)->background(\Color::rgb(0x123456)));
same(
    true,
    ($filled($h, 0x123456)[0][1] ?? 0) > 59.0 && ($filled($h, 0x123456)[0][3] ?? 852) < 100.0,
    'a background that does not touch the safe area\'s edge stays its view\'s',
);
$h = $phone(fn() => VStack()(Text('Page'))
    ->frame(maxWidth: INF, maxHeight: INF)
    ->background(\Color::rgb(0x123456)), 300.0);
same([0.0, 0.0, 393.0, 852.0], $filled($h, 0x123456)[0] ?? null, 'under the keyboard too');
$h = $phone(fn() => ZStack()(
    Color(\Color::rgb(0x123456))->ignoresSafeArea()->accessibilityLabel('fill'),
    Text('Over')->accessibilityLabel('over'),
));
same(
    [[0.0, 0.0, 393.0, 852.0], true],
    [$h->rect($h->byLabel('fill')), $h->rect($h->byLabel('over'))[1] >= 59.0],
    'ignoresSafeArea: the view takes the window, the others keep to the safe area',
);
$h = $phone(fn() => ZStack()(
    Color(\Color::rgb(0x123456))->ignoresSafeArea(edges: \Edge::bottom)->accessibilityLabel('fill'),
));
same([0.0, 59.0, 393.0, 793.0], $h->rect($h->byLabel('fill')), 'on the sides it names');
$h = $phone(fn() => ZStack()(
    Color(\Color::rgb(0x123456))->ignoresSafeArea(\SafeAreaRegions::container)->accessibilityLabel('fill'),
), 300.0);
same([0.0, 0.0, 393.0, 552.0], $h->rect($h->byLabel('fill')), 'the container\'s alone stops at the keyboard');

// safeAreaInset(): a bar along the bottom of the view, which ends where the bar begins; the safe area's bottom is the bar's, so a TabView's bar floats over it and the bar's background reaches the window's edge.
$phone = fn(\Closure $view) => new Headless(
    function (Context $c) use ($view): void {
        $c->windowSafeArea = $c->safeArea = [50.0, 0.0, 34.0, 0.0];
        \MyPHP\UI\Content::render($view, $c);
    },
    390,
    844,
);
$middle = fn(Headless $h, string $text): float => ($r = $h->rect($h->byText($text)))[1] + ($r[3] / 2);
$tab = 0;
$tabs = fn() => \TabView(selection: $tab)(
    \Tab('One', systemImage: 'house.fill', value: 0)(\Text('Page')),
    \Tab('Two', systemImage: 'star.fill', value: 1)(\Text('Other')),
);
$h = $phone(fn() => $tabs()->safeAreaInset(\Edge::bottom, content: fn() => \Text('Bar')
    ->frame(maxWidth: INF, height: 44)
    ->background(\Color::blue)));
$h->rt->touch = true;
$h->frame();
same(844.0 - 34.0 - 22.0, $middle($h, 'Bar'), 'the bar across the bottom, 44 high over the home indicator');
$label = $h->rect($h->byText('Two'));
check(
    ($label[1] + $label[3]) <= (844.0 - 34.0 - 44.0 - 8.0) && $label[1] > (844.0 - 34.0 - 44.0 - 8.0 - 56.0),
    'the tab bar floats 8 over the bar, not over the home indicator',
);
$h = $phone($tabs);
$h->rt->touch = true;
$h->frame();
$label = $h->rect($h->byText('Two'));
check($label[1] > (844.0 - 34.0 - 56.0), 'without it, over the home indicator');
$h = $phone(fn() => \VStack()(\Spacer(), \Text('Bottom'))
    ->frame(maxWidth: INF, maxHeight: INF)
    ->safeAreaInset(\Edge::top, content: fn() => \Text('Above')->frame(maxWidth: INF, height: 30))
    ->safeAreaInset(\Edge::bottom, content: fn() => \Text('Bar')->frame(maxWidth: INF, height: 44)));
$h->frame();
same(50.0 + 15.0, $middle($h, 'Above'), 'one along the top, under the status bar');
same(844.0 - 34.0 - 22.0, $middle($h, 'Bar'), 'a view inside the safe area: the bar over the home indicator, once');
$r = $h->rect($h->byText('Bottom'));
same(844.0 - 34.0 - 44.0, $r[1] + $r[3], 'the view ends where the bar begins');

$h = $phone(fn() => \Text('Content')->frame(maxWidth: INF, maxHeight: INF)
    ->safeAreaInset(\Edge::top, content: fn() => \Text('Near top')->frame(height: 20))
    ->safeAreaInset(\Edge::bottom, content: fn() => \Text('Near bottom')->frame(height: 24))
    ->safeAreaInset(\Edge::top, content: fn() => \Text('Far top')->frame(height: 30))
    ->safeAreaInset(\Edge::bottom, content: fn() => \Text('Far bottom')->frame(height: 40)));
$h->frame();
same(50.0 + 15.0, $middle($h, 'Far top'), 'outer top inset owns the status area');
same(50.0 + 30.0 + 10.0, $middle($h, 'Near top'), 'first top inset stays closest to content');
same(844.0 - 34.0 - 20.0, $middle($h, 'Far bottom'), 'outer bottom inset owns the home indicator');
same(844.0 - 34.0 - 40.0 - 12.0, $middle($h, 'Near bottom'), 'first bottom inset stays closest to content');

// A tap on a field in a sheet takes the focus and does not close it; a tap outside does.
$sheetApp = new class {
    public bool $open = true;
    public string $text = '';
};
$h = new Headless(fn(Context $c) => \MyPHP\UI\Content::render(fn() => \Text('Page')
    ->sheet(isPresented: $sheetApp->open, content: fn() => \VStack(spacing: 8)(
        \TextField('Name', text: $sheetApp->text, prompt: 'Your name'),
        \Text('In the sheet'),
    )
        ->padding(16)
        ->presentationDetents([\PresentationDetent::large()])), $c), 393, 852);
$h->rt->touch = true;
$h->theme = \MyPHP\UI\Theme::phone(false);
$h->frame(2);
usleep(700_000);
$h->frame(6);
$field = $h->byLabel('Name') ?? $h->byText('Your name');
check($field !== null, 'the sheet shows its field');
if ($field !== null) {
    $h->clickOn($field);
    $h->frame(3);
    same(true, $sheetApp->open, 'a tap on a field in a sheet does not close it');
}
$sheetApp->open = true;
$h = new Headless(fn(Context $c) => \MyPHP\UI\Content::render(fn() => \Text('Page')
    ->sheet(isPresented: $sheetApp->open, content: fn() => \VStack(spacing: 8)(
        \TextField('Name', text: $sheetApp->text, prompt: 'Your name'),
        \Text('In the sheet'),
    )
        ->padding(16)
        ->presentationDetents([\PresentationDetent::large()])), $c), 393, 852);
$h->rt->touch = true;
$h->theme = \MyPHP\UI\Theme::phone(false);
$h->frame(2);
usleep(700_000);
$h->frame(6);
$h->click(196, 3);
$h->frame(2);
usleep(700_000);
$h->frame(6); // above the panel
same(false, $sheetApp->open, 'a tap outside the sheet closes it');

// A Menu with an icon in a toolbar is the icon alone, no title or chevron, its menu a Picker's choices under a header, the one chosen checked.
$menuApp = new class {
    public string $sort = 'latency';
};
$h = new Headless(fn(Context $c) => \MyPHP\UI\Content::render(fn() => \NavigationStack()(
    \ListView()(\Section()(\Text('Row')))
        ->navigationTitle('Proxies')
        ->toolbar(\Menu('Sort', systemImage: 'arrow.up.arrow.down')(\Section('Sort By')(\Picker(
            'Sort By',
            selection: $menuApp->sort,
        )(\Text('Default')->tag('default'), \Text('Latency')->tag('latency'))))),
), $c), 393, 852);
$h->rt->touch = true;
$h->theme = \MyPHP\UI\Theme::phone(true);
$h->frame(2);
usleep(500_000);
$h->frame(6);
$btn = $h->byLabel('Sort');
check($btn !== null && $h->byText('Sort') === null, 'a toolbar menu with an icon shows no title');
if ($btn !== null) {
    same(true, $h->rect($btn)[2] < 60, 'and is no wider than an icon button');
    $h->clickOn($btn);
    $h->frame(3);
    same(['# Sort By', 'Default', 'Latency'], $h->menuLabels(), 'its menu: the header and the choices');
}

// Sections of a menu are groups: a line between them, each its header.
$h = new Headless(fn(Context $c) => \MyPHP\UI\Content::render(fn() => \NavigationStack()(
    \ListView()(\Section()(\Text('Row')))
        ->navigationTitle('Messages')
        ->toolbar(\Menu('Filter', systemImage: 'line.3.horizontal.decrease')(
            \Section()(\Button('Messages'), \Button('Junk')),
            \Section('Filter By')(\Button('Unread'), \Button('Travel')),
            \Button('Manage Filters'),
        )),
), $c), 393, 852);
$h->rt->touch = true;
$h->theme = \MyPHP\UI\Theme::phone(true);
$h->frame(2);
usleep(500_000);
$h->frame(6);
$h->clickOn($h->byLabel('Filter'));
$h->frame(3);
same(
    ['Messages', 'Junk', '-', '# Filter By', 'Unread', 'Travel', '-', 'Manage Filters'],
    $h->menuLabels(),
    'a menu of groups: lines between, a header over a group',
);

// The phone windows take what the press began on (Runtime::dragAxesAt) at the first touch, so a move before the frame that takes the down still goes to the node dragged along one axis (the edge of the interactive pop gesture, a swiped row) and does not turn into a scroll. A window's touches need the system's events, so the two files are checked for the wiring.
foreach (['iOS', 'Android'] as $platform) {
    $window = (string) file_get_contents(dirname(__DIR__) . "/src/Platform/$platform/Window.php");
    check(
        str_contains(
            (string) preg_replace('/\s+/', ' ', $window),
            '$this->touchDragAxes = $this->touchInField ? 0 : $rt?->dragAxesAt($ptX, $ptY) ?? 0;',
        ),
        "$platform Window asks dragAxesAt at the first touch",
    );
    check(
        str_contains($window, '$rt->isDraggingControl() || $this->touchDragAxes !== 0'),
        "$platform Window lets a move go to a node dragged along an axis",
    );
    check(
        str_contains($window, '$rt->pressDragAxes() ?: $this->touchDragAxes'),
        "$platform Window takes the axes from the press, or from the first touch",
    );
}

// Scrolling a page when the finger lands on an unfocused TextField must not focus it or pop the soft keyboard;
// only a clean tap (down + up without cancelTouchPress) focuses the field.
$fieldVal = '';
$h = new Headless(
    \MyPHP\UI\Content::view(function () use (&$fieldVal) {
        return \Form()(
            \Section(header: 'Profile')(
                \TextField('Username', text: $fieldVal, prompt: 'Enter username'),
            ),
        );
    })->view,
    390,
    844,
);
$h->rt->touch = true;
$h->rt->touchMode = true;
$h->frame(2);
$field = $h->byLabel('Username');
check($field !== null, 'touch scroll test finds TextField');
$fx = $field->x + ($field->w / 2);
$fy = $field->y + ($field->h / 2);
// Simulate finger landing on field and starting a scroll (cancelTouchPress)
$h->input->mouse($fx, $fy);
$h->input->push(['down', $fx, $fy, 0, 1]);
$h->frame();
same(null, $h->rt->focus, 'finger down on unfocused TextField does not focus before release');
same(null, $h->input->focus, 'finger down on unfocused TextField does not pop soft keyboard');
$h->rt->cancelTouchPress();
$h->input->push(['scroll', $fx, $fy, 0.0, -40.0, true, false]);
$h->frame();
same(null, $h->rt->focus, 'scrolling after landing on TextField keeps focus null');
same(null, $h->input->focus, 'scrolling after landing on TextField keeps keyboard closed');
// Same-frame fast swipe (down + cancelTouchPress + scroll queued before frame) also keeps focus null
$h->input->mouse($fx, $fy);
$h->input->push(['down', $fx, $fy, 0, 1]);
$h->rt->cancelTouchPress();
$h->input->push(['scroll', $fx, $fy, 0.0, -40.0, true, false]);
$h->frame();
same(null, $h->rt->focus, 'same-frame fast swipe over TextField keeps focus null');
same(null, $h->input->focus, 'same-frame fast swipe over TextField keeps keyboard closed');
// Clean tap (down + up) focuses the field
$h->clickOn($field);
$h->frame();
check($h->rt->focus !== null && $h->input->focus !== null, 'clean tap on TextField focuses it and opens keyboard');
