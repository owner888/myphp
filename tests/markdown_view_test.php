<?php

// The Markdown view: what it shows, its
// links, its code blocks' copy button, copying a selection as text and as
// Markdown, streaming and revealing text, its theme, slugs, fading.
declare(strict_types=1);

namespace MyPHP\Tests;

use MyPHP\UI\{Context, Key, Node};
use MyPHP\UI\Markdown\{Markdown, Options, Reveal, RevealState, RevealUnit, Theme, ViewState};

$sample =
    "# Title\n\nSome **bold** and a [link](https://go.dev), `code`.\n\n"
    . "- one\n- two\n\n| a | b |\n|---|---|\n| 1 | 2 |\n\n```go\nfunc main() {}\n```\n\nLast [bad](javascript:alert(1)) one.\n";

$view = fn(string $src, ?Options $o = null, float $w = 600, float $h = 800) => new Headless(
    function (Context $c) use ($src, $o) {
        Markdown::view($c, $src, $o);
    },
    $w,
    $h,
);
$hasText = fn(Headless $h, string $s) => in_array($s, $h->texts(), true);

// What it shows.
$h = $view($sample);
$h->frame();
foreach ([
    'Title',
    'Some bold and a link, code.',
    'one',
    'two',
    'a',
    'b',
    '1',
    '2',
    'func main() {}',
    'Copy',
    'go',
] as $s) {
    check($hasText($h, $s), "the view shows \"$s\" (" . json_encode($h->texts(), JSON_UNESCAPED_UNICODE) . ')');
}

// Links: a safe one opens, one of another scheme does nothing; with onLink, every link reaches it.
$opened = [];
$h = $view($sample);
$h->rt->openURL = function (string $url) use (&$opened) {
    $opened[] = $url;
};
$h->frame();
$h->clickText('link');
$h->clickText('bad');
same(['https://go.dev'], $opened, 'the safe link opens, javascript: does not');
$clicked = [];
$opened = [];
$o = new Options(onLink: function (string $url) use (&$clicked) {
    $clicked[] = $url;
});
$h = $view($sample, $o);
$h->rt->openURL = function (string $url) use (&$opened) {
    $opened[] = $url;
};
$h->frame();
$h->clickText('bad');
same([['javascript:alert(1)'], []], [$clicked, $opened], 'onLink gets the link, nothing opens');

// A code block's copy button copies its code, and says so.
$h = $view($sample);
$h->frame();
$h->clickText('Copy');
same("func main() {}\n", ($h->rt->readClipboard)(), 'Copy copies the code');
check($hasText($h, 'Copied'), 'and shows Copied');

// Select All and Copy as text: blank lines between paragraphs, newlines between a tight list's items, tabs between cells; Shift+Cmd+C as Markdown.
$src = "# Title\n\nFirst **para**.\n\n- one\n- two\n\n| a | b |\n|---|---|\n| 1 | 2 |\n";
$h = $view($src);
$h->frame();
$n = $h->byText('First para.');
$h->click($n->x + 2, $n->y + ($n->h / 2));
$h->input->push(['edit', 'selectAll']);
$h->frame();
$h->input->push(['edit', 'copy']);
$h->frame();
same("Title\n\nFirst para.\n\none\ntwo\n\na\tb\n1\t2", ($h->rt->readClipboard)(), 'copied as text');
$h->shortcut('c', Key::COMMAND | Key::SHIFT);
same(rtrim($src, "\n"), ($h->rt->readClipboard)(), 'copied as Markdown');

// Copying part of strong text as Markdown completes its syntax.
$h = $view('Some **bold text**', null, 600, 400);
$h->frame();
$n = $h->byText('Some bold text');
$y = $n->y + ($n->h / 2);
$h->press($n->x + 37, $y); // inside "bold"
$h->drag($n->x + $n->w - 1, $y);
$h->release($n->x + $n->w - 1, $y);
$h->shortcut('c', Key::COMMAND | Key::SHIFT);
$got = ($h->rt->readClipboard)();
check(
    str_starts_with($got, '**') && str_ends_with($got, 'text**') && !str_contains($got, 'Some'),
    "copied as Markdown \"$got\": the end of the strong text, completed",
);

