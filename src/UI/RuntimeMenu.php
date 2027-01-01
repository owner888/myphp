<?php

declare(strict_types=1);

namespace MyPHP\UI;

use Closure;
use MyPHP\{App, L10n};
use MyPHP\MenuItem as NativeItem;

/**
 * Context menus and menu buttons: the secondary button,
 * or Control and a click, over a node with a context menu, a text input or
 * selectable text asks the next frame to build that node's menu, whose
 * function collects the items; the window shows it after the frame
 * ($popupMenu), and the item chosen reaches the function in the frame
 * after, where its chosen() reports it. Text inputs and selectable text
 * have one with their editing commands, which a context menu of their own
 * replaces, and editItems() puts back. A menu button's menu opens below it
 * as the pointer goes down on it, or for Enter, Space or Down.
 */
trait RuntimeMenu
{
    /** What the runtime knows of menus: the node whose menu the next frame builds, at (x, y), the text it opens on, whether it is a menu button's; the menu built, which shows after the frame; the item chosen from the one shown. */
    private int $menuAsked = 0, $menuText = 0, $menuChosen = 0, $menuChoice = 0, $menuChosenText = 0;
    private float $menuX = 0, $menuY = 0;
    private bool $menuButton = false, $menuChosenButton = false;
    /** That the menu asked for opens for the menu key, Shift+F10 or a menu button's keys (or assistive technology), and that a menu button's opens below the button. */
    private bool $menuByKey = false, $menuBelow = false;
    /** The menu drawn in the window that shows (Node::popoverMenu, popoverMenuButton), null while none does. */
    private ?DrawnMenu $drawnMenu = null;
    private string $menuLabel = '';
    /** That a menu button's menu took the press, so its release is no click; that a context menu took the secondary button's, so its release is no right-click. */
    private bool $menuRelease = false, $menuTook = false;
    /** @var ?array{id: int, button: bool, items: list<NativeItem>, labels: list<string>, commands: ?list<string>, x: float, y: float, text: int, rtl: bool} */
    private ?array $menuPending = null;
    /** @var array<int, int> the nodes of last frame with a context menu (1), a menu (2) or both, by id */
    private array $menuNodes = [];
    /** The nodes of this frame laid out right to left, whose menus open to the left. @var array<int, true> */
    private array $menuRtl = [];
    /** @var array<int, true> the nodes this frame that a menu button inside grows its menu from (Node::$menuAnchor) */
    private array $menuAnchors = [];

    /**
     * Shows a menu built in a frame, once the frame is done (the reference implementation's host
     * popupMenu): its items, where (window points), whether it opens to the
     * left, and what to call with the place of the item chosen (from 1),
     * or with 0 when it closes without one. The window sets it.
     * @var Closure(list<NativeItem>, float, float, bool, Closure(int): void): void
     */
    public Closure $popupMenu;

    /** @internal a phone's context menu while it shows, which Context::touchMenu builds over the view: its items (MyPHP\MenuItem), where (window points), what takes the choice, and 'closing' while it fades out */
    public ?array $touchMenu = null;

    /** @internal the finger that opened a phone's context menu, held on after (Platform Window): where it is, and whether it lifted there; Context::touchMenu chooses the item it lifts on, as UIKit's */
    public ?array $touchMenuFinger = null;

    /** @internal the node whose context menu opens at $x, $y, 0 for none: what a phone's menu lifts over the blurred window (Context::touchMenu) */
    public function contextMenuTarget(float $x, float $y): int
    {
        return $this->menuTarget($this->menuChain($x, $y));
    }

    /** @internal the node a phone's context menu lifts (Runtime::$touchMenu's 'target'), as the last frame recorded it, which Context::touchMenu paints again over the blur (Painter::copyOf) */
    public ?Node $liftNode = null;

    /** @internal what $liftNode shows on: the color of the nearest node around it, or with it, painting one (Runtime::record) */
    public ?int $liftColor = null;

    /** @internal while record walks: the nearest cell around (Node::$contextPreview) and color around */
    private ?Node $recordCell = null;
    private ?int $recordColor = null;

    /** @internal Toolbar metadata is needed only while a button menu opens or answers. */
    public function buildingButtonMenu(): bool
    {
        return ($this->menuAsked !== 0 && $this->menuButton) || ($this->menuChosen !== 0 && $this->menuChosenButton);
    }

