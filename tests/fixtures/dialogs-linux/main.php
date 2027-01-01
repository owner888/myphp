<?php

// Run with bin/myphp run -d linux tests/fixtures/dialogs-linux [existing capture directory].
declare(strict_types=1);

use MyPHP\{App, Logger, Window, WindowOptions};
use MyPHP\Native\Mem;
use MyPHP\Platform\Linux\Gtk;
use MyPHP\UI\Content;

class_exists(App::class) || require __DIR__ . '/../../../src/autoload.php';

// ATK_ROLE_PUSH_BUTTON and its newer name ATK_ROLE_BUTTON have the same ABI value.
const ATK_ROLE_BUTTON = 42;

function verifyDialog(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
    Logger::info($message, 'dialogs');
}

function awaitDialog(Closure $ready, string $message): void
{
    $end = microtime(true) + 4;
    while (!$ready() && microtime(true) < $end) {
        App::sleep(0.025);
    }
    verifyDialog($ready(), $message);
}

function dialogWindow(object $s, int $x): Window
{
    return new Window(new WindowOptions(title: 'Dialog audit', width: 420, height: 320, x: $x, y: 80,
        content: Content::view(static function () use ($s) {
            $view = TextField('Name', text: $s->text)->defaultFocus()->frame(width: 240);
            if (!$s->mounted) {
                return $view;
            }
            $keep = Button('Keep', role: ButtonRole::cancel, action: fn() => $s->events[] = ['keep', $s->open]);
            $archive = Button('Archive', action: fn() => $s->events[] = ['archive', $s->open]);
            $remove = Button('Remove', role: ButtonRole::destructive, action: fn() => $s->events[] = ['remove', $s->open]);
            return match ($s->mode) {
                'alert' => $view->alert('Archive entry?', $s->open, [$archive, $keep], 'This change will sync.'),
                'info' => $view->alert('Saved', $s->open),
                'choices' => $view->confirmationDialog('Choose', $s->open, [
                    $remove, Button('Save_as')->keyboardShortcut(KeyEquivalent::return, []),
                ]),
                default => $view->confirmationDialog('Remove entry?', $s->open, [$remove, $keep], 'This change will sync.'),
            };
        })));
}

function grab(Window $w): ?FFI\CData
{
    $f = Gtk::ffi();
    return $f->gtk_window_group_get_current_grab($f->gtk_window_get_group($w->nativeHandle()));
}

function presentDialog(Window $w, object $s, string $mode): FFI\CData
{
    $s->mode = $mode;
    $s->open = true;
    $w->invalidate();
    awaitDialog(fn() => grab($w) !== null, "$mode presented");
    return grab($w);
}

function captureDialog(FFI $api, FFI\CData $dlg, ?string $path): void
{
    if ($path === null) {
        return;
    }
    App::sleep(0.15);
    $w = Gtk::ffi()->gtk_widget_get_window($dlg);
    $pix = $api->gdk_pixbuf_get_from_window($w, 0, 0, $api->gdk_window_get_width($w), $api->gdk_window_get_height($w));
    verifyDialog($pix !== null && $api->gdk_pixbuf_save($pix, $path, 'png', null, null) !== 0, 'GTK dialog captured');
    Gtk::ffi()->g_object_unref($pix);
}

