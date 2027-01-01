<?php

// Modifiers that were accepted and did nothing, as SwiftUI's now: zIndex, scrollIndicators,
// scrollDismissesKeyboard, accessibilityHidden, listRowBackground, listRowInsets, listRowSeparator,
// scrollContentBackground, presentationCornerRadius, presentationDragIndicator; and no declarative
// modifier that only returns $this, which an app calls to no effect and no error.
declare(strict_types=1);

namespace MyPHP\Tests;

use MyPHP\UI\{Content, Context, Node};

require_once __DIR__ . '/../src/UI/Declarative/functions.php';

/** All nodes under $n, depth first. @return list<Node> */
function modifiersNodes(Node $n): array
{
    $out = [$n];
    foreach ($n->kids as $k) {
        array_push($out, ...modifiersNodes($k));
    }
    return $out;
}

// No modifier of the declarative views is an empty body: each one does what it says, or is not there.
foreach (glob(__DIR__ . '/../src/UI/Declarative/*.php') as $file) {
    preg_match_all(
        '/public function (\w+)\([^)]*\)\s*:\s*static\s*\{\s*return \$this;\s*\}/',
        (string) file_get_contents($file),
        $m,
    );
    same([], $m[1], basename($file) . ': modifiers that do nothing');
}

// zIndex: over the views beside it as they paint, in their order where it is equal; the layout keeps their order.
$h = new Headless(fn(Context $c) => Content::render(fn() => ZStack()(
    Text('A')->frame(width: 100, height: 100)->zIndex(1),
    Text('B')->frame(width: 100, height: 100),
    Text('C')->frame(width: 100, height: 100),
), $c), 300, 300);
$root = $h->frame(2);
$zstack = array_values(array_filter(modifiersNodes($root), fn(Node $n) => $n->zOrdered))[0] ?? null;
same(
    ['B', 'C', 'A'],
    array_map(fn(Node $k) => modifiersNodes($k)[count(modifiersNodes($k)) - 1]->text, $zstack?->paintOrder() ?? []),
    'A of zIndex 1 paints over B and C, which keep their order',
);
same(
    ['A', 'B', 'C'],
    array_map(fn(Node $k) => modifiersNodes($k)[count(modifiersNodes($k)) - 1]->text, $zstack?->kids ?? []),
    'the layout\'s order unchanged',
);

// scrollIndicators: no bars on the axis named; scrollContentBackground: a Form's own background gone.
$h = new Headless(fn(Context $c) => Content::render(fn() => VStack()(
    ScrollView()(Text('Down'))->scrollIndicators(\ScrollIndicatorVisibility::hidden)->accessibilityLabel('down'),
    ScrollView(\Axis::horizontal)(Text('Across'))
        ->scrollIndicators(\ScrollIndicatorVisibility::hidden)
        ->accessibilityLabel('across'),
    ScrollView(\Axis::horizontal)(Text('Across2'))
        ->scrollIndicators(\ScrollIndicatorVisibility::never, axes: \Axis::horizontal)
        ->accessibilityLabel('across2'),
    ListView([1, 2])(fn(int $i) => Text("Row $i"))
        ->scrollIndicators(\ScrollIndicatorVisibility::hidden)
        ->accessibilityLabel('rows'),
), $c), 300, 600);
$h->frame(2);
same(
    [true, false, true, true],
    [
        $h->byLabel('down')?->hideScrollbars,
        $h->byLabel('across')?->hideScrollbars,
        $h->byLabel('across2')?->hideScrollbars,
        $h->byLabel('rows')?->hideScrollbars,
    ],
    'bars hidden on the vertical axis by default, on the horizontal one when named',
);
$form = fn(?\Visibility $v) => new Headless(
    fn(Context $c) => Content::render(fn() => ($v === null
        ? Form()(Section()(Text('X')))
        : Form()(Section()(Text('X')))->scrollContentBackground($v))->accessibilityLabel('form'), $c),
    390,
    400,
);
$shown = $form(null);
$shown->rt->touch = true;
$shown->frame(2);
$hidden = $form(\Visibility::hidden);
$hidden->rt->touch = true;
$hidden->frame(2);
check($shown->byLabel('form')?->color !== null, 'a Form paints its grouped background');
same(null, $hidden->byLabel('form')?->color, 'scrollContentBackground(.hidden): none');