    private function initMenus(): void
    {
        $this->popupMenu = fn(array $items, float $x, float $y, bool $rtl, Closure $chosen) => null;
    }

    /** The node around $id that its menu grows from (Node::$menuAnchor), a toolbar's capsule, null for none. */
    public function menuAnchorOf(int $id): ?int
    {
        for ($a = $this->parents[$id] ?? 0, $i = 0; $a !== 0 && $i < 64; $a = $this->parents[$a] ?? 0, $i++) {
            if (isset($this->menuAnchors[$a])) {
                return $a;
            }
        }
        return null;
    }

    /** Notes the menus of $n for this frame's presses and keys. */
    private function recordMenus(Node $n): void
    {
        if ($n->rtl) {
            $this->menuRtl[$n->id] = true;
        }
        if ($n->menuAnchor) {
            $this->menuAnchors[$n->id] = true;
        }
        $f = ($n->contextMenu ? 1 : 0) | ($n->menuButton ? 2 : 0);
        if ($f !== 0 && !$n->isDisabled()) {
            $this->menuNodes[$n->id] = $f;
        }
    }

    /**
     * Builds the menu of node $id, its menu button's with $button, as it
     * opens, and again for the item chosen from it:
     * Node::contextMenu and Node::menu call it as the frame builds them.
     * @param Closure(Menu): void $build
     */
    public function buildMenu(int $id, bool $disabled, bool $button, Closure $build, bool $drawn = false): void
    {
        if ($this->menuAsked === $id && $this->menuButton === $button) {
            $this->menuAsked = 0;
            if ($disabled) {
                return;
            }
            if ($drawn) { // a menu drawn in the window only opens here, or closes as its button is pressed again: drawMenu builds it
                if ($button && $this->menuBelow && $this->drawnMenu?->id === $id && $this->drawnMenu->below) {
                    $this->drawnMenu = null;
                } else {
                    $this->openDrawnMenu($id);
                }
                return;
            }
            $run = new MenuRun(true);
            $m = new Menu($run, [], $this, $this->menuText);
            $build($m);
            $commands = array_filter($run->commands, fn(string $c) => $c !== '') !== [] ? $run->commands : null;
            $this->openMenu($id, $button, $m->items, $run->labels, $commands);
        } elseif ($this->menuChosen === $id && $this->menuChosenButton === $button) {
            $this->menuChosen = 0;
            $this->menuChoice($build, $this->menuChoice, $this->menuLabel, $this->menuChosenText);
        }
    }

    /** Runs $build for the item chosen from its menu, at place $choice and labeled $label, whose chosen() then reports it; $text is the text the menu opened on. @internal DrawnMenu @param Closure(Menu): void $build */
    public function menuChoice(Closure $build, int $choice, string $label, int $text): void
    {
        $run = new MenuRun(false, $choice, $label);
        $build(new Menu($run, null, $this, $text));
        if ($run->chosen) {
            $this->consumed = true; // the choice may change what was built before: build again
        }
    }

    /** Does the editing command $name, chosen from a menu, on text input or selectable text $id. @internal DrawnMenu */
    public function menuCommand(int $id, string $name): void
    {
        $this->editCommand($id, $name);
        $this->changed();
    }

    /** Tab, or Shift-Tab, while a drawn menu has the focus: it closes, the focus going back where it came from, as the overlay goes. Whether it did. */
    private function tabOutOfMenu(): bool
    {
        if (
            $this->drawnMenu === null
            || $this->focus === null
            || !in_array($this->focus, $this->drawnMenu->panelIds, true)
        ) {
            return false;
        }
        $this->drawnMenu = null;
        return true;
    }

    /** Opens the drawn menu of node $id at the point asked for, from the node's whole box, which the menu attaches to, not its visible part: one scrolled partly out of view would put it off the point by as much (the reference implementation's openDrawnMenu, 85fd4bb). */
    private function openDrawnMenu(int $id): void
    {
        $r = $this->rects[$id] ?? null;
        if ($r === null) {
            return;
        }
        $this->drawnMenu = new DrawnMenu(
            $id,
            $this->menuBelow,
            $this->menuX - $r[0],
            $this->menuY - $r[1],
            $this->menuText,
            $this->frameNumber,
            $this->menuByKey,
            [$this->input->mouseX, $this->input->mouseY],
        );
    }

