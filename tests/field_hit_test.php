<?php

declare(strict_types=1);

namespace MyPHP\Tests;

(static function (): void {
    foreach ([false, true] as $phone) {
        foreach (['padded', 'minimum', 'fixed', 'background'] as $kind) {
            $s = (object) ['value' => '', 'clicked' => 0];
            $t = new Headless(static function () use ($kind, $s) {
                $field = TextField('Edit', $s->value, axis: $kind === 'fixed' ? \Axis::horizontal : \Axis::vertical);
                return match ($kind) {
                    'padded' => $field->padding(24),
                    'minimum' => $field->padding(12)->frame(maxWidth: INF, minHeight: 88),
                    'fixed' => $field->frame(height: 88),
                    'background' => $field->background(Button('Behind', action: static function () use ($s): void {
                        $s->clicked++;
                    }), alignment: \Alignment::top),
                };
            }, 280, 160);
            $t->rt->touch = $t->rt->touchMode = $phone;
            $t->frame();
            $n = $t->byLabel('Edit');
            $box = $t->root->kids[0];
            $y = $kind === 'background' ? $t->middle($n)[1] : $box->y + $box->h - 2;
            $x = 140;
            if ($kind === 'background') {
                $button = $t->byLabel('Behind');
                [$x, $y] = $t->middle($button);
                check($x >= $n->x && $x < $n->x + $n->w && $y >= $n->y && $y < $n->y + $n->h, 'overlapping button and field');
            }
            $t->click($x, $y);
            $what = ($phone ? 'touch ' : 'mouse ') . $kind;
            same($n->id, $t->rt->focus, "$what focuses the actual field");
            same(0, $s->clicked, "$what never activates the background");
            if ($t->rt->focus === $n->id) {
                $t->type('ok');
                same('ok', $s->value, "$what edits its binding");
            }
        }
    }

    $s = (object) ['text' => '', 'hits' => 0];
    $t = new Headless(static fn() => VStack()(static fn() => TextField('Search', $s->text)
        ->padding(10)->frame(height: 90)->overlay(
            Button('Clear', action: static function () use ($s): void { $s->hits++; }),
        )), 280, 240);
    $t->frame(4);
    $t->clickText('Clear');
    same([1, null], [$s->hits, $t->rt->focus], 'a foreground button still owns the tap');
    $t->click(20, 225);
    same(null, $t->rt->focus, 'hit extension stops at the frame boundary');
    $t->rt->touch = $t->rt->touchMode = true;
    $t->press(20, 155);
    same(null, $t->rt->focus, 'focus waits for touch release');
    $t->rt->cancelTouchPress();
    $t->frame();
    same(null, $t->rt->focus, 'a scroll beginning on padding does not open the keyboard');
    $t->click(20, 155);
    same($t->byLabel('Search')->id, $t->rt->focus, 'retained padding still focuses the field');
})();
