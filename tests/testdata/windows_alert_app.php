<?php

// Real Win32 owners and controls without a swap chain. Pass --surface on a logged-in desktop for D3D too.
declare(strict_types=1);

use MyPHP\{App, Logger, Window, WindowOptions};
use MyPHP\Native\Mem;
use MyPHP\Platform\Windows\{AlertPresenter, Win32};
use MyPHP\Tests\Headless;
use MyPHP\UI\Content;

const MYPHP_TEST_SUITE = true;
require __DIR__ . '/../Headless.php';

Logger::setLevel(Logger::INFO);
Logger::console(true);

function verifyAlert(bool $ok, string $step): void
{
    if (!$ok) {
        throw new RuntimeException($step);
    }
    Logger::info($step, 'dialogs');
}

function eventually(Closure $ready, string $step): void
{
    $end = microtime(true) + 3;
    while (!$ready() && microtime(true) < $end) {
        App::sleep(0.02);
    }
    verifyAlert($ready(), $step);
}

function alertOwner(bool $surface): object
{
    $s = (object) ['open' => false, 'danger' => true, 'mounted' => true, 'log' => [], 'mode' => ''];
    $view = static function () use ($s) {
        $v = Button('Choose');
        if (!$s->mounted) {
            return $v;
        }
        if ($s->mode === 'overflow') {
            return $v->alert('Details', $s->open, message: str_repeat('Long message. ', 1000));
        }
        if ($s->mode === 'info') {
            return $v->alert('Saved', $s->open);
        }
        if ($s->mode === 'choices') {
            return $v->confirmationDialog('Choose', $s->open, [
                Button('Remove', role: ButtonRole::destructive)->keyboardShortcut(KeyEquivalent::return, []),
                Button('Save & archive the selected entries', action: fn() => $s->log[] = ['archive', $s->open])
                    ->keyboardShortcut(KeyEquivalent::return, []),
            ]);
        }
        $actions = [
            Button('Keep', role: ButtonRole::cancel, action: fn() => $s->log[] = ['keep', $s->open]),
            $s->danger
                ? Button('Remove', role: ButtonRole::destructive, action: fn() => $s->log[] = ['remove', $s->open])
                : Button('Save', action: fn() => $s->log[] = ['save', $s->open]),
        ];
        return $s->danger ? $v->confirmationDialog('Remove this entry?', $s->open, $actions, 'This change will sync.')
            : $v->alert('Save changes?', $s->open, $actions);
    };
    if ($surface) {
        $w = new Window(new WindowOptions(title: 'Dialog test', content: Content::view($view)));
        $s->owner = $w->nativeHandle();
        $s->frame = $w->invalidate(...);
        $s->close = $w->destroy(...);
    } else {
        $h = new Headless($view);
        $h->rt->nativeDialogs = true;
        $owner = $s->owner = Win32::createWindow('AlertOwner', 'Test', 0x00CF0000, 0, static fn() => null, 0, 0, 640, 480);
        Win32::user32()->SetWindowPos($owner, 0, 0, 0, 640, 480, 0x40); // SWP_SHOWWINDOW, even with STARTF_USESHOWWINDOW
        $p = new AlertPresenter($owner, $h->rt);
        $s->frame = static function () use ($h, $p): void {
            $h->frame();
            $p->sync();
        };
        $s->close = static function () use ($owner, $p): void {
            Win32::user32()->DestroyWindow($owner);
            $p->close();
        };
    }
    return $s;
}

