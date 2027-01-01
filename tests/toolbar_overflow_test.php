<?php

declare(strict_types=1);

namespace MyPHP\Tests;

use MyPHP\UI\{AccessNode, Content, Context, Key, Role, Theme};

require_once __DIR__ . '/../src/UI/Declarative/functions.php';

(function (): void {
    $state = new class {
        public array $calls = [];
        public bool $mark = false, $locked = false, $show = true;

        public function commands(): array
        {
            return [
                Button('First', action: fn() => $this->calls[] = 'first', systemImage: 'plus'),
                Button('Next', action: fn() => $this->calls[] = 'next', systemImage: 'arrow.right'),
                Button('Locked', action: fn() => $this->calls[] = 'locked', systemImage: 'pencil')->disabled(true),
                Button('Delete', action: fn() => $this->calls[] = 'delete', role: \ButtonRole::destructive,
                    systemImage: 'trash')->disabled($this->locked),
                Menu('Options', systemImage: 'folder')(
                    Button('Rename', action: fn() => $this->calls[] = 'rename'),
                )->disabled($this->locked),
                Toggle('Mark', isOn: $this->mark)->toggleStyle(\ToggleStyle::button),
                Button('A long missing symbol title', action: fn() => $this->calls[] = 'fallback',
                    systemImage: 'no.such.symbol'),
                Button(action: fn() => $this->calls[] = 'last', label: Image(systemName: 'star'))
                    ->accessibilityLabel('Last'),
            ];
        }
    };
    $menu = static fn(Headless $h, string $label) => array_find(
        $h->menu['items'] ?? [],
        static fn($item) => $item->label === $label,
    );
    foreach ([false, true] as $touch) {
        $state->calls = [];
        $state->mark = false;
        $h = new Headless(Content::view(fn() => NavigationStack()(
            Text('Body')->navigationTitle('Title')->toolbar(...$state->commands()),
        ))->view, 224, 640);
        $h->rt->touch = $touch;
        $h->theme = $touch ? Theme::phone(false) : Theme::light();
        $h->input->push(['accessOn']);
        $h->frame(1);
        $more = $h->byLabel('More');
        check($more !== null && $h->byLabel('First') !== null, 'stack fits actions on the first frame');
        $ax = array_find($h->rt->accessTree->nodes, static fn($n) => $n->label === 'More');
        check($ax?->role === Role::MENU_BUTTON, 'More is a named accessible menu button');
        check(!array_any($h->rt->accessTree->nodes, static fn($n) => $n->label === 'Last'), 'no hidden AX targets');
        if ($touch) {
            same([44.0, 44.0], array_slice($h->rect($more), 2), 'touch overflow target');
        }
        $h->input->push(['access', $ax->id, AccessNode::PRESS]);
        $h->frame();
        $labels = $h->menuLabels() ?? [];
        same(['Delete', 'Options', 'Mark', 'A long missing symbol title', 'Last'], array_slice($labels, -5),
            'icon titles, nested menu, toggle, fallback title and custom accessible name in source order');
        same('destructive', $menu($h, 'Delete')?->role, 'delete role survives overflow');
        same('trash', $menu($h, 'Delete')?->systemImage, 'system symbol survives overflow');
        same('', $menu($h, 'A long missing symbol title')?->systemImage, 'never draw the absent symbol in the menu');
        check($h->chooseMenuItem('Options', 'Rename'), 'submenu acts');
        $h->clickLabel('More');
        check($h->chooseMenuItem('Mark') && $state->mark, 'toggle acts');
        $h->clickLabel('More');
        check($menu($h, 'Mark')?->checked === true, 'current toggle value on reopening');
        check($h->chooseMenuItem('Last'), 'custom button acts');
        $h->clickLabel('More');
        check($h->chooseMenuItem('A long missing symbol title'), 'fallback is actionable');
        same(['rename', 'last', 'fallback'], $state->calls, 'commands run once');
        $h->w = 136;
        $h->frame(1);
        $h->clickLabel('More');
        check($menu($h, 'Locked')?->disabled === true && !$h->chooseMenuItem('Locked'), 'disabled action stays disabled');
        $h->closeMenu();
        $h->w = 1200;
        $h->frame(1);
        check($h->byLabel('More') === null && $h->byText('A long missing symbol title') !== null,
            'widen restores the fallback title without another frame');
        check(array_any($h->rt->accessTree->nodes, static fn($n) => $n->role === Role::BUTTON
            && $n->label === 'A long missing symbol title'), 'fallback title is an accessible button name');
        $h->w = 320;
        $h->theme->fontSize *= $touch ? 3.0 : 1.6;
        $h->frame(1);
        $r = $h->rect($h->byLabel('More'));
        check($r[0] >= 0 && $r[0] + $r[2] <= $h->w, 'scaled stack keeps More inside the window');
        if ($touch) {
            $h->tab();
            $target = $h->rect($h->focused());
            check($target[1] >= 0 && $target[1] + $target[3] <= 44.0,
                'large text does not push touch symbols outside the bar');
        }
    }

    $state->calls = [];
    $h = new Headless(Content::view(fn() => Text('Body')->toolbar(...($state->show ? $state->commands() : [])))->view,
        224, 400);
    $h->frame(1);
    $h->tab();
    $first = $h->focused()?->id;
    $h->right();
    $h->right();
    $h->space();
    same(['delete'], $state->calls, 'Tab and arrows skip the disabled button; Space acts');
    $h->end();
    same($h->byLabel('More')?->id, $h->focused()?->id, 'End focuses More');
    foreach (['down', 'enter', 'space'] as $key) {
        $h->$key();
        check($h->menuLabels() !== null, "$key opens the overflow");
        $h->closeMenu();
    }
    $h->home();
    same($first, $h->focused()?->id, 'Home returns to the first action');
    $h->key(Key::END, 'moveToEndOfLine:');
    same($h->byLabel('More')?->id, $h->focused()?->id, 'GTK End reaches More');
    $h->key(Key::HOME, 'moveToBeginningOfLine:');
    same($first, $h->focused()?->id, 'GTK Home returns to the first action');
    $h->hover(...$h->middle($h->byLabel('More')));
    same('More', $h->rt->hoverTip(), 'More has a pointer tip');
    $h->press(...$h->middle($h->byLabel('First')));
    $h->drag(12, 300);
    $h->release(12, 300);
    same(['delete'], $state->calls, 'dragging out cancels a toolbar press');
    $h->w = 120;
    $h->frame(1);
    $h->clickLabel('More');
    $state->locked = true;
    $h->chooseMenuItem('Delete');
    same(['delete'], $state->calls, 'disable before reply vetoes the choice');
    $h->clickLabel('More');
    check($menu($h, 'Options')?->disabled === true, 'disabled menu is disabled in overflow');
    $h->chooseMenuItem('Options', 'Rename');
    same(['delete'], $state->calls, 'a disabled submenu cannot execute a child');
    $h->closeMenu();
    $state->locked = false;
    $h->clickLabel('More');
    $state->show = false;
    $h->chooseMenuItem('Last');
    $state->show = true;
    $h->frame();
    same(['delete'], $state->calls, 'a reply after removal cannot press a replacement');

    foreach ([false, true] as $touch) {
        $split = new Headless(Content::view(fn() => NavigationSplitView(
            sidebar: ListView()(Text('Inbox'))->navigationSplitViewColumnWidth(260),
            detail: Text('Page')->navigationTitle('Title')->toolbar(
                ToolbarItem('leading', fn() => ControlGroup()(...$state->commands())),
                Button('Trailing', systemImage: 'star'),
            ),
        ))->view, 720, 650);
        $split->rt->touch = $touch;
        $split->theme = $touch ? Theme::phone(false) : Theme::light();
        $split->frame(1);
        $r = $split->rect($split->byLabel('Trailing'));
        check($r[0] + $r[2] <= $split->w, 'a long leading group leaves room for the trailing control');
        $split->clickLabel('More');
        check($split->chooseMenuItem('Options', 'Rename'), 'a grouped menu moves into the overflow intact');
        $split->w = 1250;
        $split->frame(1);
        check($split->byLabel('More') === null && $split->byLabel('Last') !== null,
            'leading group expands on resize');
    }
    // Exercise the touch renderer, not only the menu model. Keep the final command reachable.
    $h = new Headless(static function (Context $c) use ($state): void {
        Content::render(static fn() => NavigationStack()(
            Text('Page')->navigationTitle('Title')->toolbar(...$state->commands()),
        ), $c);
        $c->touchMenu();
    }, 220, 218);
    $h->rt->touch = true;
    $h->theme = Theme::phone(false);
    $rt = $h->rt;
    $rt->popupMenu = static function ($items, $x, $y, $rtl, $chosen, $target) use ($rt): void {
        $rt->touchMenu = compact('items', 'x', 'y', 'chosen', 'target') + ['button' => true];
    };
    $h->frame();
    $h->clickLabel('More');
    $h->frame();
    $end = $rt->now + 1_000_000_000;
    $rt->clock = static fn() => $end;
    $h->frame();
    $scroll = $rt->touchMenu['scroll'] ?? null;
    check($scroll !== null && $scroll->extent()[1] > 0, 'a tall menu has a bounded viewport');
    $scroll?->scrollTo(1000, false);
    $h->frame();
    $last = $h->byText('Last');
    check($last !== null && $h->middle($last)[1] < $h->h, 'the last item scrolls into view');
    $h->clickOn($last);
    same('last', array_last($state->calls), 'scrolled item dispatches its original action');
    $rt->touchMenu = null;
    $rt->popupMenu = static fn() => null;
})();

(function (): void {
    if (PHP_OS_FAMILY !== 'Linux' || \MyPHP\Native\Build\Cmd::look('xvfb-run') === ''
        || \MyPHP\Native\Build\Cmd::look('timeout') === '') {
        return;
    }
    try {
        \FFI::cdef('', 'libgtk-3.so.0');
    } catch (\FFI\Exception) {
        return;
    }
    $cmd = ['timeout', '20', 'xvfb-run', '-a', PHP_BINARY, '-d', 'ffi.enable=1', __DIR__ . '/testdata/linux_toolbar_app.php'];
    $child = proc_open($cmd, [0 => ['file', DEVNULL, 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes,
        null, ['GDK_BACKEND' => 'x11'] + getenv());
    $log = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    check(proc_close($child) === 0 && str_contains($log, '[toolbar][I] PASS') && !str_contains($log, '-CRITICAL'),
        'GTK callback and Fiber popup lifetimes: ' . $log);
})();
