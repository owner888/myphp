<?php

declare(strict_types=1);

namespace MyPHP\Tests;

use MyPHP\UI\{FrameCounters, Inspector};

$out = runPHP('require ' . var_export(__DIR__ . '/bench.php', true) . ';', ['--json'], ['ffi.enable' => '1']);
$report = json_decode($out, true, flags: JSON_THROW_ON_ERROR);
same('headless-php', $report['backend'], 'no GPU timing claim');
$frames = $report['frames'];
same(['open', 'change', 'equal', 'color', 'wrap', 'scroll'], array_keys($frames), 'scenario order');
foreach ($frames as $frame) {
    same(['build', 'layout', 'runtime', 'paint'], array_keys($frame['ns']), 'phase timings');
    check(min($frame['ns']) >= 0, 'timings do not overlap');
}
same([61, 1, 0, 1, 1, 0], array_column(array_column($frames, 'work'), 'scopesBuilt'), 'only the counter rebuilds');
check($frames['change']['work']['nodesMeasured'] < $frames['open']['work']['nodesMeasured'], 'retained rows skip measurement');
same(0, $frames['open']['work']['quadsReplayed'], 'cold start');
check($frames['change']['work']['quadsReplayed'] > 0, 'stationary text reuses its quads');
same(120, $frames['scroll']['scrollY'], 'the scroll happened');
same(0, $frames['equal']['work']['textMeasures'], 'equal write reuses the subtree');
same(1, $frames['color']['work']['textMeasures'], 'the construction measurement suffices for color alone');
check($frames['wrap']['work']['nodesMeasured'] > $frames['color']['work']['nodesMeasured'], 'wrapping still takes a second layout pass');

$accent = State(false);
$bold = State(false);
$label = State('Tap me');
$hits = 0;
$tap = static function () use (&$hits): void {
    $hits++;
};
$h = new Headless(static fn() => VStack()(
    static fn() => Text(verbatim: $label->value)
        ->foregroundStyle($accent->value ? \Color::red : \Color::blue)
        ->fontWeight($bold->value ? \Weight::bold : \Weight::regular)
        ->onTapGesture($tap),
), 240, 180);
$h->metrics->advances[\MyPHP\UI\Font::BOLD] = 10.0;
$draw = static function () use ($h): string {
    $h->frame(1);
    $list = $h->paint();
    return $list->copyOut(0, $list->n);
};
$blue = $draw();
$narrow = $h->byText('Tap me');
$rect = $h->rect($narrow);
$accent->value = true;
check($blue !== $draw(), 'a color change updates the display list');
same($rect, $h->rect($h->byText('Tap me')), 'paint-only change preserves the hit box');
$h->metrics->scale = 2;
$h->metrics->textMeasures = 0;
$draw();
check($h->metrics->textMeasures > 0, 'a backing scale change invalidates the retained text');
same($rect, $h->rect($h->byText('Tap me')), 'backing pixels do not change the logical hit box');
$bold->value = true;
$draw();
$after = $h->byText('Tap me');
check($after->w > $narrow->w, 'a new font still measures its wider advance');
$h->click($after->x + $after->w - 1, $after->y + $after->h / 2);
same(1, $hits, 'newly widened hit target works');
$label->value = str_repeat('wrap me ', 8);
$draw();
$height = $h->byText($label->value)->h;
$h->w = 112;
$draw();
check($h->byText($label->value)->h > $height, "narrower proposal reflows text: $height vs " . $h->byText($label->value)->h);
$height = $h->byText($label->value)->h;
$h->rt->setZoom(1.5);
$draw();
check($h->byText($label->value)->h > $height, 'logical zoom changes available width and reflows text');

$state = new class {
    public int $left = 1, $right = 2;
};
$h = new Headless(static fn() => VStack()(
    static fn() => Text("Left $state->left"),
    static fn() => Text("Right $state->right"),
), 1000, 600);
$in = $h->rt->inspector = new Inspector();
$h->frame();
same(null, $h->rt->frameCounters, 'no counters by default');
same([], $in->scopeRows($h->byText('Left 1'), []), 'no tracing while closed');
$in->toggle($h->rt);
$h->frame();
$in->choose($h->byText('Left 1')->id);
$props = static fn() => array_column($in->sel['props'][0]['rows'], 1, 0);
$state->left = 39851;
$h->rt->frameCounters = new FrameCounters();
$h->frame(1);
same(1, $h->rt->frameCounters->scopesBuilt, 'inspection does not disable retention');
same('rebuilt', $props()['scope'] ?? null, 'selected scope rebuilt');
same('changed: left', $props()['last build'] ?? null, 'dependency name only, no property value');
$in->choose($h->byText('Right 2')->id);
$h->frame(1);
same('reused', $props()['scope'] ?? null, 'unaffected sibling reused');
$in->choose($h->byText('Left 39851')->id);
$h->frame(1);
same('reused', $props()['scope'] ?? null, 'clean on a later frame');
same('changed: left', $props()['last build'] ?? null, 'reason survives selection and reuse');
$in->toggle($h->rt);
same([], $in->scopeRows($h->byText('Left 39851'), []), 'closing inspector clears traces');

// Hook notifications arrive before the batched invalidation. Do not drop or repeat names.
$pair = new class {
    public int $a = 1 {
        get => \Observer::get($this, 'a', $this->a);
        set => \Observer::set($this, 'a', $this->a, $value);
    }
    public int $b = 2 {
        get => \Observer::get($this, 'b', $this->b);
        set => \Observer::set($this, 'b', $this->b, $value);
    }
};
$h = new Headless(static fn() => VStack()(
    static fn() => HStack()(Text("Pair $pair->a"), Text("Value $pair->b")),
), 1000, 600);
$in = $h->rt->inspector = new Inspector();
$in->toggle($h->rt);
$h->frame();
$in->choose($h->byText('Pair 1')->id);
\Observer::batch(static function () use ($pair): void {
    $pair->a++;
    $pair->b++;
    $pair->a++;
});
$h->frame(1);
$rows = array_column($in->sel['props'][0]['rows'], 1, 0);
same('changed: a, b', $rows['last build'] ?? null, 'selected descendant reports the enclosing scope and deduplicated names');