    /** Builds the drawn menu of $e, which $build fills, while it shows: an overlay holding a panel for the menu and each submenu open, as popovers of $e. @internal Node @param Closure(Menu): void $build */
    public function drawMenu(Node $e, Context $c, Closure $build): void
    {
        $d = $this->drawnMenu;
        if ($d === null || $d->id !== $e->id || $c->isInert()) {
            return;
        }
        if (!$d->build($e, $c, $this, $build) && $this->drawnMenu === $d) {
            $this->drawnMenu = null;
        }
    }

    /** The node whose context menu opens on text input or selectable text $s: $s, or the Selectable container whose text it is when the container has a context menu and $s has none. */
    private function textMenu(int $s): int
    {
        $scope = isset($this->textIndex[$s]) ? $this->texts[$this->textIndex[$s]]->textScope : 0;
        if (
            (($this->menuNodes[$s] ?? 0) & 1) === 0
            && $scope !== 0
            && $scope !== $s
            && (($this->menuNodes[$scope] ?? 0) & 1) !== 0
        ) {
            return $scope;
        }
        return $s;
    }

    /** Whether node $id is a text input, or selectable text, which has editing commands. */
    private function editable(int $id): bool
    {
        return isset($this->fields[$id]) || isset($this->textIndex[$id]);
    }

    /** The ids of last frame's nodes under (x, y) that menus look at, innermost first (the reference implementation's hit chain, as far as menus go). @return list<int> */
    private function menuChain(float $x, float $y): array
    {
        $ids = array_keys(
            $this->menuNodes + $this->fields + $this->textIndex + $this->selectScopes + $this->unselectables,
        );
        $ids = array_values(array_filter($ids, fn(int $id) => $this->under($id, $x, $y)));
        usort($ids, fn(int $a, int $b) => $this->order[$b] <=> $this->order[$a]);
        return $ids;
    }

    /** The innermost node of $chain with a context menu, a text input's or selectable text's, or none. @param list<int> $chain */
    private function menuTarget(array $chain): int
    {
        foreach ($chain as $id) {
            if ((($this->menuNodes[$id] ?? 0) & 1) !== 0 || $this->editable($id) || isset($this->selectScopes[$id])) {
                return $id;
            }
            if (isset($this->unselectables[$id])) {
                return 0;
            }
        }
        return 0;
    }

    /** Has the next frame build the context menu of node $id, or its menu button's, to show at (x, y). */
    private function askMenu(int $id, float $x, float $y, bool $button): void
    {
        $this->menuAsked = $id;
        $this->menuX = $x;
        $this->menuY = $y;
        $this->menuButton = $button;
        $this->menuText = 0;
        $this->menuByKey = $this->menuBelow = false;
        $this->needsFrame = true;
    }

    /**
     * A press of the secondary button at (x, y): when a node there has a
     * context menu, it opens, and menuPress reports true. A text input takes
     * the focus, and the caret unless the press is in its selection; in
     * selectable text, a press in the selection keeps it.
     */
    /** Whether a press at ($x, $y) would open a context menu the app gave (contextMenu), not a field's: a long press on a touch screen opens it (the phones' Windows). */
    public function hasContextMenuAt(float $x, float $y): bool
    {
        $s = $this->menuTarget($this->menuChain($x, $y));
        return $s !== 0 && (($this->menuNodes[$s] ?? 0) & 1) !== 0; // a menu of the app's, not a field's or a text's own (a long press there selects a word)
    }

