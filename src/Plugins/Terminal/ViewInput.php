<?php

declare(strict_types=1);

namespace MyPHP\Plugins\Terminal;

use MyPHP\Plugins\Terminal\Vt\Gesture;
use MyPHP\Plugins\Terminal\Vt\Key as VtKey;
use MyPHP\Plugins\Terminal\Vt\KeyEncoder;
use MyPHP\Plugins\Terminal\Vt\KeyEvent;
use MyPHP\Plugins\Terminal\Vt\MouseEncoder;
use MyPHP\Plugins\Terminal\Vt\Terminal as VtTerminal;
use MyPHP\Transfer\Data;
use MyPHP\Transfer\Format;
use MyPHP\UI\InputEvent;
use MyPHP\UI\Key;
use MyPHP\UI\Scrollbar;

/**
 * The terminal's input as it comes: keys, text, edit
 * commands, the pointer and the wheel.
 *
 * @internal part of View
 */
trait ViewInput
{
    /** Takes the view's input as it comes. */
    public function input(InputEvent $ev): bool
    {
        switch ($ev->kind) {
            case InputEvent::KEY_DOWN:
                return $this->keyDown($ev);
            case InputEvent::KEY_UP:
                return $this->keyUp($ev);
            case InputEvent::TEXT:
                $this->typed($ev->text);
                return true;
            case InputEvent::COMMAND:
                switch ($ev->text) {
                    case 'copy':
                        $this->copy(false);
                        return true;
                    case 'paste':
                        $this->paste();
                        return true;
                    case 'selectAll':
                        $this->selectAll();
                        return true;
                }
                return false;
            case InputEvent::POINTER_DOWN:
            case InputEvent::POINTER_UP:
            case InputEvent::POINTER_MOVE:
                $took = $this->pointerEvent($ev);
                if (($link = $this->opening) !== '') {
                    $this->opening = '';
                    $open = $this->t->opts->openLink;
                    if (($open === null || !$open($link)) && !$this->openingPath && $this->services !== null) {
                        $this->services->openURLThen($link);
                    }
                }
                if (($text = $this->copying) !== '') {
                    $this->copying = '';
                    $this->writeClipboard($text, CopySource::CopySelect);
                }
                if (($a = $this->rightClick) !== RightClickAction::RightClickContextMenu) {
                    $this->rightClick = RightClickAction::RightClickContextMenu;
                    switch ($a) {
                        case RightClickAction::RightClickCopy:
                            $this->copy(true);
                            break;
                        case RightClickAction::RightClickCopyOrPaste:
                            if (!$this->copy(true)) {
                                $this->paste();
                            }
                            break;
                        case RightClickAction::RightClickPaste:
                            $this->clearSelection();
                            $this->paste();
                            break;
                        default:
                            break;
                    }
                }
                return $took;
            case InputEvent::SCROLL:
                return $this->scroll($ev);
        }
        return false;
    }

    /** Taken, the key goes no further: a key that types text is left for the system's input methods, whose text comes as typed. */
    private function keyDown(InputEvent $ev): bool
    {
        $t = $this->t;
        if ($this->preedit !== '') {
            return false; // a key typed while an input method composes is the input method's, as Enter choosing a candidate
        }
        $mods = $ev->mods & Key::MODIFIERS;
        $key = $ev->key;
        if (($on = $t->opts->onKey) !== null && $on($mods, $key)) {
            $this->pending = [
                'key' => Keys::vt($key)[0],
                'unshifted' => 0,
                'mods' => 0,
                'repeat' => false,
                'taken' => true,
            ];
            return true;
        }
        if (($b = $t->binding($mods, $key)) !== null) {
            if ($this->perform($b->action, $b->performable) || !$b->performable) {
                // Its text and release are the binding's too.
                $this->pending = [
                    'key' => Keys::vt($key)[0],
                    'unshifted' => 0,
                    'mods' => 0,
                    'repeat' => false,
                    'taken' => true,
                ];
                return true;
            }
        }
        if (($mods & Key::COMMAND) !== 0) {
            return false; // the app's shortcuts
        }
        [$k, $unshifted] = Keys::vt($key);
        if ($k === VtKey::UNIDENTIFIED) {
            return false;
        }
        $alt = ($mods & Key::OPTION) !== 0;
        $ctrl = ($mods & Key::CONTROL) !== 0;
        $altMeta = $alt && $t->opts->optionAsAlt;
        if (Keys::typesText($key) && (!$ctrl && !$alt || $alt && !$altMeta && !$ctrl)) {
            // The text it types comes next, from the input methods.
            $this->pending = [
                'key' => $k,
                'unshifted' => $unshifted,
                'mods' => $mods,
                'repeat' => $ev->repeat,
                'taken' => false,
            ];
            return false;
        }
        $this->pending = null;
        $text = '';
        if ($altMeta && Keys::typesText($key) && !$ctrl) {
            // Alt as Meta: the character, which the encoder prefixes with Esc.
            $text = ($mods & Key::SHIFT) !== 0 ? Keys::shiftedText($key, $unshifted) : mb_chr($unshifted, 'UTF-8');
        }
        $this->sendKey(
            new KeyEvent(
                $ev->repeat ? KeyEvent::REPEAT : KeyEvent::PRESS,
                $k,
                Keys::mods($mods),
                text: $text,
                unshifted: $unshifted,
            ),
        );
        return true;
    }

