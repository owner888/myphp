<?php

declare(strict_types=1);

namespace MyPHP\Tests;

use MyPHP\UI\{ListState, ScrollState};

foreach ([false, true] as $lazy) {
    $kind = $lazy ? 'lazy' : 'ordinary';
    $count = 2;
    $follow = true;
    $position = new \ScrollPosition();
    $view = static function () use (&$count, &$follow, $position, $lazy) {
        $stack = $lazy ? LazyVStack(spacing: 0) : VStack(spacing: 0);
        $rows = Each(range(1, $count))(static fn(int $i) => Text("row $i")->frame(height: 30));
        $scroll = ScrollView()($stack($rows))->scrollPosition($position)->accessibilityLabel('rows');
        return $follow ? $scroll->defaultScrollAnchor(\UnitPoint::bottom) : $scroll;
    };
    $h = new Headless($view, 200, 150);
    $end = static function (string $why) use ($h, &$count, $kind): void {
        $h->frame(1);
        $row = $h->byText("row $count");
        $r = $row === null ? null : $h->rect($row);
        check($r !== null && abs($r[1] + $r[3] / 2 - 135) < 0.01, "$kind $why: last row at bottom " . json_encode($r));
    };
    $end('short content');
    $s = $h->byLabel('rows')->scroll;
    check($lazy ? $s instanceof ListState : $s instanceof ScrollState, "$kind scroll backend");
    $count = 20;
    $end('follows growth');
    $h->input->push(['scroll', 100, 60, 0, 60, true, false]);
    $h->frame(1);
    $reading = $s->extent()[0];
    $count = 25;
    $h->frame(1);
    same($reading, $s->extent()[0], "$kind does not pull a reader back down");
    $position->scrollTo(edge: \Edge::bottom);
    $end('explicit bottom');
    $position->scrollTo(edge: \Edge::top);
    $h->frame(1);
    same(0.0, $s->extent()[0], "$kind explicit top wins over follow");
    $follow = false;
    $count = 60;
    $position->scrollTo(edge: \Edge::bottom);
    $end('one-shot targets new height in one frame');
    $count = 61;
    $h->frame(1);
    check($s->extent()[0] < $s->extent()[1], "$kind explicit bottom is not persistent");
}

$pos = new \ScrollPosition();
$pos->scrollTo(edge: \Edge::bottom);
$h = new Headless(fn() => ScrollView()(Text(str_repeat('text ', 100)))->scrollPosition($pos)->accessibilityLabel('wrap'), 140, 120);
$h->frame(1);
$s = $h->byLabel('wrap')->scroll;
check($s->maxY > 0 && $s->y === $s->maxY, 'bottom resolved again after wrapping on the very first frame');
