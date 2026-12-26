<?php

// Android's text engine keeps what it shaped (Text\System moves a line's glyphs
// onto its baseline as it lays it out), so a text shaped again must come back
// in glyphs of its own: the cache's, moved at each layout, sank the tab bar's
// labels a baseline at a time.
declare(strict_types=1);

namespace MyPHP\Tests;

use MyPHP\Platform\Android\{AndroidTextEngine, Fonts};
use MyPHP\Text\{Glyph, Span, Style};

$e = new AndroidTextEngine(new Fonts());
$style = new Style(size: 10);
$font = $e->font($style);
$runes = [ord('H'), ord('i')];
$glyphs = [new Glyph($font, 1, 10, 0.0, 0.0, 5.0, 0, 0, false), new Glyph($font, 2, 10, 5.0, 0.0, 5.0, 1, 0, false)];
$cache = new \ReflectionProperty(AndroidTextEngine::class, 'shapeCache');
$cache->setValue($e, [
    "{$font->id}:0:Hi" => [[
        'start' => 0,
        'end' => 2,
        'runs' => [['font' => $font, 'start' => 0, 'end' => 2, 'glyphs' => $glyphs]],
    ]],
]);

$first = $e->shape($runes, $style, [], 100.0, false, false);
foreach ($first[0]['runs'][0]['glyphs'] as $g) {
    $g->y += 8.0;
    $g->x -= 1.0;
} // what a layout does to them
$again = $e->shape($runes, $style, [], 100.0, false, false);
same(
    [[0.0, 0.0], [5.0, 0.0]],
    array_map(fn(Glyph $g) => [$g->x, $g->y], $again[0]['runs'][0]['glyphs']),
    'a text shaped again starts where it was shaped, not where the last layout moved it',
);
check($again[0]['runs'][0]['glyphs'][0] !== $glyphs[0], 'the glyphs given are not the cache\'s');

// It breaks lines at the width asked (Engine::shape), which TextRunShaper does not: after spaces, beside CJK
// characters, inside a word longer than a line unless whole words are asked; each line's runes and clusters the
// paragraph's (a footer ran past the phone's edge in one line).
$e = new AndroidTextEngine(new Fonts());
$font = $e->font($style);
$fill = function (string $text) use ($e, $font, $cache): void { // every part of $text shaped as TextRunShaper would, 10 points a rune
    $runes = mb_str_split($text);
    $all = $cache->getValue($e);
    for ($a = 0; $a < count($runes); $a++) {
        for ($b = $a + 1; $b <= count($runes); $b++) {
            $part = array_slice($runes, $a, $b - $a);
            $glyphs = array_map(
                fn(int $i) => new Glyph($font, 1, 10, $i * 10.0, 0.0, 10.0, $i, 0, false),
                array_keys($part),
            );
            $all["{$font->id}:0:" . implode('', $part)] = [[
                'start' => 0,
                'end' => count($part),
                'runs' => [['font' => $font, 'start' => 0, 'end' => count($part), 'glyphs' => $glyphs]],
            ]];
        }
    }
    $cache->setValue($e, $all);
};
$lines = function (string $text, float $width, bool $whole = false) use ($e, $style): array {
    $out = [];
    foreach ($e->shape(
        array_map(fn(string $c) => mb_ord($c), mb_str_split($text)),
        $style,
        [],
        $width,
        false,
        $whole,
    ) as $l) {
        $out[] = [$l['start'], $l['end'], $l['runs'][0]['glyphs'][0]->cluster];
    }
    return $out;
};
$fill('ab cd ef');
$fill('设置文字');
$fill('abcdefg h');
same(
    [
        [[0, 3, 0], [3, 6, 3], [6, 8, 6]],
        [[0, 2, 0], [2, 4, 2]],
        [[0, 4, 0], [4, 8, 4], [8, 9, 8]],
        [[0, 8, 0], [8, 9, 8]],
        [[0, 8, 0]],
    ],
    [
        $lines('ab cd ef', 45),
        $lines('设置文字', 25),
        $lines('abcdefg h', 45),
        $lines('abcdefg h', 45, true),
        $lines('ab cd ef', 0),
    ],
    'lines at the width: after spaces, between CJK characters, a long word broken (or whole), one line with no width',
);