    /** Does what a key bound to an action does, and reports whether it did something (Keybind::$performable). A performable copy lets go of the selection, so that the key's next press reaches the program. */
    private function perform(Action $a, bool $performable): bool
    {
        switch ($a) {
            case Action::ActionIgnore:
                return true;
            case Action::ActionCopy:
                return $this->copy($performable);
            case Action::ActionPaste:
                return $this->paste();
            case Action::ActionSelectAll:
                $this->selectAll();
                return true;
            case Action::ActionClearScreen:
                return $this->clearScreen();
            case Action::ActionIncreaseFontSize:
                $this->zoom(new Zoom(1));
                return true;
            case Action::ActionDecreaseFontSize:
                $this->zoom(new Zoom(-1));
                return true;
            case Action::ActionResetFontSize:
                $this->zoom(new Zoom(reset: true));
                return true;
            case Action::ActionScrollPageUp:
            case Action::ActionScrollPageDown:
            case Action::ActionScrollToTop:
            case Action::ActionScrollToBottom:
                return $this->scrollBack($a);
            default:
                return false;
        }
    }

    /** Zooms, as onZoom takes it or the terminal does. */
    private function zoom(Zoom $z): void
    {
        if (($on = $this->t->opts->onZoom) !== null && $on($z)) {
            return;
        }
        $this->t->zoom($z);
    }

    /** Scrolls the scrollback as an action does, but for full-screen programs, which have none, and reports whether it did. */
    private function scrollBack(Action $a): bool
    {
        $term = $this->t->term;
        if ($term === null || $term->altScreen()) {
            return false;
        }
        $page = max($term->size()[1] - 1, 1);
        match ($a) {
            Action::ActionScrollPageUp => $term->scrollBy(-$page),
            Action::ActionScrollPageDown => $term->scrollBy($page),
            Action::ActionScrollToTop => $term->scrollToTop(),
            default => $term->scrollToBottom(),
        };
        $this->invalidate();
        return true;
    }

    /**
     * Clears as ActionClearScreen does (Terminal::clearScreen), or has
     * Options::$onClear clear, letting go of the selection and scrolling to
     * the bottom; it reports whether it cleared. A full-screen program's
     * screen, which this would break, is left alone, as in Ghostty, and
     * onClear is not asked.
     */
    private function clearScreen(): bool
    {
        $term = $this->t->term;
        if ($term === null || $term->altScreen()) {
            return false;
        }
        $term->setSelection(null);
        $term->scrollToBottom();
        if (($on = $this->t->opts->onClear) !== null && $on(Clear::ClearScreen)) {
            $this->invalidate();
            return true;
        }
        return $this->t->clearScreen();
    }