// A document streamed a character at a time shows as the whole one does.
$doc = file_get_contents(__DIR__ . '/testdata/markdown/extras.md');
$o = new Options(reveal: new Reveal(RevealUnit::AtOnce));
$text = '';
$done = false;
$h = new Headless(
    function (Context $c) use (&$text, &$done, $o) {
        $done ? Markdown::view($c, $text, $o) : Markdown::stream($c, $text, $o);
    },
    700,
    3000,
);
$chars = preg_split('//u', $doc, -1, PREG_SPLIT_NO_EMPTY);
$at = 0;
foreach ($chars as $k => $ch) {
    $text .= $ch;
    if (($k % 7) === 0) {
        $h->frame(1);
    }
}
$done = true;
$h->frame();
$whole = $view($doc, $o, 700, 3000);
$whole->frame();
same($whole->texts(), $h->texts(), 'streamed, it shows as the whole document does');

// A burst comes in over frames, all of it once the stream is done.
$now = 0;
$text = '';
$done = false;
$o = new Options();
$h = new Headless(
    function (Context $c) use (&$text, &$done, $o) {
        $done ? Markdown::view($c, $text, $o) : Markdown::stream($c, $text, $o);
    },
    600,
    400,
);
$h->rt->clock = function () use (&$now) {
    return $now;
};
$text = str_repeat('word ', 200);
$now += 16_000_000;
$h->frame(1);
$first = strlen(implode('', $h->texts()));
check($first < (strlen($text) - 1), "a burst does not show at once ($first of " . strlen($text) . ')');
$now += 60_000_000;
$h->frame(1);
check(strlen(implode('', $h->texts())) > $first, 'more shows after a while');
$done = true;
for ($k = 0; $k < 100 && implode('', $h->texts()) !== trim($text); $k++) {
    $now += 20_000_000;
    $h->frame(1);
}
same(trim($text), implode('', $h->texts()), 'all of it once done');

// A selection survives text streaming in.
$text = "First paragraph here.\n\nSecond one is being";
$o = new Options(reveal: new Reveal(RevealUnit::AtOnce));
$h = new Headless(
    function (Context $c) use (&$text, $o) {
        Markdown::stream($c, $text, $o);
    },
    600,
    400,
);
$h->frame();
$n = $h->byText('First paragraph here.');
$h->click($n->x + 2, $n->y + ($n->h / 2));
$h->input->push(['edit', 'selectAll']);
$h->frame();
$text .= ' written, word by word.';
$h->frame();
$h->input->push(['edit', 'copy']);
$h->frame();
check(
    str_starts_with(($h->rt->readClipboard)(), "First paragraph here.\n\nSecond one is being"),
    'the selection survives streaming: ' . json_encode(($h->rt->readClipboard)()),
);

// A theme sets what it changes; the rest is the default's.
$th = new Theme(link: [0xff0000, 1.0], fontSize: 20);
$def = Theme::defaultTheme(\MyPHP\UI\Theme::light());
$got = Theme::resolve($th, $def);
check(
    $got->link === [0xff0000, 1.0]
    && $got->fontSize == 20
    && $got->text === $def->text
    && $got->headings[0]->size == $def->headings[0]->size,
    'a theme over the default',
);

foreach ([
    'Hello, World!' => 'hello-world',
    'API v2 — notes' => 'api-v2--notes',
    'foo_bar-baz' => 'foo_bar-baz',
] as $in => $want) {
    same($want, Markdown::slug($in), "slug of \"$in\"");
}

