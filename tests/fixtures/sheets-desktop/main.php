<?php

// Run with bin/myphp run -d linux tests/fixtures/sheets-desktop [existing capture directory].
declare(strict_types=1);

use MyPHP\{App, Logger, Window, WindowOptions};
use MyPHP\Native\Mem;
use MyPHP\Platform\Linux\Gtk;
use MyPHP\Platform\Windows\Win32;
use MyPHP\UI\Content;

class_exists(App::class) || require __DIR__ . '/../../../src/autoload.php';

function ensure(bool $ok, string $step): void
{
    if (!$ok) {
        throw new RuntimeException($step);
    }
    Logger::info($step, 'sheets');
}

function until(Closure $ready, string $step): void
{
    $end = microtime(true) + 4;
    while (!$ready() && microtime(true) < $end) {
        App::sleep(0.025);
    }
    ensure($ready(), $step);
}

function document(object $s, int $x): Window
{
    return new Window(new WindowOptions(title: 'Sheet audit', width: 520, height: 380, x: $x, y: 60,
        content: Content::view(static function () use ($s) {
            $v = TextField('Document', text: $s->title)->defaultFocus()->frame(width: 220);
            if (!$s->mounted) {
                return $v;
            }
            $width = $s->width;
            $save = static function () use ($s): void {
                ++$s->saves;
                $s->open = false;
            };
            return $v->sheet(isPresented: $s->open, content: static fn() => VStack(spacing: 12)(
                Text('Edit note'),
                TextField('Draft', text: $s->draft)->onSubmit($save)->defaultFocus()->frame(width: 200),
                Button('Save', action: $save),
            )->padding(20)->frame(width: $width, height: 180)->interactiveDismissDisabled($s->locked)
                ->alert('Check title', isPresented: $s->alert));
        })));
}

function childOf(Window $owner): ?Window
{
    return array_find(Window::all(), static fn(Window $w) => $w->parent() === $owner && $w->isModal());
}

function openSheet(Window $owner, object $s): Window
{
    $s->open = true;
    $owner->invalidate();
    until(static fn() => childOf($owner)?->isVisible(), 'Visible modal child');
    $sheet = childOf($owner);
    until(static fn() => $sheet->contentSize() === [$s->width, 180] && $sheet->runtime->focus !== null, 'Fitted, focused');
    return $sheet;
}

function blocker(Window $window): int
{
    $h = $window->nativeHandle();
    if (PHP_OS_FAMILY === 'Windows') {
        static $u;
        $u ??= FFI::cdef('void *GetWindow(void*, int); int IsWindowEnabled(void*);', 'user32.dll');
        return $u->IsWindowEnabled($h) ? 0 : Mem::addr($u->GetWindow($h, 6)); // GW_ENABLEDPOPUP
    }
    $f = Gtk::ffi();
    return Mem::addr($f->gtk_window_group_get_current_grab($f->gtk_window_get_group($h)));
}

function requestClose(Window $sheet): void
{
    if (PHP_OS_FAMILY === 'Windows') {
        Win32::user32()->SendMessageW($sheet->nativeHandle(), Win32::WM_CLOSE, 0, 0);
    } else {
        FFI::cdef('void gtk_window_close(void*);', 'libgtk-3.so.0')->gtk_window_close($sheet->nativeHandle());
    }
}

