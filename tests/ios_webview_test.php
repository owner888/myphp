<?php

declare(strict_types=1);

namespace MyPHP\Tests;

use MyPHP\{DevTools, LoadError, Page, PageOptions, TitleEvent, WebView, Window};
use MyPHP\Platform\iOS\Page as WebKit;
use MyPHP\Platform\Unsupported;

same(
    false,
    new PageOptions(untrusted: true, allowsCrossOriginRedirects: true)->allowsFormReturn,
    'form return requires separate opt-in',
);
same(false, new PageOptions(untrusted: true)->allowsSameOriginDownloadRedirects, 'download redirects require opt-in');
foreach (['https://example.org/', str_repeat('a', 31), str_repeat('F', 32), str_repeat('a', 32) . "\0"] as $bad) {
    try {
        \MyPHP\Native\iOS::openWindow($bad);
        check(false, 'reject non-ticket activation data before FFI');
    } catch (\InvalidArgumentException) {
        check(true, 'no arbitrary activity data');
    }
}
same(1, new PageOptions()->formReturnLimit, 'one local form by default');
foreach ([0, 4] as $invalidLimit) {
    try {
        new PageOptions(formReturnLimit: $invalidLimit);
        check(false, 'reject invalid form limit');
    } catch (\InvalidArgumentException) {
        check(true, 'form step limit enforced');
    }
}
same(false, new PageOptions(untrusted: true)->allowsCrossOriginFrames, 'cross-origin frames require opt-in');
same(false, new PageOptions(untrusted: true)->allowsCrossOriginRedirects, 'no implicit cross-origin redirects');
same(false, new PageOptions(untrusted: true)->allowsFileUploads, 'file input default is cancelled');
try {
    new WebKit(allowsFileUploads: true);
    check(false, 'native upload is not a bridge feature');
} catch (Unsupported) {
    check(true, 'only isolated pages opt into the native file picker');
}
$controller = new \MyPHP\Platform\iOS\AppController();
$options = new \MyPHP\Platform\DataStoreOptions(\MyPHP\Session::id('fixture'));
$named = $controller->newDataStore($options);
same($named->bind(false), $controller->newDataStore($options)->bind(false), 'stable identified WebKit partition');
check($named->bind(false) !== $named->bind(true), 'script policy change never opens previous data');
check(
    $named->bind(false) !== $controller
        ->newDataStore(new \MyPHP\Platform\DataStoreOptions(\MyPHP\Session::id('second')))
        ->bind(false),
    'distinct profile partition',
);
foreach ([
    fn() => new WebKit(store: $named),
    fn() => $controller->listCookies($named),
    fn() => $controller->clearBrowsingData($named, \MyPHP\SiteData::COOKIES),
    fn() => $controller->newDataStore(new \MyPHP\Platform\DataStoreOptions()),
] as $reject) {
    try {
        $reject();
        check(false, 'no trusted, direct cookie, partial clear or default named store');
    } catch (Unsupported) {
        check(true, 'unsupported store access rejected');
    }
}
$store = new \MyPHP\Platform\iOS\EphemeralStore();
same($store->bind(true), $store->bind(true), 'same script policy binds to one ephemeral generation');
check($store->bind(true) !== new \MyPHP\Platform\iOS\EphemeralStore()->bind(true), 'distinct sessions');
try {
    $store->bind(false);
    check(false, 'mixed policies must fail');
} catch (Unsupported) {
    check(true, 'scriptless data cannot be shared with a scripted page');
}
try {
    new WebKit(store: $store);
    check(false, 'trusted pages must not get an ephemeral session');
} catch (Unsupported) {
    check(true, 'untrusted only');
}