// Text revealed later is more transparent.
$now = 1_000_000_000_000;
$rs = new RevealState();
$rs->marks = [[0, $now - 250_000_000], [5, $now - 150_000_000], [8, $now - 20_000_000]];
$f = $rs->fadeAt($now, false, null);
check($f(1) > $f(6) && $f(6) > $f(9), 'opacities decrease with the time revealed');
same($f(9), $f(100), 'text after the last mark is as transparent as it');

// Sentences end at a period and a space, a question mark, an ideographic full stop, a line's end; not before the space comes.
foreach ([
    ['Pi is 3.14 today. Next', strlen('Pi is 3.14 today. ')],
    ['He said "go." Then', strlen('He said "go." ')],
    ['Really? Yes', strlen('Really? ')],
    ['一句话。下一句', strlen('一句话。')],
    ["- an item\n- next", strlen("- an item\n")],
    ['Not done yet', -1],
    ['Ends here.', -1],
] as [$s, $want]) {
    same($want, RevealState::unitEnd($s, 0, strlen($s), RevealUnit::BySentence), "the sentence of \"$s\" ends");
}

// By sentence, only complete sentences show while more is coming; all once done.
$now = 0;
$text = '';
$done = false;
$o = new Options(reveal: new Reveal(RevealUnit::BySentence, catchUp: 0.001));
$h = new Headless(
    function (Context $c) use (&$text, &$done, $o) {
        $done ? Markdown::view($c, $text, $o) : Markdown::stream($c, $text, $o);
    },
    600,
    400,
);
$h->rt->clock = function () use (&$now) {
    return $now;
};
$text = 'First sentence here. Second one is still';
for ($k = 0; $k < 10; $k++) {
    $now += 10_000_000;
    $h->frame(1);
}
same('First sentence here.', implode('', $h->texts()), 'streaming shows the complete sentence');
$done = true;
for ($k = 0; $k < 10; $k++) {
    $now += 10_000_000;
    $h->frame(1);
}
same($text, implode('', $h->texts()), 'done, it shows all');

check(
    ViewState::linkAllowed('https://go.dev', false)
    && !ViewState::linkAllowed('/docs', false)
    && ViewState::linkAllowed('/docs', true)
    && !ViewState::linkAllowed('//evil', true),
    'links allowed without onLink',
);

// Copying as Markdown where its syntax cuts the selection.
$rv = function (string $src) {
    $root = null;
    $h = new Headless(
        function (Context $c) use ($src, &$root) {
            $root = Markdown::view($c, $src);
        },
        700,
        3000,
    );
    $h->frame();
    return [$h, $h->rt->local($root->id, fn() => null)];
};
$elemOf = function (ViewState $st, int $block): int {
    foreach ($st->elems as $e) {
        if ($e[1] === $block) {
            return $e[0];
        }
    }
    throw new \RuntimeException("no node of block $block");
};
$paraText = fn(ViewState $st, int $i) => implode('', array_map(fn($pc) => implode('', array_map(
    fn($s) => $s->text,
    $pc[1],
)), $st->paras[$i]['p']->pieces));
$part = fn(int $id, string $text, int $from, int $to) => new \MyPHP\UI\SelectedText($id, $text, $from, $to);

[, $st] = $rv('foo *bar* baz');
same('foo bar baz', $paraText($st, 1), 'emphasis: the text');
same(
    'foo ',
    $st->copyMarkdown([$part($elemOf($st, 1), 'foo bar baz', 0, 4)]),
    'a selection ending before emphasis copies no stray closer',
);