$dir = $argv[1] ?? null;
$passed = false;
Logger::setLevel(Logger::INFO);
Logger::console(true);
App::setName('Sheet audit');
App::onWindowAllClosed(static function (): void {});
App::whenReady(static function () use ($dir, &$passed): void {
    App::after(0, static function () use ($dir, &$passed): void {
        try {
            $s = (object) ['open' => false, 'mounted' => true, 'width' => 320, 'title' => 'Document',
                'draft' => '', 'locked' => false, 'alert' => false, 'saves' => 0];
            $t = clone $s;
            $other = document($t, 620);
            $owner = document($s, 40);
            until(fn() => $owner->runtime->focus !== null && $other->runtime->focus !== null, 'Owner fields focused');
            $focus = $owner->runtime->focus;
            $sheet = openSheet($owner, $s);
            $id = Mem::addr($sheet->nativeHandle());
            ensure(blocker($owner) === $id && !blocker($other), 'Only the presenting document is blocked');
            if (PHP_OS_FAMILY === 'Linux') {
                $probe = FFI::cdef('void *gtk_window_get_transient_for(void*); int gtk_window_get_modal(void*);',
                    'libgtk-3.so.0');
                ensure($probe->gtk_window_get_modal($sheet->nativeHandle())
                    && Mem::addr($probe->gtk_window_get_transient_for($sheet->nativeHandle())) === Mem::addr($owner->nativeHandle()),
                    'Modal transient belongs to the presenting GtkWindow');
            }
            ensure($sheet->input !== $owner->input && $sheet->runtime !== $owner->runtime, 'Independent input and runtime');
            $sheet->native()->automatedText('Draft');
            $sheet->invalidate();
            until(fn() => $s->draft === 'Draft' && $s->title === 'Document', 'Typed in sheet only');
            $releases = [WeakReference::create($sheet)];
            foreach ([320, 420, 280] as $width) {
                $s->width = $width;
                $owner->invalidate();
                until(fn() => $sheet->contentSize() === [$width, 180], "Client size $width x 180");
                ensure(childOf($owner) === $sheet && blocker($owner) === $id, 'Stable child after owner rebuild');
                if ($dir !== null) {
                    App::sleep(0.12);
                    file_put_contents("$dir/sheet-$width.png", $sheet->capturePage());
                }
            }
            $s->alert = true;
            $sheet->invalidate();
            until(fn() => blocker($sheet) !== 0 && blocker($sheet) !== $id, 'Native alert over sheet');
            $s->alert = false;
            $sheet->invalidate();
            until(fn() => blocker($owner) === $id && (PHP_OS_FAMILY !== 'Windows' || !blocker($sheet)),
                'Alert withdrawal restores sheet');
            $second = openSheet($other, $t);
            $releases[] = WeakReference::create($second);
            ensure(blocker($other) === Mem::addr($second->nativeHandle()) && blocker($owner) === $id, 'Independent modals');
            requestClose($second);
            until(fn() => $second->isDestroyed() && !$t->open && !blocker($other), 'Native close releases only its owner');
            unset($second);
            $s->locked = true;
            $sheet->invalidate();
            until(fn() => !$sheet->isClosable(), 'Close control disabled');
            requestClose($sheet);
            $sheet->native()->automatedKey(true, 53, "\e", "\e", 0);
            $sheet->invalidate();
            App::sleep(0.15);
            ensure($s->open && !$sheet->isDestroyed() && blocker($owner) === $id, 'Locked native close and Escape');
            $s->locked = false;
            $sheet->invalidate();
            until(fn() => $sheet->isClosable(), 'Close control restored');
            $sheet->native()->automatedKey(true, 53, "\e", "\e", 0);
            $sheet->invalidate();
            until(fn() => $sheet->isDestroyed() && !$s->open && !blocker($owner), 'Escape releases owner');
            ensure($focus === $owner->runtime->focus && !$s->saves, 'Document focus retained; no implicit action');
            foreach (['submit', 'withdraw', 'unmount', 'hide', 'destroy'] as $action) {
                $sheet = openSheet($owner, $s);
                $releases[] = WeakReference::create($sheet);
                match ($action) {
                    'submit' => $sheet->native()->automatedKey(true, 36, "\r", "\r", 0),
                    'withdraw' => $s->open = false,
                    'unmount' => $s->mounted = false,
                    'hide' => $owner->hide(),
                    'destroy' => $owner->destroy(),
                };
                $owner->invalidate();
                $sheet->invalidate();
                until(fn() => $sheet->isDestroyed() && !$s->open && $s->saves === 1, "$action, exactly one save");
                $s->mounted = true;
                if ($action === 'hide') {
                    $owner->show();
                }
            }
            unset($sheet);
            $other->destroy();
            App::sleep(0.1);
            gc_collect_cycles();
            ensure(array_all($releases, static fn(WeakReference $ref) => $ref->get() === null),
                'All seven sheets released after collection');
            ensure(Window::all() === [], 'No windows left');
            $passed = true;
            Logger::info('PASS', 'sheets');
        } catch (Throwable $e) {
            Logger::error((string) $e, 'sheets');
        }
        foreach (Window::all() as $win) {
            $win->destroy();
        }
        App::quit();
    });
});
App::run();
exit($passed ? 0 : 1);
