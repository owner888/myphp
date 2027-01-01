<?php

declare(strict_types=1);

namespace MyPHP\Tests;

use MyPHP\Platform\Darwin\AlertSheet;
use MyPHP\UI\Declarative\{DialogSession, Presentation};

// A native-capable host gets one request, not a modal subtree or an action during build.
$s = (object) ['open' => true, 'mounted' => true, 'log' => []];
$h = new Headless(static function () use ($s) {
    $view = \Text('Document');
    return !$s->mounted ? $view : $view->confirmationDialog('Archive?', $s->open, [
        \Button('Keep', role: \ButtonRole::cancel, action: fn() => $s->log[] = 'keep'),
        \Button('Archive', action: static function () use ($s): void {
            $s->log[] = $s->open;
            $s->open = true;
        }),
    ], 'This will sync.')->environment(locale: 'en');
});
$h->rt->nativeDialogs = true;
$h->frame();
$request = $h->rt->dialog;
check($request !== null && !$h->byText('Keep') && !$h->byText('Archive?'), 'no drawn dialog under a native sheet');
$sheet = new AlertSheet($request);
same([['Archive', 'Keep'], 0, 1], [$sheet->labels, $sheet->default, $sheet->cancel], 'role order and implicit Return');
$h->frame(3);
check($request !== $h->rt->dialog && $sheet->matches($h->rt->dialog) && !$s->log, 'rebuild preserves the binding');
$other = true;
check(!$sheet->matches(new Presentation('confirm', $other)), 'another true binding is not the same presentation');
check(!$sheet->matches(new Presentation('alert', $s->open)), 'a different kind replaces the sheet');
$sheet->answer(0);
$sheet->answer(1);
same([true, [false]], [$s->open, $s->log], 'clear before action, immediate reopen survives an old response');
$h->frame();
$second = new AlertSheet($h->rt->dialog);
$second->answer(1);
$second->answer(1);
same([false, [false, 'keep']], [$s->open, $s->log], 'only one cancel after reopening');
$h->frame();
same(null, $h->rt->dialog, 'closed binding withdraws the request');
$s->open = true;
$h->frame();
$third = new AlertSheet($h->rt->dialog);
$s->mounted = false;
$h->frame();
check(!$third->matches($h->rt->dialog) && $h->rt->dialog === null, 'unmount removes a live request');
$s->open = false;
$third->answer(0);
same([false, 'keep'], $s->log, 'a withdrawn binding cannot run an action');

// A second build pass removes the modifier before the window sees it.
$s->open = true;
$h = new Headless(static function (\MyPHP\UI\Context $c) use ($s): void {
    \MyPHP\UI\Content::render(static function () use ($s, $c) {
        $view = \Text('Document');
        if ($c->runtime->pass === 0) {
            $c->runtime->changed();
            $view->alert('Transient', $s->open);
        }
        return $view;
    }, $c);
});
$h->rt->nativeDialogs = true;
$h->frame(1);
check($h->rt->passes > 1 && $h->rt->dialog === null && $s->open, 'only the final pass can request a sheet');

// The confirmation belongs to its modifier's visible source, not to the last tap or the screen center.
$h = new Headless(static fn() => \VStack(spacing: 40)(
    \Button('Source')->confirmationDialog('Choose', $s->open, [
        \Button('Remove', role: \ButtonRole::destructive),
        \Button('Archive', action: fn() => $s->log[] = 'unexpected'),
    ], 'Details')->environment(locale: 'en'),
    \Button('Other'),
));
$h->rt->nativeDialogs = true;
$h->rt->touch = true;
$h->rt->setZoom(1.5);
$h->frame();
same($h->rect($h->byText('Source')), $h->rt->dialogAnchor(), 'zoomed anchor uses rendered source in window points');
$initial = $h->rt->dialogAnchor();
$session = new DialogSession($h->rt->dialog);
same([['Remove', 'Archive', 'Cancel'], [0], 2, -1], [$session->labels, $session->destructive, $session->cancel, $session->default],
    'native actions carry roles and no implicit desktop shortcut');
$h->w += 80;
$h->frame();
check($session->matches($h->rt->dialog) && $initial !== $h->rt->dialogAnchor(), 'resize moves a live anchor without a new session');
foreach ($h->rect($h->byText('Source')) as $i => $value) {
    closeFloat($value, $h->rt->dialogAnchor()[$i], 'anchor follows the latest layout');
}
$session->withdraw();
$s->open = true;
$session->answer(1);
same([true, [false, 'keep']], [$s->open, $s->log], 'late action cannot answer a reopened binding');

$h = new Headless(static fn() => \Button('Offscreen')->offset(x: 1000)
    ->confirmationDialog('No source', $s->open, [\Button('Choose')]));
$h->rt->nativeDialogs = true;
$h->frame();
check($h->rt->dialog !== null && $h->rt->dialogAnchor() === null, 'offscreen source cannot anchor a popover');

$h = new Headless(static fn() => \Button('Hidden')->hidden()
    ->confirmationDialog('No source', $s->open, [\Button('Choose')]));
$h->rt->nativeDialogs = true;
$h->frame();
same(null, $h->rt->dialogAnchor(), 'hidden source cannot anchor a popover');

$plan = static function (string $kind, array $buttons): AlertSheet {
    $shown = true;
    $p = new Presentation($kind, $shown);
    $p->locale = 'en';
    $p->actions = $buttons;
    return new AlertSheet($p);
};
$danger = \Button('Delete', role: \ButtonRole::destructive)->keyboardShortcut(\KeyEquivalent::return, []);
foreach (['alert', 'confirm'] as $kind) {
    $sheet = $plan($kind, [$danger]);
    same([['Delete', 'Cancel'], [0], -1, 1], [$sheet->labels, $sheet->destructive, $sheet->default, $sheet->cancel],
        "$kind protects destructive actions and supplies a safe exit");
}
$sheet = $plan('alert', []);
same([['OK'], 0, -1], [$sheet->labels, $sheet->default, $sheet->cancel], 'informational alert');
$sheet = $plan('alert', [\Button('Archive'), $danger, \Button('Stay', role: \ButtonRole::cancel)]);
same([0, [1], 2], [$sheet->default, $sheet->destructive, $sheet->cancel], 'ordinary alert default precedes destructive');
$sheet = $plan('confirm', [\Button('A'), \Button('B')]);
same(-1, $sheet->default, 'no implicit Return with several confirmation choices');
$sheet = $plan('confirm', [\Button('A'), \Button('B')->keyboardShortcut(\KeyEquivalent::return, [])]);
same(1, $sheet->default, 'explicit Return for a safe choice');