$surface = in_array('--surface', $argv, true);
$passed = false;
App::setName('Window dialogs');
App::onWindowAllClosed(static function (): void {});
App::whenReady(static function () use ($surface, &$passed): void {
    App::after(0, static function () use ($surface, &$passed): void {
        try {
            $u = Win32::user32();
            $f = FFI::cdef(<<<'C'
            void *GetWindow(void *hwnd, uint32_t cmd);
            int32_t IsWindowEnabled(void *hwnd);
            int32_t IsWindow(void *hwnd);
            int32_t GetDlgCtrlID(void *hwnd);
            void *GetDlgItem(void *hwnd, int32_t id);
            C, 'user32.dll');
            Win32::registerClass('AlertOwner');
            $show = static function (object $s) use ($f, $u): FFI\CData {
                $s->open = true;
                ($s->frame)();
                eventually(fn() => !$f->IsWindowEnabled($s->owner), 'owner disabled');
                $d = $f->GetWindow($s->owner, 6); // GW_ENABLEDPOPUP
                verifyAlert($d !== null && Mem::addr($f->GetWindow($d, 4)) === Mem::addr($s->owner)
                    && ($u->GetWindowLongPtrW($d, -16) & 0x10000000) !== 0, 'popup belongs to its window');
                return $d;
            };
            $key = static fn(int $vk) => $u->PostMessageW($u->GetFocus(), Win32::WM_KEYDOWN, $vk, 1);
            $a = alertOwner($surface);
            $d = $show($a);
            verifyAlert($f->GetDlgCtrlID($u->GetFocus()) === 2 && ($u->SendMessageW($d, 0x400, 0, 0) & 65535) === 2,
                'Keep is both focused and default');
            ($a->frame)();
            App::sleep(0.1);
            verifyAlert(Mem::addr($d) === Mem::addr($f->GetWindow($a->owner, 6)), 'timer runs; same popup after rebuild');
            $key(13);
            eventually(fn() => !$a->open && $f->IsWindowEnabled($a->owner), 'Return restores owner');
            verifyAlert($a->log === [['keep', false]] && Mem::addr($u->GetFocus()) === Mem::addr($a->owner),
                'safe Return, cleared binding and restored focus');
            $a->danger = false;
            $show($a);
            $key(13);
            eventually(fn() => isset($a->log[1]), 'alert returned');
            verifyAlert($a->log[1] === ['save', false], 'ordinary alert Return');
            $show($a);
            $key(27);
            eventually(fn() => !$a->open, 'Escape answered');
            verifyAlert($a->log[2] === ['keep', false], 'Escape calls Cancel');
            $a->mode = 'info';
            $d = $show($a);
            verifyAlert($f->GetDlgCtrlID($u->GetFocus()) === 100, 'automatic OK has focus');
            $key(13);
            eventually(fn() => !$a->open && count($a->log) === 3, 'OK closes an informational alert');
            $a->mode = 'overflow';
            $d = $show($a);
            $details = $f->GetDlgItem($d, 11);
            verifyAlert(($u->GetWindowLongPtrW($details, -16) & 0x10200800) === 0x10200800
                && $u->SendMessageW($details, 0x000E, 0, 0) > 14000, 'long text is complete, read-only and scrollable');
            $u->SendMessageW($details, 0x00B6, 0, 3); // EM_LINESCROLL
            verifyAlert($u->SendMessageW($details, 0x00CE, 0, 0) > 0, 'message scrolls without moving actions');
            $key(27);
            eventually(fn() => !$a->open && count($a->log) === 3, 'Escape without Cancel chooses no action');
            $a->mode = 'choices';
            $d = $show($a);
            $r = $u->new('RECT');
            $u->GetWindowRect($f->GetDlgItem($d, 100), FFI::addr($r));
            $bottom = $r->bottom;
            $u->GetWindowRect($f->GetDlgItem($d, 101), FFI::addr($r));
            verifyAlert($r->top >= $bottom && $f->GetDlgCtrlID($u->GetFocus()) === 101 && $f->GetDlgItem($d, 2) !== null,
                'long choices stack; explicit safe shortcut wins; automatic cancel supplied');
            $key(13);
            eventually(fn() => !$a->open, 'safe shortcut answered');
            verifyAlert(array_pop($a->log) === ['archive', false], 'shortcut keeps its original response index');
            $a->mode = '';
            $a->danger = true;
            $d = $show($a);
            $u->PostMessageW($d, 0x0112, 0xF060, 0); // WM_SYSCOMMAND, SC_CLOSE
            eventually(fn() => !$a->open, 'system close command answered');
            verifyAlert(array_pop($a->log) === ['keep', false], 'system close invokes Cancel');
            $d = $show($a);
            $key(9);
            eventually(fn() => $f->GetDlgCtrlID($u->GetFocus()) === 100, 'Tab reaches Remove');
            $u->SendMessageW($f->GetDlgItem($d, 100), 0x00F5, 0, 0); // BM_CLICK
            $u->SendMessageW($d, Win32::WM_CLOSE, 0, 0);
            eventually(fn() => !$a->open, 'explicit selection');
            verifyAlert(count($a->log) === 4 && $a->log[3] === ['remove', false], 'only the first response runs');
            $d = $show($a);
            $a->open = false;
            ($a->frame)();
            eventually(fn() => !$f->IsWindow($d), 'binding reset dismisses');
            $d = $show($a);
            $a->mounted = false;
            ($a->frame)();
            eventually(fn() => !$a->open && !$f->IsWindow($d), 'unmount dismisses');
            $a->mounted = true;
            $d = $show($a);
            $b = alertOwner($surface);
            $second = $show($b);
            $u->PostMessageW($d, Win32::WM_CLOSE, 0, 0);
            eventually(fn() => !$a->open, 'WM_CLOSE answered');
            verifyAlert(count($a->log) === 5 && $a->log[4] === ['keep', false] && $b->open && $u->IsChild($second, $u->GetFocus()),
                'withdrawals silent; close cancels without stealing focus from the other dialog');
            $u->SendMessageW($second, Win32::WM_CLOSE, 0, 0);
            ($b->close)();
            App::sleep(0.05);
            verifyAlert(!$b->open && !$b->log && !$f->IsWindow($second), 'owner destruction is silent');
            ($a->close)();
            $passed = true;
            Logger::info('PASS', 'dialogs');
        } catch (Throwable $e) {
            Logger::error($e->getMessage() . ' at line ' . $e->getLine(), 'dialogs');
        } finally {
            App::quit();
        }
    });
});
App::run();
exit($passed ? 0 : 1);
