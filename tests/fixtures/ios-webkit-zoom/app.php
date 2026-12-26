<?php

declare(strict_types=1);

// Pass to scripts/check-ios-webkit.sh. Use real System WebViews; only the
// enclosing scene/Metal window is absent in the simulator CLI host.
use MyPHP\{App, DevTools, PageOptions, WebViewOptions};
use MyPHP\Platform\PhoneHost;

$window = require __DIR__ . '/../ios-webkit-window.php';
App::whenReady(static function () use ($window): void {
    $canvas = FFI::cdef('int fixture_opaque(int page_id);');
    foreach ([[true, false], [false, true], [true, true], [false, false]] as [$isolated, $transparent]) {
        $view = $window->newWebView(new WebViewOptions(
            page: new PageOptions(untrusted: $isolated, devTools: DevTools::Disabled, zoomFactor: 1.25),
            transparent: $transparent,
        ));
        $page = $view->page();
        $check = static function (float $expected) use ($page): void {
            if (abs($page->zoomFactor() - $expected) > 0.001) {
                throw new RuntimeException("Expected $expected, got {$page->zoomFactor()}");
            }
        };
        $check(1.25);
        $view->native()->place([0, 0, 900, 700], null, 700);
        $page->loadHTML(
            '<!doctype html><meta name="viewport" content="width=device-width, initial-scale=1"><title>Zoom</title>',
        );
        $layout = static function (float $factor) use ($page, $check, $isolated): void {
            $check($factor);
            $deadline = microtime(true) + 3;
            do {
                [$title, $width, $bridge] = $page->eval(
                    "[document.title, document.documentElement?.clientWidth, typeof window.myphp !== 'undefined']",
                );
                if ($title === 'Zoom' && abs(($width * $factor) - 900) < 2) {
                    if ($bridge !== !$isolated) {
                        throw new RuntimeException('Wrong bridge state after page zoom');
                    }
                    $check($factor);
                    return;
                }
            } while (microtime(true) < $deadline);
            throw new RuntimeException("Expected 900 points at $factor, got $width CSS pixels");
        };
        $layout(1.25);
        if ($canvas->fixture_opaque($view->native()->page->id) !== (int) !$transparent) {
            throw new RuntimeException('WebKit did not honor the requested document background');
        }
        $page->zoomIn();
        $page->zoomIn();
        $page->zoomOut();
        $layout(1.5);
        $page->resetZoom();
        $layout(1.0);
        $page->zoomOut();
        $layout(0.9);
        $page->setZoomFactor(1.75);
        $view->destroy();
        $check(1.0);
    }
    App::later(static function (): void {
        echo "PASS: iOS WebKit Embed fixture\n";
        PhoneHost::stop();
    });
});
App::run();
