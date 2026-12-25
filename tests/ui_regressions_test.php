<?php

declare(strict_types=1);

namespace MyPHP\Tests;

use MyPHP\UI\{Content, Context, Node, Role, Router, TextBuffer, Theme};

// Inspect the submitted glyphs, not just TextStyle: fast text does not go through rich layout.
$h = new Headless(fn() => VStack()(
    Text('A')->foregroundStyle(\Color::black->opacity(0.3))->lineLimit(1),
    Text('B')->font(\Font::system(17))->foregroundStyle(\Color::black->opacity(0.3))->opacity(0.5),
    Text('C'),
));
$h->frame();
$list = $h->paint();
$alphas = [];
for ($i = 0; $i < $list->n * 16; $i += 16) {
    if ($list->buf[$i + 9] === 1.0) {
        $alphas[] = round($list->buf[$i + 7], 3);
    }
}
same([0.3, 0.15, 1.0], $alphas, 'fast glyphs compose foreground and view alpha exactly once');

$nodes = static function (Headless $h, \Closure $match): array {
    $queue = [$h->root];
    $out = [];
    while ($n = array_shift($queue)) {
        if ($match($n)) {
            $out[] = $n;
        }
        array_push($queue, ...$n->kids);
    }
    return $out;
};
$s = (object) ['text' => "one\ntwo", 'doc' => new TextBuffer('body')];
$h = new Headless(fn() => VStack()(
    TextField('Notes', $s->text, axis: \Axis::vertical)->lineLimit(3)->textFieldStyle(\TextFieldStyle::plain),
    TextEditor($s->text)->textFieldStyle(\TextFieldStyle::plain),
    TextEditor(buffer: $s->doc)->textFieldStyle(\TextFieldStyle::plain),
    TextField('Box', $s->text, axis: \Axis::vertical),
));
$h->frame();
$areas = $nodes($h, fn(Node $n) => $n->kind === Node::TEXTAREA);
same(4, count($areas), 'all fields are multiline');
foreach (array_slice($areas, 0, 3) as $i => $n) {
    check($n->bare && !$n->bordered && $n->color === null && array_sum($n->areaInsets()) == 0, "plain area $i has no chrome");
}
same(32.0, $areas[0]->h, 'two lines with no inset');
check($areas[3]->bordered && $areas[3]->color !== null, 'default vertical field still has chrome');
$h->clickOn($areas[0]);
$h->type('!');
check(str_contains($s->text, '!'), 'plain vertical control edits its binding');

$s = (object) ['weight' => \Weight::medium];
$h = new Headless(fn() => VStack()(
    Markdown('Body **strong**')->font(\Font::system(18, $s->weight)),
    Markdown('Stream', streaming: true)->fontWeight(\Weight::bold),
));
foreach ([\Weight::medium, \Weight::light] as $weight) {
    $s->weight = $weight;
    $h->frame();
    $paras = $nodes($h, fn(Node $n) => $n->kind === Node::RICH);
    same($weight->value, $paras[0]->textStyle()->weight, 'Markdown paragraph inherits current weight');
    same(18.0, $paras[0]->spans[0]->size, 'font size reaches cached Markdown spans');
    same(600, $paras[0]->spans[1]->weight, 'Markdown strong keeps its theme weight');
    same(700, $paras[1]->textStyle()->weight, 'stream inherits fontWeight');
}

