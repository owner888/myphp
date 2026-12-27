<?php

// Paged tabs follow a finger before selection changes. Sample the presented
// rectangles, not just the final selection or the layout before transforms.
declare(strict_types=1);

namespace MyPHP\Tests;

use MyPHP\UI\Node;

(static function (): void {
    $page = 'a';
    $style = \TabViewStyle::page;
    $t = poseTester(static function () use (&$page, &$style) {
        return TabView($page)(
            Tab('A', value: 'a')(Text('AAA')),
            Tab('B', value: 'b')(Text('BBB')),
            Tab('C', value: 'c')(Text('CCC')),
        )->tabViewStyle($style);
    }, $now, 320, 200);
    $t->rt->touch = true;
    $t->frame();
    $x = static function (string $title) use ($t): ?float {
        $n = $t->byText($title);
        return $n?->world->point($n->x, $n->y)[0];
    };
    $at = $x('AAA');
    same(null, $x('BBB'), 'only the selected page at rest');
    same(Node::HORIZONTAL, $t->rt->dragAxesAt(210, 80), 'vertical drags remain available to scroll views');
    $t->press(260, 80);
    $now += 200_000_000;
    $t->drag(180, 82);
    same('a', $page, 'selection unchanged during drag');
    same($at - 80, $x('AAA'), 'outgoing page follows the finger');
    same($at + 240, $x('BBB'), 'incoming page touches the outgoing page');
    same(null, $x('CCC'), 'no third page');
    $id = $t->byText('BBB')?->id;
    $now += 200_000_000;
    $t->drag(60, 80);
    same($at + 120, $x('BBB'), 'drag is absolute, not accumulated across passes');
    $now += 80_000_000;
    $t->release(60, 80);
    same($at + 120, $x('BBB'), 'lift does not jump');
    $now += 100_000_000;
    $t->frame(1);
    check($x('BBB') > $at && $x('BBB') < $at + 120, 'settles over subsequent frames');
    check($t->rt->needsFrame, 'schedules the next frame while gliding');
    $now += 1_000_000_000;
    $t->frame();
    same('b', $page, 'past halfway selects the next tab value');
    same($id, $t->byText('BBB')?->id, 'incoming page keeps its identity');
    same($at, $x('BBB'), 'settles exactly at the origin');
    same(null, $x('AAA'), 'old page retired after the glide');
    check(!$t->rt->needsFrame, 'idle after landing');

    $t->press(180, 80);
    $now += 250_000_000;
    $t->drag(250, 80);
    $now += 80_000_000;
    $t->release(250, 80);
    $now += 100_000_000;
    $t->frame();
    check($x('BBB') > $at && $x('BBB') < $at + 70, 'short slow drag springs back');
    $now += 1_000_000_000;
    $t->frame();
    same('b', $page, 'snap back keeps selection');

    $t->press(180, 80);
    $now += 30_000_000;
    $t->drag(212, 80);
    $now += 10_000_000;
    $t->release(212, 80);
    $now += 1_000_000_000;
    $t->frame();
    same('a', $page, 'short fast flick uses release velocity');

    $t->press(100, 80);
    $now += 80_000_000;
    $t->drag(175, 80);
    check($x('AAA') > $at && $x('AAA') < $at + 75, 'first page resists overscroll');
    $t->release(175, 80);
    $now += 1_000_000_000;
    $t->frame();
    same('a', $page, 'no wrap at the start');
    same($at, $x('AAA'), 'edge springs back');

    $t->press(280, 80);
    $t->drag(40, 80);
    $t->rt->cancelTouchPress();
    $t->frame();
    $now += 1_000_000_000;
    $t->frame();
    same('a', $page, 'cancel does not commit a turn');
    same($at, $x('AAA'), 'cancel settles to the original page');
    $style = \TabViewStyle::pageNever;
    $t->rt->reduceMotion = true;
    $t->frame();
    $t->input->push(['down', 280, 80, 0, 1, 0, $now]);
    $t->input->push(['drag', 245, 80, $now + 20_000_000]);
    $t->input->push(['up', 280, 80, 0, 1, 0, $now + 30_000_000]);
    $now += 40_000_000;
    $t->frame(1);
    same('b', $page, 'one batch with touch up at press origin still flicks one page');
    same(null, $x('AAA'), 'reduce motion lands immediately');
    same($at, $x('BBB'), 'no residual offset with dots hidden');
})();

