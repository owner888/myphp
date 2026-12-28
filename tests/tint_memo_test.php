<?php

declare(strict_types=1);

namespace MyPHP\Tests;

use MyPHP\UI\Theme;

foreach ([false, true] as $touch) {
    $model = (object) ['tab' => 1, 'rgb' => 0x1188cc];
    $builds = 0;
    $row = static function () use (&$builds) {
        $builds++;
        return Text('Tinted')->foregroundStyle(\Color::accentColor);
    };
    $h = new Headless(static fn() => TabView(selection: $model->tab)(
        Tab('One', systemImage: 'house', value: 1)(VStack()($row)),
    )->tint(\Color::rgb($model->rgb)), 390, 700);
    $h->rt->touch = $touch;
    $h->theme = Theme::light();
    $h->frame(3);
    $initial = $builds;
    $first = $h->byText('Tinted');
    $h->frame(8);
    same($initial, $builds, 'equal freshly constructed tint values keep the row');
    check($h->byText('Tinted') === $first, 'reuse the actual tinted subtree');
    $model->rgb = 0xad2888;
    $h->frame(1);
    same($initial + 1, $builds, 'a new accent rebuilds the row once');
    $theme = $h->byText('Tinted')->theme;
    same($model->rgb, $theme->accent, 'new tint reaches the content');
    same($h->theme->shades($model->rgb), [$theme->accentHover, $theme->accentPressed], 'hover and press follow tint');
    check($h->theme->accent !== $model->rgb && $first->theme->accent === 0x1188cc, 'neither previous nor source theme mutated');
    $h->theme = Theme::dark();
    $h->frame(2);
    same($initial + 2, $builds, 'one rebuild after switching to dark appearance');
    check($h->byText('Tinted')->theme->dark, 'base appearance can change under an unchanged tint');
    $h->theme->text = 0x334455;
    $h->frame(1);
    same(0x334455, $h->byText('Tinted')->theme->text, 'in-place changes to the source theme propagate');
}