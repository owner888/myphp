<?php

// The declarative views, as SwiftUI's (docs/swiftui.md): stacks, text, buttons running their actions, a toggle
// and a field bound to the state, Each keeping rows by id, modifiers in order (a padding after a background pads
// outside it), the environment flowing down, onAppear and onDisappear, keyboardShortcut.
declare(strict_types=1);

namespace MyPHP\Tests;

use Alignment,
    Axis,
    Binding,
    ButtonRole,
    ButtonStyle,
    Color,
    DatePickerComponents,
    Edge,
    Font,
    GeometryProxy,
    GridItem,
    HorizontalAlignment,
    KeyEquivalent,
    ListStyle,
    NavigationSplitViewVisibility,
    PickerStyle,
    ScrollViewProxy,
    ToggleStyle,
    ToolbarPlacement,
    TruncationMode,
    UnitPoint,
    View,
    Visibility;
use MyPHP\UI\{Content, Context, Key, Node};

require_once __DIR__ . '/../src/UI/Declarative/functions.php';
require __DIR__ . '/../src/UI/Declarative/functions.php'; // regression: plain `require` (as Composer autoload.files uses) must be idempotent
check(
    function_exists('array_first') && function_exists('array_last'),
    'Declarative/functions.php loads PHP 8.4 array_first/array_last polyfills for Composer apps',
);

// SwiftUI ButtonStyle.bordered and ButtonStyle.borderedProminent share identical outer height (plain title and icon+title).
$btnCheck = new Headless(fn(Context $c) => Content::render(fn() => HStack(spacing: 8)(
    Button('15m', action: fn() => null)->buttonStyle(\ButtonStyle::bordered),
    Button('15m', action: fn() => null)->buttonStyle(\ButtonStyle::borderedProminent),
    Button('Sync', action: fn() => null, systemImage: 'arrow.clockwise')->buttonStyle(\ButtonStyle::bordered),
), $c), 400, 100);
$btnCheck->frame(2);
$rowKids = $btnCheck->root->kids[0]->kids;
same(
    $btnCheck->rect($rowKids[0])[3],
    $btnCheck->rect($rowKids[1])[3],
    'bordered and borderedProminent buttons have identical height',
);
same(
    $btnCheck->rect($rowKids[0])[2],
    $btnCheck->rect($rowKids[1])[2],
    'bordered and borderedProminent buttons with same text have identical width',
);
same(
    $btnCheck->rect($rowKids[0])[3],
    $btnCheck->rect($rowKids[2])[3],
    'icon+title bordered button matches plain button height',
);

// Full-screen hiddenInset NavigationSplitView / TabView(.sidebarAdaptable) keeps sidebar header, toggle, navigationTitle and toolbar visible.
$fsApp = new class {
    public string $tab = 'lab';
};
$fsH = new Headless(
    function (Context $c) use ($fsApp): void {
        $c->titleBar = ['height' => 48.0, 'left' => 8.0, 'right' => 0.0, 'controls' => 24.0];
        Content::render(fn() => TabView(selection: $fsApp->tab)(
            Tab('Lab', systemImage: 'chart.xyaxis.line', value: 'lab')(
                Text('Body')->navigationTitle('Backtest Lab')->toolbar(Button('Sync', systemImage: 'arrow.clockwise')),
            ),
            Tab('Sweep', systemImage: 'cpu', value: 'sweep')(Text('Sweep')),
        )->tabViewStyle(\TabViewStyle::sidebarAdaptable), $c);
    },
    1470,
    923,
);
$fsH->frame(2);
check(
    $fsH->byText('Backtest Lab') !== null && $fsH->byLabel('Hide Sidebar') !== null && $fsH->byLabel('Sync') !== null,
    'full-screen hiddenInset keeps navigationTitle, sidebar toggle and toolbar',
);
check($fsH->rect($fsH->byText('Lab'))[1] >= 48.0, 'full-screen sidebar items start below the 48pt unified toolbar row');

// iPadOS & Android Pad HIG TabView(.sidebarAdaptable) parity:
// 1) Landscape tablet respects status-bar safeArea[0] = 24pt, uses >=44pt touch rows, and shows Hide Sidebar;
// 2) Tapping Hide Sidebar morphs into the Floating Top Capsule Tab Bar with a leading Show Sidebar button;
// 3) Tapping Show Sidebar on the top capsule expands back into the Sidebar!
$ipadApp = new class {
    public string $tab = 'lab';
};
$ipadH = new Headless(
    function (Context $c) use ($ipadApp): void {
        $c->safeArea = [24.0, 0.0, 20.0, 0.0];
        Content::render(fn() => TabView(selection: $ipadApp->tab)(
            Tab('Lab', systemImage: 'chart.xyaxis.line', value: 'lab')(
                Text('Body')->navigationTitle('Backtest Lab')->toolbar(Button('Sync', systemImage: 'arrow.clockwise')),
            ),
            Tab('Sweep', systemImage: 'cpu', value: 'sweep')(Text('Sweep')),
        )->tabViewStyle(\TabViewStyle::sidebarAdaptable), $c);
    },
    1180,
    820,
);
$ipadH->rt->touch = true;
$ipadH->theme = \MyPHP\UI\Theme::phone(true);
$ipadH->frame(2);
check(
    $ipadH->byLabel('Hide Sidebar') !== null && $ipadH->rect($ipadH->byLabel('Hide Sidebar'))[1] >= 24.0,
    'iPadOS/Android Pad sidebar toggle clears 24pt status bar safeArea',
);
check(
    $ipadH->rect($ipadH->byText('Backtest Lab'))[1] >= 24.0,
    'iPadOS/Android Pad detail navigationTitle clears 24pt status bar safeArea',
);
$findKey = function (\MyPHP\UI\Node $n, string $k) use (&$findKey): ?\MyPHP\UI\Node {
    if ($n->key === $k) {
        return $n;
    }
    foreach ($n->kids as $ch) {
        if (($f = $findKey($ch, $k)) !== null) {
            return $f;
        }
    }
    return null;
};
$dense = new Headless(
    fn() => NavigationSplitView(
        ListView(selection: $ipadApp->tab)(
            Label('Default', systemImage: 'tray')->tag('lab')->frame(height: 36),
            Label('Condensed', systemImage: 'folder')
                ->tag('dense')
                ->controlSize(\ControlSize::small)
                ->font(\Font::system(13))
                ->frame(height: 36),
        ),
        Text('Detail'),
    ),
    1024,
    768,
);
$dense->rt->touch = true;
$dense->theme = \MyPHP\UI\Theme::phone(false);
$dense->frame(3);
$normalRow = $findKey($dense->root, 'item:lab');
$smallRow = $findKey($dense->root, 'item:dense');
same(44.0, $dense->rect($normalRow)[3], 'regular tablet rows keep their touch minimum');
same(36.0, $dense->rect($smallRow)[3], 'an explicit small row honors its frame');
same(16.0, $dense->rect($smallRow->kids[0])[2], 'small row uses the compact source-list icon');
$dense->clickText('Condensed');
$dense->frame(3);
same('dense', $ipadApp->tab, 'small row retains tagged selection');
$ipadApp->tab = 'lab';
$labRow = $findKey($ipadH->root, 'item:lab');
$findKey = null;
check(
    $labRow !== null && $ipadH->rect($labRow)[3] >= 44.0,
    'iPadOS/Android Pad sidebar item meets 44pt touch target height',
);
$ipadH->clickLabel('Hide Sidebar');
$ipadH->frame(3);
check(
    $ipadH->byLabel('Show Sidebar') !== null && $ipadH->rect($ipadH->byText('Sweep'))[0] > 260.0,
    'iPadOS/Android Pad collapsing sidebar morphs into centered floating top capsule tab bar',
);
$ipadH->clickLabel('Show Sidebar');
$ipadH->frame(3);
check(
    $ipadH->byLabel('Hide Sidebar') !== null && $ipadH->rect($ipadH->byText('Sweep'))[0] < 260.0,
    'iPadOS/Android Pad tapping Show Sidebar on top capsule restores sidebar',
);

// A plain root split is inside Content's safe area, not in the window padding.
$padSplitState = new class {
    public string $selected = 'one';
    public \NavigationSplitViewVisibility $visibility = \NavigationSplitViewVisibility::automatic;
};
$padSplit = new Headless(
    static function (Context $c) use ($padSplitState): void {
        $c->safeArea = [32.0, 0.0, 20.0, 0.0];
        Content::render(fn() => NavigationSplitView(
            sidebar: ListView(selection: $padSplitState->selected)(Text('One')->tag('one')),
            detail: Text('Page')->navigationTitle('Browser'),
            columnVisibility: $padSplitState->visibility,
        ), $c);
    },
    1032,
    1376,
);
$padSplit->rt->touch = true;
$padSplit->frame();
$toggle = $padSplit->byLabel('Hide Sidebar');
check($toggle !== null && $padSplit->rect($toggle)[1] >= 32.0, 'root split toggle stays below the UIKit status bar');
$padSplit->clickLabel('Hide Sidebar');
$padSplit->frame();
$toggle = $padSplit->byLabel('Show Sidebar');
check($toggle !== null && $padSplit->rect($toggle)[1] >= 32.0, 'collapsed split toggle stays in the detail toolbar');

// A plain list of explicit views should not gain an inset card on collapse.
foreach ([\ListStyle::automatic, \ListStyle::plain] as $style) {
    $cells = new Headless(
        Content::view(
            fn() => ListView()(Section('Topics')(Text('One'), Text('Two')))
                ->listStyle($style)
                ->scrollContentBackground(\Visibility::hidden),
        )->view,
        390,
        844,
    );
    $cells->theme = \MyPHP\UI\Theme::phone(false);
    $cells->rt->touch = true;
    $cells->frame(2);
    $section = array_find(
        $cells->root->kids[0]->kids,
        static fn($n) => $n->role === \MyPHP\UI\Role::GROUP,
    );
    $rows = $section->kids[1];
    $plain = $style === \ListStyle::plain;
    same($plain ? null : $cells->theme->groupSurface, $rows->color, 'only grouped sections paint a card');
    same($plain ? 390.0 : 358.0, $cells->rect($rows)[2], 'plain sections fill the list width');
    check($cells->byText('Topics') !== null && $cells->byText('Two') !== null, 'section title and rows remain');
}

// Sidebar symbols use the same compact pitch. A different glyph must not shift its neighbors.
$icons = new Headless(
    Content::view(fn() => NavigationSplitView(
        sidebar: ListView()(Text('Items'))
            ->navigationSplitViewColumnWidth(260)
            ->toolbar(
                Button('Earlier', action: fn() => null, systemImage: 'arrow.left'),
                Button('Later', action: fn() => null, systemImage: 'arrow.right'),
                Button('Add', action: fn() => null, systemImage: 'plus'),
            ),
        detail: Text('Detail'),
    ))->view,
    960,
    780,
);
foreach ([false, true] as $touch) {
    $icons->rt->touch = $touch;
    $icons->theme = $touch ? \MyPHP\UI\Theme::phone(false) : \MyPHP\UI\Theme::light();
    $icons->frame(3);
    check(
        $icons->byText('Earlier') === null && $icons->byText('Later') === null,
        'both arrow buttons retain accessible titles without laying out fallback text',
    );
    $pitch = $icons->middle($icons->byLabel('Later'))[0] - $icons->middle($icons->byLabel('Earlier'))[0];
    check(abs($pitch - 34) <= 1, "sidebar toolbar pitch follows compact metrics: $pitch");
    check(abs($icons->middle($icons->byLabel('Add'))[0] - 240) <= 1, 'last item is aligned to the trailing edge');
}

// Both axes are window-local. A compact height also collapses a split.
$reading = new class extends \MyPHP\UI\Declarative\View {
    public ?string $selection = 'one';

    protected function build(Context $c, \MyPHP\UI\Declarative\Env $env): ?Node
    {
        $width = $env->horizontalSizeClass?->name ?? 'none';
        $height = $env->verticalSizeClass?->name ?? 'none';
        $layout = $env->navigationSplitViewCollapsed() ? 'stack' : 'split';
        return NavigationSplitView(
            sidebar: ListView(selection: $this->selection)(Text('Document')->tag('one')),
            detail: Text("$width/$height/$layout"),
        )->render($c, $env);
    }
};
$sized = new Headless(Content::view(fn() => $reading)->view);
foreach ([
    [true,  600, 500,  'regular/regular/split', true],
    [true,  599, 840,  'compact/regular/stack', false],
    [true,  920, 499,  'regular/compact/stack', false],
    [true,  390, 380,  'compact/compact/stack', false],
    [true,  768, 1024, 'regular/regular/split', true],
    [false, 540, 490,  'none/none/split',       true],
] as [$touch, $sized->w, $sized->h, $caption, $split]) {
    $sized->rt->touch = $touch;
    $sized->frame(3);
    check($sized->byText($caption) !== null, "window environment reports $caption");
    same($split, $sized->byText('Document') !== null, 'split and environment agree after resize');
    same('one', $reading->selection, 'changing size class preserves selection');
}

// Unlike the usual headless runtime, an actual touch host has a Window
// reference but cannot open the desktop flyout window.
$touchWindow = new \ReflectionClass(\MyPHP\Window::class)->newInstanceWithoutConstructor();
$touchPanel = (object) ['visible' => false, 'used' => 0];
$touchUI = new Headless(
    Content::view(fn() => Button('Options', action: fn() => $touchPanel->visible = true)->popover(
        isPresented: $touchPanel->visible,
        content: fn() => Button('Use option', action: function () use ($touchPanel): void {
            ++$touchPanel->used;
            $touchPanel->visible = false;
        }),
    ))->view,
    1024,
    768,
);
$touchUI->rt->touch = true;
$touchUI->rt->window = \WeakReference::create($touchWindow);
$touchUI->frame(2);
$touchUI->clickLabel('Options');
$touchUI->frame(2);
check($touchUI->byLabel('Use option') !== null, 'attached touch window presents popover inside its frame');
$touchUI->click(12, 12);
$touchUI->frame(2);
check(!$touchPanel->visible && $touchPanel->used === 0, 'an outside press dismisses without choosing');
$touchUI->clickLabel('Options');
$touchUI->frame(2);
$touchUI->clickLabel('Use option');
$touchUI->frame(2);
same(1, $touchPanel->used, 'touch popover action delivered once');
check($touchUI->byLabel('Use option') === null, 'closing the touch popover removes its content');

// A declarative flyout takes the content's size even at a wider anchor.
$panelState = (object) ['open' => true, 'width' => 168.0];
$anchored = new Headless(
    Content::view(fn() => Button('Wide anchor', action: static function () {})
        ->frame(width: 300)
        ->popover(
            isPresented: $panelState->open,
            content: fn() => Text('Panel')->padding(8)->frame(width: $panelState->width, height: 96),
        ))->view,
    860,
    720,
);
$anchored->rt->touch = true;
$anchored->rt->window = \WeakReference::create($touchWindow);
foreach ([168.0, 340.0] as $width) {
    $panelState->width = $width;
    $anchored->frame(2);
    $panel = array_find($anchored->root->kids, static fn($n) => $n->role === \MyPHP\UI\Role::POPUP);
    same(
        [$width, 96.0],
        array_slice($anchored->rect($panel), 2),
        'popover follows content, not anchor or theme insets',
    );
}

// A tagged source list in a compact stack must still choose its detail,
// including when sections, actions and tagged data are interleaved.
$mixed = new class {
    public ?int $selected = null;
    public int $actions = 0;
};
$mixedUI = new Headless(
    Content::view(fn() => NavigationSplitView(
        sidebar: ListView(selection: $mixed->selected)(
            Button('Add', action: fn() => ++$mixed->actions),
            Section(header: 'Pages')(
                Text('Locked')->tag(4)->disabled(true),
                Label('Draft', systemImage: 'doc')->tag(7),
            ),
        )->navigationTitle('Documents'),
        detail: Text(verbatim: 'Page ' . $mixed->selected)
            ->navigationTitle('Document with a very long title that will not fit')
            ->toolbar(
                Menu('Options', systemImage: 'ellipsis.circle')(Button('Edit')),
                Button('Share', systemImage: 'square.and.arrow.up'),
                Button('Close', systemImage: 'xmark'),
            ),
    )->bottomAccessory(fn() => Button('Manage', action: fn() => ++$mixed->actions)))->view,
    390,
    844,
);
$mixedUI->rt->touch = true;
$mixedUI->theme = \MyPHP\UI\Theme::phone(false);
// The toolbar travels with its page. Finish the slide before testing its hit regions.
$settleRoute = static function (Headless $ui): void {
    $at = $ui->rt->now + 1_000_000_000;
    $ui->rt->clock = static fn(): int => $at;
    $ui->frame(1);
};
$mixedUI->frame(3);
$mixedUI->clickText('Add');
$mixedUI->frame(3);
same([1, null], [$mixed->actions, $mixed->selected], 'compact split action is not a selection');
$mixedUI->clickLabel('Manage');
$mixedUI->frame(3);
same([2, null], [$mixed->actions, $mixed->selected], 'compact bottom accessory is actionable without selection');
$mixedUI->clickText('Locked');
$mixedUI->frame(3);
same(null, $mixed->selected, 'compact split keeps disabled tags disabled');
$mixedUI->clickText('Draft');
$mixedUI->frame(3);
$settleRoute($mixedUI);
same(7, $mixed->selected, 'compact section row keeps its integer tag');
check($mixedUI->byText('Page 7') !== null, 'tag choice pushes the detail');
check($mixedUI->byLabel('Manage') === null, 'sidebar accessory does not cover the compact detail');
[$backX, , $backW, $backH] = $mixedUI->rect($mixedUI->byLabel('Back'));
[$titleX, , $titleW] = $mixedUI->rect($mixedUI->byText('Document with a very long title that will not fit'));
[$menuX] = $mixedUI->rect($mixedUI->byLabel('Options'));
[$cx, $cy, $cw, $ch] = $mixedUI->rect($mixedUI->byLabel('Close'));
$buttons = $mixedUI->rt->toolbarButtons;
$closeId = array_find_key(
    $buttons,
    static fn(array $r) => (
        $r[0] <= $cx
        && $r[1] <= $cy
        && ($r[0] + $r[2]) >= ($cx + $cw)
        && ($r[1] + $r[3]) >= ($cy + $ch)
    ),
);
check(
    $closeId !== null && $buttons[$closeId][0] > ($titleX + $titleW),
    'repeat taps cover Close but not the toolbar title',
);
check(
    $backW === 44.0 && $backH === 44.0 && $titleX >= ($backX + $backW + 8) && ($titleX + $titleW + 8) <= $menuX,
    "compact Back keeps 44 pt and title clearance ($backX,$backW; $titleX,$titleW; $menuX)",
);
$mixedUI->clickLabel('Back');
$settleRoute($mixedUI);
$mixedUI->frame(3);
same(null, $mixed->selected, 'compact Back reveals the tagged list');
check(
    $closeId !== null && !isset($mixedUI->rt->toolbarButtons[$closeId]),
    'popping a page removes the repeat-tap region',
);
check($mixedUI->byLabel('Manage') !== null, 'compact Back restores the accessory');
$mixedUI->w = 1024;
$mixedUI->frame(3);
$mixedUI->clickText('Draft');
$mixedUI->frame(3);
same(7, $mixed->selected, 'widening restores regular tagged choice');

$many = new class {
    public array $ids = [];
};
$multiSplit = new Headless(
    Content::view(fn() => NavigationSplitView(
        sidebar: ListView(selection: $many->ids)(Text('Item')->tag(12)),
        detail: Text('Detail'),
    ))->view,
    390,
    844,
);
$multiSplit->rt->touch = true;
$multiSplit->frame(3);
$multiSplit->clickText('Item');
$settleRoute($multiSplit);
$multiSplit->frame(3);
same([12], $many->ids, 'compact tagged selection retains an array binding');
$multiSplit->clickLabel('Back');
$multiSplit->frame(3);
same([], $many->ids, 'Back clears an array selection to an empty array');

// Windows & Linux desktop HIG parity (no hiddenInset traffic lights: titleBar height == 0, touch == false):
// Still renders the macOS-HIG 44pt unified toolbar, navigationTitle, toolbar actions, and Hide/Show Sidebar toggle!
$winLinApp = new class {
    public string $tab = 'lab';
};
$winLinH = new Headless(
    function (Context $c) use ($winLinApp): void {
        $c->titleBar = ['height' => 0.0, 'left' => 0.0, 'right' => 0.0];
        Content::render(fn() => TabView(selection: $winLinApp->tab)(
            Tab('Lab', systemImage: 'chart.xyaxis.line', value: 'lab')(
                Text('Body')->navigationTitle('Backtest Lab')->toolbar(Button('Sync', systemImage: 'arrow.clockwise')),
            ),
            Tab('Sweep', systemImage: 'cpu', value: 'sweep')(Text('Sweep')),
        )->tabViewStyle(\TabViewStyle::sidebarAdaptable), $c);
    },
    1180,
    780,
);
$winLinH->frame(2);
check(
    $winLinH->byLabel('Hide Sidebar') !== null
    && $winLinH->byText('Backtest Lab') !== null
    && $winLinH->byLabel('Sync') !== null,
    'Windows/Linux desktop renders macOS-HIG sidebar toggle, navigationTitle, and toolbar',
);
[$toggleX, $toggleY] = $winLinH->middle($winLinH->byLabel('Hide Sidebar'));
$winLinH->hover($toggleX, $toggleY);
$winLinH->frame(3);
check($winLinH->byLabel('Hide Sidebar') !== null, 'hovering over the sidebar toggle does not collapse it');
$winLinH->clickLabel('Hide Sidebar');
$winLinH->frame(6);
usleep(300_000);
$winLinH->frame(3);
check(
    $winLinH->byLabel('Show Sidebar') !== null && $winLinH->rect($winLinH->byText('Body'))[0] < 50.0,
    'Windows/Linux Hide Sidebar collapses sidebar and glides Show Sidebar to toolbar leading',
);

$s = new class {
    public int $n = 0;
    public bool $wifi = false;
    public string $name = 'Ada';
    public array $todos = [['id' => 7, 'title' => 'Milk'], ['id' => 9, 'title' => 'Bread']];
    public array $seen = [];
    public bool $showExtra = true;
};
$body = function () use ($s) {
    return VStack(spacing: 12)(
        Text("Count {$s->n}")->font(Font::title),
        HStack()(
            Button('Add', action: function () use ($s) {
                $s->n++;
            })->keyboardShortcut(KeyEquivalent::upArrow, modifiers: []),
            Button('Reset', action: function () use ($s) {
                $s->n = 0;
            })->disabled($s->n === 0),
        ),
        Toggle('Wi-Fi', isOn: $s->wifi),
        TextField('Name', text: $s->name),
        Each($s->todos, id: 'id')(fn(array $t) => Text($t['title'])),
        $s->showExtra
            ? Text('Extra')->onAppear(function () use ($s) {
                $s->seen[] = 'appear';
            })->onDisappear(function () use ($s) {
                $s->seen[] = 'disappear';
            }) : null,
        Text('Boxed')->background(Color::blue)->padding(10),
        Group()(Text('In a group'))->foregroundStyle(Color::red),
    );
};
$h = new Headless(fn(Context $c) => Content::render($body, $c), 500, 600);
$h->frame();
check(
    $h->byText('Count 0') !== null && $h->byText('Milk') !== null && $h->byText('Bread') !== null,
    'the views: ' . json_encode($h->texts()),
);
$h->clickText('Add');
$h->frame();
same(1, $s->n, "a Button's action runs on a click");
$h->up();
$h->frame();
same(2, $s->n, 'and on its keyboardShortcut');
check($h->byText('Count 2') !== null, 'the body built again from the state');
$h->clickLabel('Wi-Fi');
$h->frame();
check($s->wifi, 'a Toggle sets the property it is bound to');
$h->clickLabel('Name');
$h->shortcut('a', \MyPHP\UI\Key::COMMAND);
$h->type('Grace');
$h->frame();
same('Grace', $s->name, 'a TextField writes the string it is bound to');
$s->name = 'Linus';
$h->frame();
$h->frame();
check($h->byLabel('Name')?->edit?->text === 'Linus', 'and shows what the app sets it to');
same(['appear'], $s->seen, 'onAppear the first frame');
$h->frame();
same(['appear'], $s->seen, 'once while it shows');
$s->showExtra = false;
$h->frame();
$h->frame();
same(['appear', 'disappear'], $s->seen, 'onDisappear once it is gone');
$boxed = $h->byText('Boxed');
$outer = null;
$walk = function (Node $n) use (&$walk, $boxed, &$outer) {
    foreach ($n->kids as $k) {
        if ($k === $boxed) {
            $outer = $n;
        }
        $walk($k);
    }
};
$walk($h->root);
check(
    $boxed->color !== null && $outer !== null && $outer->color === null && $outer->sides()[0] === 10.0,
    'a padding after a background pads outside it: a box around the text, the text colored',
);
check(
    in_array($h->byText('In a group')->textStyle()->color, [0xff3b30, 0xff453a], true), // UIKit's red, light or dark
    'foregroundStyle flows down to the text in a group',
);
$order = array_values(array_filter($h->texts(), fn($t) => in_array($t, ['Milk', 'Bread'], true)));
$s->todos = array_reverse($s->todos);
$h->frame();
check(
    array_values(array_filter($h->texts(), fn($t) => in_array($t, ['Milk', 'Bread'], true))) === array_reverse($order),
    'Each follows the items as they move',
);