// scrollDismissesKeyboard: a finger scrolling the scroll view takes the focus from the field (the keyboard goes),
// at once, or as it reaches the keyboard's top; by default it does not.
$scrolled = function (?\ScrollDismissesKeyboardMode $mode, float $fingerY): bool {
    $v = new class {
        public string $text = '';
    };
    $body = fn() => VStack()(
        TextField('Name', text: $v->text),
        ScrollView()(...array_map(fn(int $i) => Text("Line $i")->frame(height: 40), range(1, 40))),
    );
    $h = new Headless(
        function (Context $c) use ($body, $mode): void {
            $c->keyboard = 300.0;
            Content::render($mode === null ? $body : fn() => $body()->scrollDismissesKeyboard($mode), $c);
        },
        390,
        800,
    );
    $h->rt->touch = true;
    $h->frame(2);
    $h->clickLabel('Name');
    check($h->focused()?->label === 'Name', 'the field has the keyboard');
    $h->input->push(['scroll', 200.0, 300.0, 0.0, -30.0, true]); // a finger's, precise, over the scroll view
    if ($fingerY !== 300.0) {
        $h->input->push(['scroll', 200.0, $fingerY, 0.0, -30.0, true]);
    } // on, the finger down there
    $h->input->push(['scrollEnd']);
    $h->frame(2);
    return $h->focused()?->label !== 'Name';
};
same(
    [false, true, false, true, false],
    [
        $scrolled(null, 300.0),
        $scrolled(\ScrollDismissesKeyboardMode::immediately, 300.0),
        $scrolled(\ScrollDismissesKeyboardMode::interactively, 300.0),
        $scrolled(\ScrollDismissesKeyboardMode::interactively, 520.0),
        $scrolled(\ScrollDismissesKeyboardMode::never, 300.0),
    ],
    'scrolled: by default it keeps the keyboard; immediately it closes it; interactively only as the finger scrolling it reaches the keyboard (500 down), past the scroll view',
);

// accessibilityHidden: shown, not read, nor taken into a container's label.
$h = new Headless(fn(Context $c) => Content::render(fn() => VStack()(
    Text('Read'),
    Text('Decoration')->accessibilityHidden(),
    HStack()(Text('Kept'), Text('Dropped')->accessibilityHidden())->accessibilityLabel('')->onTapGesture(fn() => null),
    VStack()(Text('Inner'))->accessibilityHidden(),
), $c), 300, 300);
$h->frame(2);
$read = array_map(fn($n) => $n->label, $h->rt->automationTree()[0]->nodes);
check(
    in_array('Read', $read, true) && !in_array('Decoration', $read, true) && !in_array('Inner', $read, true),
    'hidden texts are not read: ' . json_encode($read),
);
check($h->byText('Decoration') !== null && $h->byText('Inner') !== null, 'but they show');
// A split view's source list takes accessibilityHidden as it takes opacity and allowsHitTesting: its column is not read, and it is the same list.
$side = new \stdClass();
$side->page = 'inbox';
$side->hidden = false;
$h = new Headless(fn(Context $c) => Content::render(fn() => NavigationSplitView(
    sidebar: ListView(selection: $side->page)(
        Label('Inbox', systemImage: 'tray')->tag('inbox'),
        Label('Sent', systemImage: 'paperplane')->tag('sent'),
    )->accessibilityHidden($side->hidden),
    detail: Text('Detail'),
), $c), 600, 300);
$h->frame(2);
$count = static function (Node $n) use (&$count): int {
    return 1 + array_sum(array_map($count, $n->kids));
};
$shown = [$count($h->root), in_array('Sent', array_map(fn($n) => $n->label, $h->rt->automationTree()[0]->nodes), true)];
$side->hidden = true;
$h->frame(2);
$read = array_map(fn($n) => $n->label, $h->rt->automationTree()[0]->nodes);
same(
    [[$shown[0], true], false, false, true, true],
    [
        $shown,
        in_array('Inbox', $read, true),
        in_array('Sent', $read, true),
        in_array('Detail', $read, true),
        $h->byText('Sent') !== null && $count($h->root) === $shown[0],
    ],
    'a sidebar hidden from assistive technology is not read, the detail is, and the sidebar is built as it was',
);