[$h] = $rv('foo *bar* baz');
$n = $h->byText('foo bar baz');
$y = $n->y + ($n->h / 2);
$found = false;
for ($dx = 10; $dx < 40 && !$found; $dx += 0.5) {
    [$h] = $rv('foo *bar* baz');
    $n = $h->byText('foo bar baz');
    $h->press($n->x + 0.5, $y);
    $h->drag($n->x + $dx, $y);
    $h->release($n->x + $dx, $y);
    $h->input->push(['edit', 'copy']);
    $h->frame();
    if (($h->rt->readClipboard)() !== 'foo ') {
        continue;
    }
    $found = true;
    $h->shortcut('c', Key::COMMAND | Key::SHIFT);
    same('foo ', ($h->rt->readClipboard)(), 'dragged over "foo ", copied as Markdown');
}
check($found, 'a drag selected "foo "');

[, $st] = $rv('Tom &amp; Jerry *ran* home');
same('Tom & Jerry ran home', $paraText($st, 1), 'an entity: the text');
same(
    'Jerry',
    $st->copyMarkdown([$part($elemOf($st, 1), 'Tom & Jerry ran home', 6, 11)]),
    'a selection after an entity maps to its source',
);

[, $st] = $rv("para\n- item\n");
same(
    'para',
    $st->copyMarkdown([$part($elemOf($st, 1), 'para', 0, 4)]),
    'a paragraph selected to its end copies no next line',
);

$lines = array_map(fn($i) => "line$i", range(0, 39));
[, $st] = $rv("```\n" . implode("\n", $lines) . "\n```\n");
$chunk = implode("\n", array_slice($lines, 0, 32));
same(
    implode("\n", array_slice($lines, 1, 31)),
    $st->copyMarkdown([$part($elemOf($st, 1), $chunk, 6, mb_strlen($chunk))]),
    'lines 1 to 32 of a 40-line block copy those',
);

$src = "[foo]\n";
$grown = null;
$h = new Headless(
    function (Context $c) use (&$src) {
        Markdown::view($c, $src);
    },
    700,
    3000,
);
$h->frame();
check(in_array('[foo]', $h->texts(), true), 'an undefined reference shows as text');
$src = "[foo]\n\n[foo]: https://go.dev\n";
$h->frame();
[$whole] = $rv($src);
same(implode('|', $whole->texts()), implode('|', $h->texts()), 'a paragraph becomes a link once its reference comes');

$now = 0;
$frames = 0;
$o = new Options(reveal: new Reveal(RevealUnit::ByLine));
$h = new Headless(
    function (Context $c) use (&$frames, $o) {
        $frames++;
        Markdown::stream($c, 'Hello world, no newline yet', $o);
    },
    600,
    400,
);
$h->rt->clock = function () use (&$now) {
    return $now;
};
$h->frame();
$now += 400_000_000;
$h->frame(1);
check(!$h->rt->needsFrame, 'by line, waiting for a line end asks for no more frames');

$opened = [];
[$h] = $rv('[a](calc) [b](\\\\\\\\evil\\\\share\\\\x.exe)');
$h->rt->openURL = function (string $u) use (&$opened) {
    $opened[] = $u;
};
$h->clickText('a');
$h->clickText('b');
same([], $opened, 'links without a scheme open nothing outside a router');

$th = Theme::resolve(new Theme(text: [0xc80000, 1.0]), Theme::defaultTheme(\MyPHP\UI\Theme::light()));
same($th->text, $th->headings[0]->color, "a heading's color follows the text's");

[, $st] = $rv('x `hello world` y');
same(
    '`world`',
    $st->copyMarkdown([$part($elemOf($st, 1), $paraText($st, 1), 8, 13)]),
    'part of a code span copies inside its ticks',
);

[, $st] = $rv('1\\. first thing *here*');
same('first', $st->copyMarkdown([$part($elemOf($st, 1), $paraText($st, 1), 3, 8)]), 'after an escape');

[, $st] = $rv("| a | b |\n|---|---|\n| 1 | 2 |\n");
$cell = 0;
for ($i = 1; $i < $st->doc->len(); $i++) {
    $b = $st->doc->block($i);
    if (
        $b->kind === \MyPHP\UI\Markdown\Parser\Block::TABLE_CELL
        && substr($st->doc->source(), $b->start, $b->end - $b->start) === '1'
    ) {
        $cell = $i;
    }
}
same('1', $st->copyMarkdown([$part($elemOf($st, $cell), '1', 0, 1)]), 'a cell selected whole copies itself');