foreach ([Router::NONE, Router::AUTO] as $mode) {
    $path = new Router();
    $path->transition = $mode;
    $s = (object) ['counts' => ['+root' => 0, '-root' => 0, '+next' => 0, '-next' => 0]];
    $page = static fn(string $name) => Text($name)->navigationTitle($name)
        ->onAppear(static fn() => $s->counts['+' . $name]++)
        ->onDisappear(static fn() => $s->counts['-' . $name]++);
    $h = poseTester(fn() => NavigationStack($path)($page('root'))->navigationDestination('/next', fn() => $page('next')), $now, 390, 844);
    $h->rt->touch = true;
    $h->frame();
    same([1, 0, 0, 0], array_values($s->counts), 'installing a navigation title does not remount the page');
    foreach (['append', 'removeLast', 'forward'] as $step) {
        match ($step) {
            'append' => $path->append('/next'),
            'removeLast' => $path->removeLast(),
            'forward' => $path->forward(),
        };
        $h->frame();
        $now += 1_000_000_000;
        $h->frame(3);
        $want = match ($step) {
            'append' => [1, 1, 1, 0],
            'removeLast' => [2, 1, 1, 1],
            'forward' => [2, 2, 2, 1],
        };
        same($want, array_values($s->counts), "appearance once on $step (transition $mode)");
    }
    $h->hover(10, 300);
    $h->press(10, 300);
    foreach ([20, 40, 60] as $x) {
        $now += 10_000_000;
        $h->drag($x, 300);
    }
    check($nodes($h, fn(Node $n) => $n->text === 'root') !== [], 'pop preview paints the history page');
    $now += 300_000_000;
    $h->release(60, 300);
    $now += 2_000_000_000;
    $h->frame();
    same([2, 2, 2, 1], array_values($s->counts), 'cancelled swipe never reappears or dismisses either page');
}

foreach (['sheet', 'fullScreenCover'] as $kind) {
    foreach ([[390, 844], [1024, 1366]] as [$w, $height]) {
        $s = (object) ['open' => true];
        $h = new Headless(static function (Context $c) use ($kind, $s): void {
            $c->windowSafeArea = $c->safeArea = [48.0, 0.0, 34.0, 0.0];
            Content::render(fn() => Text('Host')->$kind($s->open, fn() => VStack()(Text('Page'))
                ->frame(maxWidth: INF, maxHeight: INF)
                ->background(\Color::rgb(0x1256ab))
                ->presentationDetents([\PresentationDetent::large()])
                ->presentationDragIndicator(\Visibility::visible)), $c);
        }, $w, $height);
        $h->rt->touch = true;
        $h->theme = Theme::phone(false);
        $h->rt->clock = static function () use (&$now): int { return $now; };
        $h->frame();
        $now += 2_000_000_000;
        $h->frame(3);
        $handles = $nodes($h, fn(Node $n) => $n->fw === 36.0 && $n->fh === 5.0);
        same($kind === 'sheet' ? 1 : 0, count($handles), 'a cover never gets a sheet handle');
        $panel = $nodes($h, fn(Node $n) => $n->role === Role::DIALOG)[0];
        $fill = $nodes($h, fn(Node $n) => $n->color === 0x1256ab)[0];
        if ($kind === 'sheet') {
            check($panel->clip !== 0 && $panel->radius > 0, "filled sheet cuts its own content at $w");
        }
        same($h->rect($panel), $h->rect($fill), "$kind content reaches every panel edge at $w");
        if ($kind === 'fullScreenCover') {
            same([0.0, 0.0, (float) $w, (float) $height], $h->rect($panel), "cover fills the window at $w");
        } elseif ($w === 1024) {
            same(700.0, $panel->w, 'tablet sheet remains a page sheet');
        }
    }
}

