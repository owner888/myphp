<?php

declare(strict_types=1);

namespace MyPHP\Tests;

use MyPHP\UI\Markdown\{Options, Reveal, RevealUnit};
use MyPHP\UI\Node;

// Only one paragraph sets the width: no rule, code block or sibling forcing the stack wide.
$paragraph = static function (Headless $h): Node {
    $h->frame(1);
    $p = $h->byLabel('Reply')?->kids[0] ?? null;
    if ($p?->kind !== Node::RICH) {
        throw new \RuntimeException('Expected a Markdown paragraph');
    }
    return $p;
};
$fits = static function (Node $p, float $room, string $case): int {
    $layout = $p->textLayout();
    $lines = count($layout->lines);
    check(abs($p->w - $room) < 0.01 && $layout->width <= $room + 0.5 && $lines > 1,
        "$case: room $room, paragraph {$p->w}, text {$layout->width}, $lines lines");
    check(abs($p->h - $layout->height) < 0.01, "$case: height includes all wrapped lines");
    return $lines;
};

$long = str_repeat('这段文字应该按照父容器提供的宽度换行。', 6);
$static = new Headless(fn() => VStack(alignment: \HorizontalAlignment::leading)(
    Markdown($long)->accessibilityLabel('Reply')->frame(width: 192),
), 510, 3000);
$fullLines = $fits($paragraph($static), 192, 'outer frame, first build');

$options = new Options(reveal: new Reveal(RevealUnit::AtOnce, fade: -1));
$message = (object) ['text' => mb_substr($long, 0, 2), 'streaming' => true];
$stream = new Headless(fn() => VStack(alignment: \HorizontalAlignment::leading)(
    Markdown($message->text, $options, streaming: $message->streaming)->accessibilityLabel('Reply'),
)->padding(12), 216, 3000);
$short = $paragraph($stream);
check($short->w < 192 && $short->w === $short->textLayout()->width, 'short reply stays content-sized');
$message->text = $long;
same($fullLines, $fits($paragraph($stream), 192, 'stream grows from two characters'), 'same breaks as complete text');
$message->streaming = false;
same($fullLines, $fits($paragraph($stream), 192, 'stream ends'), 'finishing does not reflow the paragraph');
$stream->w = 360;
check($fits($paragraph($stream), 336, 'grow in one frame') < $fullLines, 'a wider container needs fewer lines');
$stream->w = 164;
check($fits($paragraph($stream), 140, 'shrink in one frame') > $fullLines, 'a smaller container needs more lines');

foreach ([
    'inline link' => '[Read this](https://example.com) ' . str_repeat('with **bold** words. ', 10),
    'long token' => str_repeat('abc', 64),
] as $case => $text) {
    $h = new Headless(fn() => VStack(alignment: \HorizontalAlignment::leading)(
        Markdown($text)->padding(\Edge::horizontal, 8)->accessibilityLabel('Reply'),
    )->frame(width: 198), 510, 3000);
    $fits($paragraph($h), 182, $case);
}

// The default paced reveal starts narrow too; no new tokens need to arrive for it to grow.
$paced = new Headless(fn() => VStack(alignment: \HorizontalAlignment::leading)(
    Markdown($long, streaming: true)->accessibilityLabel('Reply'),
)->frame(width: 192), 510, 3000);
$now = 16_000_000;
$paced->rt->clock = static function () use (&$now): int { return $now; };
check($paragraph($paced)->w < 192, 'the default reveal starts with part of the paragraph');
for ($i = 0; $i < 10; $i++) {
    $now += 50_000_000;
    $paced->frame(1);
}
$fits($paragraph($paced), 192, 'default reveal grows into the available width');

$code = str_repeat('abc', 40);
foreach ([false, true] as $wrap) {
    $options = new Options(wrapCode: $wrap);
    $h = new Headless(fn() => VStack(alignment: \HorizontalAlignment::leading)(
        Markdown("```\n$code\n```", $options),
    )->frame(width: 192), 510, 3000);
    $h->frame(1);
    $chunk = $h->byText($code) ?? $h->byText("$code\n");
    check($chunk !== null && ($wrap
        ? $chunk->textLayout()->width < 192 && count($chunk->textLayout()->lines) > 1
        : $chunk->textLayout()->width > 192 && count($chunk->textLayout()->lines) === 1),
        'code stays horizontally scrollable unless wrapping is requested');
}