    private function keyUp(InputEvent $ev): bool
    {
        [$k, $unshifted] = Keys::vt($ev->key);
        $mods = $ev->mods & Key::MODIFIERS;
        $p = $this->pending;
        if ($p !== null && $p['taken'] && $p['key'] === $k) {
            // The release of a key onKey or a keybind took, Command held or not.
            $this->pending = null;
            return true;
        }
        if ($k === VtKey::UNIDENTIFIED || ($mods & Key::COMMAND) !== 0) {
            return false;
        }
        if ($p !== null && $p['key'] === $k) {
            $this->pending = null;
            // No text came: the key alone.
            $text = '';
            if (($p['mods'] & Key::CONTROL) === 0) {
                $text = ($p['mods'] & Key::SHIFT) !== 0
                    ? Keys::shiftedText($ev->key, $p['unshifted'])
                    : mb_chr($p['unshifted'], 'UTF-8'); // what the key types on a US keyboard
            }
            $this->sendKey(
                new KeyEvent(
                    $p['repeat'] ? KeyEvent::REPEAT : KeyEvent::PRESS,
                    $p['key'],
                    Keys::mods($p['mods']),
                    text: $text,
                    unshifted: $p['unshifted'],
                ),
            );
        }
        return $this->encodeKey(new KeyEvent(KeyEvent::RELEASE, $k, Keys::mods($mods), unshifted: $unshifted), false);
    }

    /** Sends text typed or committed by an input method. */
    private function typed(string $text): void
    {
        $this->preedit = '';
        $p = $this->pending;
        $this->pending = null;
        if ($p !== null && $p['taken']) {
            return; // the text of a key onKey took
        }
        $n = mb_strlen($text, 'UTF-8');
        if ($p === null) {
            // Text without a key: of an input method.
            if ($n !== 1) {
                $this->sendText($text);
                return;
            }
            [$k, $unshifted, $shift] = Keys::ofRune(mb_ord($text, 'UTF-8'));
            $p = [
                'key' => $k,
                'unshifted' => $unshifted,
                'mods' => $shift ? Key::SHIFT : 0,
                'repeat' => false,
                'taken' => false,
            ];
        }
        if ($n > 1) {
            $this->sendText($text);
            return;
        }
        $consumed = 0;
        if (mb_ord($text, 'UTF-8') !== $p['unshifted']) {
            // Shift or Option made the character.
            $consumed = Keys::mods($p['mods'] & (Key::SHIFT | Key::OPTION));
        }
        $this->sendKey(
            new KeyEvent(
                $p['repeat'] ? KeyEvent::REPEAT : KeyEvent::PRESS,
                $p['key'],
                Keys::mods($p['mods']),
                $consumed,
                $text,
                $p['unshifted'],
            ),
        );
    }

    /** Sends a key, scrolling to the bottom and clearing the selection as Ghostty does when it sends something. */
    private function sendKey(KeyEvent $k): void
    {
        if ($this->encodeKey($k, true)) {
            $this->blinkStart = hrtime(true);
        }
    }

    private function encodeKey(KeyEvent $k, bool $press): bool
    {
        $t = $this->t;
        if ($t->term === null) {
            return false;
        }
        $this->keys ??= new KeyEncoder();
        $this->keys->sync($t->term, $t->opts->optionAsAlt);
        $b = $this->keys->encode($k);
        if ($b === '') {
            return false;
        }
        $t->push($b);
        if ($press) {
            $t->term->scrollToBottom();
            $t->term->setSelection(null);
        }
        return true;
    }

    /** Sends text that is no key, as of an input method. */
    private function sendText(string $text): void
    {
        $t = $this->t;
        if ($t->term !== null) {
            $t->term->scrollToBottom();
            $t->term->setSelection(null);
        }
        $t->send($text);
        $this->blinkStart = hrtime(true);
    }

    /** Copies the selection, letting go of it with $clear, and reports whether there was one. */
    private function copy(bool $clear): bool
    {
        $term = $this->t->term;
        $text = $term?->selectionText();
        if ($text === null || $text === '') {
            return false;
        }
        if ($clear) {
            $term->setSelection(null);
        }
        $this->writeClipboard($text, CopySource::CopyUser);
        if ($clear) {
            $this->invalidate();
        }
        return true;
    }

    /**
     * Pastes the clipboard and reports whether it held anything. It reads,
     * as the paste starts, every format for Options::$onPaste, those the
     * program can read for one that reads the clipboard itself (mode 5522),
     * and else only the text, so that pasting into a shell converts nothing
     * for nothing. The program's read comes later: it reads what was read
     * here.
     */
    private function paste(): bool
    {
        $t = $this->t;
        $rt = $this->services;
        if ($rt === null) {
            return false;
        }
        $held = ($rt->clipboardFormats)();
        if ($held === []) {
            return false;
        }
        if ($t->opts->onPaste !== null) {
            $d = ($rt->readClipboardData)(...$held);
            if (($t->opts->onPaste)($d)) {
                return true;
            }
        } elseif ($t->readsClipboard()) {
            $d = ($rt->readClipboardData)(...array_values(array_filter(
                $held,
                fn(string $f) => PasteOffer::mime($f) !== '',
            )));
        } else {
            $d = ($rt->readClipboardData)(Format::TEXT);
        }
        $t->pasteHeld($d, $held);
        return true;
    }