// Feed the real launcher's event format into Page::wire without a device or FFI host.
$backend = new \ReflectionClass(WebKit::class);
$pages = $backend->getProperty('pages');
$savedPages = $pages->getValue();
$wk = $backend->newInstanceWithoutConstructor();
$backend->getProperty('isolated')->setValue($wk, true);
$trusted = $backend->newInstanceWithoutConstructor();
$backend->getProperty('isolated')->setValue($trusted, false);
$win = new \ReflectionClass(Window::class)->newInstanceWithoutConstructor();
$view = new \ReflectionClass(WebView::class)->newInstanceWithoutConstructor();
$page = new Page($win, $view, 0, 0, new PageOptions(untrusted: true, devTools: DevTools::Disabled), backendPage: $wk);
try {
    $pages->setValue(null, [1 => $wk, 2 => $trusted]);
    $events = [];
    $log = static function (string $event, mixed ...$args) use (&$events): void {
        $events[] = [$event, ...$args];
    };
    $page->on('didNavigate', fn(string $url) => $log('commit', $url));
    $page->on('addressChanged', fn(string $url) => $log('address', $url));
    $page->on('loadingChanged', fn(bool ...$state) => $log('state', ...$state));
    $page->on('pageTitleUpdated', fn(TitleEvent $e) => $log('title', $e->title));
    $page->on('didFailLoad', fn(LoadError $e) => $log('fail', $e->url, $e->getCode(), $e->description, $e->domain));
    $page->on('renderProcessGone', fn(string $reason) => $log('gone', $reason));
    $page->on('didFinishLoad', fn() => $log('finish'));
    try {
        $page->setCertificateErrorHandler(static fn() => false);
        check(false, 'isolated WebKit must not accept a certificate exception handler');
    } catch (Unsupported) {
        check(true, 'isolated WebKit explicitly rejects certificate exception handlers');
    }
    $page->setCertificateErrorHandler(null);
    same(null, $wk->onCertificate, 'system server trust remains in charge');
    // The launcher never forwards these grants. The generic callbacks should
    // also fail closed if a backend ever supplies an opaque document origin.
    same(false, ($wk->onPermission)(['camera'], '://'), 'isolated opaque origin is not trusted');
    same(false, ($wk->onPermission)(['microphone'], 'https://example.invalid'), 'no grant for a website');
    foreach (['setPermissionHandler', 'setWindowOpenHandler'] as $method) {
        try {
            $page->$method(static fn() => true);
            check(false, "isolated WebKit accepted $method");
        } catch (Unsupported) {
            check(true, "isolated WebKit refuses $method explicitly");
        }
        $page->$method(null);
    }
    same(null, ($wk->onOpen)('https://example.invalid/', '_blank', 0, 0, null, true), 'no popup window');
    $frontend = new Page($win, $view, 0, 0, new PageOptions(), backendPage: $trusted);
    same(true, ($trusted->onPermission)(['camera'], '://'), 'trusted frontend default is unchanged');
    $frontend->setPermissionHandler(static fn() => false);
    same(false, ($trusted->onPermission)(['camera'], '://'), 'trusted PHP callback still works');
    $frontend->setPermissionHandler(null);
    foreach ([null, 1, new \stdClass()] as $badList) {
        try {
            $wk->setContentRules([$badList]);
            check(false, 'a foreign rule handle cannot clear the current rules');
        } catch (\InvalidArgumentException) {
            check(true, 'reject invalid rule lists before FFI');
        }
    }
    try {
        new \MyPHP\Platform\iOS\AppController()->compileContentRules('test', 'test-id', "[]\0ignored");
        check(false, 'NUL-truncated rule source accepted');
    } catch (\InvalidArgumentException) {
        check(true, 'reject embedded NUL before passing JSON to WebKit');
    }
    $wk->onMessage = fn() => $log('unexpected IPC');
    $trusted->onMessage = fn(string $msg) => $log('IPC', $msg);
    $event = static fn(array $payload) => WebKit::dispatch(1, true, json_encode($payload, JSON_THROW_ON_ERROR));
    $forged = '["commit","file:///not-a-document"]';
    WebKit::dispatch(1, false, $forged);
    WebKit::dispatch(2, false, $forged);
    WebKit::dispatch(42, true, $forged);
    same([['IPC', $forged]], $events, 'document JSON is never native; isolated IPC and destroyed IDs are ignored');
    same('', $page->url(), 'no provisional address reported');
    same([], $page->certificateChain(), 'no certificate for a provisional page');
    $events = [];
    $removePress = $page->on('mouseDown', fn() => $log('pressed'));
    $frontend->on('mouseDown', fn() => $log('unexpected frontend press'));
    WebKit::dispatch(1, false, '["press"]');
    WebKit::dispatch(2, true, '["press"]');
    WebKit::dispatch(42, true, '["press"]');
    same([], $events, 'no document, trusted frontend or stale page can activate an isolated view');
    $event(['press']);
    $removePress();
    $event(['press']);
    same([['pressed']], $events, 'only a native isolated press reaches mouseDown, until removed');
    $events = [];
    check(!$frontend->setFormResubmissionPrompt('Repeat?', 'Cancel', 'Send'), 'no repost policy on trusted frontend');
    check(!$page->setFormResubmissionPrompt("Repeat?\0x", 'Cancel', 'Send'), 'no truncated warning');
    check(!$page->setFormResubmissionPrompt('Repeat?', 'Cancel', ' Cancel '), 'distinct repost choices required');
    same(0, $frontend->popupContext(), 'trusted frontends have no popup grant');
    check(!$frontend->allowNextSameOriginPopup(1), 'trusted popup grant refused');
    check(
        !$page->allowNextSameOriginPopup(0) && !$page->allowNextSameOriginPopup(4294967297),
        'no truncated popup token',
    );
    check(!$frontend->setWebsiteContentModes(['example.org' => 'mobile']), 'no host overrides on trusted pages');
    foreach ([
        ['*' => 'desktop'],
        ['sub.example.org' => 'other'],
        ['example.org:80' => 'mobile'],
        ['a.b.com' => 2],
        ['https://example.org' => 'mobile'],
        ['EXAMPLE.ORG' => 'desktop'],
        array_fill_keys(array_map(fn($i) => "host$i.example", range(1, 65)), 'desktop'),
    ] as $invalid) {
        check(!$page->setWebsiteContentModes($invalid), 'reject invalid host, mode or oversized map before FFI');
    }
    check(!$frontend->setLinkMenu('A', 'B', 'C', 'D'), 'link actions are isolated only');
    check(!$page->setLinkMenu('Open', 'New', 'Back', 'Copy', 'Copy'), 'download choice needs a separate label');
    check(!$page->setLinkMenu('Open', 'New', 'Back', 'Copy', "Save\0"), 'no truncated download label');
    check(!$page->setLinkMenu('Open', 'New', 'New ', 'Copy'), 'no duplicate link action labels');
    check(!$page->setLinkMenu('Open', 'New', "A\0B", 'Copy'), 'no truncated link labels');
    $hop = 'https://example.invalid/final';
    check(!($wk->onNavigate)($hop, false, false, false), 'no previous origin for a document action');
    check(($wk->onNavigate)($hop, false, false, false, true), 'native-validated server hop before the first commit');
    $remove = $page->on('willNavigate', static fn(\MyPHP\NavigateEvent $e) => $e->preventDefault());
    check(!($wk->onNavigate)($hop, false, false, false, true), 'the app may still reject a native-validated hop');
    $remove();
    $event(['state', true, false, false]);
    check($page->isLoading() && !$page->canGoBack() && !$page->canGoForward(), 'native loading snapshot');
    $event(['commit', 'https://example.invalid/']);
    $capture = new \ArrayObject();
    $page->on('captureStateChanged', static function (\MyPHP\CaptureKind $kind, \MyPHP\CaptureState $state) use (
        $capture,
    ): void {
        $capture[] = [$kind->value, $state->value];
    });
    $event(['capture', 1, 0]);
    $event(['capture', 1, 0]);
    $event(['capture', 2, 1]);
    $event(['capture', 3, 0]);
    $event(['capture', 0, 0]);
    same(
        [[0, 1], [0, 2], [1, 1], [0, 0], [1, 0]],
        $capture->getArrayCopy(),
        'native capture changes, no display or duplicates',
    );
    check(
        !$page->setMediaCapturePrompts(0, true, true) && !$page->setMediaCapturePrompts(4294967297, true, false),
        'invalid document tokens never reach native capture',
    );
    $security = new \ArrayObject();
    $page->on('securityChanged', static function (string $url, bool $secure) use ($security): void {
        $security[] = [$url, $secure];
    });
    $signal = ['security', 'https://example.invalid/', true];
    WebKit::dispatch(1, false, json_encode($signal));
    $event(['security', 'https://other.invalid/', true]);
    $event($signal);
    $event(['security', $signal[1], false]);
    same(
        [[$signal[1], true], [$signal[1], false]],
        $security->getArrayCopy(),
        'native security for the committed URL only',
    );
    try {
        $page->downloadCurrentPDF('https://other.invalid/out.pdf');
        check(false, 'stale PDF cannot reach Files');
    } catch (\MyPHP\Platform\Unsupported) {
        check(true, 'stale PDF refused before native export');
    }
    same(null, $page->viewportThumbnail('https://other.invalid/'), 'stale thumbnail refused before native work');
    same([], $page->articleParagraphs('https://other.invalid/'), 'stale reader target refused before native work');
    $printBridge = file_get_contents(__DIR__ . '/../src/Platform/iOS/launcher/main.m');
    check(
        str_contains($printBridge, 'view.viewPrintFormatter')
        && str_contains($printBridge, 'presentFromRect:anchor inView:view')
        && str_contains($printBridge, '![nav secureFileContext:view]'),
        'iOS print requires a trusted page and native iPad presentation',
    );
    $exports = new \ArrayObject();
    foreach (['downloadLink', 'downloadExported'] as $name) {
        $page->on($name, static function (string $value) use ($exports): void {
            $exports[] = $value;
        });
    }
    $file = ['downloadLink', 'https://example.invalid/', 'https://example.invalid/test.pdf'];
    WebKit::dispatch(1, false, json_encode($file));
    $event(['downloadLink', 'https://other.invalid/', $file[2]]);
    $event($file);
    $event(['export', 'unknown']);
    $event(['export', 'saved']);
    same([$file[2], 'saved'], $exports->getArrayCopy(), 'only native current offers and known export outcomes');
    $progress = new \ArrayObject();
    $page->on('downloadProgress', static function (\MyPHP\DownloadProgress $p) use ($progress): void {
        $progress[] = [$p->id, $p->status->value, $p->received, $p->total, $p->url, $p->path];
    });
    $event(['transfer', 42, 0, -1, 1]);
    $event(['transfer', 42, 128, 256, 1]);
    $event(['transfer', 42, 127, 256, 1]);
    $event(['transfer', 41, 128, 256, 4]);
    $event(['transfer', 42, 128, 256, 3]);
    $event(['transfer', 42, 128, 256, 4]);
    $event(['transfer', 42, 256, 256, 3]);
    $event(['transfer', 42, 0, -1, 1]);
    same(
        [[42, 1, 0, -1, '', ''], [42, 1, 128, 256, '', ''], [42, 4, 128, 256, '', '']],
        $progress->getArrayCopy(),
        'path-free active transfer, monotone counts, terminal once',
    );
    check(!$page->cancelDownload(42), 'retired iOS token cannot cancel another download');
    $event(['transfer', 43, 0, -1, 1, false]);
    $event(['transfer', 43, 100, 200, 2, false]);
    check(!$page->pauseDownload(43) && !$page->resumeDownload(43), 'no checkpoint without native support');
    $event(['transfer', 43, 100, 200, 1, true]);
    $event(['transfer', 43, 100, 200, 2, false]);
    $event(['transfer', 43, 100, 200, 2, false]);
    $event(['transfer', 43, 100, 200, 1, false]);
    $event(['transfer', 43, 200, 200, 3, false]);
    same([1, 1, 2, 1, 3], array_column(array_slice($progress->getArrayCopy(), 3), 1), 'pause and resume exactly once');
    check(!$page->pauseDownload(43) && !$page->resumeDownload(43), 'retired token cannot resume');
    check(!$page->deferDownload(43), 'retired token cannot retain a file');
    foreach (['', '*', 'https://example.com/', "x.com\0.org", 'example.com/../another.org'] as $invalid) {
        try {
            $page->removeWebsiteDataRecord($invalid);
            check(false, 'invalid website group');
        } catch (\InvalidArgumentException) {
            check(true, 'no URL or wildcard deletes');
        }
    }
    $event(['transfer', 44, 0, -1, 1]);
    $event(['transfer', 44, 10, 268435457, 1]);
    $event(['transfer', 44, 134217728, 268435456, 1]);
    $event(['transfer', 44, 268435456, 268435456, 3]);
    same([44, 3, 268435456, 268435456, '', ''], $progress[count($progress) - 1], 'large download capped at 256 MiB');
    $receipts = new \ArrayObject();
    $page->on('downloadExported', static function (string $result, ...$details) use ($receipts): void {
        $receipts[] = $details;
    });
    $event(['export', 'saved', 'Download.txt', 7]);
    $event(['export', 'saved', '/private/file.pdf', 7]);
    $event(['export', 'saved', 'Download.bin', 268435456]);
    $event(['export', 'saved', 'Download.txt', 268435457]);
    $event(['export', 'cancel', 'Download.txt', 7]);
    $event(['export', 'deferred', 'Download.txt', 7]);
    same(
        [['Download.txt', 7], [], ['Download.bin', 268435456], [], [], []],
        $receipts->getArrayCopy(),
        'receipt is path-free, bounded and success-only',
    );
    $offers = new \ArrayObject();
    $removeOffer = $page->on('blockedLink', static function (string $url, bool $new) use ($offers): void {
        $offers[] = [$url, $new];
    });
    $link = ['blockedLink', 'https://example.invalid/', 'https://other.invalid/', true];
    WebKit::dispatch(1, false, json_encode($link));
    $event(['blockedLink', 'https://stale.invalid/', $link[2], true]);
    $event($link);
    $removeOffer();
    $event($link);
    same([[$link[2], true]], $offers->getArrayCopy(), 'only a current native refusal can offer a link for review');
    $actions = new \ArrayObject();
    $removeAction = $page->on('linkAction', static function (string $url, string $command) use ($actions): void {
        $actions[] = [$url, $command];
    });
    $chosen = ['linkAction', $link[1], $link[2], 'background'];
    $event($chosen);
    same([], $actions->getArrayCopy(), 'no selection during a load');
    $previous = 'https://previous.invalid/page';
    check(!($wk->onNavigate)($previous, false, false, false), 'document cannot choose another origin from history');
    check(($wk->onNavigate)($previous, false, false, false, true), 'native target may return to a different origin');
    $remove = $page->on('willNavigate', static fn(\MyPHP\NavigateEvent $e) => $e->preventDefault());
    check(
        !($wk->onNavigate)($previous, false, false, false, true),
        'the host may veto an authorized history traversal',
    );
    $remove();
    $event(['title', 'Test']);
    $event(['state', false, true, false]);
    $event(['finish']);
    WebKit::dispatch(1, false, json_encode($chosen));
    $event(['linkAction', $previous, $link[2], 'open']);
    $event(['linkAction', $link[1], 'file:///invalid', 'copy']);
    $event(['linkAction', $link[1], $link[2], 'unknown']);
    $event($chosen);
    $removeAction();
    $event($chosen);
    same([[$link[2], 'background']], $actions->getArrayCopy(), 'only a current native selection reaches linkAction');
    $event(['address', 'https://example.invalid/#next']);
    $event(['fail', 'https://example.invalid/other', -1200, 'TLS', 'NSURLErrorDomain']);
    $event(['fail', 'about:blank', -1200, 'Other', 'OtherDomain']);
    $event(['fail', 'about:blank', -1200, 'Legacy']);
    $event(['gone']);
    same(
        [
            ['state', true, false, false],
            ['commit', 'https://example.invalid/'],
            ['title', 'Test'],
            ['state', false, true, false],
            ['finish'],
            ['address', 'https://example.invalid/#next'],
            ['fail', 'https://example.invalid/other', -1200, 'TLS', 'NSURLErrorDomain'],
            ['fail', 'about:blank', -1200, 'Other', 'OtherDomain'],
            ['fail', 'about:blank', -1200, 'Legacy', null],
            ['gone', 'terminated'],
        ],
        $events,
        'ordered native events reach the public Page listeners; same-document change is not a commit',
    );
    same('https://example.invalid/#next', $page->url(), 'failure does not replace the document');
    check(!$page->isLoading() && $page->canGoBack() && !$page->canGoForward(), 'back is available');
    $event(['state', false, false, true]);
    check(!$page->canGoBack() && $page->canGoForward(), 'history can change without a load');
    check(!$page->trusts('https://example.invalid'), 'commit cannot grant trust');
    foreach ([
        fn() => new WebKit(onMessage: static fn() => null, isolated: true),
        fn() => new WebKit(scripts: ['1'], isolated: true),
        fn() => new WebKit(scriptless: true),
        fn() => new Page($win, $view, 0, 0, new PageOptions(allowsContentJavaScript: false), backendPage: $trusted),
        fn() => $wk->loadHTML('local', 'https://example.invalid'),
        fn() => $wk->loadURL("https://example.invalid/\0ignored"),
    ] as $unsupported) {
        try {
            $unsupported();
            check(false, 'unexpected isolated page option');
        } catch (Unsupported|\InvalidArgumentException) {
            check(true, 'reject bridge, scripts, HTML origin and embedded NUL before FFI');
        }
    }
    $html = new \ReflectionProperty(Page::class, 'html');
    $html->setValue($page, ['<title>Test</title>', '', false]);
    same(null, ($wk->htmlForReload)(), 'never reissue an uncommitted fixture');
    $event(['commit', 'about:blank']);
    same('<title>Test</title>', ($wk->htmlForReload)(), 'HTML available to a native reload ticket');
    try {
        $page->loadHTML('other', 'https://example.invalid/');
        check(false, 'invalid base reached WebKit');
    } catch (Unsupported) {
        same('<title>Test</title>', ($wk->htmlForReload)(), 'a rejected HTML base cannot replace the local source');
    }
    try {
        $page->loadURL("https://example.invalid/\0ignored");
        check(false, 'bad URL reached WebKit');
    } catch (\InvalidArgumentException) {
        same('<title>Test</title>', ($wk->htmlForReload)(), 'URL preflight did not discard the reload source');
    }
    $event(['state', true, false, false]);
    $event(['state', false, false, false]);
    same('<title>Test</title>', ($wk->htmlForReload)(), 'stop without commit keeps the original HTML');
    $event(['commit', 'about:blank']);
    same('<title>Test</title>', ($wk->htmlForReload)(), 'a second reload still has a source');
    $event(['commit', 'https://example.invalid/']);
    same(null, ($wk->htmlForReload)(), 'a replacement document never inherits local HTML');
    try {
        $page->findInPage('test');
        check(false, 'synchronous isolated find reached the bridge');
    } catch (Unsupported) {
        check(true, 'isolated find requires the async API');
    }
    foreach (["a\0b", "\xff"] as $invalid) {
        try {
            $page->findInPageAsync($invalid, static fn() => null);
            check(false, 'invalid query accepted');
        } catch (\InvalidArgumentException) {
            check(true, 'invalid query rejected before FFI');
        }
    }
    $answers = [];
    $answer = static function (\MyPHP\FindResult $result) use (&$answers): void {
        $answers[] = [$result->matches, $result->active];
    };
    $pending = $backend->getProperty('findCompletion');
    $backend->getProperty('findTicket')->setValue($wk, 8);
    $pending->setValue($wk, $answer);
    WebKit::dispatch(1, false, '["find",8,99,99]');
    $event(['find', 7, 3, 3]);
    same([], $answers, 'neither page JSON nor stale ticket can deliver a result');
    try {
        $page->findInPageAsync('x', $answer, new \MyPHP\FindOptions(findNext: true));
        check(false, 'advanced before first result');
    } catch (\LogicException) {
        check(true, 'wait for final find result before advancing');
    }
    $event(['find', 8, 3, 2]);
    $event(['find', 8, 3, 1]);
    same([[3, 2]], $answers, 'only one final result for this request');
    foreach ([['commit', 'about:blank'], ['gone']] as $change) {
        $pending->setValue($wk, $answer);
        $event($change);
        $event(['find', 8, 4, 1]);
        same([[3, 2]], $answers, 'late results cannot cross a document or process boundary');
    }
    $events = [];
    $event(['state', true, true, false]);
    WebKit::dispatch(1, false, '["gone"]');
    check($page->isLoading(), 'script JSON cannot terminate a process');
    $event(['gone']);
    same(
        [
            ['state', true,         true, false],
            ['state', false,        true, false],
            ['gone',  'terminated'],
        ],
        $events,
        'process loss settles loading before notifying listeners even without a final KVO event',
    );
    check(!$page->isLoading() && $page->canGoBack(), 'termination is not history removal');
    $wk->callAsync('return 42', static function ($value, $error): void {
        same(null, $value, 'no result for a lost page');
        same('myphp: the web content process terminated', $error, 'no evaluation until another commit');
    });
    $backend->getProperty('closed')->setValue($wk, true);
    $page->stopFindInPage();
    $wk->goForward();
    $wk->reload(true);
    foreach ([NAN, INF, -INF, 0.0, -0.5] as $invalid) {
        try {
            $page->setZoomFactor($invalid);
            check(false, 'invalid zoom accepted');
        } catch (\InvalidArgumentException) {
            check(true, 'invalid zoom rejected before FFI');
        }
    }
    $page->zoomIn();
    same(1.0, $page->zoomFactor(), 'closed pages neither send nor read zoom commands');
    check(!$wk->canGoForward(), 'closed handles neither claim history nor send commands');
} finally {
    $pages->setValue(null, $savedPages);
}

