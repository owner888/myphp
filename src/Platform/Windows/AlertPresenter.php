<?php

declare(strict_types=1);

namespace MyPHP\Platform\Windows;

use FFI;
use FFI\CData;
use MyPHP\{App, Logger};
use MyPHP\Native\Mem;
use MyPHP\UI\Runtime;
use MyPHP\UI\Declarative\{DialogSession, Localized};

/** One owner-modal Win32 dialog, using the app's existing message loop. @internal */
final class AlertPresenter
{
    private const TEXT = 10, OVERFLOW = 11, FIRST = 100, IDCANCEL = 2;
    private static ?CData $proc = null;
    /** @var array<int,self> Only live dialog HWNDs, never their owners. */
    private static array $open = [];
    private ?CData $dialog = null, $focus = null;
    private ?DialogSession $session = null;
    private bool $answered = false;

    public function __construct(private readonly CData $owner, private readonly Runtime $runtime) {}

    /** IsDialogMessage translates AND dispatches a consumed key. GA_ROOT stops at the owned popup. */
    public static function translate(CData $msg): bool
    {
        if (!self::$open || $msg->message < Win32::WM_KEYDOWN || $msg->message > 0x0109 || $msg->hwnd === null) {
            return false;
        }
        $u = Win32::user32();
        $root = $u->GetAncestor($msg->hwnd, 2);
        return isset(self::$open[Mem::addr($root)]) && $u->IsDialogMessageW($root, FFI::addr($msg)) !== 0;
    }

    public function presented(): bool
    {
        return $this->session !== null;
    }

    /** After the final frame, outside the builder. A rebuild does not replace the visible actions. */
    public function sync(): void
    {
        $next = $this->runtime->dialog;
        if ($this->session?->matches($next)) {
            return;
        }
        if ($this->session !== null) {
            $this->session->withdraw($next);
            $this->dismiss();
        }
        if (!$next?->shown) {
            return;
        }
        $f = Dialogs::formFfi();
        $s = new DialogSession($next);
        if (!$f->IsWindowEnabled($this->owner)) {
            $s->withdraw();
            $this->runtime->invalidate();
            Logger::warn('Dialog owner is already disabled', 'dialogs');
            return;
        }
        if (self::$proc === null) {
            self::$proc = $f->new('DlgProc', false);
            self::$proc->fn = static function (CData $hwnd, int $msg, int $wp): int {
                if ($msg === 0x0110) { // WM_INITDIALOG: let the manager focus the first tab stop
                    return 1;
                }
                $p = self::$open[Mem::addr($hwnd)] ?? null;
                return $p?->message($msg, $wp) ?? 0;
            };
        }
        $body = implode("\r\n\r\n", array_filter([
            Localized::say($next->title, $next->locale), Localized::say($next->message, $next->locale),
        ], 'strlen'));
        $template = self::template($s, $body);
        $dlg = $f->CreateDialogIndirectParamW(Win32::instance(), $template, $this->owner, self::$proc->fn, 0);
        if ($dlg === null) {
            $error = Win32::kernel32()->GetLastError();
            $s->withdraw();
            $this->runtime->invalidate();
            Logger::error("CreateDialogIndirectParamW failed: $error", 'dialogs');
            return;
        }
        $u = Win32::user32();
        if (!$this->layout($dlg, $s, $body)) {
            $u->DestroyWindow($dlg);
            $s->withdraw();
            $this->runtime->invalidate();
            Logger::warn('Dialog content does not fit the display work area', 'dialogs');
            return;
        }
        $this->session = $s;
        $this->dialog = $dlg;
        $this->answered = false;
        self::$open[Mem::addr($dlg)] = $this;
        $focus = $u->GetFocus();
        $this->focus = $focus !== null && $u->IsChild($this->owner, $focus) ? $focus : $this->owner;
        $active = Mem::addr($f->GetActiveWindow()) === Mem::addr($this->owner);
        $f->EnableWindow($this->owner, 0);
        if ($this->session === $s) {
            $u->ShowWindow($dlg, $active ? 5 : 4); // SW_SHOW or SW_SHOWNOACTIVATE for a background owner
        }
    }