    /** Lets go of the selection. */
    private function clearSelection(): void
    {
        $this->t->term?->setSelection(null);
        $this->invalidate();
    }

    /** Selects all the terminal holds, and copies it with Options::$copyOnSelect, as a release of the pointer does. */
    private function selectAll(): void
    {
        $term = $this->t->term;
        if ($term !== null && ($s = $term->selectAll()) !== null) {
            $term->setSelection($s);
            if (
                $this->t->opts->copyOnSelect === CopyOnSelect::CopyOnSelectClipboard
                && ($text = $term->selectionText()) !== null
                && $text !== ''
            ) {
                $this->writeClipboard($text, CopySource::CopySelect);
            }
        }
        $this->invalidate();
    }

    /** The cell under a point of the node, in points, within the grid. @return array{0: int, 1: int} */
    private function cellAt(float $x, float $y): array
    {
        if ($this->cellW === 0) {
            return [0, 0];
        }
        $col = (int) floor((($x * $this->scale) - $this->ox) / $this->cellW);
        $row = (int) floor((($y * $this->scale) - $this->oy) / $this->cellH);
        return [max(0, min($col, $this->cols - 1)), max(0, min($row, $this->rows - 1))];
    }

    /** Reports the pointer to the program that takes the mouse, or selects. */
    private function pointerEvent(InputEvent $ev): bool
    {
        $t = $this->t;
        $term = $t->term;
        $this->pointer = [$ev->x, $ev->y];
        if ($term === null || $this->cellW === 0) {
            return false;
        }
        if ($this->linkPress) {
            // The press opened a link: its moves and its release are no one else's.
            $this->linkPress = $ev->kind !== InputEvent::POINTER_UP;
            return true;
        }
        if ($this->scrollbarEvent($ev)) {
            return true;
        }
        // Command over a link: a hand, and a click opens it, before a program that takes the mouse sees it.
        [$link, $path, $hover] = $this->linkUnder($ev->mods, $ev->x, $ev->y);
        if ($hover !== $this->hover) {
            [$this->hover, $this->hoverLink, $this->hoverPath] = [$hover, $link, $path];
            $this->invalidate();
        }
        if ($link !== '' && $ev->kind === InputEvent::POINTER_DOWN && $ev->button === 0) {
            [$this->opening, $this->openingPath, $this->linkPress] = [$link, $path, true];
            return true;
        }
        $tracking = $term->mouseTracking() && ($ev->mods & Key::SHIFT) === 0;
        if ($tracking && !$this->selecting || $this->reporting) {
            return $this->report($ev);
        }
        $this->gesture ??= new Gesture(500_000_000, 5 * $this->scale);
        [$col, $row] = $this->cellAt($ev->x, $ev->y);
        $px = $ev->x * $this->scale;
        $py = $ev->y * $this->scale;
        switch ($ev->kind) {
            case InputEvent::POINTER_DOWN:
                if ($ev->button === 1 && $t->opts->rightClick !== RightClickAction::RightClickContextMenu) {
                    $this->rightClick = $t->opts->rightClick; // input() does it
                    return true;
                }
                if ($ev->button !== 0) {
                    return false; // the context menu
                }
                $ref = $term->cellAt($col, $row);
                if ($ref === null) {
                    return false;
                }
                $this->selecting = true;
                $this->extending = ($ev->mods & Key::SHIFT) !== 0 && $term->extendSelection($ref);
                if ($this->extending) {
                    $this->gesture->reset($term);
                    return true;
                }
                $term->setSelection($this->gesture->press($term, $ref, $px, $py, hrtime(true)));
                return true;
            case InputEvent::POINTER_MOVE:
                if (!$this->selecting) {
                    return false;
                }
                $ref = $term->cellAt($col, $row);
                if ($ref === null) {
                    return true;
                }
                if ($this->extending) {
                    $term->extendSelection($ref);
                    $this->ticking = $this->extendScroll() !== 0;
                    return true;
                }
                if (
                    ($s = $this->gesture->drag(
                        $term,
                        $ref,
                        $px,
                        $py,
                        $this->geometry(),
                        ($ev->mods & Key::OPTION) !== 0,
                    )) !== null
                ) {
                    $term->setSelection($s);
                }
                $this->ticking = $this->gesture->autoscroll($term) !== 0;
                return true;
            case InputEvent::POINTER_UP:
                if (!$this->selecting || $ev->button !== 0) {
                    return false;
                }
                $this->selecting = $this->ticking = false;
                if ($this->extending) {
                    $this->extending = false;
                } else {
                    $this->gesture->release($term, $term->cellAt($col, $row));
                }
                if (
                    $t->opts->copyOnSelect === CopyOnSelect::CopyOnSelectClipboard
                    && ($text = $term->selectionText()) !== null
                ) {
                    $this->copying = $text;
                }
                return true;
        }
        return false;
    }

