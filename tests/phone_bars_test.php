<?php

declare(strict_types=1);

namespace MyPHP\Tests;

use MyPHP\UI\{Content, Context, Image, Node, SVG, Theme};

$app = (object) ['tab' => 1, 'taps' => 0];
$bitmap = Image::fromPixels(2, 2, str_repeat("\xff\x11\x22\xff", 4));
$action = static function () use ($app): void {
    $app->taps++;
};
$render = static fn(Context $c) => Content::render(static fn() => TabView($app->tab)(
    Tab('Left', value: 1)(NavigationStack()(
        ScrollView()(Text('Page'))->navigationTitle('Left page'),
    )->toolbarBackground(LinearGradient(colors: [\Color::red, \Color::blue]))),
    TabAction('Camera', $action, image: $bitmap),
    Tab('Right', value: 2)(Text('Next')),
), $c);
$h = new Headless($render, 393, 852);
$h->rt->touch = true;
$h->theme = Theme::phone(false);
$h->frame(3);
$button = $h->byLabel('Camera');
$queue = [$h->root];
$gradients = [];
$original = false;
while ($queue !== []) {
    $node = array_pop($queue);
    if ($node->gradient !== null) {
        $gradients[] = $h->rect($node);
    }
    $original = $original || $node->image === $bitmap;
    array_push($queue, ...$node->kids);
}
check($original, 'the original, untinted bitmap is used in the bar');
check(array_any($gradients, static fn($r) => $r[1] === 0.0 && $r[3] > 700), 'one continuous stack background behind the bar and page');
check($button->color === null && $button->kids[0]->image === $bitmap, 'no accent disk behind a raised action');
$r = $h->rect($button);
check(abs($r[0] + $r[2] / 2 - 196.5) <= 1, 'middle action centered');
$h->clickOn($button);
$h->frame(2);
same([1, 1], [$app->tab, $app->taps], 'one action, no page change');
$h->clickOn($h->byLabel('Right'));
$h->frame(2);
same(2, $app->tab, 'destination after action still selects');
$h = new Headless($render, 800, 1024);
$h->rt->touch = true;
$h->theme = Theme::phone(false);
$h->frame(3);
$h->clickOn($h->byLabel('Camera'));
$h->frame(2);
same([2, 2], [$app->tab, $app->taps], 'tablet top action is not a selection');
$h = new Headless($render, 1024, 800);
$h->rt->touch = true;
$h->theme = Theme::phone(false);
$h->frame(3);
$h->clickOn($h->byText('Camera'));
$h->frame(2);
same([2, 3], [$app->tab, $app->taps], 'tablet sidebar action is not a selection');

$phone = static function ($middle) use ($app): Headless {
    $h = new Headless(fn() => TabView($app->tab)(
        Tab('Left', value: 1)(Text('One')),
        $middle,
        Tab('Right', value: 2)(Text('Two')),
    ), 393, 852);
    $h->rt->touch = true;
    $h->theme = Theme::phone(false);
    $h->frame(3);
    return $h;
};
$bounds = static fn(Headless $h, Node $n) => $h->rt->worldOf($n->id)->bounds(...$h->rect($n));
foreach ([0.0, 6.0, 24.0] as $lift) {
    $h = $phone(TabAction('Raised', $action, image: $bitmap, lift: $lift));
    $button = $h->byLabel('Raised');
    same($lift, $h->rect($button)[1] - $bounds($h, $button)[1], 'lift moves artwork with its hit target');
}
foreach ([18.0, 56.0, 64.0] as $size) {
    $h = $phone(TabAction('Photo', $action, image: $bitmap, imageSize: $size));
    $button = $h->byLabel('Photo');
    $pic = $button->kids[0];
    [$x, $y, $w, $height] = $bounds($h, $pic);
    same([$size, $size], [$w, $height], 'requested image size in points');
    check($pic->image === $bitmap && $pic->color === null && $pic->fit === Node::CONTAIN, 'untinted bitmap without fill');
    check(abs($x + $w / 2 - 196.5) < 1, 'changing size does not shift the center');
    check($h->rect($button)[3] >= 48 && $h->rect($h->byLabel('Left'))[3] === 48.0, 'touch target and adjacent tab height');
    $tapsBefore = $app->taps;
    $h->click($x + $w / 2, $y + 1);
    $h->frame();
    same([2, $tapsBefore + 1], [$app->tab, $app->taps], 'even the raised top edge is tappable without changing pages');
}
$svg = SVG::parse('<svg viewBox="0 0 16 16"><circle cx="8" cy="8" r="7"/></svg>');
$h = $phone(TabAction('Vector', $action, image: $svg, imageSize: 32));
$icon = $h->byLabel('Vector')->kids[0];
check($icon->svg === $svg && $icon->h === 32.0, 'SVG action uses the requested size');
$h = $phone(TabAction('Symbol', $action, systemImage: 'camera.fill', imageSize: 30));
$icon = $h->byLabel('Symbol')->kids[0];
check($icon->image !== null && $icon->h === 30.0, 'symbol action uses the requested size');
$h = $phone(TabAction('Disk', $action, image: $bitmap, showsBackground: true));
$disk = $h->byLabel('Disk')->kids[0];
check($disk->color === $h->theme->accent && $disk->h === 48.0 && $disk->kids[0]->h === 24.0, 'opt-in original disk and icon');
$h = $phone(Tab('Raised', image: $bitmap, value: 3, role: \TabRole::prominentInline)(Text('Three')));
check($h->byLabel('Raised')->kids[0]->color === $h->theme->accent, 'selectable prominent tab keeps its disk');
$h = $phone(TabAction('End', $action, image: $bitmap, role: \TabRole::prominent, imageSize: 36));
$end = $h->byLabel('End');
check(array_any($end->kids, fn(Node $n) => $n->image === $bitmap && $n->w === 36.0), 'trailing action honors image size');
foreach ([0, -1, INF, NAN] as $invalid) {
    try {
        TabAction('Invalid', $action, image: $bitmap, imageSize: $invalid);
        check(false, 'invalid icon size accepted');
    } catch (\InvalidArgumentException) {
        check(true, 'invalid image size rejected');
    }
}
