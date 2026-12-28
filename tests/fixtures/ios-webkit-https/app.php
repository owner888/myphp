<?php

declare(strict_types=1);

// Only scripts/check-ios-webkit.sh <booted-UDID> --example-https opts in.
// No user data, custom URL, credential, persistent session or trust override.
use MyPHP\{App, ContentRules, DevTools, LoadError, NavigateEvent, PageOptions, RunLoop, TitleEvent, WebViewOptions};
use MyPHP\Native\iOS;
use MyPHP\Platform\{PhoneHost, Unsupported};

if (getenv('MYPHP_TEST_EXAMPLE_HTTPS') !== '1') {
    throw new RuntimeException('Online fixture requires --example-https');
}
$window = require __DIR__ . '/../ios-webkit-window.php';
App::whenReady(static function () use ($window): void {
    $host = FFI::cdef('int fixture_example_https(int page_id);');
    // The only exception is this literal HTTPS URL, not its entire host.
    $root = ContentRules::compile('fixture.example', <<<'JSON'
    [
        {"trigger":{"url-filter":"^https?://"},"action":{"type":"block"}},
        {"trigger":{"url-filter":"^wss?://"},"action":{"type":"block"}},
        {"trigger":{"url-filter":"^https://example[.]com/$"},"action":{"type":"ignore-previous-rules"}}
    ]
    JSON);
    $deny = ContentRules::compile('fixture.offline', '[{"trigger":{"url-filter":".*"},"action":{"type":"block"}}]');
    $mode = iOS::isolatedURLMode() ?? throw new RuntimeException('No isolated HTTPS support');
    echo "Isolated HTTPS mode: $mode\n";
    $view = $window->newWebView(new WebViewOptions(
        page: new PageOptions(
            untrusted: true,
            devTools: DevTools::Disabled,
            contentRules: [$root],
            allowsContentJavaScript: $mode !== 'scriptless',
        ),
    ));
    $view->native()->place([0, 0, 900, 700], null, 700);
    $page = $view->page();
    $state = new class {
        public array $events = [];
        public array $loads = [];
        public string $title = '';
        public ?int $failure = null;
        public bool $gone = false;
    };
    $page->on('willNavigate', static fn(NavigateEvent $event) => $event->preventDefault());
    $page->on('loadingChanged', static fn(bool $loading) => $state->loads[] = $loading);
    $page->on('pageTitleUpdated', static fn(TitleEvent $event) => $state->title = $event->title);
    $page->on('didNavigate', static fn(string $url) => $state->events[] = $url);
    $page->on('didFinishLoad', static fn() => $state->events[] = 'finish');
    $page->on('didFailLoad', static fn(LoadError $e) => $state->failure = $e->getCode());
    $page->on('renderProcessGone', static fn() => $state->gone = true);
    try {
        try {
            $page->setCertificateErrorHandler(static fn() => false);
            throw new RuntimeException('Unexpected certificate exception API');
        } catch (Unsupported) {
            $page->setCertificateErrorHandler(null);
        }
        $url = 'https://example.com/';
        $page->loadURL($url);
        RunLoop::await(
            static fn() => (
                $state->failure !== null
                || $state->gone
                || in_array('finish', $state->events, true)
                && $state->title !== ''
                && !$page->isLoading()
            ),
            10,
        );
        if (
            $state->failure !== null
            || $state->gone
            || $state->events !== [$url, 'finish']
            || $page->url() !== $url
            || $state->title !== 'Example Domain'
            || !in_array(true, $state->loads, true)
            || end($state->loads) !== false
            || $page->isLoading()
            || $page->canGoBack()
            || $page->canGoForward()
        ) {
            throw new RuntimeException('HTTPS navigation failed; WebKit code ' . ($state->failure ?? 'none'));
        }
        $chain = $page->certificateChain();
        if (
            !$chain
            || !str_contains($chain[0]['subject'], 'example.com')
            || !preg_match('/^[0-9A-F]{64}$/D', $chain[0]['sha256'])
            || $chain[0]['notBefore'] >= $chain[0]['notAfter']
        ) {
            throw new RuntimeException('Expected the committed certificate and its validity interval');
        }
        if (!$host->fixture_example_https($view->native()->page->id)) {
            throw new RuntimeException('Committed WebKit security, store or certificate check failed');
        }
        if (
            $page->trusts('https://example.com')
            || $page->eval(
                "isSecureContext && typeof window.myphp === 'undefined' && typeof window.webkit?.messageHandlers?.myphp === 'undefined'",
            ) !== true
        ) {
            throw new RuntimeException('Unexpected document trust or bridge state');
        }
        $fetch = static fn() => $page->eval(<<<'JS'
        (async () => {
            try {
                const response = await fetch('https://example.com/', {
                    credentials: 'omit', redirect: 'error', cache: 'no-store', signal: AbortSignal.timeout(6000)
                });
                return [response.status, response.url];
            } catch (error) { return error.name; }
        })()
        JS);
        if ($fetch() !== [200, $url]) {
            throw new RuntimeException('Initial HTTPS exception did not allow the root');
        }
        $page->setContentRules($deny);
        if ($fetch() !== 'TypeError') {
            throw new RuntimeException('Expected a rejected fetch after removing the HTTPS exception');
        }
        $page->setContentRules($root);
        if ($fetch() !== [200, $url]) {
            throw new RuntimeException('Reinstating the HTTPS exception did not restore access');
        }
        if ($state->events !== [$url, 'finish'] || $state->gone || $state->failure !== null || $page->url() !== $url) {
            throw new RuntimeException('Changing a resource filter disturbed the main frame');
        }
        echo "PASS: example.com HTTPS, committed trust, secure content, title, loading and bridge isolation\n";
        echo "PASS: exact HTTPS root fetch allowed, rejected and allowed again without navigation\n";
        echo "PASS: iOS WebKit Embed fixture\n";
    } finally {
        $view->destroy();
        App::later(PhoneHost::stop(...));
    }
});
App::run();