(static function (): void {
    $state = (object) ['picked' => 0, 'taps' => 0, 'disabled' => false, 'rtl' => false];
    $t = poseTester(static fn() => TabView($state->picked)(
        Tab('First', value: 0)(ScrollView()(
            Button('Press', static function () use ($state): void { $state->taps++; }),
            Text('Long')->frame(height: 720),
        )),
        Tab('Second', value: 1)(Text('Next')),
        Tab('Third', value: 2)(Text('Last')),
    )->tabViewStyle(\TabViewStyle::page(\PageIndexDisplayMode::always))
        ->disabled($state->disabled)
        ->environment(layoutDirection: $state->rtl ? \LayoutDirection::rightToLeft : \LayoutDirection::leftToRight),
        $now, 320, 240);
    $t->rt->touch = true;
    $t->frame();
    [$x, $y] = $t->middle($t->byText('Press'));
    $t->click($x, $y);
    same(1, $state->taps, 'ordinary button taps inside the page');
    $t->press($x, $y);
    $now += 200_000_000;
    $t->drag($x - 200, $y);
    check($t->byText('Next') !== null, 'drag on a button reaches its enclosing page');
    $t->release($x - 200, $y);
    same(1, $state->taps, 'swipe does not activate the button');
    $now += 100_000_000;
    $t->frame();
    $state->picked = 2;
    $t->frame();
    check($t->byText('Last') !== null && $t->byText('Next') === null, 'external selection supersedes a glide');
    $state->picked = 0;
    $t->frame();
    $ty = $t->byText('Long')->y;
    $t->input->push(['scroll', 150, 80, 0, -80, true, false]);
    $t->frame();
    check($t->byText('Long')->y < $ty, 'scrolling the vertical content is unaffected');
    $state->disabled = true;
    $t->frame();
    same(0, $t->rt->dragAxesAt(160, 80), 'disabled pager takes no drags');
    $state->disabled = false;
    $state->rtl = true;
    $t->frame();
    $t->press(35, 100);
    $now += 200_000_000;
    $t->drag(245, 100);
    $next = $t->byText('Next');
    check($next !== null && $next->world->x == -110, 'in RTL the next page enters from the left');
    $t->release(245, 100);
    $now += 1_000_000_000;
    $t->frame();
    same(1, $state->picked, 'rightward swipe advances an RTL pager');
})();

(static function (): void {
    $page = 0;
    $image = \MyPHP\UI\Image::fromPixels(3, 2, str_repeat("\xff", 24));
    $t = poseTester(static function () use (&$page, $image) {
        return TabView($page)(
            Tab('A', value: 0)(ZoomableView()(Image($image)->resizable()->scaledToFit()->accessibilityLabel('Photo'))),
            Tab('B', value: 1)(Text('Next')),
        )->tabViewStyle(\TabViewStyle::page);
    }, $now, 300, 240);
    $t->rt->touch = true;
    $t->frame();
    same(Node::HORIZONTAL, $t->rt->dragAxesAt(150, 100), 'an unzoomed photo allows paging');
    $t->click(120, 60);
    $t->click(120, 60, clicks: 2);
    same(0, $t->rt->dragAxesAt(240, 100), 'zoomed page owns both axes');
    $t->press(240, 100);
    $start = $t->byLabel('Photo')->world->x;
    $t->drag(60, 100);
    same($start - 180, $t->byLabel('Photo')->world->x, 'pan follows horizontal translation');
    check($t->byText('Next') === null, 'zoomed photo pans instead of paging');
    $t->release(60, 100);
    $t->click(150, 100);
    $t->click(150, 100, clicks: 2);
    $t->press(240, 100);
    $t->drag(60, 100);
    check($t->byText('Next') !== null, 'zooming back out hands the drag back to the pager');
})();

(static function (): void {
    $s = (object) ['value' => 1];
    $t = poseTester(static fn() => VStack()(Computed(static fn() => TabView($s->value)(
        Tab('1', value: 0)(Text('First')),
        Tab('2', value: 1)(Text('Second')),
        Tab('3', value: 2)(Text('Third')),
    )->tabViewStyle(\TabViewStyle::page(\PageIndexDisplayMode::never)))), $now, 300, 200);
    $t->frame(4);
    $t->press(240, 100);
    $now += 200_000_000;
    $t->drag(70, 100);
    check($t->byText('Third') !== null, 'retained dotless pager exposes its neighbor during drag');
    $now += 30_000_000;
    $t->drag(135, 100);
    $now += 5_000_000;
    $t->release(135, 100);
    $now += 1_000_000_000;
    $t->frame();
    same(1, $s->value, 'reversing the flick returns to the starting page, not a page never shown');
    $t->press(230, 100);
    $now += 40_000_000;
    $t->drag(130, 100);
    $t->release(130, 100);
    $now += 100_000_000;
    $t->frame();
    $next = $t->byText('Third');
    check($next !== null && $next->world->x > 0 && $next->world->x < 200, 'retained pager still animates');
    $now += 1_000_000_000;
    $t->frame();
    same(2, $s->value, 'retained page commits its flick');
    same(null, $t->byText('Second'), 'retained pager stops after landing');
    $t->press(20, 80);
    $t->drag(320, 80);
    $t->drag(360, 80);
    $t->drag(380, 80);
    $t->release(380, 80);
    $now += 1_000_000_000;
    $t->frame();
    same(1, $s->value, 'release outside a retained pager finishes the turn');
})();

(static function (): void {
    $s = (object) ['value' => 0];
    $t = poseTester(static fn() => TabView($s->value)(
        Tab('A', value: 0)(Text('One')),
        Tab('B', value: 1)(Text('Two')),
    )->tabViewStyle(\TabViewStyle::page), $now, 300, 200);
    $t->frame();
    $t->click(158, 188);
    same(1, $s->value, 'page indicator stays tappable');
    $t->press(100, 60);
    $now += 80_000_000;
    $t->drag(110, 175);
    same(null, $t->byText('One'), 'predominantly vertical movement does not expose another page');
    $t->release(110, 175);
    $t->press(250, 80);
    $t->drag(120, 80);
    check($t->byText('Two')->world->x > -130 && $t->byText('Two')->world->x < 0, 'last page resists overscroll');
    $t->release(120, 80);
    $now += 1_000_000_000;
    $t->frame();
    same(1, $s->value, 'last page stays selected');
})();
