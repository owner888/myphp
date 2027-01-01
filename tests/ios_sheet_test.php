<?php

declare(strict_types=1);

namespace MyPHP\Tests;

use MyPHP\Platform\iOS\ViewSheet;
use MyPHP\UI\{Context, Node};
use MyPHP\UI\Declarative\{Env, View};
use PresentationDetent as Detent;

same(['locked' => false, 'detents' => []], ViewSheet::options(null, 800), 'no custom sheet appearance by default');
$group = \Text('Editor')->interactiveDismissDisabled()->presentationCornerRadius(18)
    ->presentationDragIndicator(\Visibility::hidden)
    ->presentationDetents([Detent::large(), Detent::fraction(0.8), Detent::height(240), Detent::medium(), Detent::large()]);
$options = ViewSheet::options($group, 800);
same([['height', 240.0], ['medium', 0.5], ['fraction', 0.8], ['large', 1.0]], $options['detents'],
    'SwiftUI set becomes an ordered UIKit list without duplicates');
same(['medium', 0.5], ViewSheet::options($group, 400)['detents'][0], 'reorder heights when the owner resizes');
same([true, false, 18.0], [$options['locked'], $options['grabber'], $options['radius']], 'explicit root modifiers');
check(Detent::medium()->specification() !== Detent::fraction(0.5)->specification(), 'system medium is inactive in compact height');
same([400.0, 800.0, 200.0, 240.0], array_map(static fn($d) => $d->points(800),
    [Detent::medium(), Detent::large(), Detent::fraction(0.25), Detent::height(240)]), 'in-window point calculations unchanged');
foreach ([Detent::height(-1), Detent::fraction(1.2), Detent::fraction(NAN)] as $bad) {
    try {
        ViewSheet::options(\Text('Bad')->presentationDetents([$bad]), 800);
        check(false, 'invalid detent reached UIKit');
    } catch (\InvalidArgumentException) {
        check(true, 'invalid detent rejected before presentation');
    }
}

$envView = new class extends View {
    public ?Env $env = null;
    protected function build(Context $c, Env $env): ?Node
    {
        $this->env = $env;
        return \Text('Content')->render($c, $env);
    }
};
$s = (object) ['open' => true];
$owner = new Headless(static fn() => \Text('Main')->sheet(isPresented: $s->open, content: static fn() => $envView)
    ->environment(locale: 'fr'), 834, 1210);
$owner->rt->nativeSheets = $owner->rt->touch = true;
$owner->frame();
$child = new Headless(static function (Context $c) use ($owner): void {
    $c->sheetCompactWidth = $c->sheetCompactHeight = false;
    $c->safeArea = [0.0, 0.0, 34.0, 0.0];
    $c->keyboard = 200;
    $owner->rt->sheet->renderSheet($c);
}, 580, 450);
$child->rt->touch = true;
$child->frame();
same([\UserInterfaceSizeClass::regular, \UserInterfaceSizeClass::regular, 'fr'],
    [$envView->env->horizontalSizeClass, $envView->env->verticalSizeClass, $envView->env->locale],
    'native traits override a narrow medium sheet without losing the inherited locale');
[$x, $y, $w, $h] = $child->rect($child->byText('Content'));
closeFloat(125, $y + $h / 2, 'the child avoids only its keyboard overlap, not the keyboard plus bottom safe area');
