<?php

declare(strict_types=1);

namespace MyPHP\Tests;

use MyPHP\Native\Build\AppImage;
use MyPHP\Native\Build\CefSdk;
use MyPHP\{PageOptions, WebEngine, WebViewOptions};
use MyPHP\Plugins\Chromium\{LocalPage, LocalSurface, PageEventKind, PageHandle, Preview, Runtime as ChromiumRuntime};
use MyPHP\UI\{Content, Context, Node};

$flat = static fn(string $src): string => (string) preg_replace(
    ['/\s+/', '/\(\s+/', '/\s+\)/', '/,\s*\]/', '/,\s*\)/', '/\(bool\)\s+/'],
    [' ', '(', ')', ']', ')', '(bool)'],
    $src,
);

// Ordinary CI runs no download or Chromium initialization.
same(
    'cef_binary_' . CefSdk::VERSION . '_macosarm64_minimal.tar.bz2',
    CefSdk::ARCHIVE,
    'CEF: archive identifies the exact platform and release',
);
same(
    'https://github.com/owner888/myphp/releases/download/cef-158.0.7-codecs-8/cef_binary_158.0.7-codecs-8_macosarm64_minimal.tar.bz2',
    CefSdk::URL,
    'CEF: pinned MyPHP GitHub Release codecs distribution',
);
check(preg_match('/^[a-f0-9]{64}$/D', CefSdk::SHA256) === 1, 'CEF: pinned SHA-256');
check(preg_match('/^[a-f0-9]{40}$/D', CefSdk::API_HASH) === 1, 'CEF: pinned macOS C API ABI');
foreach (['darwin', 'windows', 'linux', 'ios', 'android'] as $platform) {
    check(
        !AppImage::keepFrameworkFile('Native/Build/CefSdk.php', $platform),
        "CEF SDK tool excluded from $platform application images",
    );
    check(
        !AppImage::keepFrameworkFile('Native/Build/cef/helper-macos.cc', $platform),
        "CEF helper source excluded from $platform application images",
    );
    check(
        !AppImage::keepFrameworkFile('Native/Build/cef/host-macos.mm', $platform),
        "CEF smoke host source excluded from $platform application images",
    );
}
// The native test host must isolate its encryption identity and must not
// release C API references after transferring them to the browser runtime.
$host = (string) file_get_contents(__DIR__ . '/../src/Native/Build/cef/host-macos.mm');
check(
    CefSdk::API_VERSION >= 15600
    && str_contains($host, 'settings.keychain_service_name = keychainService.value;')
    && str_contains($host, 'settings.keychain_account_name = keychainAccount.value;')
    && str_contains($host, 'String keychainService(service), keychainAccount(account)'),
    'CEF: native uses explicit keychain identity, not Chromium defaults',
);
$runtimeSource = (string) file_get_contents(__DIR__ . '/../src/Plugins/Chromium/Runtime.php');
check(
    str_contains($runtimeSource, 'MyPHP CEF Probe Safe Storage')
    && str_contains($runtimeSource, 'keychainService: "$identifier Safe Storage"'),
    'CEF: smoke has its test identity; bundled app uses its own identifier',
);
check(
    str_contains($host, 'settings.root_cache_path = cache.value;')
    && str_contains($host, 'settings.cache_path = cache.value;')
    && str_contains($host, 'settings.persist_session_cookies = 1;'),
    'CEF: persistent remote profile uses Chromium native website and session-cookie storage',
);
check(
    str_contains($runtimeSource, "App::path(PathName::UserData) . '/Chromium'")
    && !str_contains($runtimeSource, "App::path(PathName::Cache) . '/Chromium'"),
    'CEF: bundled persistent data belongs in Application Support rather than evictable cache',
);
check(
    !str_contains($host, 'app->base.release') && !str_contains($host, 'client->base.release'),
    'CEF: app and client references are transferred, not double-released',
);
check(
    str_contains($host, 'settings.external_message_pump = 1;')
    && str_contains($host, 'on_schedule_message_pump_work')
    && str_contains($host, 'NSEventTrackingRunLoopMode')
    && str_contains($host, 'NSModalPanelRunLoopMode'),
    'CEF: native scheduler runs during live resize and modal loops',
);
$smoke = (string) file_get_contents(__DIR__ . '/cef_macos_smoke.php');
check(
    !str_contains($smoke, 'myphp_cef_pump()')
    && str_contains(
        $flat($smoke),
        'if (!$this->cyclePassed || $this->closing || $this->navigation && !$this->navPassed) { $this->scheduleTick(); }',
    ),
    'CEF: PHP does not drive the engine or poll a loaded page',
);
$tree = CefSdk::processTree(
    "1 0 4096 0.0 launchd\n30 1 10240 1.2 /Probe.app\n31 30 20480 0.5 /Probe Helper.app\n32 31 4096 0.1 /Probe Helper (Renderer).app\n40 1 99999 9.9 unrelated\n",
    30,
);
same([30, 31, 32], array_keys($tree), 'CEF: process snapshot includes only the test browser and descendants');
same(
    [20480, 0.5, '/Probe Helper.app'],
    [$tree[31]['rss'], $tree[31]['cpu'], $tree[31]['command']],
    'CEF: process snapshot preserves size, CPU and command with spaces',
);
// M1.1 uses two separate native-hole markers with stable identities. This
// exercises the same layout/hit-test path without loading Chromium in CI.
$left = new \stdClass();
$right = new \stdClass();
$showLeft = true;
$surface = static fn(object $marker) => Representable(static function (Context $c) use ($marker): Node {
    $n = $c->box(0, 0, 0);
    $n->webView = $marker;
    $n->self = Node::STRETCH;
    $n->focusable = true;
    return $n;
}, fills: true);
$view = function (Context $c) use ($left, $right, $surface, &$showLeft): void {
    Content::render(fn() => HStack(spacing: 0)(
        $showLeft ? $surface($left)->id('left') : null,
        $showLeft ? Divider()->id('separator') : null,
        $surface($right)->id('right'),
    ), $c);
};
$h = new Headless($view, 800, 400);
$h->frame();
$h->paint();
same(2, count($h->rt->webPlaces), 'CEF multi: two independent native holes');
same(
    [$left, $right],
    [$h->rt->webViewAt(100, 100), $h->rt->webViewAt(700, 100)],
    'CEF multi: pointer goes to the correct page',
);
$showLeft = false;
$h->frame();
$h->paint();
same(1, count($h->rt->webPlaces), 'CEF multi: closed page removes its hole');
same($right, $h->rt->webViewAt(100, 100), 'CEF multi: remaining page expands after sibling closes');
$rejected = false;
try {
    ChromiumRuntime::start('', '', '', '', '');
} catch (\RuntimeException $e) {
    $rejected = str_contains($e->getMessage(), 'Chromium');
}
check($rejected, 'CEF: typed runtime refuses an absent bundle or unsupported host before loading native code');
$rejected = false;
try {
    new PageHandle(\FFI::cdef(''), 0);
} catch (\RuntimeException $e) {
    $rejected = str_contains($e->getMessage(), 'Invalid Chromium page handle');
}
check($rejected, 'CEF: typed page rejects zero native handle');
check(
    !str_contains($smoke, 'FFI::cdef') && str_contains($smoke, 'ChromiumRuntime::start'),
    'CEF: smoke uses the reusable PHP runtime rather than its own FFI declarations',
);
same(
    [
        1,
        2,
        3,
        4,
        5,
        6,
        7,
        8,
        9,
        10,
        11,
        12,
        13,
        14,
        15,
        16,
        17,
        18,
        19,
        20,
        21,
        22,
        23,
        24,
        25,
        26,
        27,
        28,
        29,
        30,
        31,
        32,
    ],
    array_map(fn(PageEventKind $kind) => $kind->value, PageEventKind::cases()),
    'CEF: event ABI kind values',
);
check(
    str_contains($host, 'method("Storage.clearDataForOrigin")')
    && str_contains($host, 'current != origin')
    && str_contains($host, 'release(page->devToolsObserver);')
    && !str_contains($host, 'send_dev_tools_message('),
    'CEF: fixed origin cleanup only, with confirmation check and observer teardown',
);
// The top color (Arc's split panes): the top row of the screencast's frames, one a second at most, as acknowledging them a second on
// asks; no capture of a part of the page, which changes its viewport for the time of it and flashes the page.
preg_match_all('/topColorCall\\((?:page|held), "([A-Za-z.]+)"/', $host, $topMethods);
$topMethods = array_values(array_unique($topMethods[1]));
sort($topMethods);
same(
    ['Page.screencastFrameAck', 'Page.startScreencast', 'Page.stopScreencast'],
    $topMethods,
    'CEF: the top color by three fixed DevTools methods, from the screencast',
);
check(
    str_contains($host, 'if (name == "Page.screencastFrame") topColorFrame(state, params, size);')
    && str_contains($host, 'dispatch_time(DISPATCH_TIME_NOW, NSEC_PER_SEC)')
    && !str_contains($host, 'Page.captureScreenshot')
    && substr_count($host, 'Runtime.evaluate') === 3
    && str_contains($host, 'awaitKey("awaitPromise"), method("Runtime.evaluate");')
    && str_contains($host, 'devToolsCall(page, "Runtime.evaluate", now)'),
    'CEF: frames acknowledged a second on, no screenshot that flashes the page, no script run in it (the scripts are picture in picture\'s and the audible state\'s)',
);
check(
    str_contains($host, '            startTopColor(page);') && str_contains($host, 'page->topRequests = false;'),
    'CEF: a load starts the screencast again; a closing page stops reading',
);
check(
    str_contains(
        (string) file_get_contents(__DIR__ . '/../src/Plugins/Chromium/Runtime.php'),
        'int myphp_cef_top_color_requests(uint64_t, int);',
    )
    && str_contains($host, 'int myphp_cef_top_color_requests(uint64_t id, int enabled) {'),
    'CEF: top color requests exported and declared alike',
);
check(
    in_array('topColorChanged', \MyPHP\Page::EVENTS, true)
    && \MyPHP\Plugins\Chromium\PageEventKind::TopColor->value === 24,
    'CEF: topColorChanged is a page event, TopColor the 24th',
);
check(
    str_contains($host, 'if (page->overflow) return -2;') && str_contains($host, 'maxPending = 256'),
    'CEF: event queue overflow is bounded and explicit',
);
check(
    str_contains($host, 'if (eventsPending && eventWakeup)') && str_contains($host, 'eventWakeup = nullptr;'),
    'CEF: native wakeup only after pump and cleared at shutdown',
);
check(
    str_contains($host, 'CEF_RESULT_CODE_NORMAL_EXIT_PROCESS_NOTIFIED')
    && str_contains($runtimeSource, 'catch (AlreadyRunning $e)'),
    'CEF: forwarded singleton is a normal app exit',
);
$localPage = (string) file_get_contents(__DIR__ . '/../src/Plugins/Chromium/LocalPage.php');
$windowSource = (string) file_get_contents(__DIR__ . '/../src/Window.php');
check(
    !str_contains($localPage, 'App::wait(') && str_contains($localPage, 'closePage($this->page'),
    'CEF: page destruction never nests the Cocoa run loop',
);
check(
    str_contains($runtimeSource, 'private array $closingPages')
    && str_contains($runtimeSource, 'if ($pending[\'page\']->closed())'),
    'CEF: runtime retains pending pages until native acknowledgement',
);
check(
    str_contains($windowSource, 'deferChromiumClose()')
    && str_contains($windowSource, 'App::later($this->completeChromiumClose(...))'),
    'CEF: window close is deferred to later native turns',
);
check(
    preg_match('/\$this->deferredChromiumClose = true;[^}]*\$this->native->hide\(\);/s', $windowSource) === 1,
    'CEF: a window whose close waits for its pages is hidden at once, as Chrome\'s',
);
$binary = '/fixture/Browser.app/Contents/MacOS/Browser';
check(
    CefSdk::bundleRunning("/fixture/unrelated\n$binary\n", $binary),
    'CEF: running bundle executable is detected before replacement',
);
check(
    !CefSdk::bundleRunning(
        "/fixture/Browser Helper.app/Contents/MacOS/Browser Helper\n/other/Browser.app/Contents/MacOS/Browser\n",
        $binary,
    ),
    'CEF: unrelated copies/helpers do not match the bundle path',
);
same(
    42,
    CefSdk::bundleProcessId(" 41 /fixture/Browser Helper.app/Contents/MacOS/Browser Helper\n 42 $binary\n", $binary),
    'CEF: Ctrl+C targets only main bundle process',
);
same(
    null,
    CefSdk::bundleProcessId(" 43 /other/Browser.app/Contents/MacOS/Browser\n", $binary),
    'CEF: Ctrl+C never targets another bundle',
);
same(
    [
        '/usr/bin/open',
        '-W',
        '-n',
        '--stdout',
        '/fixture/out',
        '--stderr',
        '/fixture/err',
        '/fixture/My Browser.app',
        '--args',
        '--smoke',
        'two words',
    ],
    CefSdk::launchCommand('/fixture/My Browser.app', '/fixture/out', '/fixture/err', ['--smoke', 'two words']),
    'CEF: LaunchServices uses exact bundle, separate logs and preserved argument boundaries',
);
check(
    str_contains($host, '#if !defined(MYPHP_CEF_SMOKE)')
    && str_contains($host, 'if (fixtureKeychain) return 0;')
    && str_contains($host, '#if defined(MYPHP_CEF_SMOKE)'),
    'CEF: fixture keychain is not a production native build capability',
);
check(
    !str_contains($smoke, '->nextEvent()') && str_contains($smoke, '->onEvent('),
    'CEF: smoke consumes scheduled PHP events without polling native event queues',
);
same(WebEngine::System, new WebViewOptions()->engine, 'CEF: system WebView stays the default');
check(
    is_subclass_of(LocalPage::class, \MyPHP\Platform\Page::class)
    && is_subclass_of(LocalSurface::class, \MyPHP\Platform\WebView::class),
    'CEF: preview implements existing backend contracts',
);
$local = new WebViewOptions(
    url: 'data:text/html;charset=utf-8,fixture',
    page: new PageOptions(untrusted: true),
    engine: WebEngine::Chromium,
);
Preview::validate($local);
// A page with picture in picture on (PageOptions::$pictureInPicture, which a browser's tabs set) opens: refused, no tab opened.
Preview::validate(new WebViewOptions(
    url: 'data:text/html;charset=utf-8,fixture',
    page: new PageOptions(untrusted: true, pictureInPicture: true),
    engine: WebEngine::Chromium,
));
check(true, 'CEF: a page with picture in picture on is taken');
foreach ([
    new WebViewOptions(engine: WebEngine::Chromium),
    new WebViewOptions(
        url: 'https://example.invalid/',
        page: new PageOptions(untrusted: true),
        engine: WebEngine::Chromium,
    ),
    new WebViewOptions(page: new PageOptions(untrusted: true, preloadScript: 'fixture'), engine: WebEngine::Chromium),
] as $invalid) {
    $rejected = false;
    try {
        Preview::validate($invalid);
    } catch (\MyPHP\Platform\Unsupported) {
        $rejected = true;
    }
    check($rejected, 'CEF: preview rejects trusted/remote/preload options explicitly');
}
check(
    !ChromiumRuntime::allowsFixtureURL('file:///tmp/page.html')
    && !ChromiumRuntime::allowsFixtureURL('https://example.invalid/'),
    'CEF: local preview URL policy excludes files and remote documents',
);
check(
    ChromiumRuntime::allowsDocumentURL('https://example.com/', true)
    && ChromiumRuntime::allowsDocumentURL('http://example.com/', true)
    && !ChromiumRuntime::allowsDocumentURL('https://example.com/', false),
    'CEF: HTTP(S) requires explicit remote mode',
);
foreach ([
    'file:///fixture',
    'javascript:fixture',
    'https://user@example.invalid/',
    'https://',
    'https://example.invalid/ bad',
] as $url) {
    check(
        !ChromiumRuntime::allowsDocumentURL($url, true),
        'CEF: restricted remote mode rejects invalid/privileged/credential URLs',
    );
}
$remote = new WebViewOptions(
    url: 'https://example.com/',
    page: new PageOptions(untrusted: true),
    engine: WebEngine::Chromium,
);
Preview::validate($remote, true);
$named = new WebViewOptions(
    page: new PageOptions(untrusted: true),
    engine: WebEngine::Chromium,
    chromiumProfile: str_repeat('a', 32),
);
Preview::validate($named, true);
foreach ([
    [$named, false],
    [
        new WebViewOptions(
            page: new PageOptions(untrusted: true),
            engine: WebEngine::Chromium,
            chromiumProfile: '../Default',
        ),
        true,
    ],
] as [$options, $remoteEnabled]) {
    $rejected = false;
    try {
        Preview::validate($options, $remoteEnabled);
    } catch (\MyPHP\Platform\Unsupported) {
        $rejected = true;
    }
    check($rejected, 'CEF: named profile requires persistent remote runtime and opaque ID');
}
check(
    str_contains($host, 'on_request_context_initialized')
    && str_contains($host, 'context->is_sharing_with')
    && str_contains($host, 'if (profileId && !context) return 0;')
    && str_contains($host, 'releaseContext(entry.second.context)'),
    'CEF: verifies asynchronously initialized independent context, refuses fallback, releases registry before shutdown',
);
$privateFixture = new \ReflectionClass(\MyPHP\Plugins\Chromium\PrivateProfile::class)->newInstanceWithoutConstructor(); // options validation only, no live context
foreach ([
    new WebViewOptions(
        page: new PageOptions(untrusted: true),
        engine: WebEngine::Chromium,
        chromiumPrivate: $privateFixture,
    ),
    new WebViewOptions(
        page: new PageOptions(untrusted: true),
        engine: WebEngine::Chromium,
        chromiumProfile: str_repeat('a', 32),
        chromiumPrivate: $privateFixture,
    ),
] as $index => $options) {
    $rejected = false;
    try {
        Preview::validate($options, $index === 1);
    } catch (\MyPHP\Platform\Unsupported) {
        $rejected = true;
    }
    check(
        $rejected,
        'CEF: private context cannot be used in local-only mode or combined with a named persistent profile',
    );
}
check(
    str_contains($host, 'state.ephemeral ? utf8(actual).empty()')
    && str_contains($host, 'if (!ephemeral)')
    && str_contains($host, 'entry.second->privateContext && entry.second->contextId == id')
    && str_contains($runtimeSource, '$this->privateClosing'),
    'CEF: private context verifies empty path, waits for page release and is not a persistent profile',
);
$rejected = false;
try {
    ChromiumRuntime::start('', '', '', '', '', fixtureKeychain: true, remote: true);
} catch (\RuntimeException $e) {
    $rejected = str_contains($e->getMessage(), 'real keychain');
}
check($rejected, 'CEF: remote mode can never use the synthetic fixture keychain');
check(
    str_contains($host, 'client->get_request_handler = requestHandler;')
    && str_contains($host, 'handler->on_before_popup'),
    'CEF: native preview enforces URL policy and blocks popups',
);
check(
    str_contains($host, 'CEF_PERMISSION_RESULT_DENY')
    && str_contains($host, 'handler->on_file_dialog')
    && str_contains($host, 'page->permissionRequests'),
    'CEF: permissions and file chooser default deny/explicit opt-in',
);
check(
    str_contains($host, 'disable-chrome-login-prompt')
    && str_contains($host, 'handler->get_auth_credentials')
    && str_contains($host, 'std::lock_guard lock(page->authMutex)')
    && str_contains($host, 'publishAuth(std::shared_ptr<PageState> page')
    && str_contains($host, 'pending.navigation != page->authNavigation'),
    'CEF: IO challenge routed to UI with bounded ownership and navigation epoch',
);
check(
    str_contains($host, 'handler->on_certificate_error')
    && str_contains($host, 'release(ssl); release(callback); release(source); return 0;')
    && str_contains($host, 'callback->select(callback, nullptr)'),
    'CEF: strict TLS rejection and no uncontrolled client certificate selector',
);
check(
    str_contains($host, 'mode == FILE_DIALOG_OPEN || mode == FILE_DIALOG_OPEN_MULTIPLE')
    && str_contains($host, '!S_ISREG(st.st_mode)')
    && str_contains($host, 'page->fileSelection->origin != mainOrigin(page)'),
    'CEF: only opt-in regular-file selection, no save/folder or stale-origin response',
);
check(
    str_contains($host, 'myphp_cef_test_file_input_click')
    && str_contains($smoke, 'clickSyntheticFileInput($page)')
    && str_contains($host, 'url != origin + "upload"'),
    'CEF: smoke-only fixed loopback file-input click',
);
check(
    method_exists(\MyPHP\Page::class, 'setFileSelectionHandler')
    && method_exists(\MyPHP\Page::class, 'setAuthHandler')
    && property_exists(\MyPHP\AuthRequest::class, 'origin'),
    'CEF: typed auth and explicit file-selection APIs',
);
same(
    [0, 1, 2],
    array_map(fn(\MyPHP\PermissionDecision $decision) => $decision->value, \MyPHP\PermissionDecision::cases()),
    'CEF: permission decision ABI distinguishes dismissal',
);
// A prompt the host answers itself is told to the app's log with its reasons: the app is not asked, and nothing else said why a page's request failed.
check(
    str_contains(
        $host,
        'StatusMessage, PermissionRefused, Focus,',
    )
    && \MyPHP\Plugins\Chromium\PageEventKind::PermissionRefused->value === 21
    && str_contains($host, 'page->post({PermissionRefused, why, static_cast<int>(mask), origin});')
    && str_contains(
        $host,
        'enum PermissionRefusal { RefusedOff = 1, RefusedBusy = 2, RefusedOrigin = 4, RefusedNotMain = 8, RefusedKinds = 16 };',
    ),
    'CEF: a permission prompt answered without the app posts why, with the kinds asked and the origin',
);
// Page's 'focus' (Electron's webContents 'focus'): the host's focus handler posts Focus, the ABI's 22nd event, as the browser gets
// the focus; LocalPage hands it on, Page emits it.
check(
    str_contains(
        $host,
        'PermissionRefused, Focus, MouseDown,',
    )
    && \MyPHP\Plugins\Chromium\PageEventKind::Focus->value === 22
    && str_contains($host, 'client->get_focus_handler = focusHandler;')
    && str_contains($host, 'handler->on_got_focus')
    && str_contains($host, 'page->post({Focus,'),
    'CEF: the browser getting the focus is posted as Focus',
);
$focusPage = new \ReflectionClass(\MyPHP\Plugins\Chromium\LocalPage::class)->newInstanceWithoutConstructor();
$focused = 0;
$focusPage->onFocus = function () use (&$focused): void {
    $focused++;
};
new \ReflectionMethod($focusPage, 'dispatch')->invoke(
    $focusPage,
    new \MyPHP\Plugins\Chromium\PageEvent(\MyPHP\Plugins\Chromium\PageEventKind::Focus, 0, 0, '', ''),
);
same(1, $focused, 'CEF: a Focus event reaches the page\'s focus handler');
check(
    ChromiumRuntime::webStoreItems() === null
    && !ChromiumRuntime::manageWebStoreItem(null, str_repeat('a', 32), 'enable')
    && !ChromiumRuntime::loadBundledBlocker()
    && ChromiumRuntime::bundledBlockerPolicy(null, str_repeat('0', 32), true, []) === false,
    'CEF: store and component management fail closed without a live engine',
);
$bridgePatch = (string) file_get_contents(__DIR__ . '/../scripts/cef-patches/0003-native-extension-installers.patch');
check(
    str_contains($bridgePatch, 'extension->from_webstore()')
    && str_contains($bridgePatch, 'ManifestLocation::kInternal')
    && str_contains($bridgePatch, 'GetDisableReasons(id) != extensions::DisableReasonSet{reason}')
    && str_contains($bridgePatch, 'MustRemainInstalled')
    && str_contains($bridgePatch, 'contents->GetLastCommittedURL() != ext->GetResourceURL("background.html")')
    && str_contains($bridgePatch, 'contents->GetPrimaryPage(), &target, &target'),
    'CEF: registry excludes components, respects disable reasons and targets the exact background origin',
);
$installCompletion = new \ReflectionProperty(\MyPHP\Plugins\Chromium\LocalPage::class, 'webStoreCompletion');
$installResults = [];
$installCompletion->setValue($focusPage, static function (?bool $ok) use (&$installResults): void {
    $installResults[] = $ok;
});
$cancelledStore = new \MyPHP\Plugins\Chromium\PageEvent(PageEventKind::WebStoreInstallFinished, -1, 0, '', '');
$dispatch = new \ReflectionMethod($focusPage, 'dispatch');
$dispatch->invoke($focusPage, $cancelledStore);
$dispatch->invoke($focusPage, $cancelledStore);
same([null], $installResults, 'CEF: store cancellation completes once and is not a success');
check(
    in_array('focus', \MyPHP\Page::EVENTS, true)
    && str_contains(
        (string) file_get_contents(__DIR__ . '/../src/Page.php'),
        "\$w->onFocus = fn() => \$this->emit('focus');",
    ),
    "Page: Chromium's Focus is the page's 'focus' event",
);
// Page's 'mouseDown' (an NSView's mouseDown, Nook's web view making its pane the active one): one local monitor of the app's mouse
// presses, installed with the first page and taken away at shutdown, posts MouseDown, the ABI's 23rd event, to the page whose view
// the press hit, and lets the press go on to it; LocalPage hands it on, Page emits it.
check(
    \MyPHP\Plugins\Chromium\PageEventKind::MouseDown->value === 23
    && str_contains(
        $host,
        'addLocalMonitorForEventsMatchingMask:(NSEventMaskLeftMouseDown | NSEventMaskRightMouseDown',
    )
    && str_contains($host, '![hit isDescendantOf:page->parent]) continue;')
    && str_contains($host, 'if (!release) page->post({MouseDown, 0, 0, {}, {}});')
    && str_contains($host, 'return event;')
    && str_contains($host, "    watchMouseDowns();\n    NSView* host = (__bridge NSView*)container;")
    && str_contains($host, '[NSEvent removeMonitor:mouseDownWatcher]'),
    'CEF: a mouse press in a page is posted to it as MouseDown, and goes on to the page',
);
check(
    str_contains($host, '| NSEventMaskOtherMouseDown | NSEventMaskLeftMouseUp | NSEventMaskKeyDown)'),
    'CEF: the click-hint monitor leaves mouse-move and dragged samples to Chromium',
);
$pressed = 0;
$focusPage->onMouseDown = function () use (&$pressed): void {
    $pressed++;
};
new \ReflectionMethod($focusPage, 'dispatch')->invoke(
    $focusPage,
    new \MyPHP\Plugins\Chromium\PageEvent(\MyPHP\Plugins\Chromium\PageEventKind::MouseDown, 0, 0, '', ''),
);
same([1, 1], [$pressed, $focused], 'CEF: a MouseDown event reaches the page\'s mouseDown handler, not its focus one');
// Page's 'renderProcessGone' (Electron's render-process-gone): the request handler posts Gone, the ABI's 25th event, with the reason
// in Electron's words, and drops the prompts the page's process asked; LocalPage hands it on, Page emits it.
// A new page's empty document, which can start loading after the download its first navigation turned into was approved,
// keeps the approval (a download typed into a new tab was lost to it); a download that does not start says why.
check(
    str_contains(
        $host,
        "if (frameURL(frame) != \"about:blank\") {\n                if (!page->approvedDownloadURL.empty())",
    )
    && str_contains($host, 'NSLog(@"MyPHP CEF: download not started: approved=%d')
    && str_contains($host, 'NSLog(@"MyPHP CEF: download refused: requests=%d'),
    'CEF: a new page\'s empty document keeps the download approval; a download not started is logged',
);
// A download's quarantine mark names the app, as Safari's and Chrome's do; Chromium's own mark, kept, leaves the name out.
check(
    str_contains($host, 'mark.insert(second + 1, agent.UTF8String);')
    && str_contains($host, '(__bridge NSString*)kLSQuarantineAgentNameKey: agent,'),
    'CEF: a download\'s quarantine mark names the app',
);
// A page in fullscreen (a video's double click) covers the window, full screen, as Chrome and Arc show it; the app's layout
// waits until it leaves, a page the app hides leaves, and the window leaving full screen takes the page out.
check(
    str_contains($host, 'if (fullscreen) enterPageFullscreen(page); else leavePageFullscreen(page);')
    && str_contains($host, '[container addSubview:page->parent positioned:NSWindowAbove relativeTo:nil];')
    && str_contains($host, 'if (page->fullscreenWindow) [window toggleFullScreen:nil];')
    && str_contains($host, 'if (width <= 0 || height <= 0 || cw <= 0 || ch <= 0) exitPageFullscreen(page);')
    && str_contains($host, 'addObserverForName:NSWindowWillExitFullScreenNotification')
    && substr_count($host, 'leavePageFullscreen(page);') >= 3,
    'CEF: a page in fullscreen covers the full-screen window and goes back when it leaves',
);
// Picture in picture: the video picked as Nook picks it, asked for through DevTools with the user gesture it needs; an
// automatic request leaves a feed's video alone; a refusal is logged.
$pageSource = (string) file_get_contents(__DIR__ . '/../src/Page.php');
check(
    str_contains($runtimeSource, 'int myphp_cef_picture_in_picture(uint64_t, const char*);')
    && str_contains($host, 'int myphp_cef_picture_in_picture(uint64_t id, const char* script) {')
    && str_contains($host, '!params->set_bool(params, &gestureKey.value, 1)')
    && str_contains($pageSource, 'if ($auto && refuses(v)) return false;')
    && str_contains(
        $pageSource,
        'const refuses = v => !playing(v) || v.muted || v.volume === 0 || v.loop || v.videoHeight > v.videoWidth;',
    )
    && str_contains($host, 'NSLog(@"MyPHP CEF: picture in picture refused: %s"'),
    'CEF: picture in picture of the video a person is watching, with a user gesture',
);
// Whether a page plays sound (Page::isAudible, audibleChanged), as WebKit's _isPlayingAudio: while listened to, the page's
// script tells through a DevTools binding whether a video or a sound plays audibly; a new document starts silent.
check(
    \MyPHP\Plugins\Chromium\PageEventKind::Audible->value === 26
    && str_contains($runtimeSource, 'int myphp_cef_audible_requests(uint64_t, int);')
    && str_contains($host, 'int myphp_cef_audible_requests(uint64_t id, int enabled) {')
    && str_contains($host, 'devToolsCall(page, "Runtime.addBinding", binding)')
    && str_contains($host, '!m.paused && !m.ended && !m.muted && m.volume > 0 && m.readyState >= 2')
    && str_contains($host, 'tellAudible(page, false); // the new document')
    && str_contains($host, "startAudible(page);\n            runAudibleScript(page);")
    && str_contains(
        (string) file_get_contents(__DIR__ . '/../src/Page.php'),
        "\$audibleRequests = \$chromium && \$event === 'audibleChanged';",
    ),
    'CEF: a page tells whether it plays sound while audibleChanged is listened to',
);
check(
    str_contains($host, 'client->get_keyboard_handler = keyboardHandler;')
    && str_contains(
        $host,
        'page->fullscreen && event->type == KEYEVENT_RAWKEYDOWN && event->windows_key_code == 0x1B && !event->modifiers',
    ),
    'CEF: Esc takes a page out of fullscreen',
);
// No HTTPS-Upgrades and no HTTPS-First Mode: an http address loads over http. HTTPS-First's warning is Chrome's window's
// dialog, which a CEF page lacks (the page was left on ERR_BLOCKED_BY_CLIENT); an upgrade's fallback crashed CEF's network thread.
check(
    str_contains(
        $host,
        'const std::string off = "HttpsUpgrades,HttpsFirstBalancedMode,HttpsFirstModeV2ForEngagedSites,HttpsFirstModeV2ForTypicallySecureUsers";',
    )
    && !str_contains($host, 'https_only_mode'),
    'CEF: HTTPS-Upgrades and HTTPS-First Mode are off, by features, no profile\'s preference written',
);
// Password manager bridge (M5.4 / CEF-49): dynamic dlsym bridge + per-profile prefs + macOS LAContext re-auth.
check(
    str_contains($host, 'myphp_cef_bridge_password_version')
    && str_contains($host, 'myphp_cef_bridge_password_set_callbacks')
    && str_contains($host, 'dlopen(libraryPath, RTLD_LAZY | RTLD_NOLOAD)')
    && str_contains($host, 'credentials_enable_service')
    && str_contains($host, 'credentials_enable_autosignin')
    && str_contains($host, 'LAPolicyDeviceOwnerAuthentication')
    && str_contains($host, 'page->privateContext || !page->passwordRequests'),
    'CEF: native host wires password manager bridge, profile prefs, private guard, and LAContext auth',
);
check(
    is_file(__DIR__ . '/../scripts/chromium-patches/0002-password-manager-embedder-hooks.patch')
    && is_file(__DIR__ . '/../scripts/cef-patches/0002-password-manager-bridge.patch'),
    'CEF: password manager Chromium and CEF patches are present for codecs-3 rebuild',
);
$pwEntry = \MyPHP\Plugins\Chromium\PasswordEntry::fromArray([
    'url' => 'https://login.example.com/signin',
    'signonRealm' => 'https://login.example.com/',
    'username' => 'alice',
    'password' => 'secret-pass',
    'note' => 'work',
    'blockedByUser' => false,
]);
same('login.example.com', $pwEntry->host(), 'CEF: PasswordEntry extracts lowercase host');
check(strlen($pwEntry->key()) === 64, 'CEF: PasswordEntry produces stable sha256 key');
same(
    \MyPHP\PasswordPromptDecision::SAVE,
    \MyPHP\PasswordPromptDecision::save('alice', 'p')->action,
    'CEF: PasswordPromptDecision::save',
);
same(
    \MyPHP\PasswordPromptDecision::NEVER,
    \MyPHP\PasswordPromptDecision::never()->action,
    'CEF: PasswordPromptDecision::never',
);
same(
    \MyPHP\PasswordPromptDecision::DISMISS,
    \MyPHP\PasswordPromptDecision::dismiss()->action,
    'CEF: PasswordPromptDecision::dismiss',
);
same(
    false,
    \MyPHP\Plugins\Chromium\Passwords::isSupported(),
    'CEF: Passwords::isSupported() is false when runtime inactive',
);
// A page's context menu says the app's language: the host's English words are as many as its MenuLabel and the runtime's keys,
// each key one of MyPHP's strings in every language; an image, a video and a sound are saved as a link is.
preg_match('/std::vector<std::string> menuLabels = \{(.*?)\};/s', $host, $menuWords);
preg_match('/enum MenuLabel \{(.*?)MenuLabelCount \};/s', $host, $menuEnum);
$menuKeys = \MyPHP\Plugins\Chromium\Runtime::MENU_LABELS;
$wordCount = preg_match_all('/"[^"]+"/', $menuWords[1] ?? '');
$enumCount = count(array_filter(array_map('trim', explode(',', $menuEnum[1] ?? ''))));
$untranslated = [];
foreach (\MyPHP\L10n::languages() as $lang) {
    foreach ($menuKeys as $key) {
        if (\MyPHP\L10n::catalog()->message($lang, $key) === null) {
            $untranslated[] = "$lang: $key";
        }
    }
}
same(
    [26, 26, 26, [], 34],
    [$wordCount, $enumCount, count($menuKeys), $untranslated, count(\MyPHP\L10n::languages())],
    'CEF: the context menu\'s words, as many in host and runtime, each in every language',
);
check(
    str_contains($host, 'case SaveImage: if (params->get_media_type(params) == CM_MEDIATYPE_IMAGE) save(')
    && str_contains($host, 'case SaveMedia: if (media(params)) save(')
    && str_contains($host, 'if (imageURL && saves) menuItem(model, SaveImage, LSaveImage);')
    && str_contains($host, 'int myphp_cef_set_menu_labels(const char* labels) {'),
    'CEF: Save Image, Video and Audio As… download as Save Link As… does',
);
// The menu's words are told once the app is ready: before, the language is not known yet and the menu said English.
check(
    str_contains(
        $flat($runtimeSource),
        'if (App::isReady()) { $runtime->sayMenu(); } else { App::onReady(static function (): void { self::$active?->sayMenu(); }); }',
    ),
    'CEF: the context menu says the language the app shows once it is ready',
);
check(
    \MyPHP\Plugins\Chromium\PageEventKind::Gone->value === 25
    && str_contains($host, 'handler->on_render_process_terminated')
    && str_contains(
        $host,
        "cancelPermission(page); cancelFileSelection(page);\n        page->post({Gone, code, 0, {}, terminationReason(status)});",
    ),
    'CEF: a page\'s process ending is posted as Gone',
);
preg_match('/std::string terminationReason\(cef_termination_status_t status\) \{(.*?)\n\}/s', $host, $reasons);
preg_match_all('/return "([a-z-]+)";/', $reasons[1] ?? '', $reasonWords);
same(
    ['killed', 'crashed', 'oom', 'launch-failed', 'integrity-failure', 'abnormal-exit'],
    $reasonWords[1],
    'CEF: the reasons are Electron\'s render-process-gone reasons',
);
$gone = [];
$focusPage->onGone = function (string $reason) use (&$gone): void {
    $gone[] = $reason;
};
new \ReflectionMethod($focusPage, 'dispatch')->invoke(
    $focusPage,
    new \MyPHP\Plugins\Chromium\PageEvent(\MyPHP\Plugins\Chromium\PageEventKind::Gone, 11, 0, '', 'crashed'),
);
same(['crashed'], $gone, 'CEF: a Gone event reaches the page\'s onGone with its reason');
check(
    in_array('renderProcessGone', \MyPHP\Page::EVENTS, true)
    && str_contains(
        (string) file_get_contents(__DIR__ . '/../src/Page.php'),
        "\$w->onGone = fn(string \$reason) => \$this->emit('renderProcessGone', \$reason);",
    ),
    "Page: Chromium's Gone is the page's 'renderProcessGone' event",
);
check(
    in_array('mouseDown', \MyPHP\Page::EVENTS, true)
    && str_contains(
        (string) file_get_contents(__DIR__ . '/../src/Page.php'),
        "\$w->onMouseDown = fn() => \$this->emit('mouseDown');",
    ),
    "Page: Chromium's MouseDown is the page's 'mouseDown' event",
);
same(
    [
        ['another request is waiting, or the page\'s events overflowed'],
        ['the origin is not the main page\'s', 'a kind the host does not pass on'],
        ['reason 0'],
    ],
    [
        \MyPHP\Plugins\Chromium\LocalPage::permissionRefusals(2),
        \MyPHP\Plugins\Chromium\LocalPage::permissionRefusals(8 | 16),
        \MyPHP\Plugins\Chromium\LocalPage::permissionRefusals(0),
    ],
    'CEF: the log names each reason',
);
check(
    str_contains($host, 'frame->is_main(frame)') && str_contains($host, 'origin == mainOrigin(page)'),
    'CEF: only secure main-origin prompts are offered, media from the main frame',
);
// A page with frames is asked about as any other: Chromium names the main page for a frame it handed the permission to, and counts a
// prompt nobody saw as dismissed by the user (three, and the site is not asked again for a week).
check(
    !str_contains($host, 'get_frame_count')
    && !str_contains($host, 'RefusedFrames')
    && !str_contains($host, 'CEF_PERMISSION_RESULT_DISMISS : CEF_PERMISSION_RESULT_DENY'),
    'CEF: neither a generic permission prompt nor a file chooser is refused, nor a waiting one cancelled, for the page having frames',
);
check(
    str_contains($host, 'AVAuthorizationStatusAuthorized')
    && str_contains($host, 'requestAccessForMediaType:type')
    && str_contains($host, 'authorizeMediaPermission(std::shared_ptr<PageState> page'),
    'CEF: media allow requires real macOS authorization, native async ownership',
);
check(
    str_contains($host, 'CEF_CONTENT_SETTING_VALUE_DEFAULT')
    && str_contains($host, 'other->contextId == page->contextId')
    && str_contains($host, 'PermissionCanceled'),
    'CEF: reset only current origin/context, cancels pending sibling decisions',
);
// Local Network Access: the two permissions Chromium 145 split it into reach the handler as the other four do, and are read and reset with them.
$pageHandle = (string) file_get_contents(__DIR__ . '/../src/Plugins/Chromium/PageHandle.php');
check(
    str_contains($host, 'LocalNetwork = 16, LoopbackNetwork = 32')
    && str_contains($host, '| CEF_PERMISSION_TYPE_LOCAL_NETWORK | CEF_PERMISSION_TYPE_LOOPBACK_NETWORK;')
    && str_contains(
        $host,
        '((mask & CEF_PERMISSION_TYPE_LOCAL_NETWORK) ? LocalNetwork : 0) | ((mask & CEF_PERMISSION_TYPE_LOOPBACK_NETWORK) ? LoopbackNetwork : 0)',
    ),
    'CEF: a prompt for the local network or for this device is one the handler may be asked about',
);
check(
    str_contains($host, 'case LocalNetwork: return CEF_CONTENT_SETTING_TYPE_LOCAL_NETWORK;')
    && str_contains($host, 'case LoopbackNetwork: return CEF_CONTENT_SETTING_TYPE_LOOPBACK_NETWORK;')
    && str_contains(
        $host,
        'for (int kind : {Camera, Microphone, Geolocation, Notifications, LocalNetwork, LoopbackNetwork})',
    ),
    'CEF: the two network permissions are read and reset as site settings with the other four',
);
same(
    ['local-network', 'loopback-network'],
    [\MyPHP\PermissionRequest::LOCAL_NETWORK, \MyPHP\PermissionRequest::LOOPBACK_NETWORK],
    'CEF: the network permissions under the names pages know them by',
);
foreach (['PageHandle' => $pageHandle, 'LocalPage' => $localPage] as $name => $source) {
    check(
        (bool) preg_match(
            '/16 => \\\\?(?:MyPHP\\\\)?PermissionRequest::LOCAL_NETWORK, 32 => \\\\?(?:MyPHP\\\\)?PermissionRequest::LOOPBACK_NETWORK\]/',
            $flat($source),
        ),
        "CEF: $name names the host's bits 16 and 32",
    );
}
check(
    str_contains($localPage, '($e->code & ~63) !== 0') && CefSdk::API_VERSION >= 15000,
    'CEF: a request with a bit the host does not send is denied; the SDK\'s API has the split permissions (15000)',
);
// Chromium features an app turns on reach the browser process's command line, after those it has.
check(
    str_contains($host, 'std::getenv("MYPHP_CEF_ENABLE_FEATURES")')
    && str_contains($host, 'String sw("enable-features");')
    && str_contains($host, 'commandLine->get_switch_value(commandLine, &sw.value)')
    && str_contains($host, 'before.empty() ? std::string(features) : before + "," + features'),
    'CEF: MYPHP_CEF_ENABLE_FEATURES is added to --enable-features, keeping what the command line names',
);
// A PDF shows: Chromium's own viewer may load in a frame under the PDF's document, and nothing else that is not HTTP(S) may.
check(
    str_contains($host, 'url.rfind("chrome-extension://mhjfbmdgcfjbbpaeojofohoefgiehjai/", 0) == 0')
    && str_contains($host, 'allowedDocument(url) || (frame && !frame->is_main(frame) && pdfViewerURL(url))')
    && str_contains($host, '(!allowedResource(url) && !pdfViewerResource(url)) ||')
    && substr_count($host, 'chrome-extension://') === 1
    && substr_count($host, 'pdfViewerURL(url)') === 2,
    'CEF: the PDF viewer\'s page is a document only of a frame that is not the main one; its files and chrome://resources load; no other extension or chrome: address is let in',
);
check(
    str_contains($host, 'if (!ready || ![NSThread isMainThread] || !url || !allowedDocument(url)')
    && str_contains($host, '|| !url || !allowedDocument(url)) return 0;'),
    'CEF: an app still navigates a page to HTTP(S) only',
);
// An app downloads an address for the user (Page::downloadURL): HTTP(S) only, while it answers download requests, approved once.
check(
    str_contains(
        $host,
        "int myphp_cef_download_url(uint64_t id, const char* url) {\n    auto page = findPage(id);\n    if (!remoteEnabled || !page || !page->browser || page->closing || page->closed || !url || !page->downloadRequests.load() || !menuURL(url)) return 0;",
    )
    && (bool) preg_match(
        '/page->approvedDownloadURL = url;\s+String address\(url\); host->start_download\(host, &address\.value\); release\(host\);\s+return 1;/',
        $host,
    ),
    'CEF: downloadURL starts a download of an HTTP(S) address on a page that answers download requests, approving that address once',
);
check(
    str_contains(
        (string) file_get_contents(__DIR__ . '/../src/Plugins/Chromium/Runtime.php'),
        'int myphp_cef_download_url(uint64_t, const char*);',
    )
    && str_contains(
        $flat($pageHandle),
        '$this->requireHttpURL($url); return (bool)$this->ffi->myphp_cef_download_url($this->activeId(), $url);',
    )
    && str_contains(
        $flat($localPage),
        'if ($this->closed || !$this->page->downloadURL($url)) { throw new RuntimeException(',
    )
    && method_exists(\MyPHP\Page::class, 'downloadURL'),
    'CEF: Page::downloadURL reaches the host through the page handle, and a refusal throws',
);
// The viewer without its toolbar, for an app with PDF controls of its own: a PDF's address loads again with "toolbar=0".
check(
    str_contains($host, 'std::getenv("MYPHP_CEF_HIDE_PDF_TOOLBAR")')
    && str_contains(
        $host,
        'hidesPdfToolbar() && httpURL(url) && pdfAddress(url) && url.find("toolbar=") == std::string::npos',
    )
    && (bool) preg_match(
        '/if \(method == "GET"\) \{[^\n]*\n\s+String address\(withoutPdfToolbar\(url\)\.c_str\(\)\);\s+frame->load_url\(frame, &address\.value\);\s+release\(request\); release\(frame\); release\(source\);\s+return 1;/',
        $host,
    ),
    'CEF: asked to, the host cancels a main-frame GET to a PDF\'s address and loads it with the viewer\'s toolbar parameter, once',
);
/** withoutPdfToolbar and pdfAddress, as the host has them. */
$withoutPdfToolbar = static function (string $url): string {
    $hash = strpos($url, '#');
    if ($hash === false) {
        return $url . '#toolbar=0';
    }
    $fragment = substr($url, $hash + 1);
    if ($fragment === '') {
        return $url . 'toolbar=0';
    }
    if (!str_contains($fragment, '=')) {
        return substr($url, 0, $hash + 1) . 'nameddest=' . $fragment . '&toolbar=0';
    }
    return $url . '&toolbar=0';
};
check(
    str_contains($host, 'if (hash == std::string::npos) return url + "#toolbar=0";')
    && str_contains($host, 'if (fragment.empty()) return url + "toolbar=0";')
    && str_contains(
        $host,
        'if (fragment.find(\'=\') == std::string::npos) return url.substr(0, hash + 1) + "nameddest=" + fragment + "&toolbar=0";',
    )
    && str_contains($host, 'return url + "&toolbar=0";'),
    'CEF: the parameter is added to the fragment: alone, after other parameters, or after a bare name made a named destination',
);
same(
    [
        'https://a.example/x.pdf#toolbar=0',
        'https://a.example/x.pdf?v=1#page=3&toolbar=0',
        'https://a.example/x.pdf#nameddest=intro&toolbar=0',
        'https://a.example/x.pdf#toolbar=0',
    ],
    array_map($withoutPdfToolbar, [
        'https://a.example/x.pdf',
        'https://a.example/x.pdf?v=1#page=3',
        'https://a.example/x.pdf#intro',
        'https://a.example/x.pdf#',
    ]),
    'CEF: the addresses that rule gives',
);
check(
    str_contains($smoke, 'verifyRestored') && str_contains($smoke, 'CEF permission smoke passed'),
    'CEF: real permission lifecycle smoke',
);
foreach ([0.25, 0.8, 1.0, 1.25, 2.0, 5.0] as $factor) {
    check(
        abs(PageHandle::zoomFactor(PageHandle::zoomLevel($factor)) - $factor) < 0.00001,
        'CEF: zoom factor/level round trip',
    );
}
check(
    in_array('loadingChanged', \MyPHP\Page::EVENTS, true),
    'CEF: public Page exposes loading/history transition event',
);
check(
    in_array('addressChanged', \MyPHP\Page::EVENTS, true),
    'CEF: public Page exposes main-frame address notifications separately from commit',
);
check(in_array('newTabRequested', \MyPHP\Page::EVENTS, true), 'CEF: public Page exposes opt-in URL-only tab request');
$tabEventPage = new \ReflectionClass(LocalPage::class)->newInstanceWithoutConstructor();
$tabEventDispatch = new \ReflectionMethod(LocalPage::class, 'dispatch');
$tabEventFlags = [];
$tabEventPage->onNewTab = static function (string $url, bool $background, bool $plainClick) use (
    &$tabEventFlags,
): void {
    $tabEventFlags[] = [$background, $plainClick];
};
foreach ([0, 1, 2] as $flags) {
    $tabEventDispatch->invoke($tabEventPage, new \MyPHP\Plugins\Chromium\PageEvent(
        PageEventKind::NewTab,
        0,
        $flags,
        'https://example.com/',
        '',
    ));
}
same([[false, false], [true, false], [false, true]], $tabEventFlags, 'CEF: click hint does not change tab disposition');
check(method_exists(\MyPHP\Page::class, 'findInPageAsync'), 'CEF: public async find uses native results');
check(
    str_contains($smoke, 'CefFindScrollSmoke')
    && str_contains($smoke, 'scrollY>1000')
    && str_contains($smoke, "'Find scroll bottom'")
    && str_contains($smoke, 'viewport did not scroll'),
    'CEF: find-scroll gate observes actual synthetic viewport, not only match ordinals',
);
check(
    in_array('faviconChanged', \MyPHP\Page::EVENTS, true)
    && str_contains($host, 'host->download_image(host, &address.value, 1, 32, 0, callback)')
    && str_contains($host, 'ref->generation == page->faviconRevision'),
    'CEF: opt-in native cookie-free bounded favicon and stale document guard',
);
check(
    str_contains($host, 'faviconBusy')
    && str_contains($host, 'Ref<cef_download_image_callback_t>::live')
    && str_contains($smoke, 'CEF native favicon smoke passed'),
    'CEF: one in-flight icon, callback ownership, actual PNG smoke gate',
);
check(
    str_contains($host, 'void queueFavicon(std::shared_ptr<PageState> page)')
    && !str_contains($host, 'void queueFavicon(const std::shared_ptr<PageState>&'),
    'CEF: asynchronous ObjC block owns a shared_ptr copy, never a temporary handler reference',
);
check(
    in_array('downloadProgress', \MyPHP\Page::EVENTS, true)
    && method_exists(\MyPHP\Page::class, 'cancelDownload')
    && method_exists(\MyPHP\Page::class, 'pauseDownload')
    && method_exists(\MyPHP\Page::class, 'resumeDownload'),
    'CEF: download progress and controls exposed',
);
same(
    [0, 1, 2, 3, 4, 5],
    array_map(fn(\MyPHP\DownloadStatus $s) => $s->value, \MyPHP\DownloadStatus::cases()),
    'CEF: download status ABI',
);
check(
    str_contains($host, 'downloadRequests{false}')
    && str_contains($host, 'approvedDownloadURL')
    && str_contains($host, 'never delegate to an unattended default download')
    && str_contains($host, 'cancelDownloads(page)'),
    'CEF: download opt-in, user approval, no default destination and close cleanup',
);
check(
    str_contains($host, 'postDownload(Event event)') && str_contains($host, 'Ref<cef_download_handler_t>::live'),
    'CEF: coalesced progress and handler ownership',
);
check(
    str_contains($host, 'client->get_context_menu_handler = contextMenuHandler')
    && str_contains($host, 'model->clear(model);')
    && str_contains($host, 'never fall through to unsupported Chromium actions')
    && str_contains($host, 'Ref<cef_context_menu_handler_t>::live'),
    'CEF: context menu has explicit allowed commands and retained handler ownership',
);
check(
    str_contains($host, 'CM_EDITFLAG_CAN_PASTE')
    && str_contains($host, 'menuItem(model, CopyLink, LCopyLink);')
    && str_contains($host, 'menuItem(model, OpenLink, LOpenLink);'),
    'CEF: context menu uses native edit flags and explicit link actions',
);
check(
    str_contains($host, 'model->get_index_of(model, IDC_CONTENT_CONTEXT_COPYIMAGE) >= 0')
    && str_contains($host, 'if (imageURL || nativeImageCopy || loadableImage)')
    && str_contains($host, 'IDC_CONTENT_CONTEXT_COPYIMAGE : CopyImage, LCopyImage, canCopyMenuImage(params)')
    && str_contains($host, 'params->has_image_contents(params)')
    && str_contains($host, 'frame && frame->is_valid(frame) && canCopyMenuImage(params)')
    && str_contains($host, 'return nativeImageCopy ? 0 : 1;'),
    'CEF: only Chromium’s image-copy command can fall through, independently of the image URL',
);
check(
    str_contains($host, 'if (canLoadMenuImage(url, frame->is_main(frame))) copyMenuImage(page, source, url);')
    && str_contains($host, 'host->download_image(host, &address.value, 0, 0, 0, callback);')
    && str_contains(
        $host,
        'ref->generation == newestMenuImageCopy && page->menuImagePasteboardChange == board.changeCount',
    )
    && str_contains($host, 'page->pendingMenuImageCopy = 0;')
    && str_contains($host, '[board setData:data forType:NSPasteboardTypePNG];'),
    'CEF: Alloy image copy stays in the source browser and cannot overwrite a newer clipboard change',
);
check(
    str_contains($host, 'tabRequests = false')
    && str_contains($host, 'main && page->tabRequests')
    && str_contains((string) file_get_contents(dirname(__DIR__) . '/src/Page.php'), 'setTabRequests(false)'),
    'CEF: link menu actions exist only with an app tab request listener',
);
check(
    str_contains($host, 'client->get_find_handler = findHandler')
    && str_contains($host, 'identifier > page->findFloor && finalUpdate')
    && str_contains($host, 'Ref<cef_find_handler_t>::live'),
    'CEF: native find filters final requests and counts handler ownership',
);
check(
    str_contains($host, '!remoteEnabled || !userGesture')
    && str_contains($host, 'frame->is_main(frame)')
    && str_contains($host, 'other Chromium popup creation remains denied'),
    'CEF: new tab routing retains native popup denial and user gesture guard',
);
// A site's sign-in popup (window.open with its features, CEF_WOD_NEW_POPUP) is made for real, with its opener, only while the
// app decides (Page::setWindowOpenHandler): its own client and page, outside any window until adopted, told to the opener once
// Chromium made its browser; a refused popup is logged, and the client reference CEF hands over is dropped either way.
$pageSrc = (string) file_get_contents(dirname(__DIR__) . '/src/Page.php');
check(
    str_contains(
        $host,
        'disposition == CEF_WOD_NEW_POPUP && gesture && frame && makePopup(page, utf8(target), features, info, client)',
    )
    && str_contains($host, '!opener->windowOpenRequests')
    && str_contains($host, 'release(*client); // the opener\'s')
    && str_contains($host, '*client = makeClient(popup);')
    && str_contains($host, 'release(*client); // unchanged')
    && str_contains($host, 'handler->on_after_created')
    && str_contains($host, 'Event event{WindowOpen, 0, 0, page->openURL, {}};')
    && str_contains($host, 'int myphp_cef_adopt(uint64_t id, void* container, void* below)')
    && str_contains($host, 'MyPHP CEF: popup refused: disposition=%d'),
    'CEF: a sign-in popup is made with its opener only while the app decides, adopted into its window or closed',
);
check(
    \MyPHP\Plugins\Chromium\PageEventKind::WindowOpen->value === 27
    && str_contains($pageSrc, '$this->web->setWindowOpenRequests($fn !== null);')
    && str_contains($pageSrc, '$w->onWindowOpen = $this->chromiumPopup(...);')
    && str_contains($pageSrc, 'Plugins\\Chromium\\Preview::adopting($popup')
    && str_contains($pageSrc, '$this->webView === null || $this->closesWindow'),
    'CEF: Page hands a Chromium popup to setWindowOpenHandler, its window shows it and closes as it closes itself',
);
// pictureInPictureChanged: the media script tells a video going into or out of picture in picture and whether it plays, read a
// moment after leaving (the window's close pauses it, "Back to tab" does not), while the app listens.
check(
    \MyPHP\Plugins\Chromium\PageEventKind::PictureInPicture->value === 28
    && str_contains($host, "document.addEventListener('leavepictureinpicture'")
    && str_contains($host, 'const size_t v = at + 15;')
    && str_contains(
        $host,
        'state->post({PictureInPicture, body[v] == \'1\' ? 1 : 0, body[v + 2] == \'1\' ? 1 : 0, {}, {}});',
    )
    && str_contains($host, 'int myphp_cef_picture_in_picture_requests(uint64_t id, int enabled)')
    && strlen('"payload":"pip:') === 15
    && str_contains(
        $flat($pageSrc),
        "\$w->onPictureInPicture = fn(bool \$active, bool \$playing) => \$this->emit('pictureInPictureChanged', \$active, \$playing);",
    )
    && in_array('pictureInPictureChanged', \MyPHP\Page::EVENTS, true),
    'CEF: a page tells its video going into and out of picture in picture, and whether it plays on',
);
// The identity API (FedCM) is blocked in every context, global and profile, as each is initialized: Google's one tap on
// medium.com and chatgpt.com asked it, and Chromium's account chooser, a bubble of Chrome's window, crashed the browser.
check(
    str_contains($host, 'CEF_CONTENT_SETTING_TYPE_FEDERATED_IDENTITY_API, CEF_CONTENT_SETTING_VALUE_BLOCK')
    && str_contains($host, 'if (state.status == 1) blockIdentityApi(context);')
    && str_contains(
        $host,
        "auto* global = cef_request_context_get_global_context();\n        blockIdentityApi(global);",
    ),
    'CEF: the browser identity API is off in the global and every profile context',
);
foreach (['zoomIn', 'zoomOut', 'resetZoom'] as $method) {
    check(method_exists(\MyPHP\Page::class, $method), 'CEF: public Page native zoom command ' . $method);
}
$bad = tempnam(sys_get_temp_dir(), 'myphp-cef');
try {
    file_put_contents($bad, 'invalid archive');
    if (PHP_OS_FAMILY === 'Darwin' && php_uname('m') === 'arm64') {
        $rejected = false;
        try {
            ChromiumRuntime::start($bad, $bad, '', dirname($bad), '', fixtureKeychain: true);
        } catch (\RuntimeException $e) {
            $rejected = str_contains($e->getMessage(), 'new empty test profile');
        }
        check($rejected, 'CEF: fixture keychain cannot reuse a nonempty profile or load its native library');
    }
    foreach ([fn() => CefSdk::verifyArchive($bad), fn() => CefSdk::verifyDirectory($bad)] as $verify) {
        $rejected = false;
        try {
            $verify();
        } catch (\RuntimeException $e) {
            $rejected = str_contains($e->getMessage(), 'SHA-256 mismatch');
        }
        check($rejected, 'CEF: rejects incomplete or corrupt artifact before loading');
    }
} finally {
    unlink($bad);
}
$locDir = sys_get_temp_dir() . '/myphp-cef-locales-' . bin2hex(random_bytes(4));
mkdir("$locDir/en.lproj", 0700, true);
mkdir("$locDir/zh_CN.lproj", 0700, true);
mkdir("$locDir/ta.lproj", 0700, true);
mkdir("$locDir/ml.lproj", 0700, true);
file_put_contents("$locDir/en.lproj/locale.pak", 'en');
file_put_contents("$locDir/ta.lproj/locale.pak", 'ta');
file_put_contents("$locDir/resources.pak", 'keep');
try {
    same(
        2,
        CefSdk::pruneLocales($locDir, ['zh_CN']),
        'CEF: prunes unrequested .lproj packs while retaining en and requested locales',
    );
    check(
        is_dir("$locDir/en.lproj")
        && is_dir("$locDir/zh_CN.lproj")
        && !is_dir("$locDir/ta.lproj")
        && !is_dir("$locDir/ml.lproj")
        && is_file("$locDir/resources.pak"),
        'CEF: locale pruning leaves non-lproj resources and en intact',
    );
    $badLoc = false;
    try {
        CefSdk::pruneLocales($locDir, ['../bad']);
    } catch (\RuntimeException) {
        $badLoc = true;
    }
    check($badLoc, 'CEF: rejects invalid locale codes');
} finally {
    foreach ([
        "$locDir/en.lproj/locale.pak",
        "$locDir/en.lproj",
        "$locDir/zh_CN.lproj",
        "$locDir/resources.pak",
        $locDir,
    ] as $p) {
        if (is_dir($p)) {
            @rmdir($p);
        } else {
            @unlink($p);
        }
    }
}
