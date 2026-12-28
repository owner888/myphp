<?php

declare(strict_types=1);

namespace MyPHP\Tests;

$colors = [\Color::blue, \Color::purple];
foreach ([
    'linear' => LinearGradient(colors: $colors),
    'radial' => RadialGradient(colors: $colors, endRadius: 80),
    'angular' => AngularGradient(colors: $colors),
] as $kind => $gradient) {
    $body = static fn() => Text('Body')->frame(width: 160, height: 80);
    $h = new Headless(static fn() => $body()->background($gradient), 160, 80);
    $plain = $h->frame()->kids[0];
    check($plain->gradient !== null, "$kind: plain gradient stays a style");
    $decorated = $gradient->overlay(Text('Badge'), alignment: \Alignment::topTrailing);
    $h = new Headless(static fn() => $body()->background($decorated), 160, 80);
    $root = $h->frame()->kids[0];
    same(['Badge', 'Body'], $h->texts(), "$kind: overlay draws between the gradient and body");
    $mark = $h->byText('Badge');
    same([125.0, 0.0, 35.0, 16.0], $mark ? $h->rect($mark) : null, "$kind: aligned to the body");
    same([0.0, 0.0, 160.0, 80.0], $h->rect($root), "$kind: background leaves the frame alone");
    check(isset($root->kids[0]->overlayBase->gradient), "$kind: gradient remains below its overlay");
    $h->paint();
    same(1, $h->rt->passes, "$kind: layout settles");
}

$appeared = 0;
$ink = LinearGradient(colors: $colors)->onAppear(static function () use (&$appeared): void {
    $appeared++;
});
$h = new Headless(static fn() => Text('Body')->background($ink), 160, 80);
$h->frame(3);
same(1, $appeared, 'a gradient with only a lifecycle modifier also renders as a view');