// Flexible views, as SwiftUI's: a NavigationStack beside a sidebar makes the HStack take the window; a fixed frame
// width wins over it. A NavigationLink in a list (plain and in Each) pushes its value; navigationDestination gets the
// path parameters by name and type; Back pops.
$nav = new class {
    public \NavigationPath $path;
    public array $notes = [1 => 'Groceries', 2 => 'Ideas'];

    public function __construct()
    {
        $this->path = new \NavigationPath();
    }
};
$h = new Headless(fn(Context $c) => Content::render(fn() => HStack(spacing: 0)(
    Text('Side')->frame(width: 120),
    NavigationStack(path: $nav->path)(
        ListView()(Section(header: 'Notes')(Each($nav->notes)(fn(string $title, int $id) => NavigationLink(
            $title,
            value: "/notes/$id",
        ))))
            ->navigationTitle('Notes'),
    )
        ->navigationDestination(for: '/notes/{id}', destination: fn(int $id) => Text(
            "Note $id is an int: " . get_debug_type($id),
        )),
), $c), 700, 400);
$h->frame(2);
check(
    $h->root->kids[0]->w === 700.0 && $h->root->kids[0]->h === 400.0,
    'an HStack around a NavigationStack takes the window: ' . $h->root->kids[0]->w . 'x' . $h->root->kids[0]->h,
);
$side = null;
$up = function (Node $n) use (&$up, &$side, $h): void {
    foreach ($n->kids as $k) {
        if ($k === $h->byText('Side')) {
            $side = $n;
        }
        $up($k);
    }
};
$up($h->root);
$up = null;
check(
    $side->w === 120.0 && $h->byText('Side')->w < 120.0,
    "a frame's width is a box around the text, as SwiftUI's, the text its own width",
);
$h->clickText('Ideas');
$settleRoute($h);
$h->frame(3);
same('/notes/2', $nav->path->path(), 'a NavigationLink of Each in a section pushes its value');
check($h->byText('Note 2 is an int: int') !== null, 'navigationDestination gets {id} as the int it asks for');
$h->clickLabel('Back');
$h->frame(3);
check($nav->path->isEmpty() && $h->byText('Groceries') !== null, 'Back pops to the list');

// Controls, as SwiftUI's, each writing its binding: Picker (tags of any type, a pop-up menu, a segmented control,
// radio buttons), Slider (stepped, int bound), Stepper, Toggle in a Menu, onChange (not the first frame, old and new),
// onHover, DisclosureGroup keeping its own state, ProgressView, a Form row leading a control with its title.
$ctl = new class {
    public string $flavor = 'vanilla';
    public int $size = 1;
    public string $mode = 'a';
    public int $volume = 50;
    public int $qty = 2;
    public bool $reverse = false;
    public array $changes = [];
    public array $hovers = [];
    public string $chosen = '';
};
$h = new Headless(fn(Context $c) => Content::render(fn() => VStack(spacing: 8)(
    Picker('Flavor', selection: $ctl->flavor)(Text('Vanilla')->tag('vanilla'), Text('Chocolate')->tag('chocolate')),
    Picker('Size', selection: $ctl->size)(Each(['S', 'M', 'L'])(fn(string $s, int $i) => Text($s)->tag($i)))
        ->pickerStyle(PickerStyle::segmented),
    Picker('Mode', selection: $ctl->mode)(Text('Mode A')->tag('a'), Text('Mode B')->tag('b'))->pickerStyle(
        PickerStyle::radioGroup,
    ),
    Slider(value: $ctl->volume, in: [0, 100], step: 10),
    Stepper('Quantity', value: $ctl->qty, in: [1, 3]),
    Menu('Actions')(
        Button('Rename', action: fn() => $ctl->chosen = 'rename'),
        Divider(),
        Toggle('Reverse', isOn: $ctl->reverse),
    ),
    Text("Size {$ctl->size}")
        ->onChange(of: $ctl->size, action: function ($old, $new) use ($ctl) {
            $ctl->changes[] = "{$old}→{$new}";
        })
        ->onHover(function (bool $over) use ($ctl) {
            $ctl->hovers[] = $over;
        }),
    DisclosureGroup('Advanced')(Text('Hidden inside')),
    ProgressView('Copying', value: 3, total: 4),
    Form()(Section()(Stepper('In a form', value: $ctl->qty, in: [1, 3]))),
), $c), 700, 900);
$h->frame(2);
$h->clickText('L');
$h->frame(2);
same(2, $ctl->size, 'a segmented Picker writes the tag of the segment clicked');
same(['1→2'], $ctl->changes, 'onChange runs with the old and the new value, not on the first frame');
$h->clickText('Mode B');
$h->frame(2);
same('b', $ctl->mode, 'a radioGroup Picker writes its tag');
// As radio buttons a choice can be any view, as SwiftUI's: a row of its button and the view, a click anywhere on it choosing it.
$rich = new class {
    public string $icon = 'one';
};
$hr = new Headless(fn(Context $c) => Content::render(fn() => Picker('Icon', selection: $rich->icon)(
    HStack(spacing: 8)(
        Rectangle()->fill(Color::red)->frame(width: 40, height: 40),
        VStack(alignment: HorizontalAlignment::leading)(Text('First'), $rich->icon === 'one' ? Text('Current') : null),
    )->tag('one'),
    HStack(spacing: 8)(
        Rectangle()->fill(Color::blue)->frame(width: 40, height: 40),
        VStack(alignment: HorizontalAlignment::leading)(Text('Second'), $rich->icon === 'two' ? Text('Current') : null),
    )->tag('two'),
)->pickerStyle(PickerStyle::radioGroup), $c), 400, 300);
$hr->frame(2);
$radios = [];
$todo = [$hr->root];
while ($todo !== []) {
    $nd = array_pop($todo);
    if ($nd->kind === \MyPHP\UI\Node::RADIO) {
        $radios[] = $nd;
    }
    foreach ($nd->kids as $k) {
        $todo[] = $k;
    }
}
same(
    [2, 1],
    [count($radios), count(array_filter($radios, fn($r) => $r->on))],
    'a radioGroup of views: a button for each, the one chosen on',
);
$hr->clickText('Second');
$hr->frame(2);
same(
    ['two', true],
    [
        $rich->icon,
        $hr->byText('Current') !== null && $hr->rect($hr->byText('Current'))[1] > $hr->rect($hr->byText('First'))[1],
    ],
    'a click on a choice view chooses it',
);
unset($hr, $rich, $radios, $todo);
check($h->byLabel('Flavor') !== null, 'a menu Picker shows, labeled by its title');
check($h->byText('Hidden inside') === null, 'DisclosureGroup starts closed');
$h->clickText('Advanced');
$h->frame(2);
check($h->byText('Hidden inside') !== null, 'and opens on a click, keeping its own state');
$h->clickOn($h->byText('Size 2'));
$h->frame(2);
check(in_array(true, $ctl->hovers, true), 'onHover hears the pointer come over the view');
// onContinuousHover: every move over the view with where, in the view's points or the window's, then once as the pointer leaves.
$moves = new class {
    public array $local = [];
    public array $global = [];
};
$say = static fn(\MyPHP\UI\Declarative\HoverPhase $p): ?array => (
    $p->location === null ? null : [$p->location->x, $p->location->y]
);
$hc = new Headless(fn(Context $c) => Content::render(fn() => VStack(spacing: 0)(
    Spacer()->frame(width: 200, height: 40),
    Rectangle()
        ->fill(Color::red)
        ->frame(width: 200, height: 100)
        ->onContinuousHover(function (\MyPHP\UI\Declarative\HoverPhase $p) use ($moves, $say) {
            $moves->local[] = $say($p);
        })
        ->onContinuousHover(
            function (\MyPHP\UI\Declarative\HoverPhase $p) use ($moves, $say) {
                $moves->global[] = $say($p);
            },
            coordinateSpace: \CoordinateSpace::global,
        ),
)->frame(width: 200, height: 140), $c), 200, 140);
$hc->frame(2);
$hc->hover(30, 20);
$hc->frame(1);
same([], $moves->local, 'onContinuousHover says nothing while the pointer is elsewhere');
$hc->hover(30, 50);
$hc->hover(60, 90);
$hc->frame(2);
same(
    [[30.0, 10.0], [60.0, 50.0]],
    $moves->local,
    'it gives each place the pointer moves to over the view, from the view\'s top left, and none twice while it stands still',
);
same([[30.0, 50.0], [60.0, 90.0]], $moves->global, 'or in the window, in the global coordinate space');
$hc->hover(30, 20);
$hc->frame(2);
same([[30.0, 10.0], [60.0, 50.0], null], $moves->local, 'and ends once as the pointer leaves');
// Two onHover on one view each hear the pointer: they shared one memory of it, and the second heard nothing.
$twice = new class {
    public array $first = [];
    public array $second = [];
};
$ht = new Headless(fn(Context $c) => Content::render(fn() => VStack(spacing: 0)(
    Spacer()->frame(width: 200, height: 40),
    Rectangle()
        ->fill(Color::red)
        ->frame(width: 200, height: 100)
        ->onHover(function (bool $over) use ($twice) {
            $twice->first[] = $over;
        })
        ->onHover(function (bool $over) use ($twice) {
            $twice->second[] = $over;
        }),
)->frame(width: 200, height: 140), $c), 200, 140);
$ht->frame(2);
$ht->hover(30, 90);
$ht->frame(2);
$ht->hover(30, 20);
$ht->frame(2);
same(
    [[true, false], [true, false]],
    [$twice->first, $twice->second],
    'two onHover on one view both hear the pointer come and leave',
);
// onKeyPress: an action answering ignored leaves the key to the next view that asks, and to what a key no view took does.
$keys = new class {
    public array $heard = [];
    public bool $firstTakes = false;
    public bool $secondTakes = true;
    public int $closed = 0;
};
$hk = new Headless(fn(Context $c) => Content::render(fn() => VStack()(
    Text('under')->onKeyPress(\KeyEquivalent::escape, function () use ($keys) {
        $keys->heard[] = 'first';
        return $keys->firstTakes ? \KeyPressResult::handled : \KeyPressResult::ignored;
    }),
    Text('over')->onKeyPress(\KeyEquivalent::escape, function () use ($keys) {
        $keys->heard[] = 'second';
        return $keys->secondTakes ? \KeyPressResult::handled : \KeyPressResult::ignored;
    }),
    Button('Close', action: function () use ($keys) {
        $keys->closed++;
    })->keyboardShortcut(\KeyEquivalent::escape, modifiers: []),
), $c), 300, 200);
$hk->frame(2);
$hk->escape();
$hk->frame(2);
same(
    [['first', 'second'], 0],
    [$keys->heard, $keys->closed],
    'a key the first view ignores goes to the second, which takes it: the button\'s shortcut does not run',
);
$keys->heard = [];
$keys->firstTakes = true;
$hk->escape();
$hk->frame(2);
same([['first'], 0], [$keys->heard, $keys->closed], 'a key the first view takes goes no further');
$keys->heard = [];
$keys->firstTakes = false;
$keys->secondTakes = false;
$hk->escape();
$hk->frame(2);
same(
    [['first', 'second'], 1],
    [$keys->heard, $keys->closed],
    'a key both ignore is asked of each once, and then does what it would have: the button\'s shortcut',
);
$row = $h->byText('In a form');
check($row !== null && $h->rect($row)[0] < 120, 'in a Form, a control is led by its title at the start of the row');
$find = function (Node $n, \Closure $is) use (&$find): ?Node {
    if ($is($n)) {
        return $n;
    }
    foreach ($n->kids as $k) {
        if (($r = $find($k, $is)) !== null) {
            return $r;
        }
    }
    return null;
};
$stepper = $find($h->root, fn(Node $n) => $n->role === \MyPHP\UI\Role::STEPPER);
[$x, $y, $w, $hh] = $h->rect($stepper);
$h->click($x + (($w * 3) / 4), $y + ($hh / 2));
$h->frame(2);
same(3, $ctl->qty, "a Stepper's + half steps its value up");
$h->click($x + (($w * 3) / 4), $y + ($hh / 2));
$h->frame(2);
same(3, $ctl->qty, 'and not past the end of its range');
$slider = $find($h->root, fn(Node $n) => $n->kind === Node::SLIDER);
$find = null;
[$x, $y, $w, $hh] = $h->rect($slider);
$h->click($x + $w - 2, $y + ($hh / 2));
$h->frame(2);
check(
    $ctl->volume === 100 && is_int($ctl->volume),
    'a Slider bound to an int writes an int, by its step: ' . var_export($ctl->volume, true),
);
$h->clickText('Actions');
$h->frame();
same(['Rename', '-', 'Reverse'], $h->menuLabels(), "a Menu's Buttons, Divider and Toggle are its items");
$h->chooseMenuItem('Reverse');
$h->frame();
check($ctl->reverse, 'choosing a Toggle in a Menu switches it');
$h->clickText('Actions');
$h->frame();
$h->chooseMenuItem('Rename');
$h->frame();
same('rename', $ctl->chosen, 'choosing a Button in a Menu runs its action');
check($h->byText('Copying') !== null, 'ProgressView shows its title over its bar');

// NavigationSplitView: a sidebar of tagged Labels in Sections, bound to the page; a click chooses, the detail follows;
// a section folds; the split takes the window.
$app = new class {
    public ?string $page = 'inbox';
};
$h = new Headless(fn(Context $c) => Content::render(fn() => NavigationSplitView(
    sidebar: ListView(selection: $app->page)(
        Label('Inbox', systemImage: 'tray')->tag('inbox'),
        Section('Folders')(Text('Work')->tag('work'), Text('Travel')->tag('travel')),
    ),
    detail: Text("Showing {$app->page}"),
), $c), 800, 500);
$h->frame(2);
check($h->byText('Showing inbox') !== null, 'the detail shows the page the sidebar binds');
$h->clickText('Travel');
$h->frame(2);
same('travel', $app->page, 'a click on a sidebar item writes its tag');
check($h->byText('Showing travel') !== null, 'and the detail follows');
same([0.0, 0.0, 800.0, 500.0], $h->rect($h->root->kids[0]), 'the split view takes the window');
$h->clickText('Folders');
$h->frame(3);
check($h->byText('Work') === null, 'a section folds on a click on its title');
// A row of the app's in the sidebar, untagged, that chooses in its own action (onTapGesture), keeps its choice: the sidebar
// writes back only what its items choose, not the choice it started the frame with.
$own = new class {
    public ?string $page = '';
};
$h = new Headless(fn(Context $c) => Content::render(fn() => NavigationSplitView(
    sidebar: ListView(selection: $own->page)(
        Label('Inbox', systemImage: 'tray')->tag('inbox'),
        HStack()(Text('Pair'))->onTapGesture(function () use ($own): void {
            $own->page = 'pair';
        }),
    ),
    detail: Text("Showing {$own->page}"),
), $c), 800, 500);
$h->frame(2);
$h->clickText('Pair');
$h->frame(2);
same('pair', $own->page, 'a sidebar row choosing in its own action keeps its choice');
check($h->byText('Showing pair') !== null, 'and the detail follows it');
$h->clickText('Inbox');
$h->frame(2);
same('inbox', $own->page, 'a click on a tagged item still writes its tag');

// A field of lines (axis: vertical) and a TextEditor keep their caret and what is typed from frame to frame: their state
// is keyed by the text area they build, not a one-line field's id, which the runtime let go every frame.
$lines = new class {
    public string $a = '', $b = '';
};
$h = new Headless(fn(Context $c) => Content::render(fn() => VStack()(
    TextField('Lines', text: $lines->a, axis: Axis::vertical),
    TextEditor(text: $lines->b)->frame(width: 200, height: 80),
), $c), 500, 400);
$h->frame(2);
$areas = [];
$walk = function (Node $n) use (&$walk, &$areas) {
    if ($n->kind === Node::TEXTAREA) {
        $areas[] = $n;
    }
    foreach ($n->kids as $k) {
        $walk($k);
    }
};
$walk($h->root);
$walk = null;
$h->clickOn($areas[0]);
$h->type('one');
$h->frame(2);
$h->clickOn($areas[1]);
$h->type('two');
$h->frame(2);
same(['one', 'two'], [$lines->a, $lines->b], 'a field of lines and a TextEditor write what is typed');

// ScrollView(.horizontal) is as high as what it shows, inside a vertical ScrollView whose height has no end, and a
// Button with a label view has a button's face (bordered).
$h = new Headless(fn(Context $c) => Content::render(fn() => ScrollView()(VStack()(
    ScrollView(Axis::horizontal)(HStack()(Each(range(0, 40))(fn(int $i) => Text("Tag $i")))),
    Button(action: fn() => null, label: Text('A card'))->buttonStyle(ButtonStyle::bordered),
)), $c), 400, 300);
$h->frame(2);
check(
    $h->rect($h->byText('Tag 0'))[3] > 0 && $h->rect($h->byText('Tag 0'))[1] < 50,
    'a horizontal ScrollView shows its content inside a vertical one: ' . json_encode($h->rect($h->byText('Tag 0'))),
);
// What a horizontal ScrollView shows taking the height it is offered (columns with frame(maxHeight: .infinity)), it is as
// high as its room and they with it, as SwiftUI's; a LazyVStack's row that takes the width keeps it, whatever its alignment.
$tall = new Headless(fn(Context $c) => Content::render(fn() => ScrollView(Axis::horizontal)(HStack(spacing: 10)(
    Text('Column')->frame(width: 120)->frame(maxHeight: INF, alignment: Alignment::top),
    Text('Beside'),
)->padding(10)), $c), 400, 300);
$tall->frame(2);
same(
    [10.0, 142.0],
    [$tall->rect($tall->byText('Column'))[1], $tall->rect($tall->byText('Beside'))[1]],
    'a column asking for all the height reaches the top of the room; what is beside it sits in its middle',
);
$wide = new Headless(fn(Context $c) => Content::render(fn() => ScrollView()(LazyVStack(spacing: 2)(
    Text('Wide')->frame(maxWidth: INF, alignment: Alignment::leading)->padding(Edge::horizontal, 8),
    Text('Narrow'),
)), $c), 400, 300);
$wide->frame(2);
same(
    [8.0, 179.0],
    [$wide->rect($wide->byText('Wide'))[0], $wide->rect($wide->byText('Narrow'))[0]],
    'a row that takes the width is across the list, one that does not in its middle',
);

// Only three rows fit in this inset, even in a tall window. On resize
// the first layout can request another pass to fill the new viewport.
$insetHeight = (object) ['value' => 120];
$insetUI = new Headless(
    fn() => ScrollView()(LazyVStack(spacing: 0)(
        Each(range(1, 100))(fn(int $i) => Text(verbatim: "Inset $i")->frame(height: 40)),
    ))
        ->frame(height: $insetHeight->value),
    320,
    1400,
);
$insetUI->frame(3);
check(
    $insetUI->byText('Inset 3') !== null && $insetUI->byText('Inset 7') === null,
    'lazy rows overscan the inset, not the whole window',
);
$insetHeight->value = 800;
$insetUI->frame(1);
check($insetUI->byText('Inset 20') !== null, 'enlarging a short list fills the new viewport in one frame');
$insetHeight->value = 120;
$insetUI->frame(2);
check($insetUI->byText('Inset 7') === null, 'shrinking uses the new viewport again');

$card = $h->byText('A card');
$face = null;
$up = function (Node $n) use (&$up, $card, &$face): bool {
    foreach ($n->kids as $k) {
        if ($k === $card || $up($k)) {
            if ($face === null && $n->role === \MyPHP\UI\Role::BUTTON) {
                $face = $n;
            }
            return true;
        }
    }
    return false;
};
$up($h->root);
$up = null;
check(
    $face !== null && $face->bordered && $face->sides()[0] > 0,
    "a Button with a label view has a bordered button's face",
);

// Text without a catalog having its key: shown as it is, its ICU placeholders filled in the environment's language;
// Text(verbatim:) neither filled nor read as Markdown.
$h = new Headless(fn(Context $c) => Content::render(fn() => VStack()(
    Text('Hello, {name}!', ['name' => 'Ada']),
    Text('{n, plural, one {# file} other {# files}}', ['n' => 3]),
    Text(verbatim: '{n} **stays**'),
)->environment(locale: 'en'), $c), 400, 200);
$h->frame(2);
check(
    $h->byText('Hello, Ada!') !== null && $h->byText('3 files') !== null && $h->byText('{n} **stays**') !== null,
    'Text fills its placeholders, a plural too; verbatim shows as it is: ' . json_encode($h->texts()),
);

// focused($isFocused), as SwiftUI's FocusState: true moves the focus to the view, a click elsewhere makes it false;
// defaultFocus() focuses a view as it first shows.
$f = new class {
    public bool $a = false;
    public string $x = '', $y = '';
};
$h = new Headless(fn(Context $c) => Content::render(fn() => VStack()(
    TextField('First', text: $f->x)->defaultFocus(),
    TextField('Second', text: $f->y)->focused($f->a),
), $c), 400, 200);
$h->frame(2);
$fields = [];
$walk = function (Node $n) use (&$walk, &$fields) {
    if ($n->kind === Node::INPUT) {
        $fields[] = $n;
    }
    foreach ($n->kids as $k) {
        $walk($k);
    }
};
$walk($h->root);
$walk = null;
check($h->rt->focus === $fields[0]->id && !$f->a, 'defaultFocus focuses the first field as it shows');
$f->a = true;
$h->frame(2);
same($fields[1]->id, $h->rt->focus, 'focused(true) moves the focus to the second');
same($fields[1]->id, $h->rt->nativeFocusRequest, 'explicit native focus can reclaim a web view keyboard');
$f->a = false;
$h->frame(2);
same(null, $h->rt->focus, 'focused(false) explicitly resigns its own focus');
$f->a = true;
$h->frame(2);
same($fields[1]->id, $h->rt->focus, 'native focus can be requested again');
$h->clickOn($fields[0]);
$h->frame(2);
check(!$f->a, 'a click on the first makes the binding false');

// A view focused() gives the focus to, no control, has nothing for Return to press: it goes on to the window's
// shortcuts, as AppKit's default button takes it (a dialog's Return); a focused button still takes it.
$g = new class {
    public bool $card = true, $button = false;
    public int $returned = 0, $pressed = 0;
};
$h = new Headless(fn(Context $c) => Content::render(fn() => VStack()(
    VStack()(Text('Quit?'))
        ->focused($g->card)
        ->onKeyPress(KeyEquivalent::return, function () use ($g) {
            $g->returned++;
            return \KeyPressResult::handled;
        }),
    Button('Other', action: function () use ($g) {
        $g->pressed++;
    })->focused($g->button),
), $c), 400, 200);
$h->frame(2);
$h->enter();
$h->frame(2);
same([1, 0], [$g->returned, $g->pressed], 'Return at a focused view goes to the window\'s onKeyPress');
$g->card = false;
$g->button = true;
$h->frame(2);
$h->enter();
$h->frame(2);
same([1, 1], [$g->returned, $g->pressed], 'Return at a focused button presses it');

// ZStack: a view that takes the room (a Representable that fills, a Color) takes the stack's, and the stack the
// window's; the others are placed by its alignment.
$h = new Headless(fn(Context $c) => Content::render(fn() => ZStack(alignment: Alignment::bottomLeading)(
    Representable(fn(Context $c) => $c->box(0, 0, 0x000000)->label('canvas'), fills: true),
    Text('Caption'),
), $c), 500, 300);
$h->frame(2);
same([0.0, 0.0, 500.0, 300.0], $h->rect($h->byLabel('canvas')), 'a filling view in a ZStack takes the window');
$cap = $h->rect($h->byText('Caption'));
check(
    $cap[0] === 0.0 && ($cap[1] + $cap[3]) === 300.0,
    'and the other sits at the bottom leading corner: ' . json_encode($cap),
);