    /** The link a click with $mods at ($x, $y) opens, whether it is a file path, and its cells, [row, x0, x1): none without Command, or while the primary button selects or the program has a press. @return array{0: string, 1: bool, 2: ?array{0: int, 1: int, 2: int}} */
    private function linkUnder(int $mods, float $x, float $y): array
    {
        if (
            ($mods & Key::COMMAND) === 0
            || $this->selecting
            || $this->reporting
            || $this->cellW === 0
            || $this->t->term === null
            || $this->overScrollbar($x, $y)
        ) {
            return ['', false, null];
        }
        return $this->linkAt(...$this->cellAt($x, $y));
    }

    /** The link at a cell, as linkUnder() gives it: a hyperlink (OSC 8), a URL printed as text, or with Options::$openLink a file path, or "". @return array{0: string, 1: bool, 2: ?array{0: int, 1: int, 2: int}} */
    private function linkAt(int $col, int $row): array
    {
        if (($url = $this->hyperlinkAt($col, $row)) !== '') {
            // The hyperlink's cells are those around the cell with its URL.
            [$x0, $x1] = [$col, $col + 1];
            while ($x0 > 0 && $this->hyperlinkAt($x0 - 1, $row) === $url) {
                $x0--;
            }
            while ($x1 < $this->cols && $this->hyperlinkAt($x1, $row) === $url) {
                $x1++;
            }
            return [$url, false, [$row, $x0, $x1]];
        }
        [$text, $cols] = $this->t->term->rowText($row);
        [$url, $x0, $x1] = Links::urlAt($text, $cols, $col);
        if ($url !== '') {
            return [$url, false, [$row, $x0, $x1]];
        }
        if ($this->t->opts->openLink !== null) {
            [$p, $x0, $x1] = Links::pathAt($text, $cols, $col);
            if ($p !== '') {
                return [$p, true, [$row, $x0, $x1]];
            }
        }
        return ['', false, null];
    }

    /** The URL of the hyperlink (OSC 8) at the cell, or "". */
    private function hyperlinkAt(int $col, int $row): string
    {
        $term = $this->t->term;
        return ($ref = $term->cellAt($col, $row)) !== null ? $term->hyperlink($ref) : '';
    }

    /** Whether the scroll bar takes the pointer at ($x, $y): over its strip while there is a scrollback, which shows the bar, or while it is dragged. */
    private function overScrollbar(float $x, float $y): bool
    {
        if ($this->barHeld) {
            return true;
        }
        [$w, $h] = $this->size;
        if ($x < ($w - self::SCROLLBAR_STRIP) || $x >= $w || $y < 0 || $y >= $h || $this->t->term === null) {
            return false;
        }
        [$total, , $len] = $this->t->term->scrollbar();
        return $total > $len;
    }

