<?php

// Run with bin/myphp run -d macos tests/fixtures/dialogs-macos <output-directory>.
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
    Logger::info($message, 'dialogs');
}

function keyDown(mixed $sheet, string $key): void
{
    $chars = ObjC::str($key);
    $event = ObjC::msg(
        'p:LqLdlpppbS',
        ObjC::cls('NSEvent'),
        'keyEventWithType:location:modifierFlags:timestamp:windowNumber:context:characters:charactersIgnoringModifiers:isARepeat:keyCode:',
        10, ObjC::point(0, 0), 0, 0.0, ObjC::msg('l:', $sheet, 'windowNumber'),
        null, $chars, $chars, false, $key === "\r" ? 36 : 53,
    );
    ObjC::msg('v:pb', ObjC::msg('p:', ObjC::cls('NSApplication'), 'sharedApplication'), 'postEvent:atStart:', $event, false);
}

function buttons(mixed $view): array
{
    $found = [];
    if (ObjC::msg('b:p', $view, 'isKindOfClass:', ObjC::cls('NSButton'))) {
        $found[ObjC::phpStr(ObjC::msg('p:', $view, 'title'))] = $view;
    }
    $children = ObjC::msg('p:', $view, 'subviews');
    for ($i = 0; $i < ObjC::msg('L:', $children, 'count'); $i++) {
        $found += buttons(ObjC::msg('p:L', $children, 'objectAtIndex:', $i));
    }
    return $found;
}

// The sheet is a separate AppKit window, not part of capturePage's Metal texture.
function captureSheet(mixed $sheet, string $file): void
{
    $view = ObjC::msg('p:', ObjC::msg('p:', $sheet, 'contentView'), 'superview');
    $bounds = ObjC::msg('r:', $view, 'bounds');
    $rep = ObjC::msg('p:r', $view, 'bitmapImageRepForCachingDisplayInRect:', $bounds);
    ObjC::msg('v:rp', $view, 'cacheDisplayInRect:toBitmapImageRep:', $bounds, $rep);
    $png = ObjC::msg('p:Lp', $rep, 'representationUsingType:properties:', 4, ObjC::msg('p:', ObjC::cls('NSDictionary'), 'dictionary'));
    verify(ObjC::msg('b:pb', $png, 'writeToFile:atomically:', ObjC::str($file), true), 'Native view captured');
}