// Toggle's styles, as SwiftUI's: automatic a checkbox on a Mac and a switch on a phone; switch, checkbox, button.
$tg = new class {
    public bool $a = false, $b = false, $c = false;
};
$kinds = function (bool $touch) use ($tg): array {
    $h = new Headless(fn(Context $c) => Content::render(fn() => VStack()(
        Toggle('Auto', isOn: $tg->a),
        Toggle('Switch', isOn: $tg->b)->toggleStyle(ToggleStyle::switch),
        Toggle('Button', isOn: $tg->c)->toggleStyle(ToggleStyle::button),
    ), $c), 300, 200);
    $h->rt->touch = $touch;
    $h->frame(2);
    $out = [];
    $walk = function (Node $n) use (&$walk, &$out) {
        if (in_array($n->kind, [Node::CHECKBOX, Node::SWITCH, Node::BUTTON], true)) {
            $out[] = $n->kind;
        }
        foreach ($n->kids as $k) {
            $walk($k);
        }
    };
    $walk($h->root);
    return $out;
};
same(
    [Node::CHECKBOX, Node::SWITCH, Node::BUTTON],
    $kinds(false),
    'on a Mac: automatic a checkbox, then a switch and a button',
);
same(Node::SWITCH, $kinds(true)[0], 'on a phone: automatic a switch');

// A TextField takes the width it is given, as SwiftUI's, unless a frame fixes it; a field of lines too.
$tf = new class {
    public string $a = '', $b = '', $c = '';
};
$h = new Headless(fn(Context $c) => Content::render(fn() => VStack(alignment: HorizontalAlignment::leading)(
    TextField('Wide', text: $tf->a),
    TextField('Fixed', text: $tf->b)->frame(width: 120),
    TextField('Lines', text: $tf->c, axis: Axis::vertical),
)->padding(10), $c), 400, 300);
$h->frame(2);
same(
    [380.0, 120.0, 380.0],
    [$h->rect($h->byLabel('Wide'))[2], $h->rect($h->byLabel('Fixed'))[2], $h->rect($h->byLabel('Lines'))[2]],
    'fields take the width, but a fixed one',
);

// LazyVGrid with an adaptive column: as many columns as fit cells 100 wide in 430 (4, 10 apart), sharing what is left.
$h = new Headless(fn(Context $c) => Content::render(fn() => LazyVGrid(columns: [GridItem::adaptive(
    minimum: 100,
)], spacing: 10)(
    Each(range(1, 6))(fn(int $i) => Text("Cell $i")->frame(maxWidth: INF)->border(Color::separator)),
)
    ->padding(0), $c), 430, 300);
$h->frame(3);
$xs = array_map(fn(int $i) => $h->rect($h->byText("Cell $i"))[1], [1, 4, 5]);
check($xs[0] === $xs[1] && $xs[2] > $xs[0], 'four cells to a row, the fifth on the next: ' . json_encode($xs));

// GeometryReader follows the window: built with the size of the frame before, it builds again once laid out to another.
$gw = [];
$h = new Headless(fn(Context $c) => Content::render(fn() => GeometryReader(function (GeometryProxy $g) use (&$gw) {
    $gw[] = $g->size[0];
    return Text(verbatim: 'w ' . (int) $g->size[0]);
}), $c), 500, 300);
$h->paints = true;
$h->frame(2);
$h->w = 700;
$h->frame(3);
check($h->byText('w 700') !== null, 'GeometryReader builds again with the new width: ' . json_encode($h->texts()));

// Beside a sidebar the first frame knows only the window's width. An adaptive LazyVGrid's columns are counted by layout, in
// the width it gets, so its first frame is right (no jump as a tab shows); what is built for the frame before's size
// (GeometryReader) is built again in the same frame, once laid out, before it shows: no frame shows it at the window's size.
$pane = fn(View $v) => new Headless(
    fn(Context $c) => Content::render(fn() => HStack(spacing: 0)(Text('side')->frame(width: 220), $v), $c),
    1170,
    600,
);
$long = 'thirty-two characters, one line.'; // 224 points of the test's cells: one line in a column of 229, two in one of 180 or 222
$h = $pane(LazyVGrid(columns: [GridItem::adaptive(minimum: 220)], spacing: 12)(Text('a'), Text($long), Text('c')));
$h->frame(1);
[$ax, , $aw] = $h->rect($h->byText('a'));
[$lx, , , $lh] = $h->rect($h->byText($long));
same(
    [229.0, 241.0],
    [round($aw), round($lx - $ax)],
    'an adaptive LazyVGrid narrower than the window has the columns that fit its width in its first frame',
);
same(16.0, $lh, 'and a text in a cell is not wrapped for the columns it was built with');
check(!$h->rt->needsFrame, 'and it asks for no more frames');
$h->w = 676;
$h->frame(1);
same(
    2,
    count(array_unique(array_map(fn(string $t) => $h->rect($h->byText($t))[1], ['a', $long, 'c']))),
    'the window narrower, its columns fit that in the same frame: two, the third cell on a second row',
);
same(222.0, $h->byText($long)->wrapWidth, 'and the text wraps at the width of its narrower column, in that frame');
$h = $pane(GeometryReader(fn(GeometryProxy $g) => Text(verbatim: 'w ' . (int) $g->size[0])));
$h->windowFrame();
check(
    $h->byText('w 950') !== null && $h->byText('w 1170') === null,
    'a GeometryReader shows its own width in its first frame: ' . json_encode($h->texts()),
);
check(!$h->rt->needsFrame, 'and it asks for no more frames');

// A desktop's bordered and prominent buttons, as AppKit's push button (measured on NSButton): nothing changes under the
// pointer; pressed, a prominent one is a shade of its face (lighter in the dark), of the tint where one colors it, and a
// bordered one a deeper veil over what is behind it. With a label (a title and a symbol) as with a title alone, and in a
// tinted TabView too (which makes the tint its pages' accent: its shades went with the theme's blue).
$ran = new \ArrayObject();
$h = new Headless(
    function (Context $c) use ($ran): void {
        Content::render(fn() => VStack(alignment: HorizontalAlignment::leading, spacing: 20)(
            Button(
                'Scan',
                action: function () use ($ran) {
                    $ran[] = 1;
                },
                systemImage: 'bolt.fill',
            )->buttonStyle(ButtonStyle::borderedProminent),
            Button('Title alone', action: fn() => null)->buttonStyle(ButtonStyle::borderedProminent),
            Button('Bordered', action: fn() => null, systemImage: 'gear')->buttonStyle(ButtonStyle::bordered),
            Button('Bordered title', action: fn() => null)->buttonStyle(ButtonStyle::bordered),
        )->tint(Color::green), $c);
    },
    400,
    300,
);
$tinted = new class {
    public string $tab = 'one';
};
$inTabs = new Headless(fn(Context $c) => Content::render(fn() => TabView(selection: $tinted->tab)(Tab(
    'One',
    systemImage: 'house',
    value: 'one',
)(
    Button('Scan', action: fn() => null, systemImage: 'bolt.fill')->buttonStyle(ButtonStyle::borderedProminent),
))
    ->tint(Color::green), $c), 400, 300);
$inTabs->frame();
$h->frame();
$buttons = function (Node $n) use (&$buttons): array { // the frame's buttons, in order
    $out = $n->role === \MyPHP\UI\Role::BUTTON || $n->kind === Node::BUTTON ? [$n] : [];
    foreach ($n->kids as $k) {
        array_push($out, ...$buttons($k));
    }
    return $out;
};
$face = fn(Node $n): array => [sprintf('%06x', $n->color ?? -1), $n->bgAlpha];
$states = function (Headless $h, int $i) use ($buttons, $face): array { // its face at rest, under the pointer, pressed, and at rest again
    $b = $buttons($h->root)[$i];
    [$x, $y, $w, $hh] = $h->rect($b);
    $at = [$x + ($w / 2), $y + ($hh / 2)];
    $rest = $face($b);
    $over = $face($buttons($h->hover(...$at))[$i]);
    $down = $face($buttons($h->press(...$at))[$i]);
    $h->release(...$at);
    return [$rest, $over, $down, $face($buttons($h->hover(0, 290))[$i])];
};
$theme = $h->theme;
$green = sprintf('%06x', $buttons($h->root)[0]->color);
$deeper = sprintf('%06x', $theme->pressed(hexdec($green)));
foreach (['with a label', 'with a title'] as $i => $what) {
    same(
        [[$green, 1.0], [$green, 1.0], [$deeper, 1.0], [$green, 1.0]],
        $states($h, $i),
        "a prominent button $what: the tint, the same under the pointer, its shade pressed, the tint again",
    );
}
$veil = $theme->dark ? 'ffffff' : '000000';
foreach (['with a label', 'with a title'] as $i => $what) {
    same(
        [[$veil, 0.08], [$veil, 0.08], [$veil, 0.17], [$veil, 0.08]],
        $states($h, 2 + $i),
        "a bordered button $what: a veil of 8%, the same under the pointer, 17% pressed",
    );
}
same(
    [[$green, 1.0], [$green, 1.0], [$deeper, 1.0], [$green, 1.0]],
    $states($inTabs, 0),
    'in a tinted TabView a prominent button is the tint and its shade, not the theme\'s accent',
);
$h->rt->setWindowFocus(false); // AppKit's: in a window that is not key a prominent button is drawn as a bordered one
$away = array_map($face, array_slice($buttons($h->frame(1)), 0, 2));
$h->rt->setWindowFocus(true);
$back = array_map($face, array_slice($buttons($h->frame(1)), 0, 2));
same(
    [[[$veil, 0.08], [$veil, 0.08]], [[$green, 1.0], [$green, 1.0]]],
    [$away, $back],
    'a prominent button loses its tint while its window is not key, and has it again when it is',
);
$phone = new Headless(
    fn(Context $c) => Content::render(fn() => Button('Scan', action: fn() => null)
        ->buttonStyle(ButtonStyle::borderedProminent)
        ->tint(Color::green), $c),
    400,
    300,
);
$phone->rt->touch = true;
$phone->rt->setWindowFocus(false);
same([$green, 1.0], $face($buttons($phone->frame())[0]), 'on a touch screen it keeps it: there is no key window there');
$buttons = null;
same(1, count($ran), 'and the press released on it ran its action once');
same(
    [0x494949, 0xebebeb],
    [\MyPHP\UI\Theme::dark()->pressed(0x303030), \MyPHP\UI\Theme::light()->pressed(0xffffff)],
    'pressed: 12% toward white in the dark, 8% toward black in the light',
);

// Tiled Images repeat at the bitmap's natural point size, clipping the
// final tile rather than stretching the image to the enclosing frame.
$tile = \MyPHP\UI\Image::fromPixels(4, 3, str_repeat("\xff", 4 * 3 * 4));
$tiled = new Headless(
    fn() => Image($tile)->resizable(resizingMode: \ImageResizingMode::tile)->frame(width: 10, height: 7),
    30,
    20,
);
$tiled->frame(2);
$dl = $tiled->paint();
$rects = [];
for ($i = 0; $i < $dl->n; ++$i) {
    $j = $i * 16;
    if ($dl->buf[$j + 9] === 2.0) {
        $rects[] = [$dl->buf[$j + 2], $dl->buf[$j + 3]];
    }
}
same(9, count($rects), '3 by 3 repeated bitmap quads');
same([2.0, 1.0], array_last($rects), 'bottom right tile clips to the remaining room');

// Image->resizable()->scaledToFit() in a frame: as wide as the frame, as high as its aspect ratio makes it.
$pic = \MyPHP\UI\Image::fromPixels(40, 30, str_repeat("\x80\x80\x80\xff", 1200));
$h = new Headless(
    fn(Context $c) => Content::render(fn() => VStack()(Image($pic)->resizable()->scaledToFit()->frame(width: 400)), $c),
    600,
    600,
);
$h->frame(2);
$img = null;
$walk = function (Node $n) use (&$walk, &$img) {
    if ($n->kind === Node::IMAGE) {
        $img = $n;
    }
    foreach ($n->kids as $k) {
        $walk($k);
    }
};
$walk($h->root);
$walk = null;
same(
    [400.0, 300.0],
    array_slice($h->rect($img), 2),
    'a resizable picture scaled to fit: the frame\'s width, its aspect\'s height',
);

// A frame's fixed size is neither shrunk nor grown, as SwiftUI's: 48-point squares in a row narrower than they are.
$h = new Headless(fn(Context $c) => Content::render(fn() => HStack(spacing: 4)(Each(range(1, 10))(
    fn(int $i) => Rectangle()->fill(Color::red)->frame(width: 48, height: 48)->accessibilityLabel("sq $i"),
)), $c), 200, 100);
$h->frame(2);
same(48.0, $h->rect($h->byLabel('sq 1'))[2], 'a 48-point frame stays 48 in a row too narrow for ten');

// Ordinary ScrollView: reveal the whole keyed cell once, not its label
// and not a matching sibling outside the viewport. Each supplies its id.
$strip = (object) ['ids' => [1, 2, 3, 4], 'selected' => 4];
$view = fn() => ScrollViewReader(fn(ScrollViewProxy $proxy) => VStack(spacing: 0)(
    Button('First', action: fn() => $proxy->scrollTo(1))->id(1),
    ScrollView(Axis::horizontal)(HStack(spacing: 0)(
        Each($strip->ids)(fn(int $id) => Text(verbatim: "Item $id")->frame(width: 50)),
    ))
        ->onAppear(fn() => $proxy->scrollTo($strip->selected))
        ->onChange(of: $strip->selected, action: fn() => $proxy->scrollTo($strip->selected)),
));
$h = new Headless(fn(Context $c) => Content::render($view, $c), 120, 80);
$h->frame(3);
$mid = static fn(int $id) => $h->middle($h->byText("Item $id"))[0];
same(95.0, $mid(4), 'reader reveals the last complete cell on appearance');
$h->clickText('First');
$h->frame(3);
same(25.0, $mid(1), 'button scrolls back without pinning the old destination');
$strip->selected = 3;
$h->frame(3);
same(95.0, $mid(3), 'an only partly visible target moves by the minimum');
$strip->selected = 2;
$h->frame(3);
same(45.0, $mid(2), 'a fully visible target stays still');
$strip->selected = 5;
$h->frame(3);
$strip->ids[] = 5;
$h->frame(3);
same(45.0, $mid(2), 'missing id is discarded rather than stealing a later scroll');
$strip->ids[] = 6;
$strip->selected = 6;
$h->frame(3);
same(95.0, $mid(6), 'same-pass insertion and selection reveals the new cell');

$h = new Headless(
    fn() => ScrollViewReader(fn(ScrollViewProxy $proxy) => ScrollView()(
        Text('Before')->frame(height: 160),
        Text('Destination')->frame(height: 40)->id('finish'),
    )->onAppear(fn() => $proxy->scrollTo('finish'))),
    200,
    100,
);
$h->frame(3);
same(80.0, $h->middle($h->byText('Destination'))[1], 'explicit id in a vertical ScrollView');

// ListView(selection:) of a single id: a click chooses, the app's choice is the list's, Return its primary action; a ScrollViewReader's proxy scrolls it.
$app = new class {
    public ?string $chosen = null;
    public string $opened = '';
};
$view = fn() => ScrollViewReader(fn(ScrollViewProxy $proxy) => VStack()(
    Button('Last', action: fn() => $proxy->scrollTo('row 499', anchor: UnitPoint::bottom)),
    ListView(
        array_map(fn(int $i) => "row $i", range(0, 499)),
        id: fn(string $s) => $s,
        selection: $app->chosen,
    )(fn(string $s) => Text(verbatim: $s))
        ->contextMenu(primaryAction: function (array $ids) use ($app) {
            $app->opened = implode(',', $ids);
        }),
));
$h = new Headless(fn(Context $c) => Content::render($view, $c), 400, 400);
$h->frame(2);
$h->clickText('row 3');
$h->frame(2);
same('row 3', $app->chosen, 'a click chooses the row of its id');
$h->down();
$h->frame(2);
same('row 4', $app->chosen, 'Down chooses the next, not put back to the app\'s choice before it');
$app->chosen = 'row 5';
$h->frame(2);
$h->key(Key::RETURN, 'insertNewline:');
$h->frame(2);
same('row 5', $app->opened, 'the app\'s choice is the list\'s; Return opens it');
check($h->byText('row 499') === null, 'the last row not built yet');
$h->clickText('Last');
$h->frame(40);
check($h->byText('row 499') !== null, 'scrollTo() glides to it');

// Frames in frames, as SwiftUI lays them: a panel frame(width: 280)->frame(maxHeight: INF) beside what takes the row is 280 wide and full height, its Spacer pushing
// its last view down; a field's bar frame(maxWidth: 400) under what takes the column is at the bottom, 400 wide and centered, a background view under it taking no room.
$field = '';
$h = new Headless(fn(Context $c) => Content::render(fn() => HStack(alignment: \VerticalAlignment::top, spacing: 16)(
    Color(\Color::red)->frame(maxWidth: INF, maxHeight: INF),
    VStack(alignment: \HorizontalAlignment::leading)(Text('Top'), Spacer(), Text('Bottom'))
        ->padding(16)
        ->frame(width: 280)
        ->frame(maxHeight: INF)
        ->background(\Color::gray)
        ->cornerRadius(12)
        ->overlay(RoundedRectangle(cornerRadius: 12)->stroke(\Color::separator)),
), $c), 1000, 600);
$h->frame(3);
same(
    [568.0, 839.0],
    [$h->rect($h->byText('Bottom'))[1], $h->rect($h->byText('Top'))[0]],
    'the panel 280 wide at the right, the stack centered in it, its Spacer taking its height',
);
$h = new Headless(fn(Context $c) => Content::render(fn() => VStack(spacing: 0)(
    Color(\Color::red)->frame(maxWidth: INF, maxHeight: INF),
    HStack()(TextField('M', text: $field), Text('Send'))
        ->padding(6)
        ->background(\Color::gray)
        ->cornerRadius(10)
        ->padding(4)
        ->background(Canvas(fn($g) => null))
        ->frame(maxWidth: 400)
        ->padding(\Edge::horizontal, 20)
        ->accessibilityLabel('bar'),
), $c), 1000, 600);
$h->frame(3);
same(
    [304.0, 554.0, 392.0, 42.0],
    $h->rect($h->byLabel('bar')),
    'the bar at the bottom, 400 wide (less its ring) and centered',
);

// A ZStack over an Each: its views in the one cell, over the view that takes the room, which keeps all of it (confetti's bursts made the page shorter).
$h = new Headless(fn(Context $c) => Content::render(fn() => ZStack(alignment: \Alignment::topLeading)(
    \Color(\Color::red)->frame(maxWidth: INF, maxHeight: INF)->accessibilityLabel('page'),
    Each([1, 2])(fn(int $i) => \Color(\Color::blue)->frame(width: 1, height: 1)->offset(x: 10 * $i)),
), $c), 400, 300);
$h->frame(2);
same([0.0, 0.0, 400.0, 300.0], $h->rect($h->byLabel('page')), 'the page all the stack, the Each\'s views over it');

// overlay: a shape over the view, as large as it, the view keeping its size; GroupBox as wide as it is given.
$h = new Headless(fn(Context $c) => Content::render(fn() => VStack(alignment: HorizontalAlignment::leading)(
    Text('Framed')
        ->padding(10)
        ->overlay(RoundedRectangle(cornerRadius: 6)->stroke(Color::red, lineWidth: 2)->accessibilityLabel('ring')),
    GroupBox('Box')(Text('Inside')),
), $c), 400, 300);
$h->frame(2);
$ring = $h->rect($h->byLabel('ring'));
$framed = $h->rect($h->byText('Framed'));
check(
    $ring === $framed && $framed[2] > 40 && $framed[2] < 100,
    'the overlay as large as the padded text, which keeps its size: ' . json_encode([$ring, $framed]),
);
check(
    $h->rect($h->byText('Inside'))[0] < 40 && $h->byText('Box') !== null,
    'a GroupBox\'s title above its views, leading',
);

// A styled Text wraps at the width it is given as a plain one does; a Divider framed in an HStack stays a vertical hairline.
$long = str_repeat('Drag a card to the other window or a text editor. ', 4);
$h = new Headless(fn(Context $c) => Content::render(fn() => VStack(alignment: HorizontalAlignment::leading)(
    Text(verbatim: $long)->foregroundStyle(Color::secondary),
    HStack()(Text('L'), Divider()->frame(height: 20)->accessibilityLabel('rule'), Text('R')),
)
    ->padding(20)
    ->frame(maxWidth: INF, maxHeight: INF, alignment: Alignment::topLeading), $c), 400, 400);
$h->frame(2);
same(360.0, $h->rect($h->byText($long))[2], 'a secondary Text wraps at the 360 points it has');
$walk = function (Node $n) use (&$walk) {
    if ($n->kind === Node::BOX && $n->fw == 1.0) {
        return $n;
    }
    foreach ($n->kids as $k) {
        if ($r = $walk($k)) {
            return $r;
        }
    }
    return null;
};
same([1.0, 20.0], array_slice($h->rect($walk($h->root)), 2), 'the framed Divider down the HStack, 20 high');
$walk = null;

// A Picker of a Binding(get:set:): it shows what get() computes, and a choice goes through set().
$heading = 3;
$sets = [];
$h = new Headless(
    function (Context $c) use (&$heading, &$sets) {
        $style = new Binding(get: fn() => $heading, set: function (int $v) use (&$heading, &$sets) {
            $sets[] = $v;
            $heading = $v;
        });
        Content::render(fn() => Picker('Style', selection: $style)(
            Text('Title')->tag(0),
            Text('Body')->tag(3),
        )->pickerStyle(PickerStyle::segmented), $c);
    },
    400,
    200,
);
$h->frame(2);
$h->clickText('Title');
$h->frame(2);
same([[0], 0], [$sets, $heading], 'the choice set through the binding, once');

// A chosen row of a plain list: its secondary text in the accent's text color, fainter, as SwiftUI's in a selected row.
$pick = 'b';
$h = new Headless(
    fn(Context $c) => Content::render(fn() => ListView(['a', 'b'], selection: $pick)(fn(string $s) => VStack()(
        Text(verbatim: "name $s"),
        Text(verbatim: "where $s")->foregroundStyle(Color::secondary),
    ))
        ->listStyle(ListStyle::plain), $c),
    300,
    200,
);
$h->frame(2);
$fg = fn(string $s) => [$h->byText($s)->ts?->color ?? $h->byText($s)->fg, $h->byText($s)->ts?->alpha ?? 1.0];
same(
    [[$h->theme->accentText, 0.75], [$h->theme->textMuted, 1.0]],
    [$fg('where b'), $fg('where a')],
    'secondary on the accent of the chosen row, muted elsewhere',
);

// A ListView of a RandomAccessCollection, as SwiftUI's List of one: the elements of the rows in view are made, and the
// ids of the others read without them, as the choice looks for its row.
$rows = new class implements \MyPHP\UI\Declarative\RandomAccessCollection {
    /** @var array<int, true> */
    public array $made = [];

    public function count(): int
    {
        return 100000;
    }

    public function offsetExists(mixed $offset): bool
    {
        return $offset >= 0 && $offset < 100000;
    }

    public function offsetGet(mixed $offset): mixed
    {
        $this->made[$offset] = true;
        return (object) ['id' => $offset + 1, 'name' => "row $offset"];
    }

    public function offsetSet(mixed $offset, mixed $value): void
    {
        throw new \LogicException('read-only');
    }

    public function offsetUnset(mixed $offset): void
    {
        throw new \LogicException('read-only');
    }

    public function getIterator(): \Iterator
    {
        throw new \LogicException('a list reads its rows by their offsets');
    }

    public function idAt(int $offset, string $keyPath): int|string|null
    {
        return $offset + 1;
    }
};
$chosenRow = 99990;
$h = new Headless(
    fn(Context $c) => Content::render(fn() => ListView(
        $rows,
        id: 'id',
        selection: $chosenRow,
    )(fn(object $r) => Text(verbatim: $r->name))
        ->listStyle(ListStyle::plain), $c),
    300,
    200,
);
$h->frame(2);
check(
    count($rows->made) > 0 && count($rows->made) < 100,
    'a hundred thousand rows, a screenful made, the chosen one found by its id: ' . count($rows->made),
);

