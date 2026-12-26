<?php

declare(strict_types=1);

// Pass this fixture to scripts/check-ios-webkit.sh. No scene or app bundle.
use MyPHP\{App, DevTools, FindOptions, FindResult, PageOptions, RunLoop, WebViewOptions};
use MyPHP\Platform\PhoneHost;

$window = require __DIR__ . '/../ios-webkit-window.php';
App::whenReady(static function () use ($window): void {
    $view = $window->newWebView(new WebViewOptions(
        page: new PageOptions(untrusted: true, devTools: DevTools::Disabled),
    ));
    $view->native()->place([0, 0, 640, 480], null, 480);
    $page = $view->page();
    $state = new class {
        public bool $loaded = false;
        public array $results = [];
    };
    $page->on('didFinishLoad', static fn() => $state->loaded = true);
    $page->loadHTML(<<<'HTML'
    <!doctype html><meta name="viewport" content="width=device-width,initial-scale=1">
    <meta http-equiv="Content-Security-Policy" content="default-src 'none'; style-src 'unsafe-inline'">
    <title>Find</title>
    Hello 你好<div style="height:3000px"></div>he<b>ll</b>o<div style="height:3000px"></div>HELLO 你好
    HTML);
    RunLoop::await(static fn() => $state->loaded, 3);
    $body = $page->eval('document.body.innerHTML');
    $unexpected = static fn() => $state->results[] = 'stale';
    $search = static function (string $text, int $total, int $active, FindOptions $opts = new FindOptions()) use (
        $page,
        $state,
    ): void {
        $page->findInPageAsync($text, static fn(FindResult $r) => $state->results[] = [$r->matches, $r->active], $opts);
        RunLoop::await(static fn() => $state->results !== [], 3);
        if ($state->results !== [[$total, $active]]) {
            throw new RuntimeException("Expected $active/$total, got " . json_encode($state->results));
        }
        $state->results = [];
    };
    $visible = static function (int $min, int $max) use ($page): void {
        $deadline = microtime(true) + 2;
        do {
            $y = $page->eval('scrollY');
            if ($y >= $min && $y <= $max) {
                return;
            }
        } while (microtime(true) < $deadline);
        throw new RuntimeException("Expected $min..$max, got $y");
    };
    $page->findInPageAsync('ignored', $unexpected);
    $search('hello', 3, 1);
    $search('hello', 3, 2, new FindOptions(findNext: true));
    $visible(2500, 3100);
    $search('hello', 3, 3, new FindOptions(findNext: true));
    $visible(5500, 6100);
    $search('hello', 3, 1, new FindOptions(findNext: true));
    $visible(0, 20);
    $search('hello', 3, 3, new FindOptions(backward: true, findNext: true));
    $visible(5500, 6100);
    $search('hello', 1, 1, new FindOptions(matchCase: true));
    $visible(2500, 3100);
    $search('你好', 2, 2, new FindOptions(backward: true));
    $search('not in this document', 0, 0);
    $page->findInPageAsync('Hello', $unexpected);
    $page->stopFindInPage();
    $search('Hello', 3, 1);
    $search('', 0, 0);
    if ($page->eval('document.body.innerHTML') !== $body || !$page->eval("typeof window.__myphp === 'undefined'")) {
        throw new RuntimeException('Native find changed the document or injected a bridge');
    }
    $page->findInPageAsync('Hello', $unexpected);
    $view->destroy();
    App::later(static function () use ($state): void {
        if ($state->results !== []) {
            throw new RuntimeException('Result after cancellation');
        }
        echo "PASS: iOS WebKit Embed fixture\n";
        PhoneHost::stop();
    });
});
App::run();