$s = (object) ['value' => "one\ntwo", 'on' => true];
$img = \MyPHP\UI\Image::fromPixels(1, 1, "\xff\0\0\xff");
$gradient = LinearGradient(colors: [\Color::red, \Color::blue], startPoint: \UnitPoint::leading, endPoint: \UnitPoint::trailing);
$h = new Headless(fn() => VStack()(
    TextField('Notes', $s->value, axis: \Axis::vertical)->textFieldStyle(\TextFieldStyle::plain)->padding(12),
    Circle()->fill(\Color::blue)->frame(width: 40, height: 40)->shadow(),
    Image($img)->resizable()->frame(width: 60, height: 48)->clipShape(RoundedRectangle(9))->clipped()->grayscale(1),
    UnevenRoundedRectangle(1, 2, 3, 4)->fill(\Color::blue)->frame(width: 50, height: 20),
    Toggle('Example', $s->on)->tint(\Color::rgb(0x884422)),
    Text('ABC')->foregroundStyle($gradient),
    Text("X\nY")->lineSpacing(5)->kerning(2),
    Text('Scale down')->font(\Font::system(20))->lineLimit(1)->minimumScaleFactor(0.6)->frame(width: 35),
), 320, 680);
$h->rt->touch = true;
$h->theme = Theme::phone(false);
$h->frame(3);
$area = $nodes($h, fn($n) => $n->kind === Node::TEXTAREA)[0];
same([32.0, 0.0], [$area->h, $area->padT()], 'plain multiline padding is outside the two line edit box');
$shadow = $nodes($h, fn($n) => $n->shadows !== [])[0];
check($shadow->radius >= 20, 'the shadow on a framed circle follows its outline');
check($nodes($h, fn($n) => $n->image === $img)[0]->gray, 'grayscale reaches the framed image');
check($nodes($h, fn($n) => $n->radius === 9.0 && $n->clip !== 0) !== [], 'clipped retains the previous corners');
check($nodes($h, fn($n) => $n->radii === [1.0, 4.0, 3.0, 2.0]) !== [], 'leading and trailing corners map to the renderer');
$switch = $h->byText('Example');
check($switch->reverse && $switch->controlTint === 0x884422, 'touch toggle trails its title and uses tint');
$layout = $h->byText("X\nY")->textLayout();
same(5.0, $layout->lines[1]->y - $layout->lines[0]->height, 'extra spacing between lines');
same(2.0, $layout->params->style->letterSpacing, 'kerning reaches the shaping engine');
$smaller = $h->byText('Scale down')->textLayout()->params->style->fontSize();
check($smaller >= 12 && $smaller < 20, "shrinks before truncation, no smaller than the floor: $smaller");
$list = $h->paint();
$gray = $masks = 0;
for ($i = 0; $i < $list->n * 16; $i += 16) {
    $gray += (int) (fmod($list->buf[$i + 9], \MyPHP\UI\DisplayList::KIND_STRIDE) === 12.0);
    $masks += (int) ($list->buf[$i + 9] === 14.0);
}
check($gray > 0, 'bitmap submitted as grayscale');
check($masks >= 3, 'gradient glyphs submitted as coverage masks');

$path = (new \Path())->moveTo(0, 10)->lineTo(100, 10)->cap(\Path::CAP_BUTT);
$seen = new \ArrayObject();
$h = new Headless(fn() => Canvas(static function (\GraphicsContext $g) use ($seen, $gradient, $path): void {
    $g->withPainter(static function ($p) use ($seen): void {
        $p->displayList()->pathQuad = static function ($path, $width) use ($seen): array {
            $seen[] = [$width, $path->cap, $path->dash];
            return [[0.0, 0.0, 100.0, 20.0, 0, 0]];
        };
    });
    $g->fill(\Path::rect(0, 0, 30, 20), with: RadialGradient(colors: [\Color::red, \Color::blue]));
    $g->stroke($path, with: $gradient, style: new \StrokeStyle(lineWidth: 6, lineCap: \CGLineCap::round, dash: [3, 5]));
    $g->stroke($path, with: AngularGradient(colors: [\Color::blue, \Color::green]), lineWidth: 2);
})->frame(width: 120, height: 60));
$h->frame();
$h->paint();
same(0.0, $seen[0][0], 'radial path fill uses a coverage mask');
same([6.0, \Path::CAP_ROUND, [3.0, 5.0]], $seen[1], 'stroke style reaches the path rasterizer');
same([2.0, \Path::CAP_BUTT, []], $seen[2], 'the next stroke still has the original path style');

$h = new Headless(static function (Context $c): void {
    $c->bottomInset = 56;
    Content::render(fn() => ScrollView()(LazyVStack()(Text('First'), Text('Last'))), $c);
    check($c->bottomInset === 0.0 && $c->insetScroll instanceof \MyPHP\UI\ListState, 'lazy stack takes the floating bar inset');
}, 320, 480);
$h->frame();
check($nodes($h, fn($n) => $n->kind === Node::BOX && $n->h === 56.0) !== [], 'inset scrolls after the last real row');