// Modifiers in their order, as SwiftUI's: a background after searchable() is behind the search field too; before it, the view's alone.
$q = '';
foreach ([true, false] as $after) {
    $h = new Headless(
        function (Context $c) use (&$q, $after) {
            Content::render(function () use (&$q, $after) {
                $v = VStack()(Text('Rows'))->frame(maxWidth: INF, maxHeight: INF);
                return $after
                    ? $v->searchable(text: $q)->background(Color::red)
                    : $v->background(Color::red)->searchable(text: $q);
            }, $c);
        },
        300,
        200,
    );
    $h->frame(2);
    $bg = null;
    $walk = function (Node $n) use (&$walk, &$bg) {
        if ($n->color === 0xff3b30 || $n->color === 0xff453a) {
            $bg ??= $n;
        }
        foreach ($n->kids as $k) {
            $walk($k);
        }
    };
    $walk($h->root);
    $walk = null;
    $field = $h->rect($h->byLabel('Search'));
    same(
        $after,
        $h->rect($bg)[1] <= $field[1],
        $after ? 'a background after searchable() is behind its field' : 'one before it is the view\'s alone',
    );
}
$h = new Headless(
    function (Context $c) use (&$q) {
        Content::render(function () use (&$q) {
            return VStack()(Text('Rows'))->searchable(text: $q);
        }, $c);
    },
    300,
    200,
);
$h->frame();
$h->clickOn($h->byLabel('Search'));
$h->type('ab');
$h->frame();
same('ab', $q, 'the field binds its text');

// A picture scaled to fit in a frame of a height: no higher than it, drawn within it, as SwiftUI's fits both sides.
$tall = \MyPHP\UI\Image::fromPixels(30, 60, str_repeat("\x80\x80\x80\xff", 1800));
$h = new Headless(
    fn(Context $c) => Content::render(fn() => VStack()(
        Image($tall)->resizable()->scaledToFit()->frame(maxWidth: INF, height: 160),
    ), $c),
    300,
    400,
);
$h->frame(2);
$img = null;
$walk = function (Node $n) use (&$walk, &$img) {
    if ($n->kind === Node::IMAGE) {
        $img = $n;
    }
    foreach ($n->kids as $k) {
        $walk($k);
    }
};
$walk($h->root);
$walk = null;
same(160.0, $h->rect($img)[3], 'a tall picture no higher than its frame');

// help(): the tip of the view under the pointer, what a window whose system shows tips (macOS's) gives it; a press hides it.
$h = new Headless(
    fn(Context $c) => Content::render(fn() => HStack()(Text('One')->help('First tip'), Text('Two')), $c),
    300,
    100,
);
$h->frame(2);
[$x, $y] = $h->middle($h->byText('One'));
$h->hover($x, $y);
$h->frame(2);
same('First tip', $h->rt->hoverTip(), 'the tip of the view under the pointer');
[$x2, $y2] = $h->middle($h->byText('Two'));
$h->hover($x2, $y2);
$h->frame(2);
same('', $h->rt->hoverTip(), 'none over a view without one');

// iOS's semantic colors follow the theme: a surface over the background, a grouped list's the other way round, the grays as Apple gives them.
$ok = true;
foreach ([\MyPHP\UI\Theme::light(), \MyPHP\UI\Theme::dark()] as $th) {
    $ok =
        $ok
        && \Color::secondarySystemBackground->resolve($th) === $th->surface
        && \Color::systemGroupedBackground->resolve($th) === $th->surface
        && \Color::secondarySystemGroupedBackground->resolve($th) === $th->background
        && \Color::secondaryLabel->resolve($th) === $th->textMuted;
}
same(
    [true, 0xf2f2f7, 0x1c1c1e],
    [
        $ok,
        \Color::systemGray6->resolve(\MyPHP\UI\Theme::light()),
        \Color::systemGray6->resolve(\MyPHP\UI\Theme::dark()),
    ],
    'iOS\'s semantic colors in the light theme and the dark',
);
$grouped = fn(bool $dark) => [
    \Color::systemGroupedBackground->resolve(\MyPHP\UI\Theme::phone($dark)),
    \Color::secondarySystemGroupedBackground->resolve(\MyPHP\UI\Theme::phone($dark)),
    \Color::tertiarySystemGroupedBackground->resolve(\MyPHP\UI\Theme::phone($dark)),
];
same(
    [
        [0xf2f2f7, 0xffffff, 0xf2f2f7],
        [0x000000, 0x1c1c1e, 0x2c2c2e],
    ],
    [$grouped(false), $grouped(true)],
    'a phone\'s grouped colors as iOS\'s: in the dark, dark gray sections on a black page, a lighter gray on them',
);

// A plain TextField's text starts at the field, and a padding put around it moves it in (it was drawn 11 points left of it).
$typed = '';
$h = new Headless(fn(Context $c) => Content::render(fn() => HStack()(
    TextField('M', text: $typed)
        ->textFieldStyle(\TextFieldStyle::plain)
        ->padding(\Edge::vertical, 8)
        ->accessibilityLabel('plain'),
)
    ->padding(\Edge::leading, 16)
    ->frame(maxWidth: INF, alignment: \Alignment::leading), $c), 300, 100);
$h->frame(2);
$h->metrics->painted = [];
$h->paint();
$at = array_values(array_filter($h->metrics->painted, fn(array $p) => $p[0] === 'M'))[0][2] ?? null;
$h->metrics->painted = null;
same([16.0, 16.0], [$h->rect($h->byLabel('plain'))[0], $at], 'the field 16 in, and its prompt drawn where it starts');

// What a Circle clips is masked by a circle, its radius half its side: a radius of 100,000 cut all of it out on the Mac (chat-glow's send arrow).
$seen = new \ArrayObject();
$h = new Headless(fn(Context $c) => Content::render(fn() => Canvas(function (\GraphicsContext $g) use ($seen) {
    $g->withPainter(function (\MyPHP\UI\Painter $p) use ($seen) {
        $seen['mask'] = $p->displayList()->mask();
    });
})
    ->frame(width: 34, height: 34)
    ->background(\Color::gray)
    ->clipShape(Circle()), $c), 100, 100);
$h->frame(2);
$h->paint();
$m = $seen['mask'] ?? [];
same(
    [17.0, 17.0, 17.0],
    [$m[4] ?? null, $m[5] ?? null, -1.0 - ($m[6] ?? 0)],
    'the circle\'s mask rounds 17, half its 34',
);

// The caret blinks for as long as frames come, after it has rested 30 s too (chat-glow's orb animating under it), and
// stops on: rested and off, it asks for one frame more; rested and on, for none (the reference implementation's, and the Mac's).
$blinkStart = new \ReflectionProperty(\MyPHP\UI\Runtime::class, 'blinkStart');
$blinkSeen = new \ReflectionProperty(\MyPHP\UI\Runtime::class, 'blinkSeen');
$h = new Headless(fn(Context $c) => null, 100, 100);
$blinkSeen->setValue($h->rt, ['a field']);
$restedAt = hrtime(true) / 1e9; // not $now: the tests share a scope, and draggable's $now is an int
$blinkStart->setValue($h->rt, $restedAt - 31.75); // rested, in the off half of its blink
[$off, $oneMore] = [$h->rt->caretVisible(), $h->rt->nextBlink()];
$blinkStart->setValue($h->rt, $restedAt - 31.25); // rested, in the on half
[$on, $none] = [$h->rt->caretVisible(), $h->rt->nextBlink()];
same(
    [false, true, true, null],
    [$off, $oneMore !== null && $oneMore <= 0.26, $on, $none],
    'rested, the caret still blinks in the frames that come, and stops asking once on',
);

// A LabeledContent in a Form on the desktop: its text the size of the form's other rows', not a phone's 17, and 44 high as they are.
$h = new Headless(
    fn(Context $c) => Content::render(fn() => Form()(Section(header: 'S')(
        LabeledContent('Address', 'AA:BB'),
        Text('Plain row'),
    )), $c),
    400,
    300,
);
$h->frame(2);
[$label, $value, $plain] = [$h->byText('Address'), $h->byText('AA:BB'), $h->byText('Plain row')];
same(
    [$plain->fontSize, $plain->fontSize, 44.0],
    [$label->fontSize, $value->fontSize, $h->rect($h->byLabel('Address, AA:BB'))[3]],
    'a LabeledContent\'s text as the form\'s other rows\'',
);

// A Form's section on the desktop, as the Mac's grouped forms: its header the headline style, as written, not a phone's
// capitals; its footer the subheadline style.
$h = new Headless(
    fn(Context $c) => Content::render(fn() => Form()(Section(
        header: 'Noise Control',
        footer: 'Sent as it changes.',
    )(Text('Row'))), $c),
    400,
    300,
);
$h->frame(2);
[$head, $foot] = [$h->byText('Noise Control'), $h->byText('Sent as it changes.')];
same(
    [true, 13.0, 700, 11.0],
    [
        $head !== null && $h->byText('NOISE CONTROL') === null,
        $head?->fontSize,
        $head?->textStyle()->weight,
        $foot?->fontSize,
    ],
    'a section\'s header and footer on the desktop',
);

// A Form's first section without a header: as much room above its group as at its sides.
$h = new Headless(
    fn(Context $c) => Content::render(fn() => Form()(Section()(Text('First row')->accessibilityLabel('first'))), $c),
    400,
    300,
);
$h->frame(2);
$row = $h->rect($h->byLabel('first'));
same(16.0 + 16.0, $row[0], 'the group 16 in from the side, its row 16 in from the group');
check($row[1] >= 16.0, 'and 16 below the top at least: ' . json_encode($row));

// An automatic desktop TabView must fill its vertical room, including a NavigationStack's virtual list.
$desktopTabs = new class {
    public int $tab = 0;
};
$desktopTabView = new Headless(fn(Context $c) => Content::render(fn() => TabView(selection: $desktopTabs->tab)(
    Tab('List', value: 0)(NavigationStack()(
        ListView(200000)(fn(int $i) => Text("Row $i"))->accessibilityLabel('Desktop tab list')->navigationTitle('Rows'),
    )),
    Tab('Other', value: 1)(Text('Other')),
), $c), 400, 600);
$desktopTabView->frame(3);
$desktopList = $desktopTabView->byLabel('Desktop tab list');
check(
    $desktopList !== null && $desktopTabView->rect($desktopList)[3] > 400,
    'desktop automatic TabView gives its navigation list the vertical room',
);

// TabView(.sidebarAdaptable), one view for every screen: a sidebar on the desktop and a tablet on its side (a
// NavigationSplitView of the tabs), tabs across the top of a tablet held upright, the tab bar across the bottom of a
// phone; each chooses the tab, its badge in the sidebar.
$tabsApp = new class {
    public string $page = 'a';
};
$tabs = fn() => TabView(selection: $tabsApp->page)(
    Tab('Alpha', systemImage: 'gearshape', value: 'a')(Text('Page A')),
    Tab('Beta', systemImage: 'list.bullet', value: 'b')(Text('Page B'))->badge(7),
)->tabViewStyle(\TabViewStyle::sidebarAdaptable);
$where = [];
foreach ([
    'desktop' => [false, 900, 600],
    'phone' => [true, 390, 844],
    'tablet upright' => [true, 820, 1180],
    'tablet on its side' => [true, 1180, 820],
] as $name => [$touch, $w, $hgt]) {
    $tabsApp->page = 'a';
    $h = new Headless(fn(Context $c) => Content::render($tabs, $c), $w, $hgt);
    $h->rt->touch = $touch;
    $h->frame(3);
    $beta = $h->byText('Beta') ?? $h->byLabel('Beta');
    $r = $h->rect($beta);
    $where[$name] = $r[1] > ($hgt / 2) ? 'bottom' : ($r[0] < 100 ? 'side' : 'top');
    $h->clickOn($beta);
    $h->frame(3);
    $where[$name] .= $tabsApp->page === 'b' && $h->byText('Page B') !== null ? ', chosen' : ', not chosen';
    if ($name === 'desktop') {
        $where['badge'] = $h->byText('7') !== null;
    }
}
same(
    [
        'desktop' => 'side, chosen',
        'badge' => true,
        'phone' => 'bottom, chosen',
        'tablet upright' => 'top, chosen',
        'tablet on its side' => 'side, chosen',
    ],
    $where,
    'sidebarAdaptable on each screen',
);

// A phone's form, as UIKit's cells: a Picker's choice muted at the row's end with no face; a segmented Picker across the
// row, its segments sharing it; and a tab's page in a NavigationStack, its navigationTitle in the bar.
$phoneApp = new class {
    public int $speed = 0;
    public int $mode = 0;
    public string $tab = 'a';
};
$h = new Headless(fn(Context $c) => Content::render(fn() => TabView(selection: $phoneApp->tab)(
    Tab('A', systemImage: 'gearshape', value: 'a')(
        Form()(Section(header: 'S')(
            Picker('Speed', selection: $phoneApp->speed)(Text('Default')->tag(0), Text('Slower')->tag(1)),
            Picker('Mode', selection: $phoneApp->mode)(Text('Off')->tag(0), Text('On')->tag(1))
                ->pickerStyle(\PickerStyle::segmented)
                ->labelsHidden(),
        ))
            ->navigationTitle('Settings page'),
    ),
)
    ->tabViewStyle(\TabViewStyle::sidebarAdaptable), $c), 393, 852);
$h->rt->touch = true;
$h->frame(3);
$choice = $h->byText('Default');
same(
    [$h->theme->textMuted, true, true, true],
    [
        $choice->fg,
        $h->rect($choice)[0] > (393 / 2),
        $h->rect($h->byLabel('Mode'))[2] > (393 - (4 * 16) - 4),
        $h->byText('Settings page') !== null,
    ],
    'a phone\'s form: the choice muted at the end, the segments across the row, the page\'s title in its bar',
);

// A phone's form as iOS 26 draws it: every row 52 high (a switch's and segments' too); its header as written; a Toggle its title leading and the
// switch at the row's end; segments on a see-through gray track, the chosen one white; the page's title large; and
// the grouped gray behind the bar and the tab bar, which are clear over the page.
$iosApp = new class {
    public int $speed = 0;
    public int $mode = 1;
    public bool $on = true;
    public string $tab = 'a';
};
$h = new Headless(fn(Context $c) => Content::render(fn() => TabView(selection: $iosApp->tab)(
    Tab('A', systemImage: 'gearshape', value: 'a')(
        Form()(Section(header: 'Noise')(
            Picker('Mode', selection: $iosApp->mode)(Text('Off')->tag(0), Text('On')->tag(1))
                ->pickerStyle(\PickerStyle::segmented)
                ->labelsHidden(),
            Toggle('Awareness', isOn: $iosApp->on),
            Picker('Speed', selection: $iosApp->speed)(Text('Default')->tag(0), Text('Slower')->tag(1)),
            Text('Plain'),
        ))
            ->navigationTitle('Settings page'),
    ),
)
    ->tabViewStyle(\TabViewStyle::sidebarAdaptable), $c), 393, 852);
$h->rt->touch = true;
$h->theme = \MyPHP\UI\Theme::phone(false);
$h->frame(3);
$parentOf = function (Node $of, ?Node $in = null) use (&$parentOf, $h): ?Node {
    foreach (($in ?? $h->root)->kids as $k) {
        if ($k === $of) {
            return $in;
        }
        if (($p = $parentOf($of, $k)) !== null) {
            return $p;
        }
    }
    return null;
};
$rowOf = fn(Node $n) => $h->rect($parentOf($n))[3];
$switchIn = function (Node $n, string $label) use (&$switchIn): ?Node {
    if ($n->kind === Node::SWITCH && $n->label === $label) {
        return $n;
    }
    foreach ($n->kids as $k) {
        if (($f = $switchIn($k, $label)) !== null) {
            return $f;
        }
    }
    return null;
};
$switch = $switchIn($h->root, 'Awareness');
$track = $h->byLabel('Mode');
$chosen = array_values(array_filter($track->kids, fn(Node $k) => $k->on))[0];
$bar = $h->root->kids[0]->kids[0]->kids[0]->kids[0];
$row = $h->rect($parentOf($parentOf($switch)));
same(
    [
        [52.0, 52.0, 52.0, 52.0],
        [true, false],
        $row[0] + $row[2] - 16,
        [0x767680, 0.12, 0xffffff],
        true,
        0xf2f2f7,
        0xf2f2f7,
    ],
    [
        array_map($rowOf, [
            $track,
            $parentOf($switch),
            $parentOf($parentOf($h->byText('Default'))),
            $h->byText('Plain'),
        ]),
        [$h->byText('Noise') !== null, $h->byText('NOISE') !== null],
        $h->rect($switch)[0] + $h->rect($switch)[2],
        [$track->color, $track->bgAlpha, $chosen->color],
        count(array_filter($h->texts(), fn($t) => $t === 'Settings page')) === 2,
        $bar->color,
        $h->root->kids[0]->color,
    ],
    'a phone\'s form as iOS 26\'s: rows 52 high, the header as written, the switch at the end, the segments\' track, a large title, the page\'s gray behind the bars',
);

// In a phone's form, as SwiftUI's on iOS: a Button in a row, alone or in an HStack, is its title in the tint with no
// face, and a TextField has no box; on the desktop they keep theirs.
$fieldApp = new class {
    public string $name = 'Pods';
};
$formOf = fn(bool $touch) => (function () use ($touch, $fieldApp): array {
    $h = new Headless(fn(Context $c) => Content::render(fn() => Form()(Section()(
        HStack()(TextField('Name', text: $fieldApp->name)->labelsHidden(), Button('Rename', action: fn() => null)),
        Button('Pair', action: fn() => null),
    )), $c), 393, 400);
    $h->rt->touch = $touch;
    $h->frame(2);
    $rename = $h->byLabel('Rename');
    return [$rename->bordered, $rename->color === null, $h->byLabel('Name')->bordered];
})();
same(
    [[false, true, false], [true, false, true]],
    [$formOf(true), $formOf(false)],
    'a phone\'s form row: buttons in the tint, fields without a box',
);

// A plain List of data on a phone's page, as SwiftUI's in a NavigationStack: the page's title large, its first row,
// scrolling with the rows; the bar's title shows once it went under the bar. A list that chooses keeps the bar's.
$logApp = new class {
    public string $tab = 'a';
};
$h = new Headless(fn(Context $c) => Content::render(fn() => TabView(selection: $logApp->tab)(
    Tab('Log', systemImage: 'list.bullet', value: 'a')(
        ListView(200)(fn(int $i) => Text("Frame $i"))->listStyle(\ListStyle::plain)->navigationTitle('Packet Log'),
    ),
)
    ->tabViewStyle(\TabViewStyle::sidebarAdaptable), $c), 393, 852);
$h->rt->touch = true;
$h->theme = \MyPHP\UI\Theme::phone(false);
$h->frame(3);
$find = function (\Closure $is) use ($h): ?Node {
    $walk = function (Node $n) use (&$walk, $is): ?Node {
        if ($is($n)) {
            return $n;
        }
        foreach ($n->kids as $k) {
            if (($f = $walk($k)) !== null) {
                return $f;
            }
        }
        return null;
    };
    return $walk($h->root);
};
$barTitle = fn() => $find(fn(Node $n) => $n->role === \MyPHP\UI\Role::TOOLBAR)->kids[1];
$rest = [$barTitle()->opacity, $h->rect($h->byText('Packet Log'))[1] < $h->rect($h->byText('Frame 0'))[1]];
for ($k = 0; $k < 5; $k++) {
    $h->wheel(196, 400, 0, -600);
} // down the rows
$h->frame(30);
same(
    [[0.0, true], 1.0],
    [$rest, $barTitle()->opacity],
    'a list\'s large title its first row, the bar\'s title once it scrolled under',
);

// A phone's tab bar floats over the page, as iOS 26's: the page's scroll reaches the window's bottom, its content
// followed by the bar's height so its end scrolls above the bar; a page that does not scroll keeps above the bar.
$floatApp = new class {
    public string $tab = 'a';
};
$pageOf = function (\Closure $page) use ($floatApp): Headless {
    $h = new Headless(fn(Context $c) => Content::render(fn() => TabView(selection: $floatApp->tab)(
        Tab('A', systemImage: 'gearshape', value: 'a')($page()),
    )
        ->tabViewStyle(\TabViewStyle::sidebarAdaptable), $c), 393, 852);
    $h->rt->touch = true;
    $h->theme = \MyPHP\UI\Theme::phone(false);
    $h->frame(3);
    return $h;
};
$h = $pageOf(fn() => Form()(Section()(Text('Row')))->navigationTitle('Scrolls'));
$walk = function (Node $n) use (&$walk): ?Node {
    if ($n->scroll !== null) {
        return $n;
    }
    foreach ($n->kids as $k) {
        if (($f = $walk($k)) !== null) {
            return $f;
        }
    }
    return null;
};
$scrolls = $walk($h->root);
$under = $h->rect($scrolls);
$last = $h->rect(end($scrolls->kids));
$h2 = $pageOf(fn() => VStack()(Spacer(), Text('At the bottom')));
same(
    [852.0, 72.0, true],
    [$under[1] + $under[3], $last[3], ($h2->rect($h2->byText('At the bottom'))[1] + 16) <= (852 - 72)],
    'the page scrolls under the floating tab bar, its end above it; a page without a scroll above the bar',
);

// A tap on the floating tab bar is the bar's, not that of the row the page scrolled under it.
$underApp = new class {
    public string $tab = 'a';
    public array $on = [];
};
$underApp->on = array_fill(0, 30, false);
$h = new Headless(fn(Context $c) => Content::render(fn() => TabView(selection: $underApp->tab)(
    Tab('A', systemImage: 'gearshape', value: 'a')(
        Form()(Section()(...array_map(fn(int $i) => Toggle("Switch $i", isOn: $underApp->on[$i]), range(0, 29))))
            ->navigationTitle('Many'),
    ),
    Tab('B', systemImage: 'list.bullet', value: 'b')(Text('Page B')),
)->tabViewStyle(\TabViewStyle::sidebarAdaptable), $c), 393, 852);
$h->rt->touch = true;
$h->theme = \MyPHP\UI\Theme::phone(false);
$h->frame(3);
$tabB = $h->byLabel('B');
[$x, $y] = $h->middle($tabB);
$below = array_values(array_filter(range(0, 29), function (int $i) use ($h, $y): bool {
    $r = $h->rect($h->byLabel("Switch $i"));
    return $y >= $r[1] && $y < ($r[1] + $r[3]);
}));
$h->clickOn($tabB);
$h->frame(3);
same(
    [true, 'b', []],
    [$below !== [], $underApp->tab, array_keys(array_filter($underApp->on))],
    'a tap on the tab bar chooses its tab, the switch under it untouched',
);

// Tab(role: .search), as iOS 27's: titled Search, in the bar with the others; Tab(role: .prominent): apart at the bar's
// end, a circle 56 wide; a tap on either chooses it.
$searchApp = new class {
    public string $tab = 'home';
};
$tabs = fn(\TabRole $role) => fn(Context $c) => Content::render(fn() => TabView(selection: $searchApp->tab)(
    Tab('Home', systemImage: 'house', value: 'home')(Text('Home page')),
    Tab('Library', systemImage: 'folder', value: 'library')(Text('Library page')),
    Tab(value: 'search', role: $role)(Text('Search page')),
), $c);
$h = new Headless($tabs(\TabRole::search), 393, 852);
$h->rt->touch = true;
$h->theme = \MyPHP\UI\Theme::phone(false);
$h->frame(3);
$rs = $h->rect($h->byLabel('Search'));
$rl = $h->rect($h->byLabel('Library'));
$h->clickOn($h->byLabel('Search'));
$h->frame(3);
same(
    [true, 'search'],
    [$rs[3] < 56 && abs($rs[1] - $rl[1]) < 1 && $rs[0] > $rl[0], $searchApp->tab],
    'the search tab in the bar after the others, chosen by a tap',
);
$searchApp->tab = 'home';
$h = new Headless(fn(Context $c) => Content::render(fn() => TabView(selection: $searchApp->tab)(
    Tab('Home', systemImage: 'house', value: 'home')(Text('Home page')),
    Tab('Library', systemImage: 'folder', value: 'library')(Text('Library page')),
    Tab('Search', systemImage: 'magnifyingglass', value: 'search', role: \TabRole::prominent)(Text('Search page')),
), $c), 393, 852);
$h->rt->touch = true;
$h->theme = \MyPHP\UI\Theme::phone(false);
$h->frame(3);
$circle = $h->byLabel('Search');
$lib = $h->byLabel('Library');
$rc = $h->rect($circle);
$rl = $h->rect($lib);
$h->clickOn($circle);
$h->frame(3);
same(
    [[56.0, 56.0], true, true, 'search', true],
    [
        [$rc[2], $rc[3]],
        abs($rc[0] + $rc[2] - (393 - 16)) < 1,
        ($rl[0] + $rl[2]) < $rc[0],
        $searchApp->tab,
        in_array('Search page', $h->texts(), true),
    ],
    'a prominent tab apart at the bar\'s end, chosen by a tap',
);

