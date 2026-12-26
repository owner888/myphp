<?php

declare(strict_types=1);

namespace MyPHP\Tests;

use MyPHP\UI\Markdown\{Options, Reveal, RevealUnit};
use MyPHP\UI\Node;

$table = "| Product | Description |\n| --- | --- |\n| Tea | Green tea from the hills |";
$math = static fn(string $tex) => "$$\n$tex\n$$";
$options = new Options(reveal: new Reveal(RevealUnit::AtOnce, fade: -1));
$state = (object) ['text' => "Hi\n\n$table", 'stream' => false, 'width' => 380.0];
$h = new Headless(fn() => VStack(alignment: \HorizontalAlignment::leading)(
    Markdown($state->text, $options, streaming: $state->stream)->accessibilityLabel('Body'),
)->padding(10)->frame(width: $state->width), 550, 700);
$block = static function () use ($h): Node {
    $h->frame(1);
    $body = $h->byLabel('Body');
    return array_last($body->kids);
};
$viewport = $block();
$natural = $viewport->kids[0]->w;
check($natural > 100 && $natural < 360, 'table fits available width');
same($natural, $viewport->w, 'a short sibling does not clip the table or force full width');
same(0.0, $viewport->scroll->maxX, 'no scrolling when the table fits');
$state->width = 155;
$viewport = $block();
same(135.0, $viewport->w, 'wide table takes the available width after padding');
check(abs($viewport->scroll->maxX + $viewport->w - $natural) < 0.01, 'only the overflow scrolls');
$viewport->scroll->x = $viewport->scroll->maxX;
$viewport = $block();
check(abs($viewport->kids[0]->x + $natural - $viewport->x - $viewport->w) < 0.01, 'last column is reachable');
$state->width = 380;
$state->stream = true;
$state->text = "$table\n";
$viewport = $block();
same($natural, $viewport->w, 'a table alone contributes its natural width while streaming');
same(0.0, $viewport->scroll->x, 'widening removes stale offset');

$state->stream = false;
foreach (['', "Hi\n\n", str_repeat('Some surrounding text ', 8) . "\n\n"] as $prefix) {
    $state->text = $prefix . $math('x^2+y^2=1');
    $viewport = $block();
    $formula = $viewport->kids[0];
    same(360.0, $viewport->w, 'display math has a full line to center within');
    check(abs($formula->x + $formula->w / 2 - $viewport->x - 180) < 0.01, 'short display formula is centered');
    same(0.0, $viewport->scroll->maxX, 'short math does not scroll');
}
$state->width = 155;
$state->text = $math(str_repeat('a+b+', 12) . 'c');
$viewport = $block();
check($viewport->scroll->maxX > 0 && $viewport->kids[0]->x === $viewport->x, 'wide formula starts at its leading edge');