// listRowBackground, listRowInsets, listRowSeparator: of a row of a Form's section and of a ListView's.
$h = new Headless(fn(Context $c) => Content::render(fn() => Form()(Section()(
    Text('Plain')->accessibilityLabel('plain'),
    Text('Red')->listRowBackground(Color(\Color::rgb(0xff0000)))->accessibilityLabel('red'),
    Text('Tight')
        ->listRowInsets(new \EdgeInsets(top: 2, leading: 40, bottom: 2, trailing: 0))
        ->accessibilityLabel('tight'),
    Text('Behind')
        ->listRowBackground(Text('Under'))
        ->listRowSeparator(\Visibility::hidden)
        ->accessibilityLabel('behind'),
    Text('Last'),
)), $c), 390, 600);
$h->rt->touch = true;
$h->theme = \MyPHP\UI\Theme::phone(false);
$h->frame(2);
$cell = fn(string $label) => array_values(array_filter(modifiersNodes($h->frame(1)), fn(Node $n) => in_array(
    $h->byLabel($label),
    $n->kids,
    true,
)))[0] ?? null;
same(0xff0000, $cell('red')?->color, 'a color row background is the cell\'s');
same(
    [[2.0, 0.0, 2.0, 40.0], 40.0],
    [$cell('tight')?->sides(), $h->rect($h->byLabel('tight'))[0] - $h->rect($cell('tight'))[0]],
    'the row\'s insets in place of the cell\'s padding (11 by 16), its height the cell\'s least',
);
$behind = $cell('behind');
same(
    ['Under', true],
    [$behind?->kids[0]?->text, $behind?->kids[0]?->absolute],
    'a view row background under the content, as large as the cell',
);
same(Node::SEPARATOR_ABOVE | Node::SEPARATOR_BELOW, $behind?->hideSeparators, 'its separators hidden');
$hairlines = function (Headless $h): int {
    $list = $h->paint();
    $n = 0;
    for ($i = 0; $i < $list->n; $i++) {
        if ($list->buf[($i * 16) + 3] > 0 && $list->buf[($i * 16) + 3] <= 1.0 && $list->buf[($i * 16) + 2] > 200) {
            $n++;
        }
    }
    return $n;
};
same(2, $hairlines($h), 'five rows, four lines between them, the two by the row that hides its own gone');
$h = new Headless(fn(Context $c) => Content::render(fn() => ListView(range(1, 4))(fn(int $i) => $i === 3
    ? Text("Row $i")->listRowSeparator(\Visibility::hidden, edges: \Edge::top)
    : Text("Row $i")), $c), 390, 600);
$h->rt->touch = true;
$h->theme = \MyPHP\UI\Theme::phone(false);
$h->frame(2);
same(3, $hairlines($h), 'a list\'s rows: a line under each, but the one above the row that hides it');

// presentationCornerRadius, presentationDragIndicator: of the view a sheet presents.
$sheet = function (?float $radius, ?\Visibility $grabber): array {
    $s = new class {
        public bool $open = true;
    };
    $h = new Headless(
        fn(Context $c) => Content::render(
            function () use ($s, $radius, $grabber) {
                $content = Text('In the sheet')->frame(height: 300); // tall enough that the corners are not fitted to it
                if ($radius !== null) {
                    $content = $content->presentationCornerRadius($radius);
                }
                if ($grabber !== null) {
                    $content = $content->presentationDragIndicator($grabber);
                }
                return Text('Page')->sheet(isPresented: $s->open, content: fn() => $content);
            },
            $c,
        ),
        390,
        800,
    );
    $h->rt->touch = true;
    $h->frame(10);
    $grabbers = count(array_filter(modifiersNodes($h->frame(1)), fn(Node $n) => $n->fw == 36.0 && $n->fh == 5.0));
    $list = $h->paint();
    $radii = [];
    for ($i = 0; $i < ($list->n - 1); $i++) {
        if (
            fmod($list->buf[($i * 16) + 9], \MyPHP\UI\DisplayList::KIND_STRIDE) == 14.0
            && $list->buf[($i * 16) + 2] >= 370
        ) {
            $radii[] = round($list->buf[($i + 1) * 16], 1);
        }
    }
    return [$grabbers, $radii];
};
[$g0, $r0] = $sheet(null, null);
[$g1, $r1] = $sheet(12.0, \Visibility::hidden);
same([1, 0], [$g0, $g1], 'a phone\'s sheet has a grabber; presentationDragIndicator(.hidden) none');
check(
    in_array(32.0, $r0, true) && in_array(12.0, $r1, true) && !in_array(32.0, $r1, true),
    'its corners the system\'s 32, or presentationCornerRadius\'s: ' . json_encode([$r0, $r1]),
);