// preferredColorScheme and dynamicTypeSize choose the app's appearance and text size over the system's, as SwiftUI's:
// the platform's theme in that appearance (a phone's stays UIKit's), its text DynamicTypeSize's times larger; null
// follows the system again.
$looks = new class {
    public ?\ColorScheme $scheme = \ColorScheme::dark;
    public ?\DynamicTypeSize $size = \DynamicTypeSize::xxLarge;
};
$chosen = fn() => [\MyPHP\Theme::source(), new \ReflectionProperty(\MyPHP\App::class, 'textScaleChosen')->getValue()];
$h = new Headless(
    fn(Context $c) => Content::render(fn() => Text('Hi')
        ->preferredColorScheme($looks->scheme)
        ->dynamicTypeSize($looks->size), $c),
    200,
    100,
);
$h->frame();
$dark = $chosen();
[$looks->scheme, $looks->size] = [null, null];
$h->frame();
same(
    [[\MyPHP\ThemeSource::Dark, 21 / 17], [\MyPHP\ThemeSource::System, null], 53 / 17],
    [$dark, $chosen(), \DynamicTypeSize::accessibility5->scale()],
    'the app\'s appearance and text size, chosen and followed again',
);

// Haptics where the screen is touched, as UIKit's controls play them of themselves: a switch flipped taps, segments and a
// menu's choice changed tick; a tap on the segment already chosen plays none; the desktop's controls none at all.
$hapticApp = new class {
    public bool $on = false;
    public int $mode = 0;
    public int $speed = 0;
};
$played = function (bool $touch) use ($hapticApp): array {
    [$hapticApp->on, $hapticApp->mode, $hapticApp->speed] = [false, 0, 0];
    $h = new Headless(fn(Context $c) => Content::render(fn() => Form()(Section()(
        Toggle('Switch', isOn: $hapticApp->on)->toggleStyle(\ToggleStyle::switch),
        Picker('Mode', selection: $hapticApp->mode)(Text('Off')->tag(0), Text('On')->tag(1))
            ->pickerStyle(\PickerStyle::segmented)
            ->labelsHidden(),
        Picker('Speed', selection: $hapticApp->speed)(Text('Default')->tag(0), Text('Slower')->tag(1)),
    )), $c), 393, 600);
    $h->rt->touch = $touch;
    $h->frame(2);
    $sw = null;
    $walk = function (Node $n) use (&$walk, &$sw): void {
        if ($n->kind === Node::SWITCH) {
            $sw = $n;
        }
        foreach ($n->kids as $k) {
            $walk($k);
        }
    };
    $walk($h->root);
    $h->clickOn($sw);
    $h->frame(2); // the switch: its title, as UIKit's, takes no tap
    $h->clickText('On');
    $h->frame(2);
    $h->clickText('On');
    $h->frame(2);
    $h->clickText('Default');
    $h->frame(2); // the menu's button, showing its choice
    $h->menuLabels() !== null ? $h->chooseMenuItem('Slower') : $h->clickText('Slower');
    $h->frame(2); // the system's menu where it has one
    return [$h->haptics, [$hapticApp->on, $hapticApp->mode, $hapticApp->speed]];
};
same(
    [
        [
            ['light', 'selection', 'selection'],
            [true,    1,           1],
        ],
        [[], [true, 1, 1]],
    ],
    [$played(true), $played(false)],
    'haptics as UIKit\'s controls play them, on a touch screen alone',
);

// At the accessibility text sizes a phone's form row puts its title over its control, as UIKit's cells then; at the
// usual sizes beside it.
$axApp = new class {
    public int $size = 0;
};
$stacked = function (float $scale) use ($axApp): bool {
    $h = new Headless(
        fn(Context $c) => Content::render(fn() => Form()(Section()(Picker('Text Size', selection: $axApp->size)(Text(
            'Largest Accessibility Size',
        )->tag(0)))), $c),
        393,
        400,
    );
    $h->rt->touch = true;
    $h->theme = \MyPHP\UI\Theme::phone(false)->follow(new \MyPHP\UI\Preferences(textScale: $scale));
    $h->frame(2);
    return $h->rect($h->byText('Largest Accessibility Size'))[1] > ($h->rect($h->byText('Text Size'))[1] + 8);
};
same(
    [false, true],
    [$stacked(1.0), $stacked(40 / 17)],
    'a form row\'s title over its control at the accessibility sizes',
);

// tabBarMinimizeBehavior(.onScrollDown), as iOS 26's: the page scrolled down shrinks the phone's tab bar to the chosen
// tab, a tap on it brings the bar back; without it the bar stays whole.
$minApp = new class {
    public string $tab = 'a';
};
$tabsShown = function (\TabBarMinimizeBehavior $b, bool $tapBack = false) use ($minApp): array {
    $h = new Headless(fn(Context $c) => Content::render(fn() => TabView(selection: $minApp->tab)(
        Tab('Alpha', systemImage: 'gearshape', value: 'a')(
            Form()(Section()(...array_map(fn(int $i) => Text("Row $i"), range(0, 40))))->navigationTitle('Long'),
        ),
        Tab('Beta', systemImage: 'list.bullet', value: 'b')(Text('B')),
    )
        ->tabViewStyle(\TabViewStyle::sidebarAdaptable)
        ->tabBarMinimizeBehavior($b), $c), 393, 852);
    $h->rt->touch = true;
    $h->theme = \MyPHP\UI\Theme::phone(false);
    $h->frame(3);
    for ($k = 0; $k < 4; $k++) {
        $h->wheel(196, 400, 0, -200);
        $h->frame(2);
    }
    $h->frame(30);
    usleep(300_000);
    $h->frame(3); // the bar's 0.25 s to shrink
    $shown = [$h->byLabel('Alpha') !== null, $h->byLabel('Beta') !== null];
    if ($tapBack) {
        $h->clickOn($h->byLabel('Alpha'));
        $h->frame(3);
        usleep(300_000);
        $h->frame(3);
        $shown = [$h->byLabel('Alpha') !== null, $h->byLabel('Beta') !== null];
    }
    return $shown;
};
same(
    [[true, false], [true, true], [true, true]],
    [
        $tabsShown(\TabBarMinimizeBehavior::onScrollDown),
        $tabsShown(\TabBarMinimizeBehavior::onScrollDown, true),
        $tabsShown(\TabBarMinimizeBehavior::automatic),
    ],
    'the tab bar shrunk to the chosen tab as the page scrolls down, whole again on a tap, whole without the behavior',
);

// On a tablet held upright, the tabs are iPadOS 26's capsule centered at the top, their titles in it; a tap chooses.
$padTabs = new class {
    public string $tab = 'home';
};
$h = new Headless(fn(Context $c) => Content::render(fn() => TabView(selection: $padTabs->tab)(
    Tab('Home', systemImage: 'house', value: 'home')(Text('Home page')),
    Tab('Library', systemImage: 'folder', value: 'library')(Text('Library page')),
), $c), 820, 1180);
$h->rt->touch = true;
$h->theme = \MyPHP\UI\Theme::phone(false);
$h->frame(3);
$hr = $h->rect($h->byLabel('Home'));
$lr2 = $h->rect($h->byLabel('Library'));
$h->clickOn($h->byLabel('Library'));
$h->frame(3);
same(
    [true, 'library'],
    [abs((($hr[0] + $lr2[0] + $lr2[2]) / 2) - 410) < 6, $padTabs->tab],
    'a tablet\'s tabs centered at the top, chosen by a tap',
);

// On a tablet a sheet is iPadOS's page sheet: centered, 700 wide, as high as the window less its margins, its detents a phone's.
$padApp = new class {
    public bool $open = true;
};
$h = new Headless(fn(Context $c) => Content::render(fn() => Text('Page')->sheet(
    isPresented: $padApp->open,
    content: fn() => Text('Pad sheet')
        ->presentationDetents([\PresentationDetent::medium()]),
), $c), 1024, 1366);
$h->rt->touch = true;
$h->theme = \MyPHP\UI\Theme::phone(false);
for ($k = 0; $k < 5; $k++) {
    usleep(100_000);
    $h->frame(2);
}
$pad = null;
$find = function (Node $n) use (&$find, &$pad) {
    if ($n->role === \MyPHP\UI\Role::DIALOG) {
        $pad = $n;
    }
    foreach ($n->kids as $k) {
        $find($k);
    }
};
$find($h->root);
$pr = $h->rect($pad);
same(
    [700.0, 512.0, true],
    [$pr[2], $pr[0] + ($pr[2] / 2), $pr[3] > 1200],
    'a tablet\'s sheet: centered, 700 wide, nearly the window high',
);

// presentationDetents([.medium, .large]), as SwiftUI's: the sheet opens at half the window, a drag up takes it to the
// whole, a drag down past the smallest closes it.
$detentApp = new class {
    public bool $open = true;
};
$h = new Headless(fn(Context $c) => Content::render(fn() => Text('Page')->sheet(
    isPresented: $detentApp->open,
    content: fn() => Text('Sheet body')
        ->presentationDetents([\PresentationDetent::medium(), \PresentationDetent::large()]),
), $c), 393, 852);
$h->rt->touch = true;
$h->theme = \MyPHP\UI\Theme::phone(false);
$dialogOf = function (Node $n) use (&$dialogOf): ?Node {
    if ($n->role === \MyPHP\UI\Role::DIALOG) {
        return $n;
    }
    foreach ($n->kids as $k) {
        if (($f = $dialogOf($k)) !== null) {
            return $f;
        }
    }
    return null;
};
$worlds = new \ReflectionProperty(\MyPHP\UI\Runtime::class, 'worlds');
$sheetTop = function () use ($h, $dialogOf, $worlds): ?float { // where it shows, moved by its drag
    $d = $dialogOf($h->root);
    if ($d === null) {
        return null;
    }
    $r = $h->rt->rectOf($d->id);
    $w = $worlds->getValue($h->rt)[$d->id] ?? null;
    return $w !== null ? $w->bounds(...$r)[1] : $r[1];
};
$settle = function () use ($h): void {
    $h->frame(3);
    usleep(500_000);
    $h->frame(5);
};
$h->frame(2);
$rising = $sheetTop(); // shown now: below its place, rising (it showed at its place at once)
$settle();
$atMedium = $sheetTop();
$h->press(196, $atMedium + 10);
for ($y = $atMedium + 10; $y > 100; $y -= 40) {
    $h->drag(196, $y);
}
$h->release(196, 100);
$settle();
$atLarge = $sheetTop();
$h->press(196, $atLarge + 10);
for ($y = $atLarge + 10; $y < 840; $y += 60) {
    $h->drag(196, $y);
}
$h->release(196, 840);
$settle();
$settle();
same(
    [true, true, true, false],
    [$rising > ($atMedium + 100), abs($atMedium - (852 / 2)) < 20, $atLarge < 20, $detentApp->open],
    'a sheet rising from below to half the window, dragged to the whole, dragged down and gone',
);

// Closed by the app (a Done button), it goes back down below the window, then is gone; the page takes taps meanwhile.
$detentApp->open = true;
$settle();
$settle();
$up = $sheetTop();
$h->rt->accessibilityOn();
$h->frame();
$hasDialog = static fn() => array_any(
    $h->rt->accessTree->nodes,
    static fn($node) => $node->role === \MyPHP\UI\Role::DIALOG,
);
check($hasDialog(), 'a presented sheet owns accessibility');
$detentApp->open = false;
$h->frame();
check(!$hasDialog(), 'a dismissing sheet immediately releases accessibility');
usleep(100_000);
$h->frame();
$goingDown = $sheetTop();
$settle();
same(
    [true, true, null],
    [$up !== null, $goingDown !== null && $goingDown > $up, $sheetTop()],
    'a sheet closed goes down, then is gone',
);

// A phone's tabs and their page make no cycle of references frame after frame (the tab bar's fade held the tabs'
// node, which held the page holding the fade: thousands of cycles in ten seconds, MemoryWatch warned).
$cycleApp = new class {
    public string $tab = 'a';
};
$h = new Headless(fn(Context $c) => Content::render(fn() => TabView(selection: $cycleApp->tab)(
    Tab('A', systemImage: 'gearshape', value: 'a')(Form()(Section()(Text('Row')))->navigationTitle('Page')),
)
    ->tabViewStyle(\TabViewStyle::sidebarAdaptable), $c), 393, 852);
$h->rt->touch = true;
$h->theme = \MyPHP\UI\Theme::phone(false);
$h->frame(3);
gc_collect_cycles();
$was = gc_status()['collected'];
for ($i = 0; $i < 20; $i++) {
    $h->frame();
}
gc_collect_cycles();
same(0, gc_status()['collected'] - $was, 'a phone\'s tabs make no cycle each frame');

// A row of a list swiped toward the start, as a Mail's: across the row, a button in it too (the press goes to the row
// once it moves), a full swipe running the first action rather than the button's tap.
$swiped = new \ArrayObject();
$h = new Headless(fn(Context $c) => Content::render(fn() => ListView(3)(fn(int $i) => Button(
    action: fn() => $swiped->append("tap $i"),
    label: Text("Row $i"),
)
    ->buttonStyle(\ButtonStyle::plain)
    ->swipeActions(Button('Delete', role: \ButtonRole::destructive, action: fn() => $swiped->append(
        "delete $i",
    ))))->listStyle(\ListStyle::plain), $c), 393, 600);
$h->rt->touch = true;
$h->theme = \MyPHP\UI\Theme::phone(false);
$h->frame(3);
[, $y] = $h->middle($h->byText('Row 0'));
$h->hover(300, $y);
$h->press(300, $y);
foreach ([290, 270, 250, 230, 210, 190, 170, 150, 130, 110, 90, 70] as $px) {
    usleep(15_000);
    $h->drag($px, $y);
}
usleep(100_000);
$h->release(70, $y);
for ($k = 0; $k < 5; $k++) {
    usleep(100_000);
    $h->frame(2);
}
$h->clickText('Row 1');
$h->frame(2);
same(
    ['delete 0', 'tap 1'],
    $swiped->getArrayCopy(),
    'a list\'s row of a button swiped through runs its first action; a tap on another is its button\'s',
);

// Their content at the row's start whatever its width, as a list's rows (centered, rows of shorter text stood in from it).
$h = new Headless(fn(Context $c) => Content::render(fn() => ListView(['Short', 'A much longer row'])(
    fn(string $t) => Button(action: fn() => null, label: Text(verbatim: $t))
        ->buttonStyle(\ButtonStyle::plain)
        ->swipeActions(Button('Delete', action: fn() => null)),
)
    ->listStyle(\ListStyle::plain), $c), 393, 600);
$h->rt->touch = true;
$h->theme = \MyPHP\UI\Theme::phone(false);
$h->frame(3);
same(
    $h->rect($h->byText('A much longer row'))[0],
    $h->rect($h->byText('Short'))[0],
    'a swiped row\'s content at its start',
);

// A list's row of one button, or of a view with a context menu, is that control across the row, as SwiftUI's List: a tap
// beside its text runs the button, a press there finds the menu.
$rowRan = new \ArrayObject();
$h = new Headless(fn(Context $c) => Content::render(fn() => ListView(['Short'])(fn(string $t) => Button(
    action: fn() => $rowRan->append('tap'),
    label: Text(verbatim: $t),
)
    ->buttonStyle(\ButtonStyle::plain)
    ->contextMenu(Button('Copy', action: fn() => null)))->listStyle(\ListStyle::plain), $c), 393, 600);
$h->rt->touch = true;
$h->theme = \MyPHP\UI\Theme::phone(false);
$h->frame(3);
[, $y] = $h->middle($h->byText('Short'));
$h->click(370, $y);
$h->frame(2);
same(
    [['tap'], true],
    [$rowRan->getArrayCopy(), $h->rt->hasContextMenuAt(370, $y)],
    'a tap and a press at the row\'s far end are its button\'s and its menu\'s',
);

// confirmationDialog's cancel-role Button is the action sheet's own Cancel, below, not one more choice; its action runs as it closes.
$confirmApp = new class {
    public bool $asked = true;
    public array $ran = [];
};
$h = new Headless(fn(Context $c) => Content::render(fn() => Text('Page')->confirmationDialog(
    'Clear?',
    isPresented: $confirmApp->asked,
    actions: [
        Button('Clear Log', role: \ButtonRole::destructive, action: function () use ($confirmApp) {
            $confirmApp->ran[] = 'clear';
        }),
        Button('Cancel', role: \ButtonRole::cancel, action: function () use ($confirmApp) {
            $confirmApp->ran[] = 'cancel';
        }),
    ],
), $c), 393, 852);
$h->rt->touch = true;
$h->frame(2);
$cancels = count(array_filter($h->texts(), fn($t) => $t === 'Cancel'));
$h->clickText('Cancel');
$h->frame(2);
same(
    [1, ['cancel'], false],
    [$cancels, $confirmApp->ran, $confirmApp->asked],
    'one Cancel, its action run as it closes the sheet',
);

// A UIKit command list is scoped to the current frame, not all shortcuts ever rendered.
$letters = new Headless(static function (Context $c): void {
    $c->shortcut('l', \MyPHP\UI\Key::COMMAND);
    $c->shortcut('L', \MyPHP\UI\Key::COMMAND);
    $c->shortcut('x', \MyPHP\UI\Key::COMMAND);
    $c->shortcut('e', \MyPHP\UI\Key::SHIFT);
    $c->shortcut(\MyPHP\UI\Key::RETURN, \MyPHP\UI\Key::COMMAND);
});
$letters->frame(2);
same('l', $letters->rt->commandLetters(), 'only distinct plain Command letters, excluding editing');
$letters->rt->shortcut('t', \MyPHP\UI\Key::COMMAND);
same('lt', $letters->rt->commandLetters(), 'another binding in this frame');
foreach (['1', '9', '0', '[', ']', '=', '-', '+', 'x', 'z', 'ab'] as $input) {
    $letters->rt->shortcut($input, \MyPHP\UI\Key::COMMAND);
}
$letters->rt->shortcut('t', \MyPHP\UI\Key::COMMAND | \MyPHP\UI\Key::SHIFT);
$letters->rt->shortcut('z', \MyPHP\UI\Key::COMMAND | \MyPHP\UI\Key::SHIFT);
same(
    'lt190[]=-+T',
    $letters->rt->commandLetters(),
    'digits and explicit Shift-Command, not editing or multi-character keys',
);
$letters->frame(2);
same('l', $letters->rt->commandLetters(), 'stale binding withdrawn');

// A long press on a row with a contextMenu on a phone opens the view's own menu (Context::touchMenu), as UIKit's: a tap on
// an item runs it and closes the menu; a tap beside closes it, nothing chosen.
$menuRan = new \ArrayObject();
$subRan = new \ArrayObject();
$h = new Headless(
    function (Context $c) use ($menuRan, $subRan) {
        Content::render(fn() => ListView(2)(fn(int $i) => Text("Row $i")
            ->contextMenu(
                Button('Copy Hex', action: fn() => $menuRan->append("copy $i"), systemImage: 'doc.on.doc'),
                Menu('Organize')(
                    Menu('Move')(Button('Work', action: fn() => $subRan->append("move $i"))),
                    Button('Archive', action: fn() => $menuRan->append("archive $i")),
                ),
                Button('Delete', role: \ButtonRole::destructive, action: fn() => $menuRan->append("delete $i")),
            ))
            ->listStyle(\ListStyle::plain), $c);
        $c->touchMenu();
    },
    393,
    852,
);
$h->rt->touch = true;
$h->theme = \MyPHP\UI\Theme::phone(false);
$h->rt->popupMenu = function (array $items, float $x, float $y, bool $rtl, \Closure $chosen) use ($h): void {
    $h->rt->touchMenu = ['items' => $items, 'x' => $x, 'y' => $y, 'chosen' => $chosen];
};
$h->frame(2);
[$x, $y] = $h->middle($h->byText('Row 1'));
$h->rightClick($x, $y);
$h->frame(2);
$shown = in_array('Copy Hex', $h->texts(), true);
$h->clickText('Organize');
$h->frame(2);
check(in_array('Move', $h->texts(), true) && !in_array('Delete', $h->texts(), true), 'touch submenu replaces the root');
$h->clickText('Back');
$h->frame(2);
check(in_array('Delete', $h->texts(), true) && !$menuRan->count(), 'touch submenu Back runs no command');
$h->clickText('Delete');
$h->frame(2);
$fading = in_array('Copy Hex', $h->texts(), true); // it fades out, not gone at once
$endOfFade = $h->rt->now + 300_000_000;
$h->rt->clock = static fn() => $endOfFade;
$h->frame(1);
check(
    $h->rt->touchMenu === null && $h->rt->liftNode === null && $h->byText('Copy Hex') === null,
    'the last fading frame retires the lifted preview and actions without a further input',
);
$h->rt->clock = null;
$h->rightClick($x, $y);
$h->frame(2);
$h->click(20, 800);
for ($k = 0; $k < 4; $k++) {
    usleep(100_000);
    $h->frame(2);
}
same(
    [true, true, ['delete 1'], false, null],
    [$shown, $fading, $menuRan->getArrayCopy(), in_array('Copy Hex', $h->texts(), true), $h->rt->touchMenu],
    'a phone\'s context menu: shown, an item chosen and the menu fading out, a tap beside closes it',
);
$h->rightClick($x, $y);
$h->frame(2);
foreach (['Organize', 'Move', 'Work'] as $item) {
    $h->clickText($item);
    $h->frame(2);
}
same(['move 1'], $subRan->getArrayCopy(), 'deep touch choice preserves its original row and runs once');
// A node on the window's right (a message of one's own): the menu lined up with its right edge, as a messenger's.
$h2 = new Headless(
    function (Context $c) {
        Content::render(fn() => VStack()(HStack()(Spacer(), Text('Mine')
            ->padding(12)
            ->contextMenu(
                Button('Copy', action: fn() => null),
                Button('Delete', role: \ButtonRole::destructive, action: fn() => null),
            ))->padding(16))
            ->frame(maxWidth: INF, maxHeight: INF), $c);
        $c->touchMenu();
    },
    393,
    852,
);
$h2->rt->touch = true;
$h2->theme = \MyPHP\UI\Theme::phone(false);
$h2->rt->popupMenu = function (array $items, float $x, float $y, bool $rtl, \Closure $chosen) use ($h2): void {
    $h2->rt->touchMenu = ['items' => $items, 'x' => $x, 'y' => $y, 'chosen' => $chosen];
};
$h2->frame(2);
[$mx, $my] = $h2->middle($h2->byText('Mine'));
$h2->rightClick($mx, $my);
$h2->frame(3);
$lr = $h2->rt->touchMenu['rect'];
$grownR = min(1.02, (393 - 16) / $lr[2]);
$menuRight = null;
$walk = function (Node $n) use (&$walk, &$menuRight, $h2) {
    if ($n->role === \MyPHP\UI\Role::MENU) {
        $r = $h2->rect($n);
        $menuRight = $r[0] + $r[2];
    }
    foreach ($n->kids as $k) {
        $walk($k);
    }
};
$walk($h2->frame());
same(
    round($lr[0] + ($lr[2] / 2) + (($lr[2] * $grownR) / 2), 3),
    round($menuRight, 3),
    'a node on the right: the menu lined up with its right edge',
);
// disabled() in a context menu greys the item out and its action does not run, as SwiftUI's: a Button's, a Menu's whole submenu.
$greyRan = 0;
$h3 = new Headless(fn(Context $c) => Content::render(fn() => Text('Item')
    ->padding(12)
    ->contextMenu(
        Button('Mute', action: function () use (&$greyRan) {
            $greyRan++;
        })->disabled(),
        Button('Copy', action: function () use (&$greyRan) {
            $greyRan += 10;
        }),
        Menu('More')(Button('Inside', action: fn() => null))->disabled(),
    ), $c), 300, 200);