    private function menuPress(float $x, float $y): bool
    {
        $s = $this->menuTarget($this->menuChain($x, $y));
        if ($s === 0) {
            return false;
        }
        $this->chooseRowAt($x, $y);
        if (isset($this->selectScopes[$s]) && ($p = $this->textSelectionAt($s, $x, $y)) !== null) {
            $s = $p[0]; // in a Selectable container, the paragraph nearest
        }
        if (!$this->textSelectionMenu($s, $x, $y) && isset($this->fields[$s])) {
            if ($this->focus !== $s) {
                $this->focus = $s;
                $this->focusVisible = false;
            }
            $state = $this->fields[$s][0];
            $before = [$state->cursor, $state->anchor];
            $this->placeCaret($s, $x, $y, false);
            [$a, $b] = [min($before), max($before)];
            if ($a !== $b && $state->cursor >= $a && $state->cursor <= $b) {
                [$state->cursor, $state->anchor] = $before; // in the selection: it stays
            }
        }
        $text = 0;
        if ($this->editable($s)) {
            $text = $s;
            $s = $this->textMenu($s);
        }
        $this->askMenu($s, $x, $y, false);
        $this->menuText = $text;
        return true;
    }

    /** A right-click in selectable text: it takes the focus, and a click outside the selection, or with none showing, collapses it there. Whether $s is selectable text. */
    private function textSelectionMenu(int $s, float $x, float $y): bool
    {
        $i = $this->textIndex[$s] ?? null;
        if ($i === null) {
            return false;
        }
        $n = $this->texts[$i];
        $p = $this->textHit($n, $x, $y);
        $bounds = $this->selectionBounds();
        if (
            !$this->selectionVisible($n)
            || $bounds === null
            || !$bounds[2]
            || $this->comparePoints($p, $bounds[0]) < 0
            || $this->comparePoints($p, $bounds[1]) > 0
        ) {
            $this->selection = new TextSelection($n->textScope, $p);
        }
        $this->focus = $s;
        $this->focusVisible = false;
        return true;
    }

    /** The menu key or Shift+F10: the context menu of the focused node, or of the innermost around it with one, below a text input's caret or the node's top. Whether there was one. */
    private function menuKey(): bool
    {
        if ($this->focus === null) {
            return false;
        }
        $s = 0;
        for ($id = $this->focus; $id !== 0; $id = $this->parents[$id] ?? 0) { // the focus chain
            if ((($this->menuNodes[$id] ?? 0) & 1) !== 0 || $this->editable($id) || isset($this->selectScopes[$id])) {
                $s = $id;
                break;
            }
            if (isset($this->unselectables[$id])) {
                return false;
            }
        }
        if ($s === 0) {
            return false;
        }
        [$vx, $vy, $vw, $vh] = $this->visible[$s] ?? $this->rects[$s];
        $x = isset($this->menuRtl[$s]) ? $vx + $vw : $vx;
        $y = $vy + min($vh, 32); // at its start, the right right to left
        $text = 0;
        if (isset($this->fields[$s]) && $this->input->focus !== null && $s === $this->focus) {
            [$cx, $cy, $cw, $ch] = $this->input->caretRect(TextState::utf16Index(
                $this->input->focus->display(),
                $this->input->focus->displayCaret(),
            ));
            $x = $cx / $this->input->zoom;
            $y = ($cy + $ch) / $this->input->zoom; // the window's points, as input methods take them: the content's
        }
        if ($this->editable($s)) {
            $text = $s;
            $s = $this->textMenu($s);
        }
        $this->askMenu($s, $x, $y, false);
        $this->menuText = $text;
        $this->menuByKey = true;
        return true;
    }

    /** Has the next frame build the menu of menu button $id, to show below it; $key when the keyboard opens it, or assistive technology. */
    private function openMenuButton(int $id, bool $key = false): void
    {
        [$vx, $vy, $vw, $vh] = $this->visible[$id] ?? $this->rects[$id];
        $this->askMenu($id, isset($this->menuRtl[$id]) ? $vx + $vw : $vx, $vy + $vh, true); // at its bottom left corner, the right one right to left, where the menu opens to the left
        [$this->menuByKey, $this->menuBelow] = [$key, true];
    }

    /** Keeps the menu built for node $id to show once the frame is done. @param list<NativeItem> $items @param list<string> $labels @param ?list<string> $commands */
    private function openMenu(int $id, bool $button, array $items, array $labels, ?array $commands): void
    {
        if ($items === []) {
            return;
        }
        $this->menuPending = [
            'id' => $id,
            'button' => $button,
            'items' => $items,
            'labels' => $labels,
            'commands' => $commands,
            'x' => $this->menuX,
            'y' => $this->menuY,
            'text' => $this->menuText,
            'rtl' => isset($this->menuRtl[$id]),
        ];
    }