    /**
     * Drags the scroll bar, and reports whether it took the event: a press
     * on the thumb holds it where it is pressed, and one on the rest of the
     * strip by its middle, which comes to the pointer; the moves until the
     * release scroll the scrollback along.
     */
    private function scrollbarEvent(InputEvent $ev): bool
    {
        if (($over = $this->overScrollbar($ev->x, $ev->y)) !== $this->overBar) {
            $this->overBar = $over;
            $this->invalidate(); // the pointer's shape
        }
        if ($this->barHeld && $ev->kind === InputEvent::POINTER_UP && $ev->button === 0) {
            $this->barHeld = false;
            $this->invalidate();
        } elseif ($this->barHeld) {
            $this->dragScrollbar($ev->y);
        } elseif ($this->overBar && $ev->kind === InputEvent::POINTER_DOWN && $ev->button === 0) {
            [$y, $h] = self::bar($this->t->term->scrollbar(), [0.0, 0.0, 0.0, $this->size[1]])->thumb();
            $this->barGrab = $ev->y >= $y && $ev->y < ($y + $h) ? $ev->y - $y : $h / 2;
            $this->barHeld = true;
            $this->dragScrollbar($ev->y);
        } else {
            return false;
        }
        return true;
    }

    /** Scrolls the scrollback so that the thumb's top is $barGrab above $y. */
    private function dragScrollbar(float $y): void
    {
        $term = $this->t->term;
        $sb = $term->scrollbar();
        [$total, $offset, $len] = $sb;
        if ($total <= $len) {
            return;
        }
        if (
            ($d = (int) round(self::bar($sb, [0.0, 0.0, 0.0, $this->size[1]])->offsetAt($y - $this->barGrab)) - $offset)
            !== 0
        ) {
            $term->scrollBy($d);
            $this->invalidate();
        }
    }

    /** The scroll bar of the scrollback $sb (total, offset and length, in rows), along the right edge of $box. @param array{0: int, 1: int, 2: int} $sb @param array{0: float, 1: float, 2: float, 3: float} $box */
    private static function bar(array $sb, array $box): Scrollbar
    {
        return new Scrollbar($box, false, (float) $sb[2], (float) $sb[0], (float) $sb[1]);
    }

    /** The grid in pixels, for selection gestures. @return array{0: int, 1: int, 2: int, 3: int} */
    private function geometry(): array
    {
        return [$this->cols, $this->cellW, $this->ox, $this->oy + ($this->rows * $this->cellH)];
    }

    /** Scrolls a selection dragged past the top or the bottom. */
    private function autoscroll(): void
    {
        $term = $this->t->term;
        $dir = $this->extending ? $this->extendScroll() : $this->gesture->autoscroll($term);
        if ($dir === 0 || !$this->selecting) {
            $this->ticking = false;
            return;
        }
        $term->scrollBy($dir);
        [$col, $row] = $this->cellAt($this->pointer[0], $this->pointer[1]);
        if ($this->extending) {
            if (($ref = $term->cellAt($col, $row)) !== null) {
                $term->extendSelection($ref);
            }
            return;
        }
        if (
            ($s = $this->gesture->tick(
                $term,
                $col,
                $row,
                $this->pointer[0] * $this->scale,
                $this->pointer[1] * $this->scale,
                $this->geometry(),
                false,
            )) !== null
        ) {
            $term->setSelection($s);
        }
    }

    /** Which way a Shift-click drag past the top (-1) or the bottom (1) scrolls, or 0. */
    private function extendScroll(): int
    {
        $y = $this->pointer[1] * $this->scale;
        return $y < $this->oy ? -1 : ($y >= ($this->oy + ($this->rows * $this->cellH)) ? 1 : 0);
    }

    /** Reports the pointer to the program. */
    private function report(InputEvent $ev): bool
    {
        $term = $this->t->term;
        $this->mouse ??= new MouseEncoder();
        $buttons = [MouseEncoder::BUTTON_LEFT, MouseEncoder::BUTTON_RIGHT, MouseEncoder::BUTTON_MIDDLE];
        switch ($ev->kind) {
            case InputEvent::POINTER_DOWN:
                $action = MouseEncoder::PRESS;
                $this->reporting = true;
                break;
            case InputEvent::POINTER_UP:
                $action = MouseEncoder::RELEASE;
                $this->reporting = false;
                break;
            default:
                $action = MouseEncoder::MOTION;
        }
        $b = $buttons[$ev->button] ?? MouseEncoder::BUTTON_NONE;
        $this->mouse->sync(
            $term,
            ($this->ox * 2) + ($this->cols * $this->cellW),
            ($this->oy * 2) + ($this->rows * $this->cellH),
            $this->cellW,
            $this->cellH,
            $this->ox,
            $this->oy,
            $this->reporting,
        );
        $out = $this->mouse->encode($action, $b, Keys::mods($ev->mods), $ev->x * $this->scale, $ev->y * $this->scale);
        if ($out !== '') {
            $this->t->push($out);
        }
        return $ev->kind !== InputEvent::POINTER_MOVE || $out !== '';
    }

