<?php

declare(strict_types=1);

use MyPHP\{App, Logger, Window, WindowOptions};
use MyPHP\UI\Content;

class_exists(App::class) || require __DIR__ . '/../../../src/autoload.php';

function expectPanel(Closure $check, string $message): void
{
    $until = microtime(true) + 4;
    while (!$check() && microtime(true) < $until) {
        App::sleep(0.025);
        if (getenv('MYPHP_TIMED_CAPTURE') === '1') {
            foreach (Window::all() as $window) {
                if (!$window->isDestroyed()) {
                    $window->capturePage();
                }
            }
        }
    }
    if (!$check()) {
        $window = panel();
        throw new RuntimeException($message . '; state=' . json_encode([$window?->isVisible(), $window?->flyoutState()]));
    }
    Logger::info($message, 'popover');
}

function panel(): ?Window
{
    return array_find(Window::all(), static fn(Window $w) => $w->isFlyout());
}

Logger::setLevel(Logger::INFO);
Logger::console(true);
App::onWindowAllClosed(static function (): void {});
$passed = false;
App::whenReady(static function () use (&$passed): void {
    $s = (object) ['open' => true, 'width' => 280, 'mounted' => true, 'cover' => false];
    $owner = new Window(new WindowOptions(width: 640, height: 480, content: Content::view(static function () use ($s) {
        $v = Text('Details');
        $width = $s->width;
        if ($s->mounted) {
            $v->popover(isPresented: $s->open, content: static fn() => Text('Details panel')->frame(width: $width, height: 180));
        }
        return $v->fullScreenCover(isPresented: $s->cover, content: static fn() => Text('Full screen'));
    })));
    App::after(0, static function () use ($s, $owner, &$passed): void {
        try {
            $border = PHP_OS_FAMILY === 'Darwin' ? 0 : 2; // One point on each side of an unmaterialized panel.
            expectPanel(fn() => panel()?->isVisible() && panel()->flyoutState()['width'] === 280 + $border, 'Initially open, fitted panel');
            $first = panel();
            expectPanel(fn() => $first->parent() === $owner && $first->flyoutState()['height'] === 180 + $border, 'Anchored child 280 x 180');
            $s->width = 344;
            $owner->invalidate();
            expectPanel(fn() => panel() === $first && $first->flyoutState()['width'] === 344 + $border, 'Same panel after resize');
            $s->mounted = false;
            $owner->invalidate();
            expectPanel(fn() => !$s->open && $first->isDestroyed(), 'Unmount withdraws the panel');
            $s->mounted = $s->open = true;
            $owner->invalidate();
            expectPanel(fn() => panel()?->isVisible(), 'Reopened');
            $second = panel();
            $second->native()->automatedKey(true, 53, "\e", "\e", 0);
            $second->invalidate();
            expectPanel(fn() => !$s->open && $second->isDestroyed(), 'Escape clears the binding');
            $s->open = true;
            $owner->invalidate();
            expectPanel(fn() => panel()?->isVisible(), 'Visible before hide');
            $owner->hide();
            expectPanel(fn() => !$s->open && panel() === null, 'Owner hide dismisses the panel');
            $s->cover = true;
            $owner->show();
            $owner->invalidate();
            expectPanel(fn() => $owner->runtime->modal !== null && count(Window::all()) === 1, 'Cover remains in the owner');
            $s->cover = false;
            $owner->destroy();
            expectPanel(fn() => Window::all() === [], 'All windows closed');
            $passed = true;
            Logger::info('PASS', 'popover');
        } catch (Throwable $e) {
            Logger::error((string) $e, 'popover');
        }
        foreach (Window::all() as $window) {
            $window->destroy();
        }
        App::quit();
    });
});
App::run();
exit($passed ? 0 : 1);