    /** Opens the menu asked for that no context menu built, after the frame's build: a text input's or selectable text's, with its editing commands. */
    private function resolveMenu(): void
    {
        if (($d = $this->drawnMenu) !== null && ($d->built !== $this->frameNumber || $d->pass !== $this->pass)) {
            $this->drawnMenu = null; // the node whose menu it is was not built: the menu goes with it
        }
        $this->menuChosen = 0; // Never replay a choice later if its menu vanished during this frame.
        $id = $this->menuAsked;
        if ($id === 0) {
            return;
        }
        $this->menuAsked = 0;
        if (isset($this->rects[$id]) && $this->editable($id) && !$this->menuButton) {
            $this->editMenu($id);
        }
    }

    /** The items' systemImage as their icons, as a desktop's menu shows them (SwiftUI's menus on macOS 26), where they have none of their own. @param list<NativeItem> $items */
    private static function symbolIcons(array $items): void
    {
        foreach ($items as $it) {
            if ($it->icon === null && $it->systemImage !== '') {
                $it->setIcon(\MyPHP\MenuIcon::symbol($it->systemImage));
            }
            if ($it->submenu !== []) {
                self::symbolIcons($it->submenu);
            }
        }
    }

    /** Hands the menu built in the frame to the window, which shows it after the frame. */
    private function showMenu(): void
    {
        $p = $this->menuPending;
        if ($p === null) {
            return;
        }
        $this->menuPending = null;
        if (!$this->touch) {
            self::symbolIcons($p['items']);
        } // a phone's own menu draws them (Context::touchMenu)
        // The window wires the reply into each item. The reply must not retain that same item tree.
        $items = $p['items'];
        unset($p['items']);
        ($this->popupMenu)(
            $items,
            $p['x'] * $this->frameZoom,
            $p['y'] * $this->frameZoom,
            $p['rtl'],
            fn(int $choice) => $this->menuChosen($p, $choice),
            $p['button'] ? $p['id'] : null,
        ); // in the window's points; the menu button it is the menu of, if one
    }

    /** The item $choice (from 1) chosen from menu $p: the next frame reports it to its function, or the text does the editing command. @param array{id: int, button: bool, labels: list<string>, commands: ?list<string>, x: float, y: float, text: int} $p */
    private function menuChosen(array $p, int $choice): void
    {
        if ($choice < 1 || $choice > count($p['labels'])) {
            return;
        }
        if ($p['commands'] !== null && $p['commands'][$choice - 1] !== '') { // an editing command, of the text's own menu or of editItems()
            $target = $p['text'] !== 0 ? $p['text'] : $p['id'];
            $this->editCommand($target, $p['commands'][$choice - 1]);
        } else {
            $this->menuChosen = $p['id'];
            $this->menuChosenButton = $p['button'];
            $this->menuChoice = $choice;
            $this->menuLabel = $p['labels'][$choice - 1];
            $this->menuChosenText = $p['text'];
        }
        $this->needsFrame = true;
        if ($this->requestFrame !== null) {
            ($this->requestFrame)();
        }
    }

    /**
     * An editing command of a menu on text input or selectable text $id: Copy and Select All on selectable text; Cut,
     * Copy, Paste, Delete, Select All, Undo and Redo on a field. A paste's $pasted is the text the system's menu read
     * as the user pasted (iOS's edit menu: read later, the system would ask the user first); null reads the clipboard.
     */
    private function editCommand(int $id, string $name, ?string $pasted = null): void
    {
        if (isset($this->disabledIds[$id])) {
            return; // a disabled input or paragraph takes no command
        }
        if (isset($this->textIndex[$id])) {
            $this->textSelectionCommand($name, $this->texts[$this->textIndex[$id]]);
            return;
        }
        $state = $this->fields[$id][0] ?? null;
        if ($state === null) {
            return;
        }
        switch ($name) {
            case 'copy':
                if ($state->copyable()) {
                    ($this->writeClipboard)($state->selectedText());
                }
                break; // a password copies nothing
            case 'cut':
                if ($state->copyable()) {
                    ($this->writeClipboard)($state->selectedText());
                    $state->insert('');
                }
                break;
            case 'delete':
                if ($state->hasSelection()) {
                    $state->insert('');
                }
                break;
            case 'selectAll':
                $state->selectAll();
                break;
            case 'undo':
                $state->undo();
                break;
            case 'redo':
                $state->redo();
                break;
            case 'paste':
            case 'pasteAndMatchStyle': // plain text: pasted as it is
                $s = str_replace(["\r\n", "\r"], "\n", $pasted ?? ($this->readClipboard)());
                if ($state->onPaste === null || !($state->onPaste)($s)) { // the app may take the paste
                    $state->insert($state->multiline ? $s : str_replace("\n", ' ', $s));
                }
                break;
        }
    }

