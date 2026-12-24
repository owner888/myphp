<?php

declare(strict_types=1);

namespace MyPHP\Tests;

use MyPHP\UI\{Content, Context, Image, Theme};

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
