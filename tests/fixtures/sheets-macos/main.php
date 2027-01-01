<?php

// Run with bin/myphp run -d macos tests/fixtures/sheets-macos <output-directory>.
declare(strict_types=1);

use MyPHP\{App, Logger, Window, WindowOptions};
use MyPHP\Native\{Mem, ObjC};
use MyPHP\UI\Content;

class_exists(App::class) || require __DIR__ . '/../../../src/autoload.php';

function verify(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
    Logger::info($message, 'sheets');
}

function sheetOf(Window $owner): Window
{
    $sheet = array_find(Window::all(), static fn(Window $w) => $w->parent() === $owner && $w->isModal());
    verify($sheet !== null, 'Owns a modal child');
    return $sheet;
}

function attached(Window $owner, Window $sheet): bool
{
    $ns = $owner->nativeHandle();
    return Mem::addr(ObjC::msg('p:', $ns, 'attachedSheet')) === Mem::addr($sheet->nativeHandle())
        && Mem::addr(ObjC::msg('p:', $sheet->nativeHandle(), 'sheetParent')) === Mem::addr($ns);
}

$dir = $argv[1] ?? sys_get_temp_dir();
putenv('MYPHP_TIMED_CAPTURE=1');
App::onWindowAllClosed(static function (): void {});
$s = (object) ['open' => false, 'mounted' => true, 'locked' => false, 'width' => 320, 'text' => 'Draft', 'count' => 0, 'alert' => false];
App::whenReady(static function () use ($dir, $s): void {
    $owner = new Window(new WindowOptions(title: 'Sheet audit', width: 720, height: 480, useContentSize: true,
        content: Content::view(static function () use ($s) {
            $view = TextField('Title', text: $s->text)->defaultFocus()->frame(width: 240);
            if (!$s->mounted) {
                return $view;
            }
            $width = $s->width;
            return $view->sheet(isPresented: $s->open, content: static fn() => VStack(spacing: 12)(
                Text('Edit note'),
                HStack()(
                    Button('Cancel', role: ButtonRole::cancel, action: fn() => $s->open = false),
                    Button('Done', action: static function () use ($s): void {
                        $s->count++;
                        $s->open = false;
                    })->keyboardShortcut(KeyEquivalent::return, []),
                ),
            )->padding(20)->frame(width: $width, height: 180)->interactiveDismissDisabled($s->locked)
                ->alert('Check title', isPresented: $s->alert));
        })));
    App::after(0.4, static function () use ($owner, $dir, $s): void {
        try {
            $owner->capturePage();
            $focus = $owner->runtime->focus;
            $responder = Mem::addr(ObjC::msg('p:', $owner->nativeHandle(), 'firstResponder'));
            verify($focus !== null && count(Window::all()) === 1, 'Initial field, no hidden sheet');
            $s->open = true;
            $owner->capturePage();
            verify(count(Window::all()) === 1, 'No presentation inside frame');
            App::sleep(0.7);
            $sheet = sheetOf($owner);
            verify(attached($owner, $sheet), 'Attached by hidden first frame without forced capture');
            App::sleep(0.5);
            verify(attached($owner, $sheet), 'AppKit sheet attached');
            verify($sheet->runtime !== $owner->runtime && $sheet->input !== $owner->input, 'Separate input and runtime');
            foreach ([320, 420] as $width) {
                $s->width = $width;
                $owner->capturePage();
                App::sleep(0.15);
                $sheet->capturePage();
                App::sleep(0.35);
                file_put_contents("$dir/sheet-$width.png", $sheet->capturePage());
                $b = $sheet->bounds();
                $p = $owner->bounds();
                Logger::info("Sheet {$b->width}x{$b->height} at {$b->x},{$b->y}", 'sheets');
                verify($sheet === sheetOf($owner) && count(Window::all()) === 2, 'Same child after rebuild');
                verify($sheet->contentSize() === [$width, 180] && abs($b->x + $b->width / 2 - $p->x - $p->width / 2) <= 1,
                    "Fitted, centered $width x 180");
            }
            $s->alert = true;
            $sheet->capturePage();
            App::sleep(0.6);
            verify(ObjC::msg('p:', $sheet->nativeHandle(), 'attachedSheet') !== null && attached($owner, $sheet),
                'An alert in sheet content belongs to the sheet window');
            $s->alert = false;
            $sheet->capturePage();
            App::sleep(0.6);
            verify(ObjC::msg('p:', $sheet->nativeHandle(), 'attachedSheet') === null && attached($owner, $sheet),
                'Alert withdrawal leaves the sheet active');
            $other = (object) ['open' => true, 'text' => 'Independent'];
            $second = new Window(new WindowOptions(content: Content::view(static fn() =>
                Text('Other')->sheet(isPresented: $other->open, content: static fn() =>
                    VStack(spacing: 8)(
                        Text('Title'),
                        TextField('Name', text: $other->text)->defaultFocus()->frame(width: 240),
                    )->padding(20)))));
            $second->capturePage();
            App::sleep(0.75);
            $own = sheetOf($second);
            $own->capturePage();
            [$width, $height] = $own->contentSize();
            verify(attached($second, $own) && attached($owner, $sheet), 'Two owners, separate AppKit sheets');
            verify($width === 280 && $height > 40 && $height < 180, "Natural content including padding: $width x $height");
            verify($own->runtime->focus !== null, 'Sheet text field takes default focus');
            ObjC::msg('v:p', $second->nativeHandle(), 'endSheet:', $own->nativeHandle());
            App::sleep(0.7);
            verify(!$other->open && $own->isDestroyed() && $s->open && attached($owner, $sheet), 'Native end only clears its own binding');
            $second->destroy();
            $other->open = true;
            $other->cancelled = 0;
            $second = new Window(new WindowOptions(content: Content::view(static fn() =>
                Text('Cancel test')->sheet(isPresented: $other->open, content: static fn() =>
                    Button('Cancel', action: static function () use ($other): void {
                        $other->cancelled++;
                        $other->open = false;
                    })->keyboardShortcut(KeyEquivalent::escape, [])->padding(20)->interactiveDismissDisabled()))));
            $second->capturePage();
            App::sleep(0.7);
            $own = sheetOf($second);
            $own->native()->automatedKey(true, 53, "\e", "\e", 0);
            $own->capturePage();
            App::sleep(0.6);
            verify(!$other->open && $other->cancelled === 1 && $own->isDestroyed(), 'Explicit cancel shortcut still runs once');
            $second->destroy();
            $s->locked = true;
            $sheet->capturePage();
            $sheet->native()->automatedKey(true, 53, "\e", "\e", 0);
            $sheet->capturePage();
            App::sleep(0.25);
            verify($s->open && attached($owner, $sheet), 'Locked Escape');
            $s->locked = false;
            $sheet->capturePage();
            $sheet->native()->automatedKey(true, 53, "\e", "\e", 0);
            $sheet->capturePage();
            App::sleep(0.6);
            $owner->capturePage();
            verify(!$s->open && $sheet->isDestroyed() && $s->count === 0, 'Escape closes without saving');
            verify($owner->runtime->focus === $focus && Mem::addr(ObjC::msg('p:', $owner->nativeHandle(), 'firstResponder')) === $responder,
                'Focus and responder restored');
            foreach (['submit', 'withdraw', 'unmount', 'hide', 'close'] as $case) {
                $s->mounted = $s->open = true;
                $owner->capturePage();
                App::sleep(0.3);
                $sheet = sheetOf($owner);
                $sheet->capturePage();
                App::sleep(0.5);
                verify(attached($owner, $sheet), "$case attached");
                if ($case === 'submit') {
                    $sheet->native()->automatedKey(true, 36, "\r", "\r", 0);
                    $sheet->capturePage();
                } elseif ($case === 'hide') {
                    $owner->hide();
                } elseif ($case === 'close') {
                    $owner->destroy();
                } else {
                    $s->{$case === 'unmount' ? 'mounted' : 'open'} = false;
                    $owner->capturePage();
                }
                App::sleep(0.6);
                verify($sheet->isDestroyed() && !$s->open && $s->count === 1, "$case closed, submitted exactly once");
                if ($case === 'hide') {
                    $owner->show();
                }
            }
            $s->open = true;
            $pending = new Window(new WindowOptions(content: Content::view(static fn() =>
                Text('Pending')->sheet(isPresented: $s->open, content: static fn() => Text('Too late')))));
            $pending->capturePage();
            $pending->destroy();
            App::sleep(0.2);
            verify(!$s->open && Window::all() === [], 'Pending request cancelled; no windows left');
            Logger::info('PASS', 'sheets');
        } catch (Throwable $e) {
            Logger::error((string) $e, 'sheets');
            $s->failed = true;
        }
        if (!$owner->isDestroyed()) {
            $owner->destroy();
        }
        App::quit();
    });
});
App::run();
exit(isset($s->failed) ? 1 : 0);