    /** Opens the menu of text input or selectable text $id, with the editing commands macOS's text fields have in theirs. */
    private function editMenu(int $id): void
    {
        $items = [];
        $labels = [];
        $names = [];
        foreach ($this->editCommands($id) as $i => [$label, $name, $on]) {
            $items[] = $name === ''
                ? NativeItem::separator()
                : new NativeItem($label, disabled: !$on, id: (string) ($i + 1));
            $labels[] = $label;
            $names[] = $name;
        }
        $this->openMenu($id, false, $items, $labels, $names);
    }

    /**
     * The items of the editing menu of node $id:
     * Copy and Select All for selectable text, Cut, Copy, Paste and Select
     * All for a text input; label, command and whether it is enabled, a
     * separator without a command.
     * @return list<array{0: string, 1: string, 2: bool}>
     */
    public function editCommands(int $id): array
    {
        $t = L10n::in(App::locale());
        $separator = ['', '', false];
        if (isset($this->textIndex[$id])) {
            return [
                [$t->get('menuCopy'), 'copy', $this->editCommandOn($id, 'copy')],
                $separator,
                [$t->get('menuSelectAll'), 'selectAll', $this->editCommandOn($id, 'selectAll')],
            ];
        }
        if (!isset($this->fields[$id])) {
            return [];
        }
        return [
            [$t->get('menuCut'), 'cut', $this->editCommandOn($id, 'cut')],
            [$t->get('menuCopy'), 'copy', $this->editCommandOn($id, 'copy')],
            [$t->get('menuPaste'), 'paste', $this->editCommandOn($id, 'paste')],
            $separator,
            [$t->get('menuSelectAll'), 'selectAll', $this->editCommandOn($id, 'selectAll')],
        ];
    }

    /**
     * Whether the editing command $name (undo, redo, cut, copy, paste,
     * pasteAndMatchStyle, delete, selectAll) would act on text input or
     * selectable text $id, as it does it: none on
     * one disabled, only Copy and Select All on one read only, no Cut nor
     * Copy of a password; any while input waits for the next frame, which
     * the command goes behind.
     */
    /** The input that edits text, typed or commanded, which an editing command waiting for the next frame goes behind. */
    private const EDITING_EVENTS = ['key', 'command', 'insert', 'compose', 'edit', 'access'];

    private function editCommandOn(int $id, string $name): bool
    {
        $text = isset($this->textIndex[$id]) ? $this->texts[$this->textIndex[$id]] : null;
        $state = $text === null ? $this->fields[$id][0] ?? null : null;
        if ($text === null && $state === null) {
            return false;
        }
        if (
            isset($this->disabledIds[$id])
            || (
                $text !== null
                    ? !in_array($name, ['copy', 'selectAll'], true)
                    : $state->readOnly
                    && $name !== 'copy'
                    && $name !== 'selectAll'
                    || $state->password
                    && ($name === 'cut' || $name === 'copy')
            )
        ) {
            return false;
        }
        foreach ($this->input->events as $e) {
            if (in_array($e[0], self::EDITING_EVENTS, true)) {
                return true; // behind the typing or editing the next frame takes, which changes what it acts on (the reference implementation's editor's queue)
            }
        }
        if ($text !== null) {
            if ($name === 'copy') {
                $bounds = $this->selectionBounds();
                return $this->selection->scope === $text->textScope && $bounds !== null && $bounds[2];
            }
            $paragraphs = 0; // Select All selects the newlines between the paragraphs too
            foreach ($this->texts as $p) {
                if ($p->textScope !== $text->textScope) {
                    continue;
                }
                if (self::runeCount($p) > 0) {
                    return true;
                }
                $paragraphs++;
            }
            return $paragraphs > 1;
        }
        return match ($name) {
            'undo' => $state->canUndo(),
            'redo' => $state->canRedo(),
            'cut', 'copy', 'delete' => $state->hasSelection(),
            'paste', 'pasteAndMatchStyle' => true,
            'selectAll' => $state->text !== '',
            default => false,
        };
    }

