<?php

declare(strict_types=1);

namespace MyPHP\Tests;

use MyPHP\App;
use MyPHP\Platform\Android\Page;
use MyPHP\Platform\Android\WebView;
use MyPHP\Platform\Android\Window;

// The existing event-loop queue can hold the native operations without entering JNI in a headless test.
$later = new \ReflectionProperty(App::class, 'later');
$savedLater = $later->getValue();
$later->setValue(null, [static fn() => null]); // already signaled; never load a native backend here
try {
    $page = new Page();
    $page->loadHTML('<p>hello</p>');
    $page->evaluate('document.title = "ready"');
    $host = new \ReflectionClass(Window::class)->newInstanceWithoutConstructor();
    $view = new WebView($host, $page, false, false);
    $view->place(null, null, 0.0);
    $view->place(null, null, 0.0);
    same(5, count($later->getValue()), 'Android: create, HTML, JS and changed placement share the ordered queue');
    $view->close();
    $view->close();
    $page->loadURL('about:blank');
    same(6, count($later->getValue()), 'Android: close queues once and closed pages ignore new loads');
    $ops = array_slice($later->getValue(), 1);
    same(
        [$page->id, $page->id, $page->id, $page->id, $page->id],
        array_map(static fn(\Closure $fn) => new \ReflectionFunction($fn)->getStaticVariables()['id'], $ops),
        'queued operations retain the intended page ID',
    );
    $received = 0;
    $main = new Page(static function () use (&$received): void {
        $received++;
    });
    $host->setContent($main, new \MyPHP\WindowOptions(html: '<p>main</p>'));
    check(!$host->isVisible() && !$host->initEgl(), 'main page is initially hidden and does not initialize EGL');
    $main->loadHTML('<p>main</p>');
    $host->show();
    $host->show();
    check($host->isVisible(), 'main page is visible');
    $host->hide();
    check(!$host->isVisible(), 'main page hides');
    $main->loadURL('https://example.com');
    Page::onWebMessage($main->id, 'message');
    same(0, $received, 'main page does not dispatch native bridge messages');
    try {
        $main->loadURL('file:///private/document.html');
        check(false, 'main page refuses unscoped local file URLs');
    } catch (\MyPHP\Platform\Unsupported) {
        check(true, 'main page refuses unscoped local file URLs');
    }
    $main->close();
    same(13, count($later->getValue()), 'main create, attach, HTML, show, hide, URL and close queue exactly once each');
} finally {
    $later->setValue(null, $savedLater);
}

same(
    [20, -40, 200, 240, 20, 0, 200, 120],
    WebView::placement([10, -20, 100, 120], [0, 0, 200, 60], 2.0),
    'Android: clip preserves full viewport and clips top/bottom',
);
same(
    [0, 0, 200, 200, 40, 20, 120, 100],
    WebView::placement([0, 0, 100, 100], [20, 10, 60, 50], 2.0),
    'Android: clip both axes',
);
same(
    array_fill(0, 8, 0),
    WebView::placement([0, 0, 100, 100], [100, 0, 20, 20], 2.0),
    'Android: fully clipped view hides',
);
same(
    [1, 1, 3, 3, 1, 1, 3, 3],
    WebView::placement([0.4, 0.4, 1.2, 1.2], [0, 0, 2, 2], 2.5),
    'Android: consistent rounded frame and clip edges',
);

$window = file_get_contents(__DIR__ . '/../src/Platform/Android/Window.php');
check(
    str_contains($window, '$rt->webPlaces') && str_contains($window, '$v->place('),
    'Android: native window presents the embedded web view placements',
);
$activity = file_get_contents(__DIR__ . '/../bin/template/android/src/com/owner888/myphp/MyphpActivity.java');
check(
    str_contains($activity, 'for (WebView webView : sWebViews.values()) webView.onPause()')
    && str_contains($activity, 'for (WebView webView : sWebViews.values()) webView.onResume()'),
    'Android: every embedded and main page follows activity lifecycle',
);
check(
    str_contains($activity, 'if (!sInstance.mResumed) wv.onPause()'),
    'Android: a newly queued page starts paused while activity is stopped',
);
check(
    str_contains($activity, 'webView.isShown() && webView.hasFocus()')
    && str_contains($activity, 'action == MotionEvent.ACTION_DOWN && !v.hasFocus()'),
    'Android: focused browser gets hardware keys, native touch restores surface focus',
);