    private static function id(DialogSession $s, int $i): int
    {
        return $i === $s->cancel ? self::IDCANCEL : self::FIRST + $i;
    }

    private static function template(DialogSession $s, string $body): CData
    {
        // BS_DEFPUSHBUTTON alone does not move focus. Rotate the tab cycle, not the visual order.
        $first = $s->default;
        if ($first < 0) {
            $first = $s->destructive || ($s->request->kind === 'confirm' && count($s->labels) > 2) ? $s->cancel : 0;
        }
        $items = [[0x50000080, 0, 0, 0, 0, 0, self::TEXT, 0x82, $body]]; // STATIC, SS_NOPREFIX
        $count = count($s->labels);
        for ($j = 0; $j < $count; $j++) {
            $i = ($first + $j) % $count;
            // BUTTON, WS_TABSTOP | BS_MULTILINE. Ampersands in a label aren't mnemonics.
            $items[] = [0x50012000 | (int) ($j === 0), 0, 0, 0, 0, 0, self::id($s, $i), 0x80,
                str_replace('&', '&&', $s->labels[$i])];
        }
        // An initially hidden, read-only multiline EDIT with WS_VSCROLL. Last in the tab cycle.
        $items[] = [0x40210804, 0, 0, 0, 0, 0, self::OVERFLOW, 0x81, ''];
        return Dialogs::template(App::name(), 262, 0, $items);
    }

    /** Measure the system dialog font before showing. Margins, spacing and button minima in dialog units. */
    private function layout(CData $dlg, DialogSession $s, string $body): bool
    {
        $u = Win32::user32();
        $f = Dialogs::formFfi();
        $r = $u->new('RECT');
        [$r->left, $r->top, $r->right, $r->bottom] = [7, 7, 50, 14];
        $u->MapDialogRect($dlg, FFI::addr($r));
        [$mx, $my, $minW, $minH] = [$r->left, $r->top, $r->right, $r->bottom];
        $gap = intdiv($mx, 2);
        $u->GetClientRect($dlg, FFI::addr($r));
        $width = $r->right - 2 * $mx;
        $g = Win32::gdi32();
        $dc = $u->GetDC($dlg);
        $font = $u->SendMessageW($dlg, 0x0031, 0, 0); // WM_GETFONT
        $old = $g->SelectObject($dc, $g->cast('void *', $font));
        try {
            $measure = static function (string $text, int $limit) use ($u, $dc): array {
                $rect = $u->new('RECT');
                $rect->right = $limit;
                // DT_CALCRECT | DT_NOPREFIX | DT_WORDBREAK
                $u->DrawTextW($dc, Win32::wide($text), -1, FFI::addr($rect), 0x400 | 0x800 | 0x10);
                return [$rect->right, $rect->bottom];
            };
            [$bodyWidth, $height] = $measure($body, $width);
            foreach ($s->labels as $label) {
                [$w, $h] = $measure($label, $width - 2 * $mx);
                if ($w > $width - 2 * $mx) {
                    return false;
                }
                $minW = max($minW, $w + 2 * $mx);
                $minH = max($minH, $h + $my);
            }
        } finally {
            $g->SelectObject($dc, $old);
            $u->ReleaseDC($dlg, $dc);
        }
        $flags = 0x04 | 0x10; // SWP_NOZORDER | SWP_NOACTIVATE
        $row = count($s->labels) * ($minW + $gap) - $gap;
        $stack = $row > $width;
        $buttons = $stack ? count($s->labels) * ($minH + $gap) - $gap : $minH;
        $u->GetWindowRect($dlg, FFI::addr($r));
        $w = $r->right - $r->left;
        $fixed = $r->bottom - $r->top + 3 * $my + $buttons; // initial template has zero client height
        $info = $u->new('MONITORINFOEXW');
        $info->cbSize = FFI::sizeof($info);
        if (!$u->GetMonitorInfoW($u->MonitorFromWindow($this->owner, 2), FFI::addr($info))) {
            return false;
        }
        $area = $info->rcWork;
        $available = $area->bottom - $area->top - $fixed;
        if ($available < $minH || $w > $area->right - $area->left) {
            return false; // never put actions beyond the work area
        }
        $text = $f->GetDlgItem($dlg, self::TEXT);
        if ($height > $available || $bodyWidth > $width) {
            $u->ShowWindow($text, 0);
            $text = $f->GetDlgItem($dlg, self::OVERFLOW);
            $f->SetDlgItemTextW($dlg, self::OVERFLOW, Win32::wide($body));
            $height = min($available, max($minH, $height));
            $u->ShowWindow($text, 4); // SW_SHOWNOACTIVATE
        }
        $u->SetWindowPos($text, 0, $mx, $my, $width, $height, $flags);
        $x = $mx + ($stack ? 0 : $width - $row);
        $y = $my + $height + $my;
        foreach ($s->labels as $i => $_) {
            $button = $f->GetDlgItem($dlg, self::id($s, $i));
            $u->SetWindowPos($button, 0, $x, $y, $stack ? $width : $minW, $minH, $flags);
            if ($stack) {
                $y += $minH + $gap;
            } else {
                $x += $minW + $gap;
            }
        }
        $h = $fixed + $height;
        $u->GetWindowRect($this->owner, FFI::addr($r));
        $x = intdiv($r->left + $r->right - $w, 2);
        $y = intdiv($r->top + $r->bottom - $h, 2);
        $x = max($area->left, min($x, $area->right - $w));
        $y = max($area->top, min($y, $area->bottom - $h));
        $u->SetWindowPos($dlg, 0, $x, $y, $w, $h, $flags);
        return true;
    }