// A placeholder's font advance (10 here) is not the inline formula's width.
$fill("a\u{fffc}\u{fffc}b");
$math = [new Span(1), new Span(2, objectWidth: 36, objectHeight: 21, objectDescent: 6)];
$sample = [97, 0xfffc, 98];
$line = $e->shape($sample, $style, $math, 0, false, false)[0];
same(46.0, $line['runs'][2]['glyphs'][0]->x, 'the suffix starts after the full formula');
same([2, 3], array_column($e->shape($sample, $style, $math, 46, false, false), 'end'), 'break after an exact fit');
same([1, 2, 3], array_column($e->shape($sample, $style, $math, 20, false, true), 'end'), 'even a wide object is a separate break unit');
$boxes = $e->shape([0xfffc, 0xfffc], $style, [new Span(2, objectWidth: 26)], 0, false, false)[0]['runs'][0]['glyphs'];
same([0.0, 26.0], array_column($boxes, 'x'), 'object-only span advances once per rune');
check($boxes[0]->object && $boxes[1]->object, 'placeholder glyphs are never painted');
$layout = (new \MyPHP\Text\System($e))->layout(new \MyPHP\Text\Params("a\u{fffc}b", $style, spans: $math));
same(56.0, $layout->lines[0]->width, 'line width includes the formula exactly once');
same(46.0, $layout->lines[0]->glyphs[2]->x, 'final layout and break measurement agree');
check($layout->lines[0]->ascent >= 21 && $layout->lines[0]->descent >= 6, 'formula height and depth preserved');

// Same glyph number, different physical faces. A mask or an empty-glyph cache
// entry from one face must never be used by another, including the color atlas.
$fonts = new Fonts();
$engine = $fonts->engine();
$regular = $fonts->face(1, 10, 400 << 2, 8, 2);
$other = $fonts->face(2, 10, 400 << 2, 8, 2);
$bold = $fonts->face(3, 10, (700 << 2) | 1, 8, 2);
$emoji = $fonts->face(-4, 10, 400 << 2, 8, 2);
same($regular, $fonts->face(1, 10, 400 << 2, 8, 2), 'the resolved font is stable');
same(4, count(array_unique([$regular->id, $other->id, $bold->id, $emoji->id])), 'no shared key for different faces');
check($regular->id !== $fonts->face(1, 20, 400 << 2, 16, 4)->id, 'size participates in the atlas key');
check($fonts->isColor($emoji->id) && !$fonts->isColor($other->id), 'signed face selects the RGBA atlas');
same(null, $fonts->rasterize($emoji->id, 6, stroke: 1), 'a color image is not uploaded as an outline mask');

// Seed only the native runs. Exercise weight selection in both the break
// candidates and the final lines, including the offsets into a wrapped span.
$regularId = $engine->font($style)->id;
$boldId = $engine->font(new Style(size: 10, weight: 700))->id;
$cached = static function ($face, float $advance): array {
    $g = new Glyph($face, 6, 10, 0.0, 0.0, $advance, 0, 0, false);
    return [['start' => 0, 'end' => 1, 'runs' => [['font' => $face, 'start' => 0, 'end' => 1, 'glyphs' => [$g]]]]];
};
$cache->setValue($engine, [
    "$regularId:0:中" => $cached($regular, 10),
    "$boldId:0:中" => $cached($bold, 12),
    "$regularId:0:😀" => $cached($emoji, 11),
]);
$spans = [new Span(1), new Span(2, weight: 700), new Span(3)];
$runes = [0x4e2d, 0x4e2d, 0x1f600];
$shaped = $engine->shape($runes, $style, $spans, 0, false, false);
same([$regular, $bold, $emoji], array_column($shaped[0]['runs'], 'font'), 'rich spans retain weights and fallback fonts');
same([0.0, 10.0, 22.0], array_map(static fn($r) => $r['glyphs'][0]->x, $shaped[0]['runs']), 'span advances accumulate');
$shaped = $engine->shape($runes, $style, $spans, 21, false, false);
same([1, 2, 3], array_column($shaped, 'end'), 'the wider bold run affects the line break');
same([0, 1, 2], array_map(static fn($l) => $l['runs'][0]['glyphs'][0]->cluster, $shaped), 'wrapped clusters are paragraph-relative');
same($bold, $shaped[1]['runs'][0]['font'], 'a new line can start in a strong span');