$h3->frame(2);
[$mx, $my] = $h3->middle($h3->byText('Item'));
$h3->rightClick($mx, $my);
$h3->frame(2);
$items = $h3->menu['items'] ?? [];
same(
    [['Mute', true], ['Copy', false], ['More', true]],
    array_map(fn(\MyPHP\MenuItem $it) => [$it->label, $it->disabled], $items),
    'disabled() greys out a context menu\'s Button and Menu',
);
check(!$h3->chooseMenuItem('Mute') && $greyRan === 0, 'a disabled item is not chosen, its action not run');
// A ShareLink in a menu, as SwiftUI's on a Mac: a Share submenu of the system's sharing services (NSSharingService); off a Mac
// the one item that copies, as its button does. A menu threw on it before.
$h4 = new Headless(
    fn(Context $c) => Content::render(fn() => Text('Link')
        ->padding(12)
        ->contextMenu(ShareLink('https://example.com/'), Button('Copy', action: fn() => null)), $c),
    300,
    200,
);
$h4->frame(2);
[$mx, $my] = $h4->middle($h4->byText('Link'));
$h4->rightClick($mx, $my);
$h4->frame(2);
same(['Share', 'Copy'], $h4->menuLabels(), 'a ShareLink is a menu item, Share');
$menuSrc = (string) file_get_contents(dirname(__DIR__) . '/src/UI/Declarative/Menu.php');
check(
    str_contains($menuSrc, '$v instanceof ShareLink => self::share(')
    && str_contains($menuSrc, 'Platform\\Darwin\\Sharing::services($item)')
    && str_contains($menuSrc, '->icon($service[\'png\'] === null ? null : \\MyPHP\\MenuIcon::of($service[\'png\']))')
    && str_contains(
        (string) file_get_contents(dirname(__DIR__) . '/src/Platform/Darwin/Sharing.php'),
        "'sharingServicesForItems:'",
    ),
    'on a Mac it is a submenu of the sharing services that take its item',
);

// The finger that opened it held on: slid onto an item it presses it, lifted there chooses it, as UIKit's; lifted where it opened, nothing.
$h->rightClick($x, $y);
$h->rt->touchMenuFinger = [$x, $y, false];
$h->frame(2);
$sharp = $h->rt->touchMenu['rect'] ?? null;
$images = 0;
$walk = function (Node $n) use (&$walk, &$images) {
    if ($n->role === \MyPHP\UI\Role::MENU) {
        foreach ($n->kids as $row) {
            foreach ($row->kids as $k) {
                if ($k->kind === Node::IMAGE) {
                    $images++;
                }
            }
        }
    }
    foreach ($n->kids as $k) {
        $walk($k);
    }
};
$walk($h->frame());
same(
    ['doc.on.doc', 2],
    [$h->rt->touchMenu['items'][0]->systemImage, $images],
    'a Button\'s systemImage plus one submenu disclosure',
);
$liftedStart = $sharp[0] + (($sharp[2] * (1 - min(1.02, (393 - 16) / $sharp[2]))) / 2);
same(
    $liftedStart + 16 + 20 + 12,
    $h->rect($h->byText('Copy Hex'))[0],
    'the menu lined up with the lifted row\'s start (its items 16 in, the labels after a column of symbols 20 wide, 12 apart)',
);
$liftedRow =
    ($h->rt->liftNode?->contextPreview ?? false) && $h->rt->liftNode->id !== ($h->rt->touchMenu['target'] ?? -1); // the list's whole cell, not the Text in its padding
$withCopy = $h->paint()->n;
$kept = $h->rt->liftNode;
$h->rt->liftNode = null;
$without = $h->paint()->n;
$h->rt->liftNode = $kept;
same(
    [true, true],
    [$liftedRow, $withCopy > $without],
    'the pressed row\'s cell lifted: recorded, and painted again over the blur',
);
$h->rt->touchMenuFinger = [$x, $y, true];
$h->frame(2);
$still = $h->rt->touchMenu !== null && $menuRan->count() === 1;
$r = $h->rt->rectOf($h->byText('Copy Hex')->id);
$h->rt->touchMenuFinger = [$r[0] + 4, $r[1] + 4, false];
$h->frame(2);
$h->rt->touchMenuFinger = [$r[0] + 4, $r[1] + 4, true];
$h->frame(2);
same(
    [true, true, ['delete 1', 'copy 1']],
    [$sharp !== null && $y >= $sharp[1] && $y < ($sharp[1] + $sharp[3]), $still, $menuRan->getArrayCopy()],
    'the row kept sharp; a lift where it opened chooses nothing; slid onto Copy Hex and lifted, it is chosen',
);

// searchable() on a phone: iOS 26's field, a capsule 44 high 16 in from the sides, no border, the prompt in it.
$query = '';
$h = new Headless(
    function (Context $c) use (&$query) {
        Content::render(fn() => ListView(['Result'])(fn(string $t) => Text(verbatim: $t))
            ->listStyle(\ListStyle::plain)
            ->searchable($query, prompt: 'Find frames'), $c);
    },
    393,
    852,
);
$h->rt->touch = true;
$h->theme = \MyPHP\UI\Theme::phone(true);
$h->frame(2);
$field = null;
$walk = function (Node $n) use (&$walk, &$field) {
    if ($n->kind === Node::INPUT) {
        $field = $n;
    }
    foreach ($n->kids as $k) {
        $walk($k);
    }
};
$walk($h->frame());
$r = $h->rect($field);
same(
    [16.0, 393.0 - 32, 44.0, 22.0, 0.0, 'Find frames'],
    [$r[0], $r[2], $r[3], $field->radius, $field->borderWidth, $field->text],
    'a phone\'s search field as iOS 26\'s',
);
// searchScopes(): its choices a segmented control across under the field, bound to the scope.
$scopeApp = new class {
    public string $q = '';
    public string $scope = 'media';
};
$h = new Headless(fn(Context $c) => Content::render(fn() => ListView(['Result'])(fn(string $t) => Text(verbatim: $t))
    ->listStyle(\ListStyle::plain)
    ->searchable($scopeApp->q)
    ->searchScopes(
        $scopeApp->scope,
        Text('Media')->tag('media'),
        Text('Servers')->tag('servers'),
        Text('Widgets')->tag('widgets'),
    ), $c), 393, 852);
$h->rt->touch = true;
$h->theme = \MyPHP\UI\Theme::phone(false);
$h->frame(2);
$fieldBottom = null;
$walk = function (Node $n) use (&$walk, &$fieldBottom, $h) {
    if ($n->kind === Node::INPUT) {
        $r = $h->rect($n);
        $fieldBottom = $r[1] + $r[3];
    }
    foreach ($n->kids as $k) {
        $walk($k);
    }
};
$walk($h->frame());
$m = $h->rect($h->byText('Media'));
$w = $h->rect($h->byText('Widgets'));
$h->clickText('Servers');
$h->frame(2);
same(
    [true, true, 'servers'],
    [$m[1] > $fieldBottom, ($w[0] + $w[2]) > 300, $scopeApp->scope],
    'the scopes under the field, across the view; a tap on one chooses it',
);
try {
    Text('x')->searchScopes($scopeApp->scope, Text('A')->tag('a'));
    $threw = false;
} catch (\LogicException) {
    $threw = true;
}
same(true, $threw, 'searchScopes() without searchable() says where it goes');

// NumberField, DecimalField and EditableText: the engine's number input, decimal input and editable text as views,
// bound to the state, each titled in a Form.
$fieldsApp = new class {
    public int $copies = 1;
    public string $price = '19.99';
    public string $name = 'Notes.txt';
};
$h = new Headless(
    fn() => Form()(
        NumberField('Copies', value: $fieldsApp->copies, in: [1, 9]),
        DecimalField('Price', value: $fieldsApp->price, in: ['0', '100'], step: '0.01'),
        EditableText(text: $fieldsApp->name),
    ),
    420,
    300,
);
$h->frame(2);
$inputs = [];
$walk = function (Node $n) use (&$walk, &$inputs) {
    if ($n->kind === Node::INPUT) {
        $inputs[] = $n;
    }
    foreach ($n->kids as $k) {
        $walk($k);
    }
};
$walk($h->root);
$h->clickOn($inputs[0]);
$h->up();
$h->up();
$h->frame(2);
$h->clickOn($inputs[1]);
$h->up();
$h->frame(2);
same(
    [3, '20.00', true],
    [$fieldsApp->copies, $fieldsApp->price, in_array('Notes.txt', $h->texts(), true)],
    'Up steps the number and the decimal fields; the editable text shows its text',
);

// A NavigationSplitView's sidebar of the app's data, as SwiftUI's takes any List: rows of any views, a selection, a search
// field and a context menu over it.
$splitApp = new class {
    public ?int $chosen = null;
    public string $query = '';
    public array $notes = [
        ['id' => 1, 'title' => 'Groceries', 'line' => 'Milk'],
        ['id' => 2, 'title' => 'Ideas', 'line' => 'A notepad'],
    ];
};
$h = new Headless(
    fn() => NavigationSplitView(
        ListView(
            array_values(array_filter(
                $splitApp->notes,
                fn($n) => $splitApp->query === '' || stripos($n['title'], $splitApp->query) !== false,
            )),
            id: 'id',
            selection: $splitApp->chosen,
        )(
            fn(array $n) => VStack(alignment: HorizontalAlignment::leading)(
                Text(verbatim: $n['title'])->bold(),
                Text(verbatim: $n['line'])->foregroundStyle(Color::secondary),
            ),
        )
            ->searchable($splitApp->query)
            ->contextMenu(menu: fn(array $ids) => [Button('Delete', action: fn() => null)]),
        $splitApp->chosen === null ? Text('No note') : Text(verbatim: 'Showing ' . $splitApp->chosen),
    ),
    800,
    500,
);
$h->frame(2);
$h->clickText('Ideas');
$h->frame(2);
$shownIdeas = in_array('Showing 2', $h->texts(), true);
$splitApp->query = 'gro';
$h->frame(2);
same(
    [2, true, true, false],
    [
        $splitApp->chosen,
        $shownIdeas,
        in_array('Groceries', $h->texts(), true),
        in_array('A notepad', $h->texts(), true),
    ],
    'a sidebar of data rows: two-line rows chosen, the detail following, the search filtering',
);

// A desktop sidebar can own its toolbar and fixed top inset while keeping
// native tagged-row selection; hiding the detail bar does not duplicate it.
$chrome = new class {
    public string $selection = 'a', $address = '';
    public NavigationSplitViewVisibility $visibility = NavigationSplitViewVisibility::all;
    public int $clicks = 0, $closed = 0, $added = 0;
};
$chromeUI = new Headless(
    fn() => NavigationSplitView(
        ListView(selection: $chrome->selection)(
            Label('First Row', systemImage: 'globe')->tag('a')->contextMenu(Button(
                'Close Row',
                action: fn() => $chrome->closed++,
            )),
            Divider(),
            Button('Add Row', action: fn() => $chrome->added++),
            Text('Second Row')->tag('b'),
        )
            ->toolbar(Button('Sidebar Action', action: fn() => $chrome->clicks++))
            ->safeAreaInset(Edge::top, content: fn() => TextField(
                'Sidebar Address',
                text: $chrome->address,
            )->labelsHidden()),
        Text('Page Body')
            ->navigationTitle('Hidden Detail Title')
            ->toolbar(Button('Hidden Detail Action', action: fn() => null))
            ->toolbarVisibility(Visibility::hidden, for: ToolbarPlacement::navigationBar),
        columnVisibility: $chrome->visibility,
    ),
    800,
    500,
);
$chromeUI->frame(3);
$sidebarField = $chromeUI->byLabel('Sidebar Address');
check(
    $sidebarField !== null && $chromeUI->rect($sidebarField)[0] < 220 && $chromeUI->byText('Sidebar Action') !== null,
    'sidebar toolbar and top inset render in sidebar',
);
check(
    $chromeUI->byText('Hidden Detail Title') === null
    && $chromeUI->byText('Hidden Detail Action') === null
    && $chromeUI->byText('Page Body') !== null,
    'hidden detail navigation toolbar is not rendered elsewhere',
);
$chromeUI->clickText('Sidebar Action');
$chromeUI->frame(2);
same(1, $chrome->clicks, 'sidebar toolbar action works');
$chromeUI->clickText('Second Row');
$chromeUI->frame(2);
same('b', $chrome->selection, 'fixed inset retains native tagged sidebar selection');
$chromeUI->clickText('Add Row');
$chromeUI->frame(2);
same(
    [1, 'b'],
    [$chrome->added, $chrome->selection],
    'untagged action and divider share native scroll without selecting a data row',
);
$row = $chromeUI->byText('First Row');
$chromeUI->rightClick(...$chromeUI->middle($row));
$chromeUI->chooseMenuItem('Close Row');
same(1, $chrome->closed, 'tagged sidebar row context menu reaches its declarative action');
// The regular touch split must honor the same explicit toolbar as the desktop.
$chromeUI->rt->touch = true;
$chromeUI->frame(4);
$action = $chromeUI->byText('Sidebar Action');
check(
    $action !== null
    && $chromeUI->rect($action)[0] < 260
    && $chromeUI->rect($action)[1] < $chromeUI->rect($chromeUI->byLabel('Sidebar Address'))[1],
    'tablet sidebar toolbar is above the fixed address field',
);
if ($action !== null) {
    $chromeUI->clickText('Sidebar Action');
    $chromeUI->frame(2);
}
same([2, 'b'], [$chrome->clicks, $chrome->selection], 'tablet sidebar toolbar acts without changing selection');
// A tagged native sidebar can reveal trailing buttons without selecting
// or changing the stable row identity when its selection tag changes.
$rows = new class {
    public string $selected = 'a', $tag = 'saved';
    public int $actions = 0;
};
$rowUI = new Headless(
    fn() => NavigationSplitView(
        ListView(selection: $rows->selected)(
            Text('Other Row')->tag('a'),
            Label('Long Saved Destination', systemImage: 'globe')
                ->id('saved-stable')
                ->tag($rows->tag)
                ->frame(height: 36)
                ->font(\Font::system(13, \Weight::medium))
                ->opacity(0.55)
                ->sidebarTrailing(fn(bool $hovered) => $hovered
                    ? Button('Unload saved', action: fn() => $rows->actions++)->buttonStyle(\ButtonStyle::plain)
                    : null),
        ),
        Text('Detail'),
    ),
    640,
    400,
);
$rowUI->frame(3);
$label = $rowUI->byText('Long Saved Destination');
check($label !== null && $rowUI->byText('Unload saved') === null, 'trailing action absent until hover');
$rowUI->hover(...$rowUI->middle($label));
$rowUI->frame(3);
check($rowUI->byText('Unload saved') !== null, 'hover reveals trailing action');
$rowUI->clickText('Unload saved');
$rowUI->frame(2);
same([1, 'a'], [$rows->actions, $rows->selected], 'trailing button does not choose its nonselected row');
$trailingRect = $rowUI->rect($rowUI->byText('Unload saved'));
check(
    ($trailingRect[0] + $trailingRect[2]) <= 220.0,
    'long sidebar title never pushes trailing button past sidebar width',
);
// Short and long sidebar titles must align their trailing buttons at the exact same x and width.
$alignSel = 'a';
$alignUI = new Headless(
    fn() => NavigationSplitView(
        ListView(selection: $alignSel)(
            Label('Grok', systemImage: 'globe')
                ->tag('a')
                ->frame(height: 36)
                ->font(\Font::system(13, \Weight::medium))
                ->padding(\Edge::leading, 20)
                ->sidebarTrailing(fn() => HStack(spacing: 0)(
                    Button(action: fn() => null, label: Text('-')->frame(width: 20, height: 20))
                        ->buttonStyle(\ButtonStyle::plain)
                        ->accessibilityLabel('ShortTrail'),
                )),
            Label('ChatGPT: Chat, Work, Create, Very Long Title That Must Ellipsize', systemImage: 'globe')
                ->tag('b')
                ->frame(height: 36)
                ->font(\Font::system(13, \Weight::medium))
                ->padding(\Edge::leading, 20)
                ->sidebarTrailing(fn() => HStack(spacing: 0)(
                    Button(action: fn() => null, label: Text('-')->frame(width: 20, height: 20))
                        ->buttonStyle(\ButtonStyle::plain)
                        ->accessibilityLabel('LongTrail'),
                )),
        ),
        Text('Detail'),
    ),
    640,
    400,
);
$alignUI->frame(3);
[$sx, , $sw] = $alignUI->rect($alignUI->byLabel('ShortTrail'));
[$lx, , $lw] = $alignUI->rect($alignUI->byLabel('LongTrail'));
same([$sx, $sw], [$lx, $lw], 'short and long sidebar titles place trailing action at identical x and width');
$rowIdentityBefore = $rowUI->byText('Long Saved Destination')->id;
$rows->tag = 'live';
$rowUI->frame(3);
same(
    $rowIdentityBefore,
    $rowUI->byText('Long Saved Destination')->id,
    'explicit sidebar row identity survives unloaded/live tag change',
);
$weighted = new Headless(
    fn() => Text('A long weighted label that cannot fit')
        ->font(\Font::system(13, \Weight::medium))
        ->lineLimit(1)
        ->frame(width: 70),
    150,
    100,
);
$weighted->frame(3);
$weightedText = $weighted->byText('A long weighted label that cannot fit');
check(
    $weightedText !== null
    && $weightedText->kind === Node::RICH
    && $weightedText->textLayout()->truncated
    && $weightedText->textLayout()->width <= 70.5,
    'single-line medium text internally ellipsizes within its allocated width',
);
$rowUI->clickText('Long Saved Destination');
$rowUI->frame(2);
same('live', $rows->selected, 'ordinary row click still selects live tag');
$tileActions = new class {
    public int $select = 0, $reset = 0;
};
$tileUI = new Headless(
    fn() => Button('Tile', action: fn() => $tileActions->select++)
        ->frame(width: 100, height: 48)
        ->overlay(Button('Reset', action: fn() => $tileActions->reset++), Alignment::topTrailing),
    240,
    100,
);
$tileUI->frame(3);
$tileUI->clickText('Reset');
$tileUI->frame(2);
same([0, 1], [$tileActions->select, $tileActions->reset], 'overlay reset button acts without selecting its tile');

$indentDrag = new class {
    public string $selected = 'a';
    public float $draggedDy = 0.0;
};
$indentUI = new Headless(
    fn() => NavigationSplitView(
        ListView(selection: $indentDrag->selected)(
            Text('Root Row')->tag('a'),
            Label('Nested Row', systemImage: 'folder')
                ->tag('b')
                ->padding(\Edge::leading, 20)
                ->border(Color::accentColor, 1.5)
                ->gesture(
                    \DragGesture(minimumDistance: 3)
                        ->onEnded(
                            fn(\MyPHP\UI\Declarative\DragGestureValue $v) => $indentDrag->draggedDy =
                                $v->translation->height,
                        ),
                ),
        ),
        Text('Detail'),
    ),
    640,
    400,
);
$indentUI->frame(3);
$rootNode = $indentUI->byText('Root Row');
$nestedNode = $indentUI->byText('Nested Row');
check(
    $indentUI->rect($nestedNode)[0] >= ($indentUI->rect($rootNode)[0] + 19),
    'tagged sidebar row leading padding indents nested content',
);
[$nx, $ny] = $indentUI->middle($nestedNode);
$indentUI->press($nx, $ny);
$indentUI->drag($nx, $ny + 42);
$indentUI->release($nx, $ny + 42);
$indentUI->frame(2);
check(
    abs($indentDrag->draggedDy - 42) < 1 && $indentDrag->selected === 'a',
    'dragging a tagged sidebar row fires DragGesture without selecting the row',
);

// A DragGesture attached to a Button wrapper promoted from a child press
// keeps the full translation from the press origin, without clicking it.
$btnDrag = new class {
    public int $clicks = 0;
    public float $dx = 0.0;
};
$btnDragUI = new Headless(
    fn() => Button(action: fn() => $btnDrag->clicks++, label: Text('Tile'))
        ->buttonStyle(\ButtonStyle::plain)
        ->frame(width: 60, height: 48)
        ->cornerRadius(12)
        ->gesture(
            \DragGesture(minimumDistance: 4)
                ->onEnded(fn(\MyPHP\UI\Declarative\DragGestureValue $v) => $btnDrag->dx = $v->translation->width),
        ),
    200,
    100,
);
$btnDragUI->frame(2);
[$bx, $by] = $btnDragUI->middle($btnDragUI->byText('Tile'));
$btnDragUI->press($bx, $by);
$btnDragUI->drag($bx + 65, $by);
$btnDragUI->release($bx + 65, $by);
$btnDragUI->frame(2);
check(
    abs($btnDrag->dx - 65) < 1 && $btnDrag->clicks === 0,
    'promoted Button DragGesture keeps full translation without firing click',
);

// A moving touch can lift before its last frame. The host has no
// hovering pointer afterwards; the release is not a point at (-1,-1).
$touchDrag = (object) ['events' => []];
$dragUI = new Headless(
    fn() => Text('Grab')
        ->frame(width: 80, height: 44)
        ->gesture(
            \DragGesture(minimumDistance: 2)
                ->onChanged(fn($v) => $touchDrag->events[] = ['move', $v->translation->width])
                ->onEnded(fn($v) => $touchDrag->events[] = ['end', $v->translation->width]),
        ),
    400,
    200,
);
$dragUI->rt->touch = true;
$dragUI->frame(2);
[$x0, $y0] = $dragUI->middle($dragUI->byText('Grab'));
$dragUI->press($x0, $y0);
$dragUI->drag($x0 + 42, $y0);
$dragUI->input->push(['drag', $x0 + 100, $y0]);
$dragUI->input->push(['up', $x0 + 100, $y0, 0, 1, 0]);
$dragUI->input->mouseInside = false;
$dragUI->input->mouseX = $dragUI->input->mouseY = -1;
$dragUI->frame(3);
same(
    [['move', 42.0], ['move', 100.0], ['end', 100.0]],
    $touchDrag->events,
    'the final touch translation arrives exactly once before onEnded',
);

// A value alone stays in the window. A swipe before the lift belongs
// to scrolling. Exercise both sides using the host's down timestamps.
$localDrop = (object) ['clicks' => 0, 'values' => [], 'visible' => true];
$liftUI = new Headless(
    fn() => VStack(spacing: 0)(
        !$localDrop->visible
            ? Text('New row')->frame(width: 140, height: 48)
            : Button('Lift', action: fn() => ++$localDrop->clicks)
                ->frame(width: 140, height: 48)
                ->draggable(value: 'local'),
        Text('Land')
            ->frame(width: 140, height: 48)
            ->dropDestination(for: 'string', action: fn($v) => $localDrop->values[] = $v),
    ),
    140,
    96,
);
$liftUI->rt->touch = $liftUI->rt->touchMode = true;
$liftUI->frame(3);
$liftUI->press(70, 24);
check(!$liftUI->rt->isDraggingControl(), 'a quick swipe on a local source can start scrolling');
$liftUI->rt->cancelTouchPress();
$liftUI->frame(2);
$liftUI->input->mouse(70, 24);
$liftUI->input->push(['down', 70, 24, 0, 1, 0, hrtime(true) - 300_000_000]);
$liftUI->frame();
check($liftUI->rt->isDraggingControl(), 'holding a local source before moving lifts instead');
$liftUI->drag(70, 72);
same(false, $liftUI->rt->valueDrag['native'] ?? null, 'value alone starts no platform transfer');
// Recycle the source while the finger is still down.
$localDrop->visible = false;
$liftUI->frame(2);
check(
    $liftUI->byText('New row') !== null && $liftUI->rt->isDraggingControl(),
    'a recycled row does not cancel the lift',
);
$liftUI->drag(72, 74);
$liftUI->release(70, 72);
$liftUI->frame(2);
same([['local'], 0], [$localDrop->values, $localDrop->clicks], 'one typed drop without a tap');
$localDrop->visible = true;
$liftUI->frame(2);
$liftUI->rt->touch = $liftUI->rt->touchMode = false;
$liftUI->press(70, 24);
check($liftUI->rt->isDraggingControl(), 'pointer dragging requires no hold');
$liftUI->release(70, 24);
$liftUI->frame(2);
same(1, $localDrop->clicks, 'tapping a source still clicks');

// In-app reorder: when scrolling moves the handle under a stationary
// touch, its local position changes even though its translation does not.
$tracking = (object) ['ys' => [], 'ends' => 0];
$localUI = new Headless(
    fn() => ScrollView()(VStack(spacing: 0)(
        Representable(static fn($c) => $c->drag($c->box(140, 44, 0), 'local'))
            ->gesture(
                \DragGesture(minimumDistance: 6)
                    ->onChanged(fn($v) => $tracking->ys[] = $v->startLocation->y)
                    ->onEnded(fn() => ++$tracking->ends),
            ),
        Text('Tail')->frame(width: 140, height: 620),
    )),
    140,
    200,
);
$localUI->rt->touch = true;
$localUI->frame(3);
$localUI->press(70, 22);
$localUI->drag(70, 186);
$localUI->frame(8);
check(
    $localUI->rt->valueDrag !== null && count($tracking->ys) > 1 && array_last($tracking->ys) > 22,
    'edge scroll updates the local grip under a stationary touch',
);
$localUI->rt->cancelTouchPress();
$localUI->frame(3);
check(
    $localUI->rt->valueDrag === null && $tracking->ends === 0,
    'a cancelled touch ends local scrolling without committing a drop',
);

