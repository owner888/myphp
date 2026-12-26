<?php

declare(strict_types=1);

namespace MyPHP\Tests;

$state = new class {
    public float $position = 0.0;
    public int $step = 0;
    public array $events = [];
    public bool $disabled = false;
};
$h = new Headless(fn() => VStack(spacing: 12)(
    Slider(value: $state->position, onEditingChanged: static function (bool $editing) use ($state): void {
        $state->events[] = $editing ? 'start' : 'end';
    })->accessibilityLabel('Seek')->disabled($state->disabled),
    Slider(value: $state->step, in: [0, 10], step: 1, onEditingChanged: static function (bool $editing) use ($state): void {
        $state->events[] = $editing ? 'step start' : "step end $state->step";
    })->accessibilityLabel('Level'),
)->frame(width: 240), 320, 200);
$h->frame();
[$x, $y, $w, $height] = $h->rect($h->byLabel('Seek'));
$y += $height / 2;
$x += $w / 2;
same([], $state->events, 'no edits on first build');
$h->press($x, $y);
$h->drag($x + 30, $y);
$h->drag($x + 70, $y);
$h->frame();
same(['start'], $state->events, 'one start through multiple drag frames');
$h->release($x + $w, $y);
same(['start', 'end'], $state->events, 'release outside ends the edit');
$state->events = [];
$h->click($x, $y);
$h->frame();
same(['start', 'end'], $state->events, 'one press and release in one frame, no replay on rebuild');
$state->events = [];
$h->press($x, $y);
$h->rt->cancelTouchPress();
$h->frame();
same(['start', 'end'], $state->events, 'cancel ends the hold');
$state->events = [];
$state->disabled = true;
$h->frame();
$h->click($x, $y);
same([], $state->events, 'disabled track never starts an edit');
[$x, $y, $w, $height] = $h->rect($h->byLabel('Level'));
$h->click($x + $w - 1, $y + $height / 2);
same(['step start', 'step end 10'], $state->events, 'the end sees the snapped bound value');
$state->events = [];
for ($i = 0; $i < 2; $i++) {
    $h->input->push(['down', $x + 1, $y + $height / 2, 0, 1, 0]);
    $h->input->push(['up', $x + 1, $y + $height / 2, 0, 1, 0]);
}
$h->frame();
same(['step start', 'step end 0', 'step start', 'step end 0'], $state->events, 'each tap is reported, even at the same value');
