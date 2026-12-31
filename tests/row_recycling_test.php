<?php

declare(strict_types=1);

namespace MyPHP\Tests;

use MyPHP\UI\{Context, FrameCounters, Image, Node, Runtime, Theme};
use MyPHP\UI\Declarative\{Env, RowTemplate, View};

$c = new Context(new Metrics());
$env = Env::root($c);
$type = static fn(View $row): ?array => RowTemplate::of($row, $c, $env)?->shape;
$label = static fn(string $s) => Text(verbatim: $s);
$base = $type(HStack()($label('a'), $label('b')));
check($base !== null && $base === $type(HStack()($label('c'), $label('d'))), 'new text can use the same layout');
check($base !== $type(VStack()($label('a'), $label('b'))), 'different axis');
check($base !== $type(HStack()($label('a')->padding(1), $label('b'))), 'different padding');
check($type(HStack()(VStack()($label('a'), null), $label('b')))
    !== $type(HStack()(VStack()($label('a'), $label('b')), null)), 'same preorder, different parent');
foreach ([
    $label('keyed')->id('key'),
    $label('tip')->help('description'),
    $label('badge')->overlay($label('overlay')),
    $label('animated')->animation(null, value: 1),
    $label('pressed')->onTapGesture(static fn() => null),
    Text('localized'),
    Button('control', action: static fn() => null),
    VStack()(static fn() => Text('binding')),
] as $i => $view) {
    check($type(HStack()($view)) === null, "unsupported child $i renders normally");
}
$env->theme->accent ^= 1;
check($base !== $type(HStack()($label('a'), $label('b'))), 'changing a theme in place invalidates the template');

// A plain button owns the action, not the detached tree. Change its
// picture, label length, script and color on the same layout.
$images = [
    Image::fromPixels(8, 8, str_repeat("\xff", 256)),
    Image::fromPixels(12, 8, str_repeat("\x33\x55\x77\xff", 96)),
];
$label = static fn(int $i): string => ($i % 3 === 0 ? 'مرحبا ' : ($i % 3 === 1 ? '标签 ' : 'Item ')) . $i;
$scene = static function (object $state, bool $keyed = false) use ($images, $label): Headless {
    $body = static function () use ($state, $keyed, $images, $label) {
        $rows = [];
        foreach (range(0, 89) as $i) {
            $title = Text(verbatim: $label($i))->lineLimit(1)
                ->foregroundStyle(\Color::rgb(0x102030 + $i))->padding(2);
            if ($keyed) {
                $title->id("label-$i");
            }
            $rows[] = Button(action: static fn() => $state->picked = $i, label: HStack(spacing: 4)(
                Image($images[$i % 2])->resizable()->frame(width: 24, height: 24),
                $title,
                Text(verbatim: str_repeat('x', 1 + ($i % 12)))->fontWeight(\Weight::medium),
            )->frame(width: 220, height: 50)->background(\Color::white))
                ->buttonStyle(\ButtonStyle::plain);
        }
        return ScrollView()(LazyVStack(spacing: 0)(...$rows));
    };
    $h = new Headless(static fn() => VStack()($body), 240, 200);
    $h->theme = Theme::phone(false);
    $h->rt->touch = $h->rt->touchMode = $h->paints = true;
    $h->rt->cancelTouchPress();
    $h->frame(4);
    return $h;
};
$previous = getenv('MYPHP_PLATFORM');
$spare = new \ReflectionProperty(Runtime::class, 'spareRows');
$scroll = static function (Headless $h, float $dy): FrameCounters {
    $work = $h->rt->frameCounters = new FrameCounters();
    $h->input->push(['scroll', 110, 90, 0, -$dy, true, false]);
    $h->frame(1);
    return $work;
};
try {
    putenv('MYPHP_PLATFORM=android');
    $actual = $scene($state = (object) ['picked' => -1]);
    $control = $scene((object) ['picked' => -1]);
    $count = 0;
    $seen = new \WeakMap();
    $rebound = [];
    foreach ([...array_fill(0, 28, 47.5), ...array_fill(0, 12, -51.25)] as $step => $delta) {
        $spare->setValue($control->rt, []);
        $base = $scroll($control, $delta);
        $work = $scroll($actual, $delta);
        $count += $work->nodesRebound;
        check(count($spare->getValue($actual->rt)) <= 2, "step $step: bounded pool");
        same($base->nodesBuilt, $work->nodesBuilt + $work->nodesRebound, "step $step: account for every node");
        foreach (['rects', 'parents', 'visible', 'order', 'clickable', 'focusables', 'given'] as $field) {
            $prop = new \ReflectionProperty(Runtime::class, $field);
            check($prop->getValue($control->rt) == $prop->getValue($actual->rt), "step $step: $field matches a rebuild");
        }
        $a = $control->painted();
        $b = $actual->painted();
        check($a->copyOut(0, $a->n) === $b->copyOut(0, $b->n), "step $step: identical drawing");
        $nodes = [$actual->root];
        while (($node = array_pop($nodes)) !== null) {
            if ($node->kind === Node::IMAGE) {
                check($node->image === $control->find($node->id)?->image, "step $step: current picture");
            }
            if ($node->kind === Node::TEXT && $node->text !== null) {
                if (isset($seen[$node]) && $seen[$node] !== $node->id) {
                    $rebound[$node->id] = $node->text;
                }
                $seen[$node] = $node->id;
            }
            array_push($nodes, ...$node->kids);
        }
    }
    check($count > 0 && $rebound !== [], 'same objects really serve different item identities');
    $clicked = null;
    foreach ($rebound as $id => $text) {
        $n = $actual->find($id);
        if ($n !== null && $n->text === $text && $n->y >= 10 && $n->y + $n->h <= 190) {
            $clicked = (int) substr($text, strrpos($text, ' ') + 1);
            $actual->clickOn($n);
            break;
        }
    }
    check($clicked !== null && $state->picked === $clicked, 'a tap runs the new item action');
    check($spare->getValue($actual->rt) === [], 'non-scroll input releases the spare');
    foreach (['android', 'ios'] as $platform) {
        putenv("MYPHP_PLATFORM=$platform");
        $h = $scene((object) ['picked' => -1], $platform === 'android');
        $count = 0;
        for ($i = 0; $i < 24; $i++) {
            $count += $scroll($h, 50)->nodesRebound;
        }
        same(0, $count, "$platform: no recycling for keyed children or other platforms");
    }
} finally {
    putenv($previous === false ? 'MYPHP_PLATFORM' : "MYPHP_PLATFORM=$previous");
}