// Sidebar onScrollWheel receives horizontal trackpad swipes while leaving vertical scrolling untouched.
$wheelLog = new \ArrayObject();
$wheelSel = 'a';
$wheelUI = new Headless(
    fn() => NavigationSplitView(
        ListView(selection: $wheelSel)(Text('Row A')->tag('a'), Text('Row B')->tag('b'))
            ->onScrollWheel(function (float $dx, float $dy) use ($wheelLog): bool {
                $wheelLog[] = [$dx, $dy];
                return abs($dx) > abs($dy);
            }),
        Text('Detail'),
    ),
    640,
    400,
);
$wheelUI->frame(2);
$wheelUI->wheel(80, 120, -30, 0);
same([[30.0, 0.0]], $wheelLog->getArrayCopy(), 'sidebar onScrollWheel receives horizontal wheel delta');

// A touch sidebar's wheel handler belongs to its rows, not the separate
// horizontal strip in a pinned safe area.
$wheelLog->exchangeArray([]);
$stripUI = new Headless(
    fn() => NavigationSplitView(
        ListView(selection: $wheelSel)(Text('Row A')->tag('a'), Text('Row B')->tag('b'))
            ->onScrollWheel(function (float $dx) use ($wheelLog): bool {
                $wheelLog[] = $dx;
                return true;
            })
            ->safeAreaInset(Edge::bottom, content: fn() => ScrollView(Axis::horizontal)(
                HStack()(Each(range(1, 8))(fn(int $id) => Text(verbatim: "Cell $id")->frame(width: 64))),
            )
                ->frame(height: 44)),
        Text('Detail'),
    ),
    1032,
    800,
);
$stripUI->rt->touch = true;
$stripUI->theme = \MyPHP\UI\Theme::phone(false);
$stripUI->frame(3);
[$x, $y] = $stripUI->middle($stripUI->byText('Cell 2'));
$stripUI->input->push(['scroll', $x, $y, -48.0, 0.0, true]);
$stripUI->frame(3);
same([], $wheelLog->getArrayCopy(), 'the pinned strip owns its own scroll');
check($stripUI->middle($stripUI->byText('Cell 2'))[0] < $x, 'the strip moved');
$stripUI->wheel(80, 120, -30, 0);
same([30.0], $wheelLog->getArrayCopy(), 'swiping the rows still reaches the sidebar handler');
$stripUI->press(80, 120); // in the scrollable space below the two rows, over the list itself
check(
    !$stripUI->rt->isDraggingControl(),
    'a sidebar wheel callback must not turn a touch between rows into a control drag',
);
$stripUI->rt->cancelTouchPress();
$stripUI->release(80, 120);
// A source list faded or silenced is so as a column: its toolbar, the rows, the accessory and its toggle together, the
// fade a pose that withAnimation takes there, as any view's opacity().
$col = new class {
    public string $sel = 'a';
    public mixed $vis = \NavigationSplitViewVisibility::all;
    public float $fade = 1.0;
    public bool $hit = true;
    public int $taps = 0;
};
$colUI = new Headless(
    fn() => NavigationSplitView(
        columnVisibility: $col->vis,
        sidebar: ListView(selection: $col->sel)(Text('Row A')->tag('a'), Text('Row B')->tag('b'))
            ->toolbar(Button('Back', action: fn() => $col->taps++))
            ->opacity($col->fade)
            ->allowsHitTesting($col->hit),
        detail: Text('Detail'),
    )->bottomAccessory(fn() => Button('Dock', action: fn() => $col->taps++)),
    640,
    400,
);
$colNow = 1_000 * 1_000_000_000;
$colUI->rt->clock = function () use (&$colNow): int {
    return $colNow;
};
$colUI->frame(2);
$colUI->clickLabel('Back');
$colUI->clickLabel('Dock');
same(2, $col->taps, 'the sidebar\'s toolbar and accessory take their clicks');
$fades = fn(): array => array_map(fn(array $p): float => round($p['ch'][4]->value, 3), array_values($colUI->rt->poses));
same([0.0, 0.0], $fades(), 'the column and its toggle are posed, opaque');
$col->hit = false;
$colUI->frame(2);
$colUI->clickLabel('Back');
$colUI->clickLabel('Dock');
$colUI->clickLabel('Row B');
$colUI->clickLabel('Hide Sidebar');
$colUI->frame(2);
same(
    [2, 'a', \NavigationSplitViewVisibility::all],
    [$col->taps, $col->sel, $col->vis],
    'not hit-testable: neither its toolbar, its rows, its accessory nor its toggle takes a click',
);
$col->fade = 0.5;
$colUI->frame(1);
same([0.5, 0.5], $fades(), 'faded outside an animation: the column and the toggle, at once, in the same frame');
$colNow += 16_000_000;
$colUI->frame(1);
withAnimation(\MyPHP\UI\Animation::linear(0.1), fn() => $col->fade = 0.0);
$colUI->frame(1);
$colNow += 50_000_000;
$colUI->frame(1);
same([0.75, 0.75], $fades(), 'faded in withAnimation: half way after half its time');
$colNow += 60_000_000;
$colUI->frame(1);
same([1.0, 1.0], $fades(), 'and gone');

// opacity and allowsHitTesting fade or silence the sidebar's source list, as SwiftUI's List: it keeps its rows where they were.
$plainSel = 'a';
$plainUI = new Headless(
    fn() => NavigationSplitView(
        ListView(selection: $plainSel)(Text('Row A')->tag('a'), Text('Row B')->tag('b')),
        Text('Detail'),
    ),
    640,
    400,
);
$plainUI->frame(2);
$fadeUI = new Headless(
    fn() => NavigationSplitView(
        ListView(selection: $plainSel)(Text('Row A')->tag('a'), Text('Row B')->tag('b'))
            ->opacity(0.5)
            ->allowsHitTesting(false),
        Text('Detail'),
    ),
    640,
    400,
);
$fadeUI->frame(2);
same(
    $plainUI->rect($plainUI->byText('Row A')),
    $fadeUI->rect($fadeUI->byText('Row A')),
    'a faded, non-hit-testing sidebar stays the native source list',
);
$fadeUI->click(...$fadeUI->middle($fadeUI->byText('Row B')));
$fadeUI->frame(2);
same('a', $plainSel, 'a sidebar that does not allow hit testing chooses nothing');

// macOS ScrollState elastic rubber-band overscroll & release bounce-back.
$el = new \MyPHP\UI\ScrollState();
$el->maxY = 200.0;
$el->viewport = 300.0;
$el->scrollByElastic(-60.0, false);
check(
    $el->y === 0.0 && $el->overscrollY < 0.0 && $el->overscrollY > -40.0,
    'pulling past top rubber-bands with Apple c=0.55 curve',
);
$el->releaseElastic();
check($el->moving(), 'releasing elastic pull starts bounce-back animation');
for ($i = 0; $i < 40; ++$i) {
    $el->glide(0.016, $i * 16_000_000);
}
same([0.0, 0.0, false], [$el->y, $el->overscrollY, $el->moving()], 'elastic overscroll settles cleanly back to 0');

// An explicit split background is app-owned chrome, spanning both columns
// rather than being hidden under the default sidebar/detail fills.
$skin = new Headless(
    fn() => NavigationSplitView(
        ListView(selection: $chrome->selection)(Text('First Row')->tag('a')),
        Rectangle()
            ->fill(Color::clear)
            ->frame(maxWidth: INF, maxHeight: INF)
            ->accessibilityLabel('Resize Target')
            ->pointerStyle(\MyPHP\UI\Cursor::ResizeColumn),
        columnVisibility: $chrome->visibility,
    )->background(LinearGradient(colors: [Color::rgb(0x303050), Color::rgb(0x503030)])),
    800,
    500,
);
$skin->frame(3);
$gradient = null;
$walk = function (Node $n) use (&$walk, &$gradient): void {
    if ($n->gradient !== null) {
        $gradient = $n;
    }
    foreach ($n->kids as $k) {
        $walk($k);
    }
};
$walk($skin->root);
$walk = null;
check($gradient !== null && $skin->rect($gradient)[2] === 800.0, 'explicit split gradient spans both columns');
check(
    $gradient !== null
    && ($gradient->kids[0]->kids[0]->color ?? null) === null
    && ($gradient->kids[2]->color ?? null) === null,
    'default column fills do not cover explicit gradient',
);
$target = $skin->byLabel('Resize Target');
$skin->hover(...$skin->middle($target));
$skin->frame(2);
same(\MyPHP\UI\Cursor::ResizeColumn, $skin->rt->cursor, 'pointerStyle assigns system resize cursor');

// Realistic hidden-titlebar traffic-light reserve: three icon controls must
// fit the standard 220pt sidebar. Use an actual SVG icon for the geometry
// check: headless Linux may lack the OS symbol theme and Label then correctly
// falls back to its wider text title, even in iconOnly style.
$navIcon = \MyPHP\UI\SVG::parse(
    '<svg viewBox="0 0 16 16"><path d="M12 3L5 8L12 13" fill="none" stroke="currentColor"/></svg>',
);
$navChrome = new class {
    public string $selection = 'a';
    public NavigationSplitViewVisibility $visibility = NavigationSplitViewVisibility::all;
};
$navUI = new Headless(
    function (Context $c) use ($navChrome, $navIcon): void {
        $c->titleBar = ['height' => 44.0, 'left' => 78.0, 'right' => 0.0, 'controls' => 22.0];
        Content::render(fn() => NavigationSplitView(
            ListView(selection: $navChrome->selection)(Text('Tab')->tag('a'))
                ->toolbar(
                    Button('Back', action: fn() => null, label: Label('Back', image: $navIcon)),
                    Button('Forward', action: fn() => null, label: Label('Forward', image: $navIcon)),
                    Button('Reload', action: fn() => null, label: Label('Reload', image: $navIcon)),
                ),
            Text('Page')->toolbarVisibility(Visibility::hidden, for: ToolbarPlacement::navigationBar),
            columnVisibility: $navChrome->visibility,
        ), $c);
    },
    1120,
    760,
);
$navUI->frame(3);
check(
    $navUI->byLabel('Back') !== null && $navUI->byLabel('Forward') !== null && $navUI->byLabel('Reload') !== null,
    'three navigation buttons fit beside native controls at standard sidebar width',
);

// Head truncation keeps the host suffix visible instead of presenting a
// misleading long prefix. Middle/tail remain ordinary single-line modes.
$trunc = new Headless(
    fn() => VStack()(
        Text(verbatim: 'long.example.evil.tld')->lineLimit(1)->truncationMode(TruncationMode::head)->frame(width: 70),
        Text(verbatim: 'abcdefghijklmnop')->lineLimit(1)->truncationMode(TruncationMode::middle)->frame(width: 56),
        Text(verbatim: 'abcdefghijklmnop')->lineLimit(1)->frame(width: 56),
    ),
    180,
    150,
);
$trunc->frame(2);
$trunc->metrics->painted = [];
$trunc->paint();
$painted = array_column($trunc->metrics->painted, 0);
check(
    array_any($painted, fn(string $s) => str_starts_with($s, '…') && str_ends_with($s, 'evil.tld')),
    'head truncation preserves long host suffix',
);
check(
    in_array('abcd…nop', $painted, true) && in_array('abcdefg…', $painted, true),
    'middle and tail fit the measured width',
);

// On a phone a NavigationSplitView collapses, as SwiftUI's on an iPhone: the sidebar alone, a choice pushing the detail,
// Back choosing nothing; and the app choosing nothing (it deleted the note) goes back too.
$splitApp->query = '';
$splitApp->chosen = null;
$h = new Headless(
    fn() => NavigationSplitView(
        ListView($splitApp->notes, id: 'id', selection: $splitApp->chosen)(fn(array $n) => Text(verbatim: $n['title']))
            ->navigationTitle('Notes'),
        $splitApp->chosen === null ? Text('No note') : Text(verbatim: 'Showing ' . $splitApp->chosen),
    ),
    390,
    844,
);
$h->rt->touch = true;
$h->frame(3);
$collapse = ['list alone' => $h->byText('Groceries') !== null && $h->byText('No note') === null];
$h->clickText('Ideas');
$h->frame(3);
$settleRoute($h);
$collapse['pushed'] = [$splitApp->chosen, $h->byText('Showing 2') !== null];
$h->clickLabel('Back');
$h->frame(3);
$settleRoute($h);
$collapse['back'] = [$splitApp->chosen, $h->byText('Groceries') !== null];
$h->clickText('Groceries');
$h->frame(3);
$splitApp->chosen = null;
$h->frame(3);
$collapse['app chose nothing'] = $h->byText('Showing 1') === null && $h->byText('Groceries') !== null;
same(
    ['list alone' => true, 'pushed' => [2, true], 'back' => [null, true], 'app chose nothing' => true],
    $collapse,
    'a phone\'s NavigationSplitView is a stack',
);

// A toolbar outside a NavigationStack and a split view's detail is a bar of its own over the view, as a Mac window's,
// not dropped.
$barApp = new class {
    public int $n = 0;
};
$h = new Headless(
    fn() => HSplitView()(Text('List'), Text('Editor'))->toolbar(Button('New', action: fn() => $barApp->n++)),
    600,
    400,
);
$h->frame(2);
$h->clickText('New');
$h->frame(2);
same(
    [1, true],
    [$barApp->n, $h->rect($h->byText('New'))[1] < $h->rect($h->byText('Editor'))[1]],
    'the toolbar shows above the view and its button runs',
);

// Over an alert, a test's click on a title finds the alert's button, not the one of that title it covers.
$askApp = new class {
    public bool $asking = true;
    public string $did = '';
};
$h = new Headless(
    fn() => VStack()(Button('Delete', action: fn() => $askApp->did = 'toolbar'))
        ->alert('Delete this note?', isPresented: $askApp->asking, actions: [
            Button('Cancel', role: ButtonRole::cancel),
            Button('Delete', action: fn() => $askApp->did = 'alert', role: ButtonRole::destructive),
        ]),
    393,
    600,
);
$h->frame(2);
$h->clickText('Delete');
$h->frame(2);
same('alert', $askApp->did, 'the click lands on the alert, the button it covers left alone');
// An alert with no actions has the system's OK, in MyPHP's words for the language ("好"), and closes on it.
$okApp = new class {
    public bool $shown = true;
};
$h = new Headless(
    fn() => Text('Page')->alert('Done', isPresented: $okApp->shown)->environment(locale: 'zh-Hans'),
    393,
    600,
);
$h->frame(2);
$ok = $h->byText('好') !== null && $h->byText('OK') === null;
$h->clickText('好');
$h->frame(2);
same(
    [true, false],
    [$ok, $okApp->shown],
    'an alert with no actions: the system\'s OK in the app\'s language, closing it',
);

// A test types into what has the focus: with nothing focused, type() throws rather than drop the text; a TextEditor(text:)
// is found by its accessibilityLabel, and backspace() deletes back.
$editApp = new class {
    public string $body = '';
};
$h = new Headless(fn() => TextEditor(text: $editApp->body)->accessibilityLabel('Note'), 400, 300);
$h->frame(2);
try {
    $h->type('x');
    $threw = false;
} catch (\LogicException) {
    $threw = true;
}
$h->clickLabel('Note');
$h->type('Milk');
$h->backspace();
$h->frame(2);
same(
    [true, 'Mil'],
    [$threw, $editApp->body],
    'typing with nothing focused throws; clicked by its label, typed, one deleted back',
);

// A Text's placeholders are named arguments, as SwiftUI's interpolation, args: still taken; one given by place is a mistake said.
$countApp = new class {
    public int $n = 1;
};
$h = new Headless(
    fn() => VStack()(
        Text('{n, plural, one {# word} other {# words}}', n: $countApp->n),
        Text('{a} and {b}', ['b' => 'y'], a: 'x'),
    ),
    300,
    200,
);
$h->frame(2);
$one = $h->texts();
$countApp->n = 4;
$h->frame(2);
try {
    Text('{n}', [], null, 3);
    $said = false;
} catch (\LogicException) {
    $said = true;
}
same(
    [['1 word', 'x and y'], ['4 words', 'x and y'], true],
    [$one, $h->texts(), $said],
    'named placeholders, plural forms, args: alongside; a placeholder by place throws',
);

// A desktop's context menu shows a Button's systemImage as its item's icon, as macOS 26's menus; a toolbar's Labels show
// their icon alone, their title on hover and to assistive technology.
$h = new Headless(
    fn() => Text('Row')->contextMenu(Button('Copy', action: fn() => null, systemImage: 'doc.on.doc')),
    300,
    200,
);
$h->frame(2);
[$x, $y] = $h->middle($h->byText('Row'));
$h->rightClick($x, $y);
$h->frame(2);
$icon = $h->menu['items'][0]->icon ?? null;
$h = new Headless(
    fn() => HSplitView()(Text('List'), Text('Editor'))->toolbar(Button(
        'New note',
        systemImage: 'square.and.pencil',
        action: fn() => null,
    )),
    600,
    400,
);
$h->frame(2);
same(
    [true, false, true],
    [
        $icon !== null && str_starts_with($icon->png, "\x89PNG"),
        in_array('New note', $h->texts(), true),
        $h->byLabel('New note') !== null,
    ],
    'a menu item\'s symbol; a toolbar\'s icon alone',
);

// A disabled icon-only toolbar button never acquires a face or a tip, even
// if history changes while the pointer is already resting on it.
$history = new class {
    public bool $canBack = false;
    public int $clicks = 0;
};
$nav = new Headless(
    fn() => HSplitView()(Text('List'), Text('Page'))->toolbar(
        Button(action: fn() => $history->clicks++, label: Label('Back', systemImage: 'chevron.left'))
            ->disabled(!$history->canBack)
            ->help('Back')
            ->accessibilityLabel('History back button'),
    ),
    600,
    400,
);
$nav->frame(2);
[$nx, $ny] = $nav->middle($nav->byLabel('History back button'));
$nav->hover($nx, $ny);
$disabledBack = $nav->byLabel('History back button');
check($disabledBack->isDisabled() && $disabledBack->color === null, 'disabled toolbar icon has no hover face');
same(
    ['', \MyPHP\UI\Cursor::Default],
    [$nav->rt->hoverTip(), $nav->rt->cursor],
    'disabled toolbar icon has no hover tip or interactive cursor',
);
$nav->click($nx, $ny);
same(0, $history->clicks, 'disabled toolbar action cannot run');
$history->canBack = true;
$nav->frame(2);
$nav->hover($nx, $ny);
$enabledBack = $nav->byLabel('History back button');
check(!$enabledBack->isDisabled() && $enabledBack->color !== null, 'enabled toolbar icon has native hover face');
same('Back', $nav->rt->hoverTip(), 'enabled toolbar icon has its tip');
$history->canBack = false;
$nav->frame(2);
same(null, $nav->byLabel('History back button')->color, 'disabling while hovered clears the face immediately');
same('', $nav->rt->hoverTip(), 'disabling while hovered clears the tip');

// A full-color bitmap Label retains the native tagged sidebar path and choice.
$iconModel = new class {
    public string $selected = 'two';
};
$bitmap = \MyPHP\UI\Image::fromPixels(1, 1, "\x28\x78\xd2\xff");
$iconSidebar = new Headless(fn() => NavigationSplitView(sidebar: ListView(selection: $iconModel->selected)(
    Label('Bitmap one', image: $bitmap)->tag('one'),
    Label('Symbol two', systemImage: 'globe')->tag('two'),
), detail: Text('Detail')), 800, 400);
$iconSidebar->frame(2);
$iconSidebar->clickText('Bitmap one');
$iconSidebar->frame(2);
same('one', $iconModel->selected, 'bitmap Label selects in native sidebar');
check(
    $iconSidebar->byText('Bitmap one') !== null && $iconSidebar->byText('Symbol two') !== null,
    'bitmap and symbol share sidebar layout',
);

// A LabeledContent too long for its row keeps its title whole and shortens its value, as UIKit's value1 cell.
$h = new Headless(
    fn(Context $c) => Content::render(fn() => Form()(Section()(LabeledContent('JNI constructor', str_repeat(
        'Legacy(type,auth,enc,Device,psm,uuid)',
        2,
    )))), $c),
    393,
    300,
);
$h->frame(2);
$title = $h->byText('JNI constructor');
same(mb_strlen('JNI constructor') * 7.0, $h->rect($title)[2], 'the title whole, the value shortened');

// A SecureField and a TextField taking each other's place share the field's state: the plain one shows what is typed again, as the boxed one does.
foreach ([\TextFieldStyle::automatic, \TextFieldStyle::plain] as $style) {
    $pw = new class {
        public string $text = 'secret';
        public bool $shown = false;
    };
    $h = new Headless(
        fn(Context $c) => Content::render(fn() => VStack()(($pw->shown
            ? TextField('Password', text: $pw->text)
            : SecureField('Password', text: $pw->text))->textFieldStyle($style)), $c),
        300,
        100,
    );
    $h->frame(2);
    $hidden = $h->byLabel('Password')?->edit?->shown();
    $pw->shown = true;
    $h->frame(2);
    same(
        ['••••••', 'secret'],
        [$hidden, $h->byLabel('Password')?->edit?->shown()],
        'a SecureField hides its text, the TextField in its place shows it: ' . $style->name,
    );
}

// Explicit field fonts and SF symbol fonts retain their point sizes and weights.
$fontState = new class {
    public string $text = 'Search or Enter URL...';
    public \Weight $weight = \Weight::medium;
    public bool $focus = true;
};
$h = new Headless(fn(Context $c) => Content::render(fn() => HStack()(
    Image(systemName: 'magnifyingglass')->font(\Font::system(12, \Weight::regular))->accessibilityLabel('Search glyph'),
    TextField('Weighted field', text: $fontState->text)
        ->textFieldStyle(\TextFieldStyle::plain)
        ->font(\Font::system(13, $fontState->weight))
        ->focused($fontState->focus),
), $c), 400, 100);
$h->frame(3);
$field = $h->byLabel('Weighted field');
same(
    [13.0, 500],
    [$field->fontSize, \MyPHP\UI\Font::weight($field->edit->style)],
    'field uses exact medium font and point size',
);
$fontState->weight = \Weight::semibold;
$h->frame(3);
same(600, \MyPHP\UI\Font::weight($h->byLabel('Weighted field')->edit->style), 'semibold is not flattened to bold');
$fontState->weight = \Weight::regular;
$h->frame(3);
same(
    400,
    \MyPHP\UI\Font::weight($h->byLabel('Weighted field')->edit->style),
    'regular clears the previous explicit weight',
);
$glyph = $h->byLabel('Search glyph');
$expected = \MyPHP\UI\Image::symbol('magnifyingglass', 12, $h->theme->text, 0.0, 1.0);
same(
    [$expected->w, $expected->h],
    [$glyph->image->w, $glyph->image->h],
    'explicit symbol font uses actual native bitmap dimensions',
);

$prefill = new class {
    public string $text = 'https://example.com/';
    public bool $focus = true;
    public int $id = 1;
};
$h = new Headless(
    fn(Context $c) => Content::render(fn() => TextField('Prefilled', text: $prefill->text)
        ->id($prefill->id)
        ->focused($prefill->focus)
        ->selectAllOnAppear(), $c),
    320,
    100,
);
$h->frame(3);
$f = $h->byLabel('Prefilled')->edit;
same([0, strlen($prefill->text)], [$f->anchor, $f->cursor], 'new keyed field selects the initial text');
$h->type('replacement');
$h->frame(3);
same('replacement', $prefill->text, 'typing replaces the selected prefill');
$f = $h->byLabel('Prefilled')->edit;
same(
    [strlen($prefill->text), strlen($prefill->text)],
    [$f->anchor, $f->cursor],
    'ordinary frames do not select text again',
);
++$prefill->id;
$prefill->text = 'next';
$h->frame(3);
$f = $h->byLabel('Prefilled')->edit;
same([0, 4], [$f->anchor, $f->cursor], 'a new keyed prefill selects its own value');

// UpdateCapsule across platforms: on a phone it is Telegram's 40pt capsule floating centered above the tab bar; on the
// desktop it is Arc's 28pt pill at the bottom of the sidebar, morphing upward in place on hover into a 96pt card with
// "Automatic Updates" and "Restart and Update", without shifting the sidebar items above it.
$wasAppName = \MyPHP\App::name();
\MyPHP\App::setName('Arc');
$upApp = new class {
    public string $tab = 'home';
    public string $version = '1.2.0';
    public string $status = 'available';
    public float $progress = 0.0;
    public bool $auto = false;
    public int $actions = 0;
};
$upView = fn() => TabView(selection: $upApp->tab)(
    Tab('Home', systemImage: 'house', value: 'home')(Text('Main page')),
    Tab('Spaces', systemImage: 'folder', value: 'spaces')(Text('Spaces page')),
)
    ->tabViewStyle(\TabViewStyle::sidebarAdaptable)
    ->bottomAccessory(fn() => UpdateCapsule(
        version: $upApp->version,
        status: $upApp->status,
        progress: $upApp->progress,
        onAction: function () use ($upApp): void {
            $upApp->actions++;
        },
        automaticUpdates: $upApp->auto,
    ));