// scrollClipDisabled: content hanging outside a ScrollView's frame paints unclipped and receives clicks.
$clipCase = function (bool $unclipped): array {
    $s = new class {
        public bool $tapped = false;
    };
    $h = new Headless(fn(Context $c) => Content::render(function () use ($unclipped, $s) {
        $sv = ScrollView()(
            Button('Bear', action: function () use ($s): void {
                $s->tapped = true;
            })
                ->frame(width: 60, height: 60)
                ->offset(y: -30),
        )
            ->frame(width: 200, height: 100)
            ->accessibilityLabel('sv');
        return VStack()(Spacer()->frame(height: 80), $unclipped ? $sv->scrollClipDisabled() : $sv);
    }, $c), 300, 300);
    $h->frame(2);
    $list = $h->paint();
    $clipY = $list->buf[(1 * 16) + 13]; // quad 1 (the button's box) clip y
    $bear = $h->byText('Bear');
    $sv = $h->byLabel('sv');
    $r = $h->rect($bear);
    $svR = $h->rect($sv);
    // Click 10pt above the ScrollView's top edge (inside the button shifted by offset(y: -30)).
    $h->click($r[0] + ($r[2] / 2), $svR[1] - 10);
    return [$sv?->scrollUnclipped, $clipY, $s->tapped];
};
[$u0, $clipY0, $tap0] = $clipCase(false);
[$u1, $clipY1, $tap1] = $clipCase(true);
same([false, true], [$u0, $u1], 'scrollClipDisabled sets scrollUnclipped on the scroll container');
check($clipY0 > 0 && !$tap0, 'clipped by default: quad clip is constrained to ScrollView and top half ignores clicks');
same(
    [0.0, true],
    [$clipY1, $tap1],
    'scrollClipDisabled(): quad clip stays at window root (0) and top half above ScrollView takes clicks',
);

// A symbol takes the foreground's opacity, not its color alone, as SwiftUI's: foregroundStyle(\Color::primary->opacity(0.68)) dims it,
// in a plain button's label too (a browser's toolbar icons and close buttons showed at full white).
$dimmed = new Headless(
    fn() => VStack()(
        Image(systemName: 'xmark')->foregroundStyle(\Color::primary->opacity(0.68)),
        Button(
            action: fn() => null,
            label: Image(systemName: 'arrow.left')->foregroundStyle(\Color::primary->opacity(0.25)),
        )->buttonStyle(\ButtonStyle::plain),
        Image(systemName: 'link'),
    ),
    300,
    200,
);
$dimmed->frame(2);
$symbolAlphas = [];
$collect = function (\MyPHP\UI\Node $n) use (&$collect, &$symbolAlphas): void {
    if ($n->kind === \MyPHP\UI\Node::IMAGE && $n->image !== null) {
        $symbolAlphas[] = round($n->alpha, 2);
    }
    foreach ($n->kids as $k) {
        $collect($k);
    }
};
$collect($dimmed->root);
same(
    [0.68, 0.25, 1.0],
    $symbolAlphas,
    'a symbol takes the opacity of its foregroundStyle, in a plain button too; none, it is opaque',
);
unset($dimmed, $collect);