$dir = $argv[1] ?? null;
$passed = false;
Logger::setLevel(Logger::INFO);
Logger::console(true);
App::setName('Dialog audit');
App::onWindowAllClosed(static function (): void {});
App::whenReady(static function () use ($dir, &$passed): void {
    App::after(0, static function () use ($dir, &$passed): void {
        try {
            $f = Gtk::ffi();
            $api = FFI::cdef(<<<'C'
            void *gtk_window_get_transient_for(void*); int gtk_window_get_modal(void*);
            void *gtk_window_get_focus(void*); void *gtk_window_get_default_widget(void*);
            int gtk_window_activate_default(void*); void gtk_button_clicked(void*);
            int gtk_style_context_has_class(void*, const char*);
            void *gtk_widget_get_accessible(void*); const char *atk_object_get_name(void*);
            int atk_object_get_role(void*);
            int gdk_window_get_width(void*); int gdk_window_get_height(void*);
            void *gdk_pixbuf_get_from_window(void*, int, int, int, int);
            int gdk_pixbuf_save(void*, const char*, const char*, void*, ...);
            C, 'libgtk-3.so.0');
            $button = static fn($d, int $i) => $f->gtk_dialog_get_widget_for_response($d, $i);
            $label = static fn($b) => $api->atk_object_get_name($api->gtk_widget_get_accessible($b));
            $a = (object) ['text' => 'Draft', 'mode' => 'confirm', 'open' => false, 'mounted' => true, 'events' => []];
            $b = clone $a;
            $w = dialogWindow($a, 60);
            $second = dialogWindow($b, 560);
            awaitDialog(fn() => $w->runtime->focus !== null && $second->runtime->focus !== null, 'Both GL windows ready');
            $owner = $w->nativeHandle();
            $focus = $w->runtime->focus;
            $f->gtk_grab_add($second->nativeHandle());
            $a->open = true;
            $w->invalidate();
            awaitDialog(fn() => !$a->open, 'Already blocked owner withdraws');
            verifyDialog(Mem::addr(grab($w)) === Mem::addr($second->nativeHandle()) && !$a->events,
                'Existing grab untouched');
            $f->gtk_grab_remove($second->nativeHandle());
            $d = presentDialog($w, $a, 'confirm');
            verifyDialog(Mem::addr($api->gtk_window_get_transient_for($d)) === Mem::addr($owner)
                && $api->gtk_window_get_modal($d) && grab($second) === null, 'Modal only to the presenting window');
            verifyDialog($api->gtk_window_get_default_widget($d) === null && $label($api->gtk_window_get_focus($d)) === 'Keep'
                && $api->gtk_style_context_has_class($f->gtk_widget_get_style_context($button($d, 0)), 'destructive-action'),
                'No destructive default; native Keep focus and destructive class');
            $accessible = $api->gtk_widget_get_accessible($button($d, 0));
            verifyDialog($api->atk_object_get_role($accessible) === ATK_ROLE_BUTTON
                && $api->atk_object_get_name($accessible) === 'Remove', 'ATK push button role and action label');
            $w->invalidate();
            App::sleep(0.1);
            verifyDialog(Mem::addr(grab($w)) === Mem::addr($d), 'Timer runs and rebuild keeps the dialog');
            captureDialog($api, $d, $dir === null ? null : "$dir/remove.png");
            $f->gtk_window_close($d);
            awaitDialog(fn() => !$a->open && grab($w) === null, 'Window close dismisses');
            verifyDialog($a->events === [['keep', false]] && !$f->gtk_window_has_group($owner)
                && $focus === $w->runtime->focus && Mem::addr($api->gtk_window_get_focus($owner)) === Mem::addr($w->contentView()),
                'One cancel, cleared binding, original group and field focus');
            $group = $f->gtk_window_group_new();
            $f->gtk_window_group_add_window($group, $owner);
            $d = presentDialog($w, $a, 'alert');
            captureDialog($api, $d, $dir === null ? null : "$dir/archive.png");
            verifyDialog($label($api->gtk_window_get_default_widget($d)) === 'Archive', 'Ordinary alert default');
            $api->gtk_window_activate_default($d);
            awaitDialog(fn() => !$a->open && ($a->events[1] ?? null) === ['archive', false], 'Default action once');
            verifyDialog(Mem::addr($f->gtk_window_get_group($owner)) === Mem::addr($group), 'Existing GTK group preserved');
            $f->gtk_window_group_remove_window($group, $owner);
            $f->g_object_unref($group);
            $d = presentDialog($w, $a, 'choices');
            verifyDialog($label($api->gtk_window_get_default_widget($d)) === 'Save_as' && $button($d, -6) !== null,
                'Explicit safe default, literal underscore and automatic Cancel');
            captureDialog($api, $d, $dir === null ? null : "$dir/choices.png");
            $api->gtk_button_clicked($button($d, 0));
            $api->gtk_button_clicked($button($d, -6));
            awaitDialog(fn() => !$a->open && ($a->events[2] ?? null) === ['remove', false], 'First response wins');
            $d = presentDialog($w, $a, 'info');
            verifyDialog($button($d, -6) === null && $button($d, 0) !== null, 'Empty alert supplies OK');
            $api->gtk_window_activate_default($d);
            awaitDialog(fn() => !$a->open, 'Informational alert dismissed');
            presentDialog($w, $a, 'confirm');
            $a->open = false;
            $w->invalidate();
            awaitDialog(fn() => grab($w) === null, 'Binding reset withdraws');
            presentDialog($w, $a, 'confirm');
            $a->mounted = false;
            $w->invalidate();
            awaitDialog(fn() => !$a->open && grab($w) === null, 'Unmount withdraws');
            $a->mounted = true;
            presentDialog($w, $a, 'confirm');
            $f->gtk_widget_destroy(grab($w));
            awaitDialog(fn() => !$a->open && grab($w) === null, 'Direct GTK destruction withdraws');
            presentDialog($w, $a, 'confirm');
            $w->hide();
            verifyDialog(!$a->open && grab($w) === null, 'Hide withdraws');
            $w->show();
            presentDialog($w, $a, 'confirm');
            App::hide();
            verifyDialog(!$a->open && grab($w) === null, 'App hide withdraws');
            $a->open = true;
            $w->invalidate();
            awaitDialog(fn() => $w->runtime->dialog?->shown === true, 'Request built while hidden');
            verifyDialog(grab($w) === null, 'Hidden owner does not start a dialog');
            App::show();
            awaitDialog(fn() => grab($w) !== null, 'Request presented on app show');
            $d = grab($w);
            $other = presentDialog($second, $b, 'alert');
            verifyDialog(Mem::addr($d) !== Mem::addr($other) && Mem::addr(grab($w)) === Mem::addr($d), 'Two independent dialogs');
            $api->gtk_button_clicked($button($d, 0));
            $w->destroy();
            App::sleep(0.1);
            verifyDialog(!$a->open && count($a->events) === 3 && $b->open && Mem::addr(grab($second)) === Mem::addr($other),
                'Withdrawals and parent close are silent even with an answer queued');
            $second->destroy();
            verifyDialog(!$b->open && !$b->events, 'Second owner released');
            $passed = true;
            Logger::info('PASS', 'dialogs');
        } catch (Throwable $e) {
            Logger::error($e->getMessage() . ' at ' . $e->getFile() . ':' . $e->getLine(), 'dialogs');
        } finally {
            App::quit();
        }
    });
});
App::run();
exit($passed ? 0 : 1);