    /** Scrolls the scrollback, or reports the wheel to the program. */
    private function scroll(InputEvent $ev): bool
    {
        $t = $this->t;
        if ($this->cellH === 0) {
            return false;
        }
        $zooming = ($ev->mods & Key::COMMAND) !== 0;
        if ($ev->precise) { // a touchpad gesture keeps what it began as, though Command comes down while its momentum still runs
            if (!$ev->momentum) {
                $this->scrollZoom = $zooming;
            }
            $zooming = $this->scrollZoom;
        }
        if ($zooming) {
            // Rolling up is a step up. dy is the scroll offset's change, so up comes negative; a wheel's event is a notch, a trackpad's many small moves, which add up to a step by 40.
            if (!$ev->precise) {
                if ($ev->dy < 0) {
                    $this->zoom(new Zoom(1));
                } elseif ($ev->dy > 0) {
                    $this->zoom(new Zoom(-1));
                }
                return true;
            }
            $this->zoomed -= $ev->dy;
            if (($steps = (int) ($this->zoomed / 40)) !== 0) {
                $this->zoomed -= $steps * 40;
                $this->zoom(new Zoom($steps));
            }
            return true;
        }
        $ch = $this->cellH / $this->scale;
        $this->scrolled += $t->opts->scrollMultiplier->rows($ev->dy, $ch, $ev->precise, self::WHEEL_LINE) * $ch;
        $rows = (int) ($this->scrolled / $ch);
        $this->scrolled -= $rows * $ch;
        if ($rows === 0) {
            return true;
        }
        if (($on = $t->opts->onScroll) !== null && $this->wheelScrollsBack($ev->mods) && $on($rows)) {
            return true;
        }
        $term = $t->term;
        if ($term === null) {
            return false;
        }
        if ($this->wheelTracked($ev->mods)) {
            $this->mouse ??= new MouseEncoder();
            $this->mouse->sync(
                $term,
                ($this->ox * 2) + ($this->cols * $this->cellW),
                ($this->oy * 2) + ($this->rows * $this->cellH),
                $this->cellW,
                $this->cellH,
                $this->ox,
                $this->oy,
                false,
            );
            $button = $rows < 0 ? MouseEncoder::WHEEL_UP : MouseEncoder::WHEEL_DOWN;
            for ($i = abs($rows); $i > 0; $i--) {
                if (
                    ($out = $this->mouse->encode(
                        MouseEncoder::PRESS,
                        $button,
                        Keys::mods($ev->mods),
                        $ev->x * $this->scale,
                        $ev->y * $this->scale,
                    )) !== ''
                ) {
                    $t->push($out);
                }
            }
        } elseif ($this->wheelArrows()) {
            // Full-screen programs scroll with the arrows (mode 1007).
            $this->keys ??= new KeyEncoder();
            $this->keys->sync($term, false);
            $key = $rows < 0 ? VtKey::ARROW_UP : VtKey::ARROW_DOWN;
            for ($i = abs($rows); $i > 0; $i--) {
                $t->push($this->keys->encode(new KeyEvent(KeyEvent::PRESS, $key)));
            }
        } else {
            $term->scrollBy($rows);
        }
        return true;
    }

    /** Whether the program takes the wheel as the mouse: Shift keeps it for the terminal. */
    private function wheelTracked(int $mods): bool
    {
        return $this->t->term->mouseTracking() && ($mods & Key::SHIFT) === 0;
    }

    /** Whether a full-screen program takes the wheel as arrow keys (alternate scroll, mode 1007). */
    private function wheelArrows(): bool
    {
        return $this->t->term->altScreen() && $this->t->term->mode(VtTerminal::MODE_ALT_SCROLL);
    }

    /** Whether the wheel scrolls the scrollback, no program taking it, as Options::$onScroll may then. */
    private function wheelScrollsBack(int $mods): bool
    {
        return $this->t->term !== null && !$this->wheelTracked($mods) && !$this->wheelArrows();
    }
}