// 1. Mobile (touch): Telegram capsule centered above bottom tab bar
$hm = new Headless(fn(Context $c) => Content::render($upView, $c), 393, 852);
$hm->rt->touch = true;
$hm->theme = \MyPHP\UI\Theme::phone(false);
$hm->frame(3);
$mTitle = $hm->byText('Update Arc');
check($mTitle !== null && in_array('1.2.0', $hm->texts(), true), 'mobile UpdateCapsule shows Update <app> and version');
$hm->clickOn($mTitle);
$hm->frame(2);
same(1, $upApp->actions, 'tapping mobile UpdateCapsule runs onAction');

// 2. Desktop: Arc pill pinned at bottom of the 220pt sidebar, morphing upward in place on hover
$upApp->actions = 0;
$hd = new Headless(
    function (Context $c) use ($upView): void {
        $c->disableAnimations();
        Content::render($upView, $c);
    },
    900,
    600,
);
$hd->frame(3);
$homeItemBefore = $hd->rect($hd->byText('Home'));
$pillText = $hd->byText('New Version Available');
check($pillText !== null, 'desktop UpdateCapsule shows New Version Available');
same(
    [false, false],
    [in_array('Automatic Updates', $hd->texts(), true), in_array('Restart and Update', $hd->texts(), true)],
    'collapsed desktop pill hides card body',
);
$pillCard = $hd->byLabel('New Version Available');
$collapsedRect = $hd->rect($pillCard);
same(
    [8.0, 204.0, 28.0, 592.0],
    [$collapsedRect[0], $collapsedRect[2], $collapsedRect[3], $collapsedRect[1] + $collapsedRect[3]],
    'collapsed pill sits 8pt inset across the 220pt sidebar, 28pt tall, 8pt from the bottom',
);

// Hover over the pill: morphs upward to 96pt keeping bottom anchored at 592pt, sidebar items untouched
[$px, $py] = $hd->middle($pillCard);
$hd->hover($px, $py);
$hd->frame(2);
$expandedCard = $hd->byLabel('New Version Available');
$expandedRect = $hd->rect($expandedCard);
$homeItemAfter = $hd->rect($hd->byText('Home'));
same(
    [8.0, 204.0, 96.0, 592.0, $homeItemBefore],
    [$expandedRect[0], $expandedRect[2], $expandedRect[3], $expandedRect[1] + $expandedRect[3], $homeItemAfter],
    'hovering morphs the card upward to 96pt with its bottom edge fixed and sidebar items unmoved',
);
same(
    [true, true],
    [in_array('Automatic Updates', $hd->texts(), true), in_array('Restart and Update', $hd->texts(), true)],
    'expanded card reveals Automatic Updates checkbox and Restart and Update button',
);

// Toggle Automatic Updates checkbox and click Restart and Update while hovered inside the card
$hd->clickLabel('Automatic Updates');
$hd->frame(2);
same(true, $upApp->auto, 'clicking Automatic Updates toggles the bound state');
$ctaNode = $hd->byLabel('Restart and Update');
$hd->clickOn($ctaNode);
$hd->frame(2);
same(1, $upApp->actions, 'clicking Restart and Update triggers onAction');

// Move pointer away from the card: collapses back to the 28pt pill
$hd->hover(500, 200);
$hd->frame(2);
$collapsedAgain = $hd->rect($hd->byLabel('New Version Available'));
same(
    [28.0, false],
    [$collapsedAgain[3], in_array('Restart and Update', $hd->texts(), true)],
    'moving pointer outside collapses the card back to the 28pt pill',
);

// App Store distribution hides Automatic Updates and shows Update on the App Store
$hdStore = new Headless(
    function (Context $c) use ($upApp): void {
        $c->disableAnimations();
        Content::render(fn() => NavigationSplitView(
            ListView(selection: $upApp->tab)(Label('Home', systemImage: 'house')->tag('home')),
            Text('Detail'),
        )->bottomAccessory(fn() => UpdateCapsule(version: '2.0.0', store: 'appstore', onAction: fn() => null)), $c);
    },
    900,
    600,
);
$hdStore->frame(2);
[$sx, $sy] = $hdStore->middle($hdStore->byLabel('New Version Available'));
$hdStore->hover($sx, $sy);
$hdStore->frame(2);
same(
    [73.0, false, true],
    [
        $hdStore->rect($hdStore->byLabel('New Version Available'))[3],
        in_array('Automatic Updates', $hdStore->texts(), true),
        in_array('Update on the App Store', $hdStore->texts(), true),
    ],
    'NavigationSplitView->bottomAccessory with store: appstore omits Automatic Updates',
);

// Animated hover-in, flick into upper target area mid-animation, and hover-out collapse run cleanly without errors
$hdAnim = new Headless(fn(Context $c) => Content::render($upView, $c), 900, 600);
$hdAnim->frame(2);
[$ax, $ay] = $hdAnim->middle($hdAnim->byLabel('New Version Available'));
$hdAnim->hover($ax, $ay);
usleep(40_000);
$hdAnim->hover($ax, $ay - 50.0); // upper expanded area while still mid-animation ($inTarget path)
usleep(40_000);
$hdAnim->hover(500.0, 200.0); // pointer leaves while $open > 0.01 (!$isOpen collapsing path)
$animH = $hdAnim->rect($hdAnim->byLabel('New Version Available'))[3];
check($animH > 28.0 && $animH < 96.0, 'mid-collapse frame interpolates smoothly between 96pt and 28pt');

// All statuses ('downloading', 'installing', 'failed') render cleanly in both collapsed and expanded states
foreach ([
    'downloading' => 'Downloading 45%...',
    'installing' => 'New Version Available',
    'failed' => 'Download Failed · Retry',
] as $st => $expectedLabel) {
    $upApp->status = $st;
    $upApp->progress = 0.45;
    $hd->hover(500.0, 200.0);
    $hd->frame(2);
    $collapsedNode = $hd->byLabel($expectedLabel);
    check($collapsedNode !== null, "desktop UpdateCapsule collapsed in status $st");
    [$hx, $hy] = $hd->middle($collapsedNode);
    $hd->hover($hx, $hy);
    $hd->frame(2);
    check($hd->byLabel($expectedLabel) !== null, "desktop UpdateCapsule expanded in status $st");
}
\MyPHP\App::setName($wasAppName);

// Desktop NavigationSplitView / TabView(.sidebarAdaptable) automatically asks its window for SwiftUI's default split chrome
// (hiddenInset title bar + sidebar vibrancy on macOS, Mica on Windows 11) and uses a soft dark charcoal fallback instead of near-black when vibrancy is off.
$scApp = new class {
    public string $tab = 'a';
};
$scDesktop = new Headless(fn(Context $c) => Content::render(fn() => TabView(selection: $scApp->tab)(
    Tab('Alpha', systemImage: 'house', value: 'a')(Text('Page A')),
    Tab('Beta', systemImage: 'gearshape', value: 'b')(Text('Page B')),
)->tabViewStyle(\TabViewStyle::sidebarAdaptable), $c), 900, 600);
$scDesktop->theme = \MyPHP\UI\Theme::dark();
$scDesktop->frame(2);
same(
    true,
    $scDesktop->rt->windowAsks['splitChrome'] ?? false,
    'desktop TabView(.sidebarAdaptable) requests default splitChrome',
);
$sidePane = $scDesktop->root->kids[0]->kids[0]->kids[0]->kids[0] ?? null;
same(
    \MyPHP\UI\Theme::mix($scDesktop->theme->background, $scDesktop->theme->surface, 0.55),
    $sidePane?->color,
    'non-vibrant dark sidebar uses soft charcoal surface mix instead of darkening toward black',
);

$scTouch = new Headless(fn(Context $c) => Content::render(fn() => TabView(selection: $scApp->tab)(
    Tab('Alpha', systemImage: 'house', value: 'a')(Text('Page A')),
    Tab('Beta', systemImage: 'gearshape', value: 'b')(Text('Page B')),
)->tabViewStyle(\TabViewStyle::sidebarAdaptable), $c), 1180, 820);
$scTouch->rt->touch = true;
$scTouch->frame(2);
same(
    false,
    $scTouch->rt->windowAsks['splitChrome'] ?? false,
    'touch tablet NavigationSplitView does not request desktop splitChrome',
);

// Desktop Form rows automatically show leading labels for TextField (clicking label focuses input) and segmented Picker.
$formAuto = new class {
    public string $name = 'hdrnet';
    public string $preset = 'balanced';
};
$hf = new Headless(fn(Context $c) => Content::render(fn() => Form()(Section()(
    TextField('Model Name', text: $formAuto->name),
    Picker('Preset', selection: $formAuto->preset)(
        Text('Fast')->tag('fast'),
        Text('Balanced')->tag('balanced'),
    )->pickerStyle(\PickerStyle::segmented),
)), $c), 600, 300);
$hf->frame(2);
check($hf->byText('Model Name') !== null, 'desktop Form TextField renders leading title label');
check($hf->byText('Preset') !== null, 'desktop Form segmented Picker renders leading title label');
$hf->clickText('Model Name');
$hf->type('_v2');
$hf->frame();
same('hdrnet_v2', $formAuto->name, 'clicking leading label of desktop Form TextField focuses its input');

// TextField / segmented Picker nested inside an HStack in a Form row do not duplicate leading labels.
$nestedName = 'hdrnet_bilateral';
$hfNested = new Headless(fn(Context $c) => Content::render(fn() => Form()(Section()(
    HStack()(Text('Model Name'), Spacer(), TextField('hdrnet_bilateral', text: $nestedName)->frame(width: 220)),
)), $c), 600, 200);
$hfNested->frame(2);
$textNodes = [];
$walkText = function (Node $n) use (&$walkText, &$textNodes): void {
    if ($n->kind === Node::TEXT && $n->text === 'hdrnet_bilateral') {
        $textNodes[] = $n;
    }
    foreach ($n->kids as $k) {
        $walkText($k);
    }
};
$walkText($hfNested->root);
$walkText = null;
same(0, count($textNodes), 'HStack-wrapped TextField in Form does not emit a duplicate leading Text label');

// A Picker with an unmatched selection (empty label) keeps the exact same height as one with a selected option.
$pickUnmatched = 'missing';
$pickMatched = 'a';
$hPick = new Headless(fn(Context $c) => Content::render(fn() => VStack(spacing: 8)(
    Picker('Unmatched', selection: $pickUnmatched)(Text('Alpha')->tag('a'), Text('Beta')->tag('b')),
    Picker('Matched', selection: $pickMatched)(Text('Alpha')->tag('a'), Text('Beta')->tag('b')),
), $c), 400, 200);
$hPick->frame(2);
same(
    $hPick->rect($hPick->byLabel('Matched'))[3],
    $hPick->rect($hPick->byLabel('Unmatched'))[3],
    'Picker keeps identical height when selection matches no option',
);

// Switching tabs from an empty/narrow toolbar to a wider toolbar button never traps the button inside the overflow » menu.
$tbApp = new class {
    public string $tab = 'empty';
};
$hTb = new Headless(fn(Context $c) => Content::render(fn() => TabView(selection: $tbApp->tab)(
    Tab('Previews', systemImage: 'photo.stack', value: 'empty')(
        Text('Empty')->navigationTitle('Previews')->toolbar(null),
    ),
    Tab('Workspace', systemImage: 'slider.horizontal.3', value: 'work')(
        Text('Main')
            ->navigationTitle('HDRnet Trainer')
            ->toolbar(Button('Start Training', action: fn() => null)->buttonStyle(\ButtonStyle::borderedProminent)),
    ),
)->tabViewStyle(\TabViewStyle::sidebarAdaptable), $c), 960, 680);
$hTb->frame(2);
$tbApp->tab = 'work';
$hTb->frame(3);
same(
    [true, null],
    [$hTb->byText('Start Training') !== null, $hTb->byLabel('More')],
    'switching from empty toolbar tab to wider button shows the button directly without » overflow',
);

// A frame with least sizes larger than its content holds it by its alignment, centered by default, as SwiftUI's:
// a keycap's "ESC" in a frame(minWidth: 28, minHeight: 20) sat at the frame's top.
$hMin = new Headless(fn(Context $c) => Content::render(fn() => HStack()(
    Text(verbatim: 'ESC')->frame(minWidth: 28, minHeight: 20),
    Text(verbatim: 'Low')->frame(minWidth: 80, minHeight: 60, alignment: Alignment::bottomTrailing),
), $c), 400, 200);
$hMin->frame(2);
$boxOf = function (Node $t) use ($hMin): Node {
    $p = null;
    $up = function (Node $x) use (&$up, &$p, $t): void {
        foreach ($x->kids as $k) {
            if ($k === $t) {
                $p = $x;
            }
            $up($k);
        }
    };
    $up($hMin->root);
    return $p;
};
[$esc, $low] = [$hMin->byText('ESC'), $hMin->byText('Low')];
[$escBox, $lowBox] = [$boxOf($esc), $boxOf($low)];
same(
    [$escBox->y + (($escBox->h - $esc->h) / 2), $escBox->x + (($escBox->w - $esc->w) / 2)],
    [$esc->y, $esc->x],
    'a frame(minWidth:minHeight:) centers its text',
);
same(
    [$lowBox->y + $lowBox->h - $low->h, $lowBox->x + $lowBox->w - $low->w],
    [$low->y, $low->x],
    'its alignment places it',
);

// buttonStyle(Closure), as SwiftUI's custom ButtonStyle: makeBody(configuration:) draws the button of its label and
// whether it is pressed; the button is clicked, focused and pressed by keys as any.
$bs = new class {
    public int $taps = 0;
    public array $pressed = [];
};
$h = new Headless(fn(Context $c) => Content::render(fn() => VStack()(
    Button('Go', action: function () use ($bs) {
        $bs->taps++;
    })
        ->buttonStyle(function (\ButtonStyleConfiguration $cfg) use ($bs): View {
            $bs->pressed[] = $cfg->isPressed;
            return $cfg->label->padding(8)->opacity($cfg->isPressed ? 0.8 : 1.0);
        }),
), $c), 300, 200);
$h->frame(2);
check(
    $h->byText('Go') !== null && $bs->pressed !== [] && !end($bs->pressed),
    'the closure draws the label, not pressed',
);
[$gx, $gy] = $h->middle($h->byText('Go'));
$h->press($gx, $gy);
$h->frame(2);
check(end($bs->pressed) === true, 'pressed while the button is down');
$h->input->push(['up', $gx, $gy, 0, 1, 0]);
$h->frame(2);
same([1, false], [$bs->taps, end($bs->pressed)], 'released over it: clicked, no longer pressed');

// A button of a fixed size keeps it in a crowded row when a modifier wraps it (a background, a corner, a padding), as SwiftUI's
// frame(width:): the wrapper took the button's least as its glyph's and squeezed it against the row's edge.
$rigid = new Headless(fn(Context $c) => Content::render(fn() => HStack(spacing: 0)(
    Text(verbatim: str_repeat('A long title ', 8))->lineLimit(1)->frame(maxWidth: INF),
    Button(action: fn() => null, label: Image(systemName: 'xmark')->frame(width: 20, height: 20))
        ->buttonStyle(ButtonStyle::plain)
        ->background(\Color::clear)
        ->cornerRadius(6)
        ->padding(Edge::trailing, 8),
)->frame(width: 240, height: 36), $c), 240, 100);
$rigid->frame(2);
$rigidRow = $rigid->root->kids[0];
while (count($rigidRow->kids) === 1) {
    $rigidRow = $rigidRow->kids[0];
}
same(
    [28.0, 20.0],
    [round($rigidRow->kids[1]->w, 2), round($rigidRow->kids[1]->kids[0]->w, 2)],
    'a fixed-size button wrapped in a background keeps its 20pt and its padding in a crowded row',
);

// Views that fill a row share it evenly whatever their content, as SwiftUI's HStack offers each its part: a long title is cut
// short rather than leaving a short one no room (AGC Browser's split row, its right half's title gone).
$even = new Headless(fn(Context $c) => Content::render(fn() => HStack(spacing: 0)(
    Text(verbatim: str_repeat('A long title ', 10))->lineLimit(1)->frame(maxWidth: INF),
    Text(verbatim: 'Grok')->lineLimit(1)->frame(maxWidth: INF),
)->frame(width: 240, height: 36), $c), 240, 100);
$even->frame(2);
same(
    [166.0, 28.0],
    [$even->rect($even->byText('Grok'))[0], $even->rect($even->byText('Grok'))[2]],
    'two views filling a row take half of it each: the short title shows whole, centered in its half',
);
unset($even);

// A GeometryReader beside a sidebar is built for its own room in the first frame that shows it, as SwiftUI's proxy: built
// first for the window's size, it is built again in the same frame once laid out (AGC Browser's split covered its sidebar
// for a frame, laid out 1000 wide in a room 800 wide).
$geo = new Headless(fn(Context $c) => Content::render(fn() => HStack(spacing: 0)(
    Color(\Color::gray)->frame(width: 200),
    GeometryReader(fn(GeometryProxy $g) => Text(verbatim: 'room ' . (int) $g->size[0])),
), $c), 1000, 400);
$geo->frame(1);
same(
    true,
    $geo->byText('room 800') !== null,
    'the first frame shows the reader built for its own room, 800 wide beside the sidebar',
);
unset($geo);

// A NavigationSplitView's window chrome (the view under a hidden title bar) keeps the window's frame, as SwiftUI's: AppKit keeps
// the content's rect as fullSizeContentView turns on, and the window lost the title bar's height off its top (AGC Browser 32
// points shorter each launch, at its saved frame).
$chrome = (string) file_get_contents(__DIR__ . '/../src/Platform/Darwin/Window.php');
$chromeAt = strpos($chrome, 'public function enableSplitChrome');
$chromeBody = $chromeAt === false ? '' : substr($chrome, $chromeAt, 2000);
check(
    str_contains(
        $chromeBody,
        "\$frame = ObjC::msg('r:', \$this->ns, 'frame');\n            \$this->setFullSizeContentView(true);",
    )
    && str_contains($chromeBody, "ObjC::msg('v:rb', \$this->ns, 'setFrame:display:', \$frame, false);"),
    'the split chrome puts the window back at the frame it had',
);
unset($chrome, $chromeAt, $chromeBody);
// A sidebar of rows of any views with a search field (System Settings'): its rows the source list's on a Mac, rounded and
// inset, the choice filled, no separators; its search field a capsule; Back and Forward placed .navigation before the
// title, in one capsule of a ControlGroup.
$ss = new class {
    public string $tab = 'general', $query = '';
    public int $back = 0;
};
$ssUI = new Headless(
    fn() => NavigationSplitView(
        ListView(
            [['id' => 'general', 'name' => 'General'], ['id' => 'privacy', 'name' => 'Privacy']],
            id: 'id',
            selection: $ss->tab,
        )(fn(array $r) => HStack(spacing: 8)(
            Image(systemName: 'gearshape')->frame(width: 20, height: 20),
            Text(verbatim: $r['name']),
        ))
            ->searchable(text: $ss->query),
        Text('Page')
            ->navigationTitle('General')
            ->toolbar(ToolbarItem('navigation', fn() => ControlGroup()(
                Button('Back', action: fn() => $ss->back++, systemImage: 'chevron.backward'),
                Button('Forward', action: fn() => null, systemImage: 'chevron.forward'),
            ))),
    ),
    780,
    500,
);
$ssUI->frame(3);
$ssAll = [];
$todo = [$ssUI->root];
while ($todo !== []) {
    $nd = array_pop($todo);
    $ssAll[] = $nd;
    foreach ($nd->kids as $k) {
        $todo[] = $k;
    }
}
$ssChosen = array_values(array_filter($ssAll, fn($nd) => $nd->selected));
$ssField = array_values(array_filter($ssAll, fn($nd) => $nd->search));
same(
    [1, true, true],
    [count($ssChosen), ($ssChosen[0]->radius ?? 0) >= 8, ($ssUI->rect($ssChosen[0])[0] ?? 0) >= 10],
    'a sidebar of any rows: the chosen one rounded and inset from the column, as the source list\'s',
);
check($ssField !== [] && $ssField[0]->radius === ($ssField[0]->fh / 2), 'a sidebar\'s search field is a capsule');
same(
    [$ssUI->rect($ssChosen[0])[0], $ssUI->rect($ssChosen[0])[2]],
    [$ssUI->rect($ssField[0])[0], $ssUI->rect($ssField[0])[2]],
    'and as wide as its rows, as System Settings\'',
);
$ssBack = $ssUI->byLabel('Back');
check(
    $ssBack !== null
    && $ssUI->rect($ssBack)[0] < 400
    && array_any($ssAll, fn($nd) => $nd->radius === 16.0 && $nd->dir === Node::ROW && count($nd->kids) === 3),
    'Back and Forward at the toolbar\'s start, in one capsule with a hairline between',
);
unset($ss, $ssUI, $ssAll, $todo, $ssChosen, $ssField, $ssBack);
// A Button in a Mac's Form is a push button in its row, as System Settings' (Check for Updates…), not a phone's cell in the tint.
$fb = new class {
    public int $runs = 0;
};
$fbUI = new Headless(fn() => Form()(Section()(Button('Check for Updates…', action: fn() => $fb->runs++))), 500, 200);
$fbUI->frame(3);
$fbText = $fbUI->byText('Check for Updates…');
check(
    $fbText !== null && $fbText->fg !== $fbUI->root->theme?->accent && $fbText->fg !== \MyPHP\UI\Theme::light()->accent,
    'a Form\'s Button on a Mac is a push button, its title not in the tint',
);
$fbUI->clickText('Check for Updates…');
$fbUI->frame(2);
same(1, $fb->runs, 'and a click runs its action');
unset($fb, $fbUI, $fbText);
// Its groups: Sections of tagged rows of any views, a space between them outside the rows, the space never chosen.
$sg = new class {
    public string $tab = 'a';
};
$sgUI = new Headless(
    fn() => NavigationSplitView(
        ListView(selection: $sg->tab)(
            Section()(HStack()(Text(verbatim: 'Alpha'))->tag('a'), HStack()(Text(verbatim: 'Beta'))->tag('b')),
            Section()(HStack()(Text(verbatim: 'Gamma'))->tag('c')),
        ),
        Text('Page'),
    ),
    780,
    500,
);
$sgUI->frame(3);
$sgUI->clickText('Gamma');
$sgUI->frame(2);
[$ra, $rb, $rc] = [
    $sgUI->rect($sgUI->byText('Alpha')),
    $sgUI->rect($sgUI->byText('Beta')),
    $sgUI->rect($sgUI->byText('Gamma')),
];
same(
    ['c', true],
    [$sg->tab, abs($rc[1] - $rb[1] - ($rb[1] - $ra[1]) - 13) < 0.5],
    'a sidebar\'s Sections of any rows: a click chooses by tag, 13 points between groups outside the rows, as System Settings\'',
);
$sgUI->down();
$sgUI->frame(2);
$sgUI->up();
$sgUI->up();
$sgUI->frame(2);
same('a', $sg->tab, 'the keys pass over the space between groups');
unset($sg, $sgUI, $ra, $rb, $rc);
// An open panel's choice: files, else directories with $directory; both, a folder or a .zip (an unpacked extension), on macOS.
same(
    [true, false, false, true, true, true],
    [
        new \MyPHP\OpenDialogOptions()->choosesFiles(),
        new \MyPHP\OpenDialogOptions()->choosesDirectories(),
        new \MyPHP\OpenDialogOptions(directory: true)->choosesFiles(),
        new \MyPHP\OpenDialogOptions(directory: true)->choosesDirectories(),
        new \MyPHP\OpenDialogOptions(files: true, directories: true)->choosesFiles(),
        new \MyPHP\OpenDialogOptions(files: true, directories: true)->choosesDirectories(),
    ],
    'OpenDialogOptions: files, directories with directory:, both with files: and directories:',
);
$odRefused = false;
try {
    new \MyPHP\OpenDialogOptions(files: false);
} catch (\InvalidArgumentException) {
    $odRefused = true;
}
check($odRefused, 'OpenDialogOptions: choosing neither is refused');
unset($odRefused);