// The host is already retired here, so closing the PHP wrapper must not need an FFI call or a GC pass.
(static function () use ($backend, $win): void {
    $retired = $backend->newInstanceWithoutConstructor();
    $backend->getProperty('closed')->setValue($retired, true);
    $view = new \ReflectionClass(WebView::class)->newInstanceWithoutConstructor();
    $page = new Page($win, $view, 0, 0, new PageOptions(untrusted: true), backendPage: $retired);
    new \ReflectionProperty(WebView::class, 'page')->setValue($view, $page);
    $owner = \WeakReference::create($view);
    $wired = \WeakReference::create($page);
    $page->on('didFinishLoad', static fn() => $view->page());
    check($page->webView() === $view && $retired->onCommit !== null, 'wired page knows its active view');
    $page->destroy();
    $page->destroy();
    check($page->webView() === $view, 'a caller still holding the view sees the same object');
    unset($view);
    check($owner->get() === null && $page->webView() === null, 'a retired page releases its view and listener');
    unset($page);
    check($wired->get() === null, 'a retired WebKit backend does not retain the page through wire callbacks');
})();

$dir = dirname(__DIR__) . '/src/Platform/iOS';
$main = file_get_contents("$dir/launcher/main.m");
$nav = file_get_contents("$dir/launcher/WebNavigation.h");
check(
    str_contains($main, 'isolated ? nil : [MyphpWebBridge new]')
    && substr_count($nav, 'addScriptMessageHandler:') === 1
    && !str_contains($main, 'addScriptMessageHandler:')
    && str_contains($main, '!g_navigation[@(page_id)].isolated'),
    'launcher gates handler and script installation',
);
check(
    str_contains($nav, 'WKWebsiteDataStore.nonPersistentDataStore')
    && str_contains($nav, 'WKPermissionDecisionDeny')
    && !str_contains($nav, 'credentialForTrust'),
    'isolated native store, permission denial and system TLS',
);
check(
    str_contains($main, '[nav traverse:wv forward:action == 2]')
    && str_contains($nav, '[view goForward] : [view goBack]'),
    'host history commands use WebKit on this view',
);
check(
    str_contains($main, '[nav reload:wv fromOrigin:action == 4]')
    && str_contains($nav, '[view reloadFromOrigin] : [view reload]'),
    'normal and force reload use the WebKit view',
);
check(
    str_contains($nav, 'WKContentWorld.defaultClientWorld')
    && str_contains($nav, 'history.scrollRestoration')
    && !str_contains($nav, 'scrollTo('),
    'scroll policy read is isolated; no scripted scroll',
);
check(
    str_contains($main, '[nav stop:wv]') && str_contains($nav, '[view stopLoading]'),
    'native stopLoading and policy cancellation',
);