    private function message(int $msg, int $wp): int
    {
        if ($msg === Win32::WM_DESTROY) { // Windows can destroy owned windows before the owner's WM_DESTROY.
            unset(self::$open[Mem::addr($this->dialog)]);
            $this->dialog = null;
            $this->session?->withdraw();
            $this->session = null;
            return 0;
        }
        if ($msg !== Win32::WM_CLOSE && ($msg !== Win32::WM_COMMAND || ($wp >> 16) !== 0)) {
            return 0;
        }
        $s = $this->session;
        $id = $wp & 0xFFFF;
        if ($msg === Win32::WM_CLOSE || $id === self::IDCANCEL) {
            $index = $s->cancel; // no cancel action: close without choosing a button
        } elseif ($id >= self::FIRST && isset($s->labels[$id - self::FIRST])) {
            $index = $id - self::FIRST;
        } else {
            return 0;
        }
        if (!$this->answered) {
            $this->answered = true;
            App::later(function () use ($s, $index): void {
                if ($this->session !== $s) {
                    return;
                }
                $this->dismiss();
                if ($s->matches($this->runtime->dialog)) {
                    $s->answer($index);
                } else {
                    $s->withdraw($this->runtime->dialog);
                }
                $this->runtime->invalidate();
            });
        }
        return 1;
    }

    /** Owner hidden or destroyed, including before the first presentation. */
    public function close(): void
    {
        if ($this->runtime->dialog !== null) {
            $this->runtime->dialog->shown = false;
            $this->runtime->dialog = null;
        }
        $this->session?->withdraw();
        $this->dismiss();
    }

    private function dismiss(): void
    {
        $dlg = $this->dialog;
        if ($dlg === null) {
            return;
        }
        $u = Win32::user32();
        $f = Dialogs::formFfi();
        $active = Mem::addr($f->GetActiveWindow()) === Mem::addr($dlg);
        unset(self::$open[Mem::addr($dlg)]);
        $this->session = null;
        $this->dialog = null;
        $f->EnableWindow($this->owner, 1); // before DestroyWindow, or Windows may activate a different app
        $u->DestroyWindow($dlg);
        if ($active && $f->IsWindowEnabled($this->owner)) {
            $f->SetActiveWindow($this->owner);
            $u->SetFocus($u->IsChild($this->owner, $this->focus) ? $this->focus : $this->owner);
        }
        $this->focus = null;
    }
}