$dir = $argv[1] ?? sys_get_temp_dir();
putenv('MYPHP_TIMED_CAPTURE=1');
App::onWindowAllClosed(static function (): void {});
$s = (object) ['open' => false, 'mounted' => true, 'danger' => false, 'confirm' => false, 'text' => 'Draft', 'log' => []];
App::whenReady(static function () use ($dir, $s): void {
    $window = new Window(new WindowOptions(title: 'Dialog audit', content: Content::view(static function () use ($s) {
        $view = TextField('Name', text: $s->text)->defaultFocus()->frame(width: 240);
        if (!$s->mounted) {
            return $view;
        }
        $actions = [
            Button('Keep', role: ButtonRole::cancel, action: fn() => $s->log[] = ['keep', $s->open]),
            $s->danger
                ? Button('Remove', role: ButtonRole::destructive, action: fn() => $s->log[] = ['remove', $s->open])
                : Button('Archive', action: fn() => $s->log[] = ['archive', $s->open]),
        ];
        $title = $s->danger ? 'Remove this entry?' : 'Archive this entry?';
        return $s->confirm
            ? $view->confirmationDialog($title, $s->open, $actions, 'This change will sync.')
            : $view->alert($title, $s->open, $actions, 'This change will sync.');
    })));
    App::after(0.4, static function () use ($dir, $s, $window): void {
        try {
            $ns = $window->nativeHandle();
            $window->capturePage();
            $responder = Mem::addr(ObjC::msg('p:', $ns, 'firstResponder'));
            $focus = $window->runtime->focus;
            verify($focus !== null && $responder === Mem::addr($window->contentView()), 'Initial field and native responder');
            $expected = [];
            foreach (['alert-return', 'confirm-escape', 'confirm-remove', 'alert-remove', 'reset', 'unmount', 'close'] as $case) {
                $s->confirm = str_starts_with($case, 'confirm');
                $s->danger = str_ends_with($case, 'remove');
                $s->mounted = $s->open = true;
                $window->capturePage();
                verify(ObjC::msg('p:', $ns, 'attachedSheet') === null, 'No sheet in the build callback');
                App::sleep(0.65);
                $sheet = ObjC::msg('p:', $ns, 'attachedSheet');
                verify($sheet !== null && Mem::addr(ObjC::msg('p:', $sheet, 'sheetParent')) === Mem::addr($ns), "$case attached");
                $window->capturePage();
                $window->capturePage();
                App::sleep(0.1);
                verify(Mem::addr(ObjC::msg('p:', $ns, 'attachedSheet')) === Mem::addr($sheet)
                    && ObjC::msg('L:', ObjC::msg('p:', $ns, 'sheets'), 'count') === 1, 'Rebuilds retain one sheet');
                $items = buttons(ObjC::msg('p:', $sheet, 'contentView'));
                verify(isset($items['Keep']) && ObjC::phpStr(ObjC::msg('p:', $items['Keep'], 'keyEquivalent')) === "\e", 'Cancel role has Escape');
                foreach (['Keep', $s->danger ? 'Remove' : 'Archive'] as $name) {
                    $button = $items[$name];
                    // As in SwiftUI, the button's cell carries AXButton, not necessarily the wrapper.
                    $cell = ObjC::msg('p:', $button, 'cell');
                    verify(ObjC::phpStr(ObjC::msg('p:', $cell, 'accessibilityRole')) === 'AXButton'
                        && ObjC::phpStr(ObjC::msg('p:', $button, 'accessibilityLabel')) === $name, "AXButton: $name");
                }
                if ($case === 'close') {
                    $other = (object) ['open' => true];
                    $peer = new Window(new WindowOptions(content: Content::view(static fn() => Text('Peer')->alert('Notice', $other->open))));
                    $peer->capturePage();
                    App::sleep(0.65);
                    $notice = ObjC::msg('p:', $peer->nativeHandle(), 'attachedSheet');
                    verify($notice !== null && Mem::addr($notice) !== Mem::addr($sheet), 'Independent window sheet');
                    $window->close();
                    App::sleep(0.5);
                    verify($window->isDestroyed() && !$s->open && $s->log === $expected, 'Close clears binding without an action');
                    verify($other->open && Mem::addr(ObjC::msg('p:', $peer->nativeHandle(), 'attachedSheet')) === Mem::addr($notice),
                        'Closing one parent leaves the peer intact');
                    keyDown($notice, "\r");
                    App::sleep(0.65);
                    verify(!$other->open, 'Return on generated OK');
                    $peer->close();
                    break;
                }
                if ($case === 'unmount') {
                    $s->mounted = false;
                    $window->capturePage();
                } elseif ($case === 'reset') {
                    $s->open = false;
                    $window->capturePage();
                } elseif ($s->danger) {
                    captureSheet($sheet, "$dir/$case.png");
                    verify(ObjC::msg('b:', $items['Remove'], 'hasDestructiveAction')
                        && ObjC::msg('p:', $sheet, 'defaultButtonCell') === null, 'Destructive, no implicit default');
                    keyDown($sheet, "\r");
                    App::sleep(0.4);
                    verify($s->open && $s->log === $expected, 'Return did not answer');
                    ObjC::msg('v:p', $items['Remove'], 'performClick:', null);
                    $expected[] = ['remove', false];
                } else {
                    captureSheet($sheet, "$dir/$case.png");
                    verify(ObjC::phpStr(ObjC::msg('p:', $items['Archive'], 'keyEquivalent')) === "\r", 'Default has Return');
                    keyDown($sheet, $s->confirm ? "\e" : "\r");
                    $expected[] = [$s->confirm ? 'keep' : 'archive', false];
                }
                App::sleep(0.65);
                $window->capturePage();
                verify(!$s->open && $s->log === $expected && ObjC::msg('p:', $ns, 'attachedSheet') === null,
                    "$case dismissed, callbacks " . json_encode($s->log));
                verify($window->runtime->focus === $focus && Mem::addr(ObjC::msg('p:', $ns, 'firstResponder')) === $responder,
                    'Field and native first responder restored');
            }
            $s->open = true;
            $pending = new Window(new WindowOptions(content: Content::view(static fn() => Text('Pending')->alert('Test', $s->open))));
            $pending->capturePage();
            $pending->close();
            App::sleep(0.2);
            verify($pending->isDestroyed() && !$s->open, 'Close before deferred presentation');
            Logger::info('PASS', 'dialogs');
        } catch (Throwable $e) {
            Logger::error((string) $e, 'dialogs');
            $s->failed = true;
        }
        if (!$window->isDestroyed()) {
            $window->destroy();
        }
        App::quit();
    });
});
App::run();
exit(isset($s->failed) ? 1 : 0);
