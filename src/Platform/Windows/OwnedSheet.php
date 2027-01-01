<?php

declare(strict_types=1);

namespace MyPHP\Platform\Windows;

use FFI;
use FFI\CData;
use MyPHP\Native\Mem;

/** An owned top-level HWND is not modal by itself. Never run a second message loop. @internal */
final class OwnedSheet
{
    private ?CData $focus = null;

    public function __construct(private readonly CData $owner, private readonly CData $sheet) {}

    /** Work entirely in screen pixels, using the owner's monitor and DPI even before the first move. */
    public function fit(int $width, int $height): void
    {
        $u = Win32::user32();
        $info = $u->new('MONITORINFOEXW');
        $info->cbSize = FFI::sizeof($info);
        $u->GetMonitorInfoW($u->MonitorFromWindow($this->owner, 2), FFI::addr($info));
        $wa = $info->rcWork;
        $dpi = $u->GetDpiForWindow($this->owner);
        $r = $u->new('RECT');
        $r->right = (int) round($width * $dpi / 96);
        $r->bottom = (int) round($height * $dpi / 96);
        $u->AdjustWindowRectExForDpi(FFI::addr($r), $u->GetWindowLongPtrW($this->sheet, -16) & 0xffffffff,
            0, $u->GetWindowLongPtrW($this->sheet, -20) & 0xffffffff, $dpi);
        $w = min($r->right - $r->left, $wa->right - $wa->left);
        $h = min($r->bottom - $r->top, $wa->bottom - $wa->top);
        $u->GetWindowRect($this->owner, FFI::addr($r));
        $x = max($wa->left, min($wa->right - $w, intdiv($r->left + $r->right - $w, 2)));
        $y = max($wa->top, min($wa->bottom - $h, intdiv($r->top + $r->bottom - $h, 2)));
        $u->SetWindowPos($this->sheet, 0, $x, $y, $w, $h, 0x14); // SWP_NOZORDER | SWP_NOACTIVATE
    }

    public function present(): bool
    {
        $f = Dialogs::formFfi();
        if (!$f->IsWindowEnabled($this->owner)) {
            return false;
        }
        $u = Win32::user32();
        $focus = $u->GetFocus();
        $this->focus = $focus !== null && $u->IsChild($this->owner, $focus) ? $focus : $this->owner;
        $active = Mem::addr($f->GetActiveWindow()) === Mem::addr($this->owner);
        $f->EnableWindow($this->owner, 0);
        if ($this->focus !== null) { // WM_ENABLE can synchronously close the owner.
            $u->ShowWindow($this->sheet, $active ? 5 : 4); // SW_SHOW or SW_SHOWNOACTIVATE
        }
        return true;
    }

    /** Enable before DestroyWindow. Never activate a background document on withdrawal. */
    public function end(): void
    {
        if (($focus = $this->focus) === null) {
            return;
        }
        $this->focus = null;
        $u = Win32::user32();
        $f = Dialogs::formFfi();
        $active = Mem::addr($f->GetActiveWindow()) === Mem::addr($this->sheet);
        $f->EnableWindow($this->owner, 1);
        // Restore thread-local focus when the document itself is shown, even on an inactive desktop.
        if ($active && ($u->GetWindowLongPtrW($this->owner, -16) & 0x10000000) && $f->IsWindowEnabled($this->owner)) {
            $f->SetActiveWindow($this->owner);
            $u->SetFocus($u->IsChild($this->owner, $focus) ? $focus : $this->owner);
        }
    }
}