[, $st] = $rv("- foo\n\n\t\tbar\n");
$code = 0;
for ($i = 1; $i < $st->doc->len(); $i++) {
    if ($st->doc->block($i)->kind === \MyPHP\UI\Markdown\Parser\Block::CODE_BLOCK) {
        $code = $i;
    }
}
[$line] = $st->doc->line($code, 0);
$len = mb_strlen($line);
same(
    'ba',
    $st->copyMarkdown([$part($elemOf($st, $code), $line, $len - 3, $len - 1)]),
    'a code line with a tab partly taken by indentation',
);

// An image loads in a fiber of its own: its description shows while the loader waits, the window is asked to draw again once it is done, and the image shows.
$asked = [];
$o = new Options(loadImage: function (string $url) use (&$asked) {
    $asked[] = $url;
    \MyPHP\Native\Fibers::sleep(0.01); // a loader that waits, as Image's decoding does off the main thread
    return \MyPHP\UI\SVG::parse('<svg viewBox="0 0 20 10"><rect width="20" height="10" fill="red"/></svg>');
});
$h = $view('![a red box](box.svg)', $o);
$redrawn = 0;
$h->rt->requestFrame = function () use (&$redrawn) {
    $redrawn++;
};
$h->frame();
check($hasText($h, 'a red box'), 'the description shows while the image loads');
$h->frame();
same(['box.svg'], $asked, 'the image is loaded once');
\MyPHP\Native\Fibers::drain();
same(1, $redrawn, 'the window is asked to draw again once it loaded');
$h->frame();
check(!$hasText($h, 'a red box'), 'the image shows in place of its description');

// An image wider than the view: at most as wide, keeping its aspect (the reference implementation's MaxWidthPercent(100) and AspectRatio), in the first frame it shows.
$o = new Options(
    loadImage: fn(string $url) => \MyPHP\UI\SVG::parse(
        '<svg viewBox="0 0 2000 1000"><rect width="2000" height="1000" fill="red"/></svg>',
    ),
);
$h = $view('![wide](wide.svg)', $o, 400, 600);
$h->frame();
\MyPHP\Native\Fibers::drain();
$h->frame();
$imgOf = function (Node $n) use (&$imgOf): ?Node {
    if ($n->kind === Node::IMAGE) {
        return $n;
    }
    foreach ($n->kids as $k) {
        if (($r = $imgOf($k)) !== null) {
            return $r;
        }
    }
    return null;
};
$wide = $imgOf($h->root);
check($wide !== null, 'the wide image shows');
[, , $iw, $ih] = $h->rect($wide);
check($iw <= 400 && $iw > 300 && abs($ih - ($iw / 2)) < 0.5, "fitted to the view, its aspect kept: $iw × $ih");