// Opposite local directions in the same tree must not share the wrong cached chevron.
$navigationIcons = static fn() => HStack()(
    Image(systemName: 'chevron.backward'),
    Image(systemName: 'chevron.forward'),
    Image(systemName: 'arrow.left'),
    Image(systemName: 'arrow.right'),
);
$directions = new Headless(fn() => VStack()(
    $navigationIcons()->environment(layoutDirection: \LayoutDirection::leftToRight),
    $navigationIcons()->environment(layoutDirection: \LayoutDirection::rightToLeft),
));
$directions->frame(2);
$images = [];
foreach (modifiersNodes($directions->root) as $node) {
    if ($node->kind === Node::IMAGE) {
        $images[] = $node->image;
    }
}
check(
    count($images) === 8 && $images[0] !== $images[1] && $images[0] === $images[5] && $images[1] === $images[4],
    'backward and forward follow the local layout direction',
);
check(
    count($images) === 8 && $images[2] !== $images[3] && $images[2] === $images[6] && $images[3] === $images[7],
    'physical arrows keep their direction',
);
unset($navigationIcons, $directions, $images, $node);

// cornerRadius cuts what the view holds to its corners, as SwiftUI's (it rounded only its own background, a child's square
// corner showing past it); clipped() cuts to its rectangle.
$cut = new Headless(fn(Context $c) => Content::render(fn() => VStack(spacing: 0)(
    VStack(spacing: 0)(Text('a'))
        ->background(\Color::gray)
        ->cornerRadius(6)
        ->id('rounded'),
    VStack(spacing: 0)(Text('b'))->clipped()->id('clipped'),
    VStack(spacing: 0)(Text('c'))->background(\Color::gray)->id('plain'),
), $c), 200, 200);
$cut->frame(2);
$cutNodes = [];
$cutWalk = function (\MyPHP\UI\Node $n) use (&$cutWalk, &$cutNodes): void {
    if ($n->kind === \MyPHP\UI\Node::CONTAINER && count($n->kids) === 1 && $n->kids[0]->kind === \MyPHP\UI\Node::TEXT) {
        $cutNodes[$n->kids[0]->text] = $n;
    }
    foreach ($n->kids as $k) {
        $cutWalk($k);
    }
};
$cutWalk($cut->root);
same(
    [[6.0, true], [0.0, true], [0.0, false]],
    array_map(fn(string $t) => [$cutNodes[$t]->radius, $cutNodes[$t]->clip !== 0], ['a', 'b', 'c']),
    'cornerRadius rounds and clips what it holds; clipped() clips to the rectangle; neither, nothing is cut',
);
unset($cut, $cutNodes, $cutWalk);

// A stroke in SwiftUI's dashes (StrokeStyle(dash: [7, 10])) draws them: along the outline, inside the edge as a strokeBorder,
// square-ended; with none given, a dashed border keeps the engine's own even dashes.
$dashLane = new Headless(fn(Context $c) => Content::render(fn() => ZStack()(
    RoundedRectangle(cornerRadius: 12)
        ->stroke(\Color::white, style: new \MyPHP\UI\Declarative\StrokeStyle(lineWidth: 2, dash: [7, 10]))
        ->frame(width: 100, height: 60),
), $c), 200, 200);
$dashLane->frame(2);
$dashNode = null;
$dashFind = function (\MyPHP\UI\Node $n) use (&$dashFind, &$dashNode): void {
    if ($n->borderStyle === \MyPHP\UI\BorderStyle::Dashed) {
        $dashNode = $n;
    }
    foreach ($n->kids as $k) {
        $dashFind($k);
    }
};
$dashFind($dashLane->root);
same([7.0, 10.0], $dashNode?->borderDash, 'a stroke keeps the dashes and gaps it was given');
$dashPaths = [];
$dashList = new \MyPHP\UI\DisplayList(
    \FFI::cdef()->new('float[' . (4096 * 16) . ']'),
    4096,
    \FFI::cdef()->new('float[' . (16 * 16) . ']'),
    16,
);
$dashList->pushClip(0, 0, 2000, 2000);
$dashList->pathQuad = function (\MyPHP\UI\Path $p, float $w) use (&$dashPaths): array {
    $dashPaths[] = [$p, $w];
    return [];
};
\MyPHP\UI\Painter::paint($dashNode, $dashList, new Metrics(), \MyPHP\UI\Theme::dark());
$dashB = $dashPaths === [] ? null : $dashPaths[0][0]->bounds();
same(
    [1, 2.0, [7.0, 10.0], \MyPHP\UI\Path::CAP_BUTT],
    [count($dashPaths), $dashPaths[0][1] ?? null, $dashPaths[0][0]->dash ?? null, $dashPaths[0][0]->cap ?? null],
    'it is stroked as a path 2pt wide in those dashes, square-ended',
);
same(
    [$dashNode->x + 1, $dashNode->y + 1, $dashNode->x + 99, $dashNode->y + 59],
    $dashB === null ? null : [round($dashB[0], 2), round($dashB[1], 2), round($dashB[2], 2), round($dashB[3], 2)],
    'its line runs inside the edge, as a strokeBorder\'s',
);
$dashNode->borderStyle(\MyPHP\UI\BorderStyle::Dashed);
$dashPaths = [];
\MyPHP\UI\Painter::paint($dashNode, $dashList, new Metrics(), \MyPHP\UI\Theme::dark());
same(0, count($dashPaths), 'a dashed border given no dashes keeps the engine\'s own');
unset($dashLane, $dashNode, $dashFind, $dashPaths, $dashList, $dashB);

