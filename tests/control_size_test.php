<?php

declare(strict_types=1);

namespace MyPHP\Tests;

use MyPHP\UI\Theme;

$app = new class {
    public int $presses = 0;
    public \ControlSize $size = \ControlSize::small;
};
$h = new Headless(
    fn() => VStack(alignment: \HorizontalAlignment::leading)(
        HStack()(
            Button('Regular action'),
            ProgressView()->accessibilityLabel('Regular spinner'),
            ProgressView(value: 0.45)->frame(width: 90)->accessibilityLabel('Regular bar'),
        ),
        HStack()(
            Button('Small action', action: fn() => $app->presses++),
            ProgressView()->accessibilityLabel('Small spinner'),
            ProgressView(value: 0.45)->frame(width: 90)->accessibilityLabel('Small bar'),
        )->controlSize($app->size),
        HStack()(
            Button('Reset action')->controlSize(\ControlSize::regular),
            Button('Small labeled', label: Text('Small labeled'))->accessibilityLabel('Small labeled'),
            Button('Explicit font', label: Text('Explicit font')->font(\Font::system(21)))->accessibilityLabel(
                'Explicit font',
            ),
        )->controlSize(\ControlSize::small),
        Text('Unstyled text'),
        Text('Ordinary text')->controlSize(\ControlSize::mini),
    ),
    705,
    360,
);
$h->frame();
$height = static fn(string $s): float => $h->rect($h->byLabel($s) ?? throw new \RuntimeException("No control: $s"))[3];
check($height('Small action') < $height('Regular action'), 'inherited small size makes a desktop button compact');
check($height('Small spinner') < $height('Regular spinner'), 'the same inherited size reduces the spinner');
check($height('Small bar') < $height('Regular bar'), 'the determinate bar thickness follows control size');
same($height('Regular action'), $height('Reset action'), 'an inner regular size restores the default metrics');
check($height('Small labeled') < $height('Regular action'), 'button labels receive the compact default font');
same(21.0, $h->byText('Explicit font')?->ts?->size, 'an explicit label font overrides the compact default');
same(11.0, $h->byText('Small labeled')?->ts?->size, 'a plain button label receives the small default font');
$plain = $h->byText('Unstyled text');
$mini = $h->byText('Ordinary text');
check($plain !== null && $mini !== null, 'ordinary text nodes present');
same($plain->ts?->size, $mini->ts?->size, 'controlSize does not change ordinary text');
$h->clickText('Small action');
same(1, $app->presses, 'a compact button still dispatches a click at its actual bounds');
$app->size = \ControlSize::large;
$h->frame();
check(
    $height('Small action') > $height('Regular action') && $height('Small spinner') > $height('Regular spinner'),
    'updating the environment invalidates retained controls',
);

$phone = new Headless(fn() => HStack()(Button('Tap'))->controlSize(\ControlSize::mini), 350, 180);
$phone->rt->touch = true;
$phone->theme = Theme::phone(false);
$phone->frame();
check($phone->rect($phone->byText('Tap'))[3] >= 44, 'a smaller touch button preserves the minimum tap height');

$tap = new Headless(
    fn() => HStack(spacing: 0)(
        Button('Archive', action: fn() => $app->presses++, label: Text('A')->frame(width: 30, height: 30))
            ->buttonStyle(static fn(\ButtonStyleConfiguration $style) => $style->label)
            ->accessibilityLabel('Archive')
            ->controlSize(\ControlSize::regular),
        Button('Add', action: fn() => $app->presses += 10, label: Text('B')->frame(width: 30, height: 30))
            ->buttonStyle(\ButtonStyle::plain)
            ->accessibilityLabel('Add')
            ->controlSize(\ControlSize::regular),
    ),
    350,
    180,
);
foreach ([false, true] as $touch) {
    $tap->rt->touch = $touch;
    $tap->theme = $touch ? Theme::phone(false) : Theme::light();
    $tap->frame(3);
    $side = $touch ? 44.0 : 30.0;
    foreach (['Archive', 'Add'] as $label) {
        $button = $tap->byLabel($label);
        same([$side, $side], array_slice($tap->rect($button), 2), "$label follows the platform target");
        same([30.0, 30.0], array_slice($tap->rect($button->kids[0]), 2), "$label keeps its visible label size");
    }
}
[$x, $y] = $tap->middle($tap->byLabel('Archive'));
$tap->click($x + 20, $y);
same(2, $app->presses, 'the transparent rim activates its button');
$tap->click($x + 24, $y);
same(12, $app->presses, 'the next target owns its own edge');

$open = (object) ['value' => true];
$nested = new Headless(
    fn() => Button('Menu')
        ->controlSize(\ControlSize::regular)
        ->popover(
            isPresented: $open->value,
            content: fn() => Button(label: Text('Inside')->frame(width: 88, height: 32))
                ->buttonStyle(\ButtonStyle::plain)
                ->accessibilityLabel('Menu item'),
        ),
    350,
    240,
);
$nested->theme = Theme::phone(false);
$nested->rt->touch = true;
$nested->frame();
same(32.0, $nested->rect($nested->byLabel('Menu item'))[3], 'the anchor target does not resize popover actions');