// Math within text drawn by the app (Options::$inlineMath, the reference implementation's 610df69 math_test.go): objects in links and strong text too, as TeX where it makes none; copied as its source.
$math = new class {
    public array $asked = [], $sizes = [], $drawn = [];

    public function options(): Options
    {
        return new Options(extensions: \MyPHP\UI\Markdown\Parser\Extensions::DEFAULT
        | \MyPHP\UI\Markdown\Parser\Extensions::DOLLAR_MATH, inlineMath: function (string $tex, float $size) {
            $this->asked[] = $tex;
            $this->sizes[] = $size;
            return $tex === 'bad' ? null : new \MyPHP\UI\Markdown\InlineObject(20, 10, 6, function (
                    \MyPHP\UI\Painter $p,
                    array $r,
                ) use ($tex) {
                    $this->drawn[$tex] = $r;
                });
        });
    }
};
$mv = function (string $src, Options $o) {
    $root = null;
    $h = new Headless(
        function (Context $c) use ($src, $o, &$root) {
            $root = Markdown::view($c, $src, $o);
        },
        700,
        3000,
    );
    $h->frame();
    $h->paint();
    return [$h, $h->rt->local($root->id, fn() => null)];
};
[$h, $st] = $mv(
    "Let \$x_i\$ be **big \$y\$**, [see \$z\$](https://go.dev) and \$bad\$ or \\(w\\).\n\n# Head \$h\$\n",
    $math->options(),
);
same('Let ￼ be big ￼, see ￼ and bad or ￼.', $paraText($st, 1), 'math as objects, and as TeX where none is made');
foreach (['x_i', 'y', 'z', 'w', 'h'] as $tex) {
    $r = $math->drawn[$tex] ?? null;
    check($r !== null && $r[2] == 20 && $r[3] == 16, "$tex drawn in its box: " . json_encode($r));
}
check(
    !isset($math->drawn['bad'])
    && in_array('bad', $h->texts(), true) === false
    && str_contains(implode('', $h->texts()), 'bad'),
    'bad shown as TeX',
);
foreach ($math->asked as $k => $tex) {
    check(
        $tex === 'h' ? $math->sizes[$k] > $st->th->fontSize : $math->sizes[$k] == $st->th->fontSize,
        "$tex asked at {$math->sizes[$k]}, the size of the text around it",
    );
}
same($math->drawn['x_i'][1], $math->drawn['y'][1], 'on the baseline of their line');

$math = new $math();
[, $st] = $mv("Let \$x_i\$ be **big \$y\$** or \\(w\\) — café.\n", $math->options());
$text = $paraText($st, 1);
$k = $elemOf($st, 1);
same(
    'Let $x_i$ be big $y$ or \(w\) — café.',
    $st->copyText([$part($k, $text, 0, mb_strlen($text))]),
    'copied whole, the math as its source',
);
foreach ([
    [4, 7,  '$x_i$ b',          '$x_i$ b'],
    [2, 5,  't $x_i$',          't $x_i$'],
    [4, 5,  '$x_i$',            '$x_i$'],
    [9, 19, 'big $y$ or \(w\)', '**big $y$** or \(w\)'],
] as [$from, $to, $plain, $md]) {
    same($plain, $st->copyText([$part($k, $text, $from, $to)]), "runes $from to $to copied");
    same($md, $st->copyMarkdown([$part($k, $text, $from, $to)]), 'and as Markdown');
}

$math = new $math();
$o = $math->options();
$o->reveal = new Reveal(RevealUnit::AtOnce, fade: -1);
$h = new Headless(
    function (Context $c) use ($o) {
        Markdown::stream($c, 'Costs $5, so $x_i', $o);
    },
    600,
    400,
);
$h->frame();
check(
    end($math->asked) === 'x_i' && !str_contains(implode(' ', $math->asked), '5'),
    'streaming, math a dollar leaves open asked for, healed; money as text: ' . json_encode($math->asked),
);
check(in_array('Costs $5, so ￼', $h->texts(), true), 'shows ' . json_encode($h->texts(), JSON_UNESCAPED_UNICODE));

[, $st] = $mv(
    "Let \$x_i\$ be.\n",
    new Options(extensions: \MyPHP\UI\Markdown\Parser\Extensions::DEFAULT
    | \MyPHP\UI\Markdown\Parser\Extensions::DOLLAR_MATH),
);
same("Let \u{FFFC} be.", $paraText($st, 1), 'native math is the default');
[, $st] = $mv('已知$x^2$与$2x+1$，求$\frac{1}{\sqrt{2}}$。价格 $5 和 $20。', new Options());
same("已知\u{FFFC}与\u{FFFC}，求\u{FFFC}。价格 $5 和 $20。", $paraText($st, 1), 'Chinese prose, numeric expressions and prices');
[, $st] = $mv('公式 $\unsupported{x}$。', new Options());
same('公式 \unsupported{x}。', $paraText($st, 1), 'unknown commands preserve the source');

