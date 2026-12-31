<?php

declare(strict_types=1);

namespace MyPHP\Tests;

use MyPHP\UI\{Context, DisplayList, FrameCounters, LinearGradient, Node, Painter, Theme};

// A plain wrapper has no drawing commands. Its children still see the
// inherited theme, clip, world and opacity, and still receive input.
$light = Theme::light();
$seen = [];
$clicked = 0;
$h = new Headless(static function (Context $c) use ($light, &$seen, &$clicked): void {
    $c->column()->size(140, 80)->translate(4, 3)->opacity(0.5)->clip();
    $c->column()->size(90, 60)->label('wrapper')->theme = $light;
    $c->row()->size(120, 30)->draw(static function (Painter $p, array $r) use (&$seen): void {
        $seen = [$p->theme(), $p->world()->set, $p->displayList()->opacity()];
        $p->fill($r, $p->theme()->accent);
    })->onClick(static function () use (&$clicked): void {
        $clicked++;
    })->label('target');
    $c->end();
    $c->box(40, 20, 0x3388cc);
    $c->end();
    $c->end();
    $c->box(60, 20, 0x444444);
}, 200, 150);
$h->frame();
$commands = static function () use ($h): array {
    // Unused quad fields can retain bytes from the previous decoration.
    if (($last = $h->painted()) !== null) {
        \FFI::memset($last->buf, 0, $last->n * DisplayList::FLOATS_PER_RECT * 4);
    }
    $list = $h->paint();
    return [$list->copyOut(0, $list->n), $list->transformBytes()];
};
$plain = $commands();
check($seen === [$light, true, 0.5], 'child under a plain wrapper inherits paint state');
$wrapper = $h->byLabel('wrapper');
// A no-op overlay forces the full paint path without adding any commands.
$wrapper->drawOver(static function (): void {});
check($commands() === $plain, 'same child and sibling commands with full paint traversal');
$wrapper->drawOver = null;
$h->clickOn($h->byLabel('target'));
same(1, $clicked, 'plain wrapper keeps its clickable descendant');

// Repaint the same tree, without rebuilding or preparing an eligibility flag.
$wrapper = $h->byLabel('wrapper');
$plain = $commands();
foreach ([
    'focusVisible' => true,
    'selected' => true,
    'gradient' => new LinearGradient(),
    'borders' => [0.0, 1.0, 0.0, 0.0],
    'opacity' => 0.3,
    'disabled' => true,
    'clip' => Node::CLIP_X | Node::CLIP_Y,
    'drawOver' => static fn(Painter $p, array $r) => $p->fill($r, 0x123456),
] as $property => $value) {
    $original = $wrapper->$property;
    $wrapper->$property = $value;
    check($commands() !== $plain, "repaint observes $property");
    $wrapper->$property = $original;
    check($commands() === $plain, "removing $property restores plain drawing");
}

$h = new Headless(static function (Context $c): void {
    $c->column()->fill();
    $c->memo('child', [], static fn() => $c->box(50, 40, 0x336699));
    $c->end();
});
$h->input->mouseInside = false;
$h->paints = true;
$h->rt->frameCounters = new FrameCounters();
$h->frame(2);
check($h->rt->frameCounters->quadsReplayed > 0, 'plain parent preserves child paint replay');