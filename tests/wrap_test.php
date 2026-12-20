<?php

// Text wraps at the width layout gives it, as the reference implementation's: in a column, beside
// what takes its room in a row, Chinese between its characters, up to its
// largest number of lines; not on one line or without wrapping; again at
// each width of the window, in the frame of the resize.
declare(strict_types=1);

namespace MyPHP\Tests;

use MyPHP\UI\Context;
use MyPHP\UI\Node;

$long = 'A card with a shadow and a long text that wraps across lines when the window is narrow enough to need it.';
$lineH = fn(Node $n) => $n->kind === Node::RICH ? $n->textLayout()->lines[0]->height : $n->h;
$lines = fn(Node $n) => $n->kind === Node::RICH ? count($n->textLayout()->lines) : 1;

// In a column of the window, the card's text wraps within its padding; wider, on fewer lines; in the frame of the resize.
$h = new Headless(
    function (Context $c) use ($long): void {
        $c->column(20, 8)->alignItems(Node::START);
        $c->column(12, 0, 0, 0xffffff)->radius(8)->label('card');
        $c->text($long)->label('text');
        $c->end();
        $c->text('After')->label('after');
        $c->end();
    },
    300,
    400,
);
$h->frame(1);
$t = $h->byLabel('text');
$card = $h->rect($h->byLabel('card'));
check(
    $lines($t) >= 3
    && $card[2] <= (300 - 40 + 0.5)
    && ($h->rect($t)[0] + $h->rect($t)[2]) <= ($card[0] + $card[2] - 12 + 0.5),
    'narrow: on ' . $lines($t) . ' lines, within the card: ' . json_encode([$card, $h->rect($t)]),
);
$after = $h->rect($h->byLabel('after'));
check($after[1] >= ($card[1] + $card[3]), 'what comes after, below the lines');
$was = $lines($t);
$h->w = 600;
$h->frame(1);
$t = $h->byLabel('text');
check($lines($t) < $was, "wider, on {$lines($t)} lines, in the frame of the resize");
$h->w = 1200;
$h->frame(1);
same(Node::TEXT, $h->byLabel('text')->kind, 'with room, on one line, as text measures it');

// In a row beside a fixed box: it takes the room left, and wraps in it.
$h = new Headless(
    function (Context $c) use ($long): void {
        $c->row(0, 10)->width(300)->alignItems(Node::START);
        $c->box(100, 40, 0x333333);
        $c->text($long)->label('text');
        $c->end();
    },
    400,
    400,
);
$h->frame(1);
$r = $h->rect($h->byLabel('text'));
check(
    $r[0] == 110.0 && $r[2] <= 190.5 && $lines($h->byLabel('text')) > 1,
    'beside the box, in the 190 left: ' . json_encode($r),
);

// Chinese breaks between its characters; a word no line breaks in keeps its width.
$h = new Headless(
    function (Context $c): void {
        $c->column()->width(100)->alignItems(Node::START);
        $c->text(str_repeat('中文排版测试', 4))->label('zh');
        $c->text(str_repeat('x', 30))->label('word');
        $c->end();
    },
    400,
    400,
);
$h->frame(1);
check(
    $lines($h->byLabel('zh')) > 1 && $h->rect($h->byLabel('zh'))[2] <= 100.5,
    'Chinese, on ' . $lines($h->byLabel('zh')) . ' lines',
);
check($h->rect($h->byLabel('word'))[2] > 100, 'a long word overflows, unbroken');

// At most two lines, the second ending in an ellipsis; on one line, cut; not wrapping, one line wider than the room.
$h = new Headless(
    function (Context $c) use ($long): void {
        $c->column(0, 4)->width(150)->alignItems(Node::START);
        $c->text($long)->maxLines(2)->label('two');
        $c->text($long)->singleLine()->label('one');
        $c->text($long)->noWrap()->label('nowrap');
        $c->end();
    },
    400,
    400,
);
$h->frame(1);
$two = $h->byLabel('two');
check($lines($two) === 2 && $two->textLayout()->truncated, 'at most two lines, cut');
check(
    $lines($h->byLabel('one')) === 1 && $h->rect($h->byLabel('one'))[2] <= 150.5,
    'single line: one, cut to the room',
);
check(
    $lines($h->byLabel('nowrap')) === 1 && $h->rect($h->byLabel('nowrap'))[2] > 150,
    'not wrapping: one line, wider than the room',
);

// A text's min-content width, its widest word, comes from the line that measured it (v1.30): no layout of the text system each frame, as it took.
$n = [];
$h = new Headless(
    function (Context $c) use (&$n): void {
        $c->row(0, 0);
        $n['plain'] = $c->text('aa bbbbbb  ');
        $n['zh'] = $c->text('中文排版');
        $c->end();
    },
    400,
    400,
);
$h->frame(1);
$sys = $h->metrics->textSystem();
$made = $sys->made;
$h->frame(1);
same(
    [6 * 7.0, 7.0, $made],
    [$n['plain']->minContentWidth(), $n['zh']->minContentWidth(), $sys->made],
    'bbbbbb, its spaces after it left out; Chinese between its characters; nothing laid out again',
);

// In a row too narrow for it, a text wraps between its words and keeps its widest word whole (v1.30): its min-content width was one glyph's.
$n = [];
$h = new Headless(
    function (Context $c) use (&$n): void {
        $c->row(0, 0)->width(40)->alignItems(Node::START);
        $n['t'] = $c->text('aa bbbbbbbbbb cc');
        $c->text('x');
        $c->end();
    },
    400,
    400,
);
$h->frame(1);
check(
    $h->rect($n['t'])[2] >= ((10 * 6.5) - 0.01),
    'no narrower than bbbbbbbbbb, laid out by the stub engine: ' . json_encode($h->rect($n['t'])),
);

// A text with a largest width wraps there, as one its container narrows: the gallery's line under "Live data" ran past its card.
$n = null;
$h = new Headless(
    function (Context $c) use (&$n) {
        $c->row(0, 16)->alignItems(Node::START);
        $c->column(18, 12, 0);
        $n = $c->text('A timer pushes a sample every second with Window::update.')->maxWidth(260);
        $c->box(260, 80, 0);
        $c->end();
        $c->end();
    },
    900,
    600,
);
$h->frame();
check(
    $n->w <= 260 && $n->h > 16 && $n->wrapWidth !== null,
    'a text past its maxWidth wraps there: ' . json_encode([$n->w, $n->h]),
);

// In a split's second pane, a wrapping text, an image paragraph of Markdown and a row that wraps (wrap(0)) settle: the
// second pass of layout shares the room as the first did (their widths are what they ask unwrapped, the reference implementation's max-content),
// so they are shown at the width they wrapped at, and no frame follows (a feedback loop drew 60 frames a second).
foreach (['text', 'row'] as $what) {
    $side = 200.0;
    $t = null;
    $r = null;
    $h = new Headless(
        function (Context $c) use (&$side, &$t, &$r, $what): void {
            $c->split($side, fn() => $c->text('left'), function () use ($c, &$t, &$r, $what): void {
                $c->column(20)->fill();
                if ($what === 'text') {
                    $t = $c->text('A description long enough to wrap onto a second line in this pane.');
                    $c->scroll()->grow(1);
                    \MyPHP\UI\Markdown\Markdown::view(
                        $c,
                        "![build](https://example.com/badge.svg)\n",
                        new \MyPHP\UI\Markdown\Options(),
                    );
                    $c->end();
                } else {
                    $r = $c->row(0, 16)->wrap(0);
                    $c->text('★ 49,120 stars')->shrink(0);
                    $c->text('⑂ 5,457 forks')->shrink(0);
                    $c->text('Updated 2026-10-01')->shrink(0);
                    $c->end();
                }
                $c->end();
            })->fill();
        },
        $what === 'text' ? 500 : 460,
        300,
    );
    for ($i = 0; $i < 3; $i++) {
        $h->windowFrame(false);
    }
    same(null, $h->rt->pace(60), "$what: idle after three frames, no frame asked for");
    $n = $what === 'text' ? $t : $r;
    check(
        abs($n->w - $n->wrapWidth) <= 0.5 && ($what === 'row' || count($n->textLayout()->lines) >= 2),
        "$what: wrapped at the width it shows at: " . json_encode([$n->w, $n->wrapWidth]),
    );
}