// macOS's semantic colors, as SwiftUI's Color(nsColor:): NSColor's values in Aqua and Dark Aqua, those with an alpha of their own
// carrying it (labelColor 0.847, controlColor 0.247 in the dark only), times an opacity asked for.
$nsLight = \MyPHP\UI\Theme::light();
$nsDark = \MyPHP\UI\Theme::dark();
same(
    [0xffffff, 0x1e1e1e, 0xffffff, 0x1e1e1e, 0xf6f6f6, 0x282828],
    [
        \Color::controlBackgroundColor->resolve($nsLight),
        \Color::controlBackgroundColor->resolve($nsDark),
        \Color::windowBackgroundColor->resolve($nsLight),
        \Color::windowBackgroundColor->resolve($nsDark),
        \Color::underPageBackgroundColor->resolve($nsLight),
        \Color::underPageBackgroundColor->resolve($nsDark),
    ],
    'NSColor\'s backgrounds, light and dark, as AppKit gives them',
);
same(
    [0.847, 0.498, 0.549, 1.0, 0.247, 1.0],
    [
        \Color::labelColor->opacityIn($nsLight),
        \Color::secondaryLabelColor->opacityIn($nsLight),
        \Color::secondaryLabelColor->opacityIn($nsDark),
        \Color::controlColor->opacityIn($nsLight),
        \Color::controlColor->opacityIn($nsDark),
        \Color::controlBackgroundColor->opacityIn($nsDark),
    ],
    'and the alpha each has of its own, light or dark',
);
$nsLane = new Headless(fn(Context $c) => Content::render(fn() => VStack(spacing: 0)(
    Rectangle()
        ->fill(\Color::labelColor->opacity(0.5))
        ->frame(width: 20, height: 20)
        ->id('ns-label'),
    Color(\Color::controlBackgroundColor)->frame(width: 20, height: 20)->id('ns-control'),
), $c), 200, 200);
$nsLane->frame(2);
$nsFills = [];
$nsWalk = function (\MyPHP\UI\Node $n) use (&$nsWalk, &$nsFills): void {
    if ($n->color !== null && round($n->w) == 20.0) {
        $nsFills[] = [$n->color, round($n->bgAlpha, 4)];
    }
    foreach ($n->kids as $k) {
        $nsWalk($k);
    }
};
$nsWalk($nsLane->root);
same(
    [[0xffffff, round(0.847 * 0.5, 4)], [0x1e1e1e, 1.0]],
    $nsFills,
    'in the dark, a fill in labelColor at half opacity shows its own alpha times it; controlBackgroundColor is opaque',
);
unset($nsLight, $nsDark, $nsLane, $nsFills, $nsWalk);