// Options::$anchor: the view scrolls to the heading when the document first shows, again when $anchorVersion changes, and when another document replaces it; not every frame.
$anchorView = function (string &$source, Options $o, ?\MyPHP\UI\ScrollState &$scroll): Headless {
    return new Headless(
        function (Context $c) use (&$source, $o, &$scroll): void {
            $c->disableAnimations();
            $n = $c->scroll()->fill();
            $scroll = $n->scroll;
            Markdown::view($c, $source, $o);
            $c->end();
        },
        400,
        160,
    );
};
$scroll = null;
$o = new Options(anchor: '#target');
$source = "# Intro\n\n" . str_repeat("A paragraph before the destination.\n\n", 30) . "# Target\n\nDestination.\n";
$h = $anchorView($source, $o, $scroll);
$h->frame(3);
check($scroll->y > 0, 'the anchor shows its heading as the document first shows');
$scroll->y = 0;
$h->frame(3);
same(0.0, $scroll->y, 'an anchor unchanged does not scroll again');
$o->anchorVersion++;
$h->frame(3);
check($scroll->y > 0, 'a new version scrolls to the same anchor again');
$scroll->y = 0;
$source =
    "# Another document\n\n"
    . str_repeat("Different text before the target.\n\n", 20)
    . "# Target\n\nNew destination.\n";
$h->frame(3);
check($scroll->y > 0, 'another document scrolls to the anchor');

// onLink keeps getting #a-heading links, and scrolls to the heading by setting $anchor.
$clicked = [];
$opened = [];
$o = new Options();
$o->onLink = function (string $dest) use (&$clicked, $o): void {
    $clicked[] = $dest;
    if (str_starts_with($dest, '#')) {
        $o->anchor = $dest;
    }
};
$source =
    "[Jump](#target) [File](next.md)\n\n"
    . str_repeat("A paragraph before the destination.\n\n", 30)
    . "# Target\n\nDestination.\n";
$h = $anchorView($source, $o, $scroll);
$h->rt->openURL = function (string $url) use (&$opened) {
    $opened[] = $url;
};
$h->frame(3);
$h->clickText('File');
$h->frame();
$h->clickText('Jump');
$h->frame(3);
same([['next.md', '#target'], []], [$clicked, $opened], 'onLink gets both, nothing opens');
check($scroll->y > 0, 'the anchor onLink set shows its heading');

// Theme::$linkWeight: link text no lighter than it, code in a link too, which keeps the code face and wash; code outside links its own weight.
$o = new Options(theme: new Theme(linkWeight: 500));
$root = null;
$h = new Headless(
    function (Context $c) use ($o, &$root) {
        $root = Markdown::view($c, 'Read [the `x.go` docs](https://example.com) and `y.go`.', $o);
    },
    400,
    100,
);
$h->frame();
$st = $h->rt->local($root->id, fn() => null);
$found = [];
foreach ($st->paras as $p) {
    foreach ($p['p']->pieces as $pc) {
        foreach ($pc[1] as $sp) {
            $found[$sp->text] = $sp;
        }
    }
}
$th = $st->th;
same(500, $found['the ']->weight ?? null, 'link text weighs the link weight');
same(
    [$th->codeFont, $th->codeBackground, 500],
    [
        $found['x.go']->font ?? null,
        [$found['x.go']->background ?? null, $found['x.go']->backgroundAlpha ?? null],
        $found['x.go']->weight ?? null,
    ],
    'code in a link: the code face and wash, at the link weight',
);
check(
    ($found['y.go']->font ?? null) === $th->codeFont && ($found['y.go']->weight ?? null) !== 500,
    'code outside a link: its own weight',
);