    /**
     * Whether the Edit menu's command $name would act now, for its item to
     * be enabled, as the 'edit' event routes it: a
     * node taking its input as it comes takes every command; a text input
     * or selectable text with the focus as editCommandOn says; else, and
     * for what a read-only input leaves, whether a shortcut of the
     * command's key asked for last frame would take it (commandKey).
     */
    public function commandEnabled(string $name): bool
    {
        $f = $this->focus;
        if ($f !== null && isset($this->inputs[$f]) && !isset($this->fields[$f])) {
            return true; // it tells what it does with a command only by doing it
        }
        if ($f !== null && isset($this->fields[$f])) {
            if (
                $this->fields[$f][0]->readOnly
                && in_array($name, ['paste', 'pasteAndMatchStyle', 'cut', 'undo', 'redo'], true)
            ) {
                return $this->commandShortcut($name);
            }
            return $this->editCommandOn($f, $name);
        }
        if ($f !== null && isset($this->textIndex[$f])) {
            return in_array($name, ['copy', 'selectAll'], true)
                ? $this->editCommandOn($f, $name)
                : $this->undoCommand($name, false) || $this->commandShortcut($name);
        }
        return $this->undoCommand($name, false) || $this->commandShortcut($name);
    }

    /** A key with modifiers written as menus take it, as "Super+Shift+z"; "" for a key menus cannot show. */
    public static function accelerator(int $mods, int $key): string
    {
        $name = self::keyName($key);
        if ($name === '') {
            return '';
        }
        $out = '';
        $mac = PHP_OS_FAMILY === 'Darwin'; // elsewhere Control comes as Command, the shortcut modifier, and Super as Control (Platform\Linux\Keys)
        foreach ([
            [Key::COMMAND, $mac ? 'Super' : 'Ctrl'],
            [Key::CONTROL, $mac ? 'Ctrl' : 'Super'],
            [Key::OPTION, 'Alt'],
            [Key::SHIFT, 'Shift'],
        ] as [$m, $s]) {
            if (($mods & $m) !== 0) {
                $out .= $s . '+';
            }
        }
        return $out . $name;
    }

    /** The name menus give a key. */
    private static function keyName(int $k): string
    {
        static $names = null;
        if ($names === null) {
            $names = [];
            foreach (str_split('abcdefghijklmnopqrstuvwxyz') as $ch) {
                $names[constant(Key::class . '::' . strtoupper($ch))] = $ch;
            }
            for ($i = 0; $i <= 9; $i++) {
                $names[constant(Key::class . '::N' . $i)] = (string) $i;
            }
            for ($i = 1; $i <= 12; $i++) {
                $names[constant(Key::class . '::F' . $i)] = 'F' . $i;
            }
            $names += [
                Key::RETURN => 'Enter',
                Key::ENTER => 'Enter',
                Key::ESCAPE => 'Escape',
                Key::DELETE => 'Backspace',
                Key::TAB => 'Tab',
                Key::SPACE => 'Space',
                Key::FORWARD_DELETE => 'Delete',
                Key::INSERT => 'Insert',
                Key::HOME => 'Home',
                Key::END => 'End',
                Key::PAGE_UP => 'PageUp',
                Key::PAGE_DOWN => 'PageDown',
                Key::LEFT => 'Left',
                Key::RIGHT => 'Right',
                Key::UP => 'Up',
                Key::DOWN => 'Down',
                Key::MINUS => '-',
                Key::EQUAL => '=',
                Key::COMMA => ',',
                Key::PERIOD => '.',
                Key::SLASH => '/',
                Key::SEMICOLON => ';',
                Key::QUOTE => "'",
                Key::BRACKET_LEFT => '[',
                Key::BRACKET_RIGHT => ']',
                Key::BACKSLASH => '\\',
                Key::GRAVE => '`',
            ];
        }
        return $names[$k] ?? '';
    }
}
