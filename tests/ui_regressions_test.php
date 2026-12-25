<?php

declare(strict_types=1);

namespace MyPHP\Tests;

use MyPHP\UI\{Content, Context, Node, Role, Router, TextBuffer, Theme};

// Inspect the submitted glyphs, not just TextStyle: fast text does not go through rich layout.
$h = new Headless(fn() => VStack()(
    Text('A')->foregroundStyle(\Color::black->opacity(0.3))->lineLimit(1),
    Text('B')->font(\Font::system(17))->foregroundStyle(\Color::black->opacity(0.3))->opacity(0.5),
    Text('C'),
));
$h->frame();
$list = $h->paint();
$alphas = [];
for ($i = 0; $i < $list->n * 16; $i += 16) {
    if ($list->buf[$i + 9] === 1.0) {
        $alphas[] = round($list->buf[$i + 7], 3);
    }
}
same([0.3, 0.15, 1.0], $alphas, 'fast glyphs compose foreground and view alpha exactly once');

$nodes = static function (Headless $h, \Closure $match): array {
    $queue = [$h->root];
    $out = [];
    while ($n = array_shift($queue)) {
        if ($match($n)) {
            $out[] = $n;
        }
        array_push($queue, ...$n->kids);
    }
    return $out;
};
$s = (object) ['text' => "one\ntwo", 'doc' => new TextBuffer('body')];
$h = new Headless(fn() => VStack()(
    TextField('Notes', $s->text, axis: \Axis::vertical)->lineLimit(3)->textFieldStyle(\TextFieldStyle::plain),
    TextEditor($s->text)->textFieldStyle(\TextFieldStyle::plain),
    TextEditor(buffer: $s->doc)->textFieldStyle(\TextFieldStyle::plain),
    TextField('Box', $s->text, axis: \Axis::vertical),
));
$h->frame();
$areas = $nodes($h, fn(Node $n) => $n->kind === Node::TEXTAREA);
same(4, count($areas), 'all fields are multiline');
foreach (array_slice($areas, 0, 3) as $i => $n) {
    check($n->bare && !$n->bordered && $n->color === null && array_sum($n->areaInsets()) == 0, "plain area $i has no chrome");
}
same(32.0, $areas[0]->h, 'two lines with no inset');
check($areas[3]->bordered && $areas[3]->color !== null, 'default vertical field still has chrome');
$h->clickOn($areas[0]);
$h->type('!');
check(str_contains($s->text, '!'), 'plain vertical control edits its binding');

$s = (object) ['weight' => \Weight::medium];
$h = new Headless(fn() => VStack()(
    Markdown('Body **strong**')->font(\Font::system(18, $s->weight)),
    Markdown('Stream', streaming: true)->fontWeight(\Weight::bold),
));
foreach ([\Weight::medium, \Weight::light] as $weight) {
    $s->weight = $weight;
    $h->frame();
    $paras = $nodes($h, fn(Node $n) => $n->kind === Node::RICH);
    same($weight->value, $paras[0]->textStyle()->weight, 'Markdown paragraph inherits current weight');
    same(18.0, $paras[0]->spans[0]->size, 'font size reaches cached Markdown spans');
    same(600, $paras[0]->spans[1]->weight, 'Markdown strong keeps its theme weight');
    same(700, $paras[1]->textStyle()->weight, 'stream inherits fontWeight');
}

foreach ([Router::NONE, Router::AUTO] as $mode) {
    $path = new Router();
    $path->transition = $mode;
    $s = (object) ['counts' => ['+root' => 0, '-root' => 0, '+next' => 0, '-next' => 0]];
    $page = static fn(string $name) => Text($name)->navigationTitle($name)
        ->onAppear(static fn() => $s->counts['+' . $name]++)
        ->onDisappear(static fn() => $s->counts['-' . $name]++);
    $h = poseTester(fn() => NavigationStack($path)($page('root'))->navigationDestination('/next', fn() => $page('next')), $now, 390, 844);
    $h->rt->touch = true;
    $h->frame();
    same([1, 0, 0, 0], array_values($s->counts), 'installing a navigation title does not remount the page');
    foreach (['append', 'removeLast', 'forward'] as $step) {
        match ($step) {
            'append' => $path->append('/next'),
            'removeLast' => $path->removeLast(),
            'forward' => $path->forward(),
        };
        $h->frame();
        $now += 1_000_000_000;
        $h->frame(3);
        $want = match ($step) {
            'append' => [1, 1, 1, 0],
            'removeLast' => [2, 1, 1, 1],
            'forward' => [2, 2, 2, 1],
        };
        same($want, array_values($s->counts), "appearance once on $step (transition $mode)");
    }
    $h->hover(10, 300);
    $h->press(10, 300);
    foreach ([20, 40, 60] as $x) {
        $now += 10_000_000;
        $h->drag($x, 300);
    }
    check($nodes($h, fn(Node $n) => $n->text === 'root') !== [], 'pop preview paints the history page');
    $now += 300_000_000;
    $h->release(60, 300);
    $now += 2_000_000_000;
    $h->frame();
    same([2, 2, 2, 1], array_values($s->counts), 'cancelled swipe never reappears or dismisses either page');
}

foreach (['sheet', 'fullScreenCover'] as $kind) {
    foreach ([[390, 844], [1024, 1366]] as [$w, $height]) {
        $s = (object) ['open' => true];
        $h = new Headless(static function (Context $c) use ($kind, $s): void {
            $c->windowSafeArea = $c->safeArea = [48.0, 0.0, 34.0, 0.0];
            Content::render(fn() => Text('Host')->$kind($s->open, fn() => VStack()(Text('Page'))
                ->frame(maxWidth: INF, maxHeight: INF)
                ->background(\Color::rgb(0x1256ab))
                ->presentationDetents([\PresentationDetent::large()])
                ->presentationDragIndicator(\Visibility::visible)), $c);
        }, $w, $height);
        $h->rt->touch = true;
        $h->theme = Theme::phone(false);
        $h->rt->clock = static function () use (&$now): int { return $now; };
        $h->frame();
        $now += 2_000_000_000;
        $h->frame(3);
        $handles = $nodes($h, fn(Node $n) => $n->fw === 36.0 && $n->fh === 5.0);
        same($kind === 'sheet' ? 1 : 0, count($handles), 'a cover never gets a sheet handle');
        $panel = $nodes($h, fn(Node $n) => $n->role === Role::DIALOG)[0];
        $fill = $nodes($h, fn(Node $n) => $n->color === 0x1256ab)[0];
        same($h->rect($panel), $h->rect($fill), "$kind content reaches every panel edge at $w");
        if ($kind === 'fullScreenCover') {
            same([0.0, 0.0, (float) $w, (float) $height], $h->rect($panel), "cover fills the window at $w");
        } elseif ($w === 1024) {
            same(700.0, $panel->w, 'tablet sheet remains a page sheet');
        }
    }
}
