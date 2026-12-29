<?php

declare(strict_types=1);

namespace MyPHP;

use Closure;
use MyPHP\Native\Frontend;
use RuntimeException;

/**
 * The web page a window shows: what it loads, the scripts it
 * runs, its developer tools and its events; Window::page() returns it, null
 * for a window showing native UI.
 *
 *     $win = new Window(new WindowOptions(title: 'Editor', url: '/'));
 *     $win->page()->on('domReady', fn() => Logger::debug('ready'));
 *
 * Its events, by on(): pageTitleUpdated (a TitleEvent, whose
 * preventDefault() keeps the window's title), willNavigate (a
 * NavigateEvent, whose preventDefault() keeps the page: a link, a form,
 * the page's script; not loadURL() and friends), didNavigate (the URL: a
 * navigation committed, a new document started), addressChanged (Chromium
 * preview or isolated iOS WebKit: main-frame address changes without a new document),
 * faviconChanged (Chromium preview and isolated iOS WebKit: document URL and bounded PNG bytes),
 * newTabRequested (Chromium preview only: user-initiated HTTP(S) tab URL
 * and background flag, native popup canceled), domReady, didFinishLoad,
 * didFailLoad (a LoadError), renderProcessGone (the reason: "terminated" for
 * the system WebView; Chromium's as Electron's, "crashed", "killed", "oom",
 * "abnormal-exit", "launch-failed", "integrity-failure"), willDownload
 * (a DownloadEvent, to choose where a download goes or prevent it),
 * downloadDone (a Download), downloadProgress (Chromium and isolated iOS exports:
 * DownloadProgress snapshot, native id/status/bytes), themeColorChanged (themeColor()'s, null for
 * none), topColorChanged (Chromium preview only: topColor()'s), audibleChanged (isAudible()'s), pictureInPictureChanged
 * (Chromium preview only: a video in or out of picture in picture, and whether it plays: out of it and playing is the
 * window's "Back to tab", Chromium pausing it as its window closes), captureStateChanged (a
 * CaptureKind and its CaptureState), contextMenu (a ContextMenuEvent,
 * as the page's context menu is about to open, the reference implementation's OnContextMenu: what
 * was right-clicked, and the web view's menu to change or replace), and
 * message (a name and a JSON value the page posted to the app,
 * webkit.messageHandlers.myphp.postMessage(JSON.stringify({t: "post", n:
 * name, d: value})), of any page, trusted or not: myphp's, for the
 * player's plugins' web views, as IINA's messages of theirs), and focus
 * (Chromium preview only: the page got the focus, a click in it, the
 * keyboard moving into it or WebView::focus(), as Electron's webContents
 * 'focus'), and mouseDown (a mouse press before delivery in Chromium
 * preview; on isolated iOS WebKit, a queued notification at the start of
 * a touch, including one that becomes a scroll). Use it to select a pane,
 * not to intercept input or authorize actions. On isolated iOS WebKit,
 * blockedLink(string $url, bool $newWindow) reports an already refused
 * HTTPS link. Even scripted clicks can trigger it. Require user review.
 * linkAction(string $url, string $action) reports a selected native iOS link menu command
 * (open, new, background, copy or download). Check the destination and selected tab before acting.
 * downloadLink(string $url) reports a cancelled same-origin download link.
 * downloadExported(string $result, ...$details) reports saved, deferred, cancel or fail on iOS.
 * A saved export also supplies a generated basename and byte count, never a destination path.
 * securityChanged(string $url, bool $secure) reports committed HTTPS
 * content and server trust on isolated iOS views, not a pending URL.
 *
 *     $page->on('contextMenu', function (ContextMenuEvent $e) {
 *         $e->menu->remove(ContextMenuEvent::RELOAD, ContextMenuEvent::BACK, ContextMenuEvent::FORWARD);
 *         if ($e->linkURL !== '') {
 *             $e->menu->append(MenuItem::separator(), new MenuItem('Open in Browser', fn() => Shell::openExternal($e->linkURL)));
 *         }
 *     });
 *
 * On system WebViews without a listener the page shows WebKit's menu as it is.
 * Chromium preview instead uses its restricted native CEF menu, without PHP
 * menu customization; newTabRequested listeners enable URL-only tab actions.
 * A system page's own
 * contextmenu handler that calls preventDefault shows none, and the
 * listeners are not called. What was clicked comes from the page's
 * contextmenu event, which the bridge reports just before, in the page's
 * own document: a click in a frame tells nothing. WebKit's items keep Look
 * Up, Translate, Services and the spelling suggestions working.
 */
final class Page
{
    public const EVENTS = [
        'pageTitleUpdated',
        'willNavigate',
        'didNavigate',
        'addressChanged',
        'faviconChanged',
        'newTabRequested',
        'loadingChanged',
        'domReady',
        'didFinishLoad',
        'didFailLoad',
        'renderProcessGone',
        'willDownload',
        'downloadDone',
        'downloadProgress',
        'themeColorChanged',
        'topColorChanged',
        'audibleChanged',
        'pictureInPictureChanged',
        'captureStateChanged',
        'contextMenu',
        'message',
        'statusMessage',
        'focus',
        'mouseDown',
        'blockedLink',
        'linkAction',
        'downloadLink',
        'downloadExported',
        'securityChanged',
    ];
    /** How many events wait for a page that never gets ready, as an image. */
    private const MAX_HELD = 1024;
    /** The forms Page::eval tries, an expression first: one that does not compile is no expression (the reference implementation's evalExpr, evalBody). */
    private const EVAL_EXPR = "try{return JSON.stringify({ok:true,v:await(\n%s\n)})}catch(e){return JSON.stringify({ok:false,e:String(e&&e.message||e)})}";
    private const EVAL_BODY = "try{return JSON.stringify({ok:true,v:await(async()=>{\n%s\n})()})}catch(e){return JSON.stringify({ok:false,e:String(e&&e.message||e)})}";

    /** @internal the WKWebView with the bridge */
    public readonly Platform\Page $web;
    /** What every message the page's bridge posts carries. */
    private string $secret;
    private bool $domReady = false, $destroyed = false;
    /** @var list<array> the events sent before the page's DOM was ready, which it gets once it is */
    private array $held = [];
    /** The context of the calls of the document shown now, made on its first call. */
    private ?CallContext $callContext = null;
    /** @var array<int, Channel> open channels by the page's id */
    private array $channels = [];
    /** @var array<string, array<int, Closure>> */
    private array $listeners = [];
    private int $next = 0;
    /** @var ?Closure(PermissionRequest): (bool|PermissionDecision) */
    private ?Closure $permissionHandler = null;
    /** @var ?Closure(WindowOpenRequest): ?WindowOptions */
    private ?Closure $openHandler = null;
    /** A Chromium popup's page, in the window the opener's handler gave it: closing itself (window.close()) closes the window. */
    private bool $closesWindow = false;
    /** The document loadHTML() loaded, whose reload loads it again: [html, base URL, committed]. @var ?array{0: string, 1: string, 2: bool} */
    private ?array $html = null;
    /** @var list<string> PageOptions::$trustedOrigins */
    private array $trustedOrigins;
    /** PageOptions::$untrusted, and the origin of the page it shows, which it navigates no further than */
    private bool $untrusted;
    private string $origin = '';
    /** PageOptions::$pictureInPicture, and whether the page's document has a video in picture in picture, as its bridge last told */
    private bool $pip;
    private bool $pipActive = false;
    /** The session whose store the page's web view uses, which it leaves as it goes; null for the default one, and for a window window.open opened, which keeps its opener's */
    private ?Session $session = null;
    /** What the bridge recorded of the page's latest contextmenu event, while 'contextMenu' listeners listen: the target, at x, y CSS pixels of the viewport */
    private ?array $contextTarget = null;

    /**
     * The script that moves the video a person is watching into picture in picture, or the one there back, run as a user's
     * gesture, which requestPictureInPicture() needs: the video picked as Nook picks it (SidebarPiPController.pickerScript),
     * the one in picture in picture, else playing, audible, largest, an open shadow root's too. $on null toggles; $automatic
     * leaves a video that is not playing, is muted, loops or stands upright (a feed's short) where it is. A refusal rejects
     * the promise, which the platform reports.
     */
    private static function pipScript(?bool $on, bool $automatic): string
    {
        $mode = $on === null ? '-1' : ($on ? '1' : '0');
        $auto = $automatic ? 'true' : 'false';
        return <<<JS
        (async () => {
          const playing = v => !v.paused && !v.ended && v.readyState >= 2;
          const refuses = v => !playing(v) || v.muted || v.volume === 0 || v.loop || v.videoHeight > v.videoWidth;
          const area = v => { const r = v.getBoundingClientRect(); return r.width * r.height; };
          const found = [...document.querySelectorAll('video')];
          if (!found.some(playing)) {
            const roots = [document];
            while (roots.length) {
              for (const el of roots.pop().querySelectorAll('*')) {
                if (!el.shadowRoot) continue;
                roots.push(el.shadowRoot);
                found.push(...el.shadowRoot.querySelectorAll('video'));
              }
            }
          }
          const current = document.pictureInPictureElement;
          const score = v => (v === current ? 8 : 0) + (playing(v) ? 4 : 0) + (!v.muted && v.volume > 0 ? 2 : 0);
          const v = found.filter(v => area(v) > 1 || v === current).sort((a, b) => score(b) - score(a) || area(b) - area(a))[0] || null;
          const on = $mode < 0 ? !current : $mode === 1;
          if (!on) { if (current) await document.exitPictureInPicture(); return !!current; }
          if (!v || v.disablePictureInPicture || !document.pictureInPictureEnabled) return false;
          if ($auto && refuses(v)) return false;
          if (v !== current) await v.requestPictureInPicture();
          return true;
        })()
        JS;
    }

    /** The largest message an untrusted page may post: what the bridge posts in pages that call no PHP method is much smaller. */
    private const MAX_UNTRUSTED_MESSAGE = 4 << 10;

    private string $preload;
    private bool $preloadAllFrames = false;
    /**
     * The page's theme color as its bridge told it, [0xRRGGBB, alpha] or
     * null; pending from a navigation's commit until the new page tells
     * it, which it does by the time its DOM is ready: a page without the
     * bridge (an image) never does, and has none once it loaded.
     * @var ?array{0: int, 1: float}
     */
    private ?array $themeColor = null;
    /** The color along the page's top edge as its host last told it (topColor()), 0xRRGGBB. */
    private ?int $topColor = null;
    private bool $themeColorPending = false;
    /** What WebKit last told of the page's sound and capture, by CaptureKind, so that listeners hear changes alone. */
    private bool $audible = false;
    /** @var array<int, CaptureState> */
    private array $capture = [];
    private bool $devTools;
    private bool $bridgeEnabled = true;
    /** The zoom the page was made with, which its first scripts tell the title bar's room in. */
    private float $zoom;

    /** A retired iOS page can still identify a held view, but must not keep it alive. */
    private WebView|\WeakReference|null $webView;

    /** @internal a window's page, or a web view's ($webView); $configuration the one WebKit hands over for window.open() */
    public function __construct(
        private Window $window,
        ?WebView $webView,
        int $width,
        int $height,
        PageOptions $o,
        $configuration = null,
        ?Platform\Page $backendPage = null,
    ) {
        $this->webView = $webView;
        $this->secret = bin2hex(random_bytes(16));
        $this->trustedOrigins = $o->trustedOrigins;
        $this->untrusted = $o->untrusted;
        $this->pip = $o->pictureInPicture;
        $this->preload = $o->preloadScript;
        $this->devTools = $o->devTools->on();
        $this->zoom = $o->zoomFactor > 0 ? $o->zoomFactor : 1.0;
        $this->preloadAllFrames = $o->preloadAllFrames;
        $this->session = $configuration === null ? $o->session : null;
        if (
            !$o->allowsContentJavaScript
            && ($backendPage !== null || !$o->untrusted || !App::backend() instanceof Platform\iOS\Backend)
        ) {
            throw new Platform\Unsupported('Disabling content scripts requires an isolated iOS WebKit view');
        }
        if (
            $o->allowsFileUploads
            && ($backendPage !== null || !$o->untrusted || !App::backend() instanceof Platform\iOS\Backend)
        ) {
            throw new Platform\Unsupported('Native file upload requires an isolated iOS WebKit view');
        }
        if ($backendPage === null && App::backend() instanceof Platform\iOS\Backend) {
            if (
                $o->session !== null
                && (!$o->untrusted || $o->session === Session::defaultSession() || $configuration !== null)
            ) {
                throw new Platform\Unsupported(
                    'iOS sessions require an isolated view and an explicit non-default session',
                );
            }
            if ($o->untrusted) {
                if ($o->preloadScript !== '' || $o->sessionState !== null) {
                    throw new Platform\Unsupported('Isolated iOS pages do not support preload or session state');
                }
                // No document scripts or message handler, even for a shared store.
                $store = $this->session?->attach();
                try {
                    $backendPage = new Platform\iOS\Page(
                        isolated: true,
                        zoom: $this->zoom,
                        scriptless: !$o->allowsContentJavaScript,
                        store: $store,
                        allowsFileUploads: $o->allowsFileUploads,
                        swipeNavigation: $o->swipeNavigation,
                        swipeNavigationHost: $o->swipeNavigationHost,
                        allowsCrossOriginRedirects: $o->allowsCrossOriginRedirects,
                        allowsFormReturn: $o->allowsFormReturn,
                        formReturnLimit: $o->formReturnLimit,
                        allowsCrossOriginFrames: $o->allowsCrossOriginFrames,
                        allowsSameOriginDownloadRedirects: $o->allowsSameOriginDownloadRedirects,
                    );
                } catch (\Throwable $error) {
                    $this->session?->detach();
                    throw $error;
                }
            }
        }
        $this->bridgeEnabled = $backendPage === null;
        $this->web = $backendPage ?? App::backend()->newPage(
            $width,
            $height,
            $this->scripts(),
            $this->message(...),
            $this->devTools,
            $configuration,
            $o->userAgent,
            $o->zoomFactor,
            trim($o->userAgentSuffix),
            $o->swipeNavigation,
            $o->pinchZoom,
            $o->autoplay === Autoplay::Allow,
            $o->backgroundThrottling === BackgroundThrottling::On,
            $o->pictureInPicture,
            $this->session?->attach(),
        );
        if ($o->contentRules !== []) {
            try {
                $this->setContentRules(...$o->contentRules);
            } catch (\Throwable $error) {
                if ($this->web instanceof Platform\iOS\Page) {
                    $this->web->close();
                    $this->session?->detach();
                }
                throw $error;
            }
        }
        $this->wire();
    }

    /** The window that shows the page: for a web view's, the window it is in. */
    public function window(): Window
    {
        return $this->window;
    }

    /** @internal its web view moved into $window (WebView::moveTo): the page and the calls from it are $window's */
    public function movedTo(Window $window): void
    {
        $this->window = $window;
        if ($this->web instanceof Plugins\Chromium\LocalPage) {
            $this->web->movedTo($window);
        } // its close is $window's to wait for
        if ($this->bridgeEnabled && !$this->destroyed) {
            $this->web->evaluate('window.myphp&&(window.myphp.windowId=' . $window->id . ')');
        }
    }

    /** The web view whose page this is, null for a window's. */
    public function webView(): ?WebView
    {
        return $this->webView instanceof \WeakReference ? $this->webView->get() : $this->webView;
    }

    /**
     * Calls $fn on $event, one of EVENTS (see the class). Returns a
     * function that removes it.
     */
    public function on(string $event, Closure $fn): Closure
    {
        if (!in_array($event, self::EVENTS, true)) {
            throw new RuntimeException("no page event \"$event\"");
        }
        $k = $this->next++;
        $chromium = $this->web instanceof Plugins\Chromium\LocalPage;
        $tabRequests = $chromium && $event === 'newTabRequested';
        $downloadRequests = $chromium && $event === 'willDownload';
        $faviconRequests = ($chromium || $this->web instanceof Platform\iOS\Page) && $event === 'faviconChanged';
        $topRequests = $chromium && $event === 'topColorChanged';
        $audibleRequests = $chromium && $event === 'audibleChanged'; // Chromium's page tells whether it plays sound while it is listened to
        $pipRequests = $chromium && $event === 'pictureInPictureChanged';
        if ($pipRequests && empty($this->listeners[$event])) {
            $this->web->setPictureInPictureRequests(true);
        }
        if ($audibleRequests && empty($this->listeners[$event])) {
            $this->web->setAudibleRequests(true);
        }
        if ($tabRequests && empty($this->listeners[$event])) {
            $this->web->setTabRequests(true);
        }
        if ($downloadRequests && empty($this->listeners[$event])) {
            $this->web->setDownloadRequests(true);
        }
        if ($faviconRequests && empty($this->listeners[$event])) {
            $this->web->setFaviconRequests(true);
        }
        if ($topRequests && empty($this->listeners[$event])) {
            $this->web->setTopColorRequests(true);
        }
        $this->listeners[$event][$k] = $fn;
        return function () use (
            $event,
            $k,
            $tabRequests,
            $downloadRequests,
            $faviconRequests,
            $topRequests,
            $audibleRequests,
            $pipRequests,
        ): void {
            unset($this->listeners[$event][$k]);
            if (!$this->destroyed && empty($this->listeners[$event])) {
                if ($tabRequests) {
                    $this->web->setTabRequests(false);
                }
                if ($downloadRequests) {
                    $this->web->setDownloadRequests(false);
                }
                if ($faviconRequests) {
                    $this->web->setFaviconRequests(false);
                }
                if ($topRequests) {
                    $this->web->setTopColorRequests(false);
                }
                if ($audibleRequests) {
                    $this->web->setAudibleRequests(false);
                }
                if ($pipRequests) {
                    $this->web->setPictureInPictureRequests(false);
                }
            }
        };
    }

    private function emit(string $event, mixed ...$args): void
    {
        foreach ($this->listeners[$event] ?? [] as $fn) {
            if ($event === 'domReady' || $event === 'didFinishLoad') {
                App::go($fn); // a page script may await a reply; decisions such as willNavigate stay synchronous
            } else {
                $fn(...$args);
            }
        }
        UI\Reactive\Observer::sync();
    }

    // Loading.

    /**
     * Navigates the page to $url. A URL without a scheme,
     * "/" or "/settings?tab=1", is a page of the app's frontend
     * (App::setFrontend): the dev server at devUrl during `myphp dev`, the
     * frontend's files otherwise. Besides http(s) and file: URLs, the
     * schemes Protocol serves load.
     */
    /**
     * The page's back/forward list, with the scroll positions and form
     * fields WebKit saved, which PageOptions::$sessionState brings back in
     * a new window or web view: at the next launch, as browsers bring back
     * their windows, or after the app closed a page it was not showing
     *. WebKit saves them as it goes: the scroll
     * position of the page it shows a moment after the user stops
     * scrolling, its form fields as it goes out of view, the other
     * entries' as the page leaves them. Bytes for the app to keep: the
     * page's URL and WebKit's interactionState, which may hold what the
     * user typed into forms, so keep it as the user's data; HTML that
     * loadHTML() loaded is not in it.
     */
    public function sessionState(): string
    {
        if ($this->destroyed) {
            throw new RuntimeException('myphp: session state: the page is closed');
        }
        return self::encodeSessionState(self::goos(), $this->web->url(), $this->web->sessionState());
    }

    /**
     * The page's theme color, [0xRRGGBB, alpha], null when it has none
     *: the content of the first <meta
     * name="theme-color"> in its head whose media is absent or matches and
     * whose content is a CSS color, as browsers pick it, so that a page
     * with one for light and one for dark appearance has the app's
     * appearance's. MyPHP's runtime in the page tells it, in pages of any
     * origin; a page it does not run in, as an image or a PDF, has none.
     * A page that just started loading has the color of the one before
     * until its DOM is ready, so that going between pages of one color
     * changes nothing. themeColorChanged tells its changes.
     * @return ?array{0: int, 1: float}
     */
    public function themeColor(): ?array
    {
        return $this->themeColor;
    }

    /** "#rrggbbaa", as the bridge tells a theme color, as [0xRRGGBB, alpha]; null for "" or what is no such color. @internal @return ?array{0: int, 1: float} */
    public static function parseThemeColor(string $v): ?array
    {
        if (preg_match('/^#([0-9a-f]{6})([0-9a-f]{2})$/iD', $v, $m) !== 1) {
            return null;
        }
        return [(int) hexdec($m[1]), hexdec($m[2]) / 255.0];
    }

    /**
     * The color along the top edge of the page as it is drawn, 0xRRGGBB, as Arc's split panes take it: the color most of
     * the top row of the drawn page has, scaled down, whatever painted it (a background, an image, a gradient), read as
     * the page draws, at most once a second, null until then. Chromium preview only, while topColorChanged has a listener,
     * which hears it as it changes; a page not drawn (in the background) is read once it is again.
     */
    public function topColor(): ?int
    {
        return $this->topColor;
    }

    /** The page's theme color, as its bridge told it, its listeners told when it changed. */
    private function setThemeColor(?array $c): void
    {
        $this->themeColorPending = false;
        if ($c === $this->themeColor) {
            return;
        }
        $this->themeColor = $c;
        $this->emit('themeColorChanged', $c);
    }

    /**
     * Whether the page makes sound: a video or audio element playing, Web
     * Audio, from any of its frames, as a browser tab's speaker shows; it
     * can stay true while the page is muted. WebKit's
     * private _isPlayingAudio, false where it does not answer it, and once
     * the page closed. audibleChanged tells its changes.
     */
    public function isAudible(): bool
    {
        return !$this->destroyed && $this->web->isAudible();
    }

    /**
     * Mutes all the page's sound, or lets it play again, as a browser mutes
     * a tab: its own media elements, Web Audio and its frames of other
     * sites, without the page seeing its elements muted; it lasts as the
     * page navigates. WebKit's private
     * _setPageMuted:, nothing where it does not answer it. WebKit's mute of
     * the page's sound mutes the camera and the microphone together, so
     * while only one of them is muted (setCaptureState), it mutes the
     * other for a moment.
     */
    public function setAudioMuted(bool $muted): void
    {
        if (!$this->destroyed) {
            $this->web->setAudioMuted($muted);
        }
    }

    /** Whether the page is muted (setAudioMuted): false where WebKit cannot mute, and once the page closed. */
    public function isAudioMuted(): bool
    {
        return !$this->destroyed && $this->web->isAudioMuted();
    }

    /**
     * Whether the page captures the camera, the microphone or the display,
     * from any of its frames, and whether it is muted, as Safari's
     * recording indicators show. The page asks for
     * the devices first, which setPermissionHandler decides. WKWebView's
     * cameraCaptureState and microphoneCaptureState, and WebKit's private
     * _displayCaptureState (macOS 13); None where WebKit does not answer
     * them, and once the page closed. captureStateChanged tells changes.
     */
    public function captureState(CaptureKind $kind): CaptureState
    {
        return $this->destroyed ? CaptureState::None : CaptureState::from($this->web->captureState($kind->value));
    }

    /**
     * Mutes the page's capture of a kind of device (Muted), unmutes it
     * (Active) or stops it (None), as the mute button of a call app,
     * without the page's help: a muted capture keeps the page's tracks,
     * which get silence or black frames, and a stopped one ends them. The
     * page cannot unmute it itself: asking for the device again goes to
     * setPermissionHandler. Nothing while the page captures no such
     * device. The change shows in captureState() a moment later, once the
     * page took it.
     */
    public function setCaptureState(CaptureKind $kind, CaptureState $state): void
    {
        if (!$this->destroyed) {
            $this->web->setCaptureState($kind->value, $state->value);
        }
    }

    /**
     * Answers the HTTP sign-in challenges (Basic, Digest, NTLM, Negotiate)
     * of the page and of what it loads, the server's or a proxy's (the reference implementation's
     * SetAuthHandler): $fn returns the credentials, or an empty
     * AuthResponse to cancel, on the main thread while the load waits. A
     * server that refuses them asks again; WebKit keeps those it accepts
     * for the rest of the session, for that server and realm, so $fn is
     * not asked for every request. myphp never logs them.
     *
     *     $page->setAuthHandler(fn(AuthRequest $r) => $r->host === 'router.lan' && !$r->isProxy
     *         ? new AuthResponse('admin', $password) : new AuthResponse());
     *
     * Chromium preview supports explicit same-navigation-origin Basic/Digest
     * server challenges over HTTPS or loopback HTTP. The handler runs on a
     * later app Fiber, so it can show Dialog::login without reentering CEF.
     * Other schemes/proxies/new challenges without a handler are denied;
     * native same-context session credentials may still be reused.
     * System engines retain their existing behavior.
     * @param ?Closure(AuthRequest): AuthResponse $fn
     */
    public function setAuthHandler(?Closure $fn): void
    {
        $this->web->onAuth = $fn === null
            ? null
            : static function (
                string $host,
                int $port,
                string $realm,
                string $scheme,
                bool $proxy,
                string $origin = '',
            ) use ($fn): array {
                $r = $fn(new AuthRequest($host, $port, $realm, $scheme, $proxy, $origin));
                return [$r->username, $r->password];
            };
        if ($this->web instanceof Plugins\Chromium\LocalPage) {
            $this->web->setAuthRequests($fn !== null);
        }
    }

    /** Opt in to Chromium's user file-input chooser. The trusted application
     * must return only the regular files explicitly selected by the user,
     * or null/[] to cancel. No default path, folder or save mode is enabled.
     * @param ?Closure(FileSelectionRequest): (?array) $fn */
    public function setFileSelectionHandler(?Closure $fn): void
    {
        if (!$this->web instanceof Plugins\Chromium\LocalPage) {
            throw new Platform\Unsupported('Custom file selection handler requires Chromium');
        }
        $this->web->onFiles = $fn;
        $this->web->setFileSelectionRequests($fn !== null);
    }

    /**
     * Receives Chromium's save/update password prompt after form submission.
     * The handler receives ($request, $decide) where calling $decide(PasswordPromptDecision)
     * resolves the prompt asynchronously without blocking the UI loop.
     * No-op on non-Chromium engines.
     * @param ?Closure(PasswordPromptRequest, Closure(PasswordPromptDecision): bool): void $fn
     */
    public function setPasswordPromptHandler(?Closure $fn): void
    {
        if (!$this->web instanceof Plugins\Chromium\LocalPage) {
            return;
        }
        $this->web->onPasswordPrompt = $fn;
        $this->web->setPasswordRequests($fn !== null);
    }

    /**
     * Receives Chromium's "Manage passwords..." action from the native autofill popup.
     * The handler receives the current page URL. No-op on non-Chromium engines.
     * @param ?Closure(string): void $fn
     */
    public function setManagePasswordsHandler(?Closure $fn): void
    {
        if (!$this->web instanceof Plugins\Chromium\LocalPage) {
            return;
        }
        $this->web->onManagePasswords = $fn;
        $this->web->setManagePasswordRequests($fn !== null);
    }

    /**
     * Decides about the server certificates that do not verify, for the
     * page and what it loads: $fn
     * returns true to load them anyway, as for a dev server with a
     * self-signed certificate, on the main thread while the load waits. By
     * default, and whenever $fn returns false, the load fails as in a
     * browser (didFailLoad). It is asked of each connection to the server,
     * and a yes lasts for that connection; myphp checks the certificate
     * itself (SecTrustEvaluateAsyncWithError) only while a handler is set.
     * Allow only the certificate expected, never a host whatever its
     * certificate, which anyone between the app and the server can present:
     *
     *     $page->setCertificateErrorHandler(fn(CertificateError $e) => $e->host === 'dev.example'
     *         && hash('sha256', $e->certificate) === DEV_CERTIFICATE_SHA256);
     *
     * System engines only. Chromium preview and isolated iOS pages refuse
     * a non-null exception handler. Null restores the system default.
     * @param ?Closure(CertificateError): bool $fn
     */
    public function setCertificateErrorHandler(?Closure $fn): void
    {
        if ($this->web instanceof Plugins\Chromium\LocalPage && $fn !== null) {
            throw new Platform\Unsupported('Chromium preview does not allow certificate exceptions');
        }
        if ($this->web instanceof Platform\iOS\Page && $this->untrusted && $fn !== null) {
            throw new Platform\Unsupported('Isolated WebKit pages do not allow certificate exceptions');
        }
        $this->web->onCertificate = $fn === null
            ? null
            : static fn(string $url, string $host, string $error, string $der): bool => (
                $fn(new CertificateError($url, $host, $error, $der)) === true
            );
    }

    /** The ID of the page's web content process (WebKit's com.apple.WebKit.WebContent), 0 when WebKit does not tell it or runs none yet, or the page closed. WebKit may give a page another as it goes to another site or after its process crashed: ask again rather than keep it. */
    public function processID(): int
    {
        return $this->destroyed ? 0 : $this->web->processID();
    }

    /** Loads the first page of a new window or web view: the one of $state (PageOptions::$sessionState), else $url. @internal */
    public function loadFirst(?string $state, string $url): void
    {
        if ($state !== null && ($s = self::decodeSessionState($state)) !== null) {
            [$os, $u, $native] = $s;
            if ($os === self::goos() && $native !== '' && $this->web->restoreSessionState($native)) {
                return;
            } // only the system that saved it reads WebKit's own
            if ($u !== '') {
                $url = $u;
            }
        }
        if ($url !== '') {
            $this->loadURL($url);
        }
    }

    /** Session states, as the reference implementation's version 1: the magic, the version byte, the system that saved it and the URL each ended by a NUL, then WebKit's own. */
    private const SESSION_MAGIC = 'myphp-session', SESSION_VERSION = 1;

    /** @internal */
    public static function encodeSessionState(string $os, string $url, string $native): string
    {
        return self::SESSION_MAGIC . chr(self::SESSION_VERSION) . "$os\0$url\0" . $native;
    }

    /** [system, URL, WebKit's] of a state encodeSessionState made, null for anything else, a later version's included. @internal @return ?array{0: string, 1: string, 2: string} */
    public static function decodeSessionState(string $b): ?array
    {
        $head = self::SESSION_MAGIC . chr(self::SESSION_VERSION);
        if (!str_starts_with($b, $head)) {
            return null;
        }
        $parts = explode("\0", substr($b, strlen($head)), 3);
        return count($parts) === 3 ? [$parts[0], $parts[1], $parts[2]] : null;
    }

    // Isolated WebKit can reject a URL before starting navigation. Its
    // onCommit handler discards the local source only on replacement.
    private function prepareURLLoad(): void
    {
        if (!$this->untrusted || !$this->web instanceof Platform\iOS\Page) {
            $this->html = null;
        }
    }

    public function loadURL(string $url): void
    {
        $this->prepareURLLoad();
        $this->restoreQueue = []; // a page the app asks for ends a restore under way
        $this->web->loadURL(Frontend::resolve($url));
    }

    /** The data: documents standing for the entries restoreNavigationHistory() put back, by the start of their URL. */
    private const HISTORY_STUB = 'data:text/html;charset=utf-8,%3C!--myphp-history%3A';

    /** @var list<string> what restoreNavigationHistory() still loads: the documents of the entries left, then the page at its index */
    private array $restoreQueue = [];
    /** The URL the history document shown stands for, null while a page of its own shows. */
    private ?string $stubFor = null;

    /**
     * The back/forward list, as Electron's navigationHistory.getAllEntries() and getActiveIndex(): its entries oldest
     * first, each its URL and title, and the index of the page shown, -1 before any. An entry restoreNavigationHistory()
     * put back is the page it stands for. Chromium only.
     * @return array{entries: list<array{url: string, title: string}>, index: int}
     */
    public function navigationHistory(): array
    {
        if (!$this->web instanceof Plugins\Chromium\LocalPage) {
            throw new Platform\Unsupported('Navigation history requires Chromium');
        }
        $h = json_decode($this->web->navigationHistoryJson(), true, 8, JSON_THROW_ON_ERROR);
        $entries = array_map(
            static fn(array $e): array => (
                self::historyStub($e['url']) ?? ['url' => (string) $e['url'], 'title' => (string) $e['title']]
            ),
            $h['entries'],
        );
        return ['entries' => array_values($entries), 'index' => (int) $h['index']];
    }

    /**
     * Puts back a back/forward list navigationHistory() gave, as Electron's navigationHistory.restore(): the entries
     * before $index go into the history as small documents standing for them, each loading its page when the user
     * goes back to it, and then the page at $index loads. The entries after $index stay out: Chromium goes forward
     * only to a page it has shown. Entries that are not http or https stay out too. Chromium only.
     * @param list<array{url: string, title?: string}> $entries
     */
    public function restoreNavigationHistory(array $entries, int $index): void
    {
        if (!$this->web instanceof Plugins\Chromium\LocalPage) {
            throw new Platform\Unsupported('Navigation history requires Chromium');
        }
        if (!is_string($entries[$index]['url'] ?? null)) {
            throw new \InvalidArgumentException("restoreNavigationHistory: no entry at index $index");
        }
        $queue = [];
        foreach (array_slice($entries, 0, $index) as $e) {
            if (
                is_string($e['url'] ?? null)
                && in_array(strtolower((string) parse_url($e['url'], PHP_URL_SCHEME)), ['http', 'https'], true)
            ) {
                $queue[] = self::historyStubURL($e['url'], (string) ($e['title'] ?? ''));
            }
        }
        $queue[] = Frontend::resolve($entries[$index]['url']);
        $this->html = null;
        $this->restoreQueue = $queue;
        $this->web->loadURL(array_shift($this->restoreQueue));
    }

    /** The data: document standing for $url in a restored history: back at it, it loads $url in its place. */
    private static function historyStubURL(string $url, string $title): string
    {
        $data = rtrim(
            strtr(
                base64_encode(json_encode(
                    ['url' => $url, 'title' => $title],
                    JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
                )),
                '+/',
                '-_',
            ),
            '=',
        );
        $target = json_encode(
            $url,
            JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES,
        );
        // Loaded by a restore it stays; reached by Back or Forward, or shown again from the back/forward cache, it goes to its page.
        $html =
            '--><!doctype html><meta charset="utf-8"><title>'
            . htmlspecialchars($title, ENT_QUOTES)
            . '</title><script>function go(){location.replace('
            . $target
            . ')}addEventListener("pageshow",function(e){if(e.persisted)go()});var n=performance.getEntriesByType("navigation")[0];if(n&&n.type==="back_forward")go();</script>';
        return self::HISTORY_STUB . $data . rawurlencode($html);
    }

    /** What the history document at $url stands for, null for any other URL. @return ?array{url: string, title: string} */
    private static function historyStub(string $url): ?array
    {
        if (!str_starts_with($url, self::HISTORY_STUB)) {
            return null;
        }
        $rest = substr($url, strlen(self::HISTORY_STUB));
        $end = strpos($rest, '--%3E');
        $json = $end === false ? false : base64_decode(strtr(substr($rest, 0, $end), '-_', '+/'), true);
        $e = $json === false ? null : json_decode($json, true);
        return (
            is_array($e) && is_string($e['url'] ?? null)
                ? ['url' => $e['url'], 'title' => (string) ($e['title'] ?? '')]
                : null
        );
    }

    /**
     * Loads a local HTML file: a relative path is
     * resolved against the working directory, then the directory of the
     * script the app runs, then the bundle's Resources. Throws when none
     * has it. The page reads the files of its folder, or of $readAccess
     * where given (a folder it is in: a plugin's, its pages in folders of
     * it reading the rest).
     */
    public function loadFile(string $path, string $readAccess = ''): void
    {
        $abs = self::resolveFile($path);
        $this->prepareURLLoad();
        $this->web->loadFile($abs, $readAccess !== '' ? $readAccess : dirname($abs));
    }

    /** Loads $html, whose relative URLs resolve against $baseURL; the page is at $baseURL, or about:blank. Reloading it, by reload() or from the page, loads $html again. */
    public function loadHTML(string $html, string $baseURL = ''): void
    {
        // The iOS backend checks the base before queueing the native load.
        // A refused base must not replace the committed reload source.
        if ($this->untrusted && $this->web instanceof Platform\iOS\Page) {
            $this->web->loadHTML($html, $baseURL);
            $this->html = [$html, $baseURL, false];
            return;
        }
        $this->html = [$html, $baseURL, false];
        $this->web->loadHTML($html, $baseURL);
    }

    public function reload(): void
    {
        $this->web->reload(false);
    }

    /** Reloads the page, the cache bypassed. */
    public function reloadIgnoringCache(): void
    {
        $this->web->reload(true);
    }

    /** Stops loading. */
    public function stop(): void
    {
        $this->web->stop();
    }

    /** Cancel a Chromium download or a live isolated iOS export on its owning page by DownloadProgress::$id. */
    public function cancelDownload(int $id): bool
    {
        if ($this->web instanceof Platform\iOS\Page) {
            return !$this->destroyed && $this->web->cancelDownload($id);
        }
        return $this->controlDownload($id, 0);
    }

    /** Chromium or a pausable iOS export. Wait for DownloadStatus::Paused before resuming. */
    public function pauseDownload(int $id): bool
    {
        if ($this->web instanceof Platform\iOS\Page) {
            return !$this->destroyed && $this->web->changeDownload($id, false);
        }
        return $this->controlDownload($id, 1);
    }

    /** Keep the latest paused iOS export in a named session for a new confirmed offer of the same URL. Wait for downloadExported('deferred'). */
    public function deferDownload(int $id): bool
    {
        return !$this->destroyed && $this->web instanceof Platform\iOS\Page && $this->web->deferDownload($id);
    }

    /** Resume a paused Chromium download or same-page iOS export by its original token. */
    public function resumeDownload(int $id): bool
    {
        if ($this->web instanceof Platform\iOS\Page) {
            return !$this->destroyed && $this->web->changeDownload($id, true);
        }
        return $this->controlDownload($id, 2);
    }

    private function controlDownload(int $id, int $action): bool
    {
        if (!$this->web instanceof Plugins\Chromium\LocalPage) {
            throw new Platform\Unsupported('Download progress controls require Chromium');
        }
        return !$this->destroyed && $this->web->controlDownload($id, $action);
    }

    public function goBack(): void
    {
        $this->web->goBack();
    }

    public function goForward(): void
    {
        $this->web->goForward();
    }

    public function canGoBack(): bool
    {
        return $this->web->canGoBack();
    }

    public function canGoForward(): bool
    {
        return $this->web->canGoForward();
    }

    /** The URL of the page shown, '' before any; about:blank for HTML loaded without a base URL. */
    public function url(): string
    {
        return $this->web->url();
    }

    public function isLoading(): bool
    {
        return $this->web->isLoading();
    }

    /** Zooms the page; 1 is its own size. The title bar's room follows, in the page's pixels. */
    public function setZoomFactor(float $f): void
    {
        if ($f <= 0) {
            throw new \InvalidArgumentException('myphp: the zoom factor must be positive');
        }
        $this->web->setZoom($f);
        $this->refreshScripts();
        $this->sendTitleBar();
        if (($fit = $this->fitContent()) !== null) { // its limits in its new CSS pixels; the content keeps its size in CSS pixels, which are other points now
            $this->event('myphp:fit-content', $fit->limits($f));
            if ($fit->content !== null) {
                $this->window->fitContentSize($fit->content, $f);
            }
        }
    }

    public function zoomFactor(): float
    {
        return $this->web->zoom();
    }

    public function zoomIn(): void
    {
        $this->stepZoom(1);
    }

    public function zoomOut(): void
    {
        $this->stepZoom(-1);
    }

    public function resetZoom(): void
    {
        $this->stepZoom(0);
    }

    private function stepZoom(int $direction): void
    {
        // Chromium owns its zoom command/history; do not read a potentially
        // stale factor and write the same step on rapid consecutive commands.
        if ($this->web instanceof Plugins\Chromium\LocalPage) {
            $this->web->zoomStep($direction);
        } else {
            $this->setZoomFactor($direction === 0 ? 1.0 : Menu::nextZoom($this->zoomFactor(), $direction));
        }
    }

    /** Overrides the user agent; '' restores WebKit's. */
    public function setUserAgent(string $ua): void
    {
        $this->web->setUserAgent($ua);
    }

    public function userAgent(): string
    {
        return $this->web->userAgent();
    }

    /**
     * Replaces the content rules the page applies, which
     * PageOptions::$contentRules set, with $rules; none removes them
     *. Loads from then on go through them: a page
     * loaded already keeps what it loaded and hid until it reloads. Nulls
     * are ignored.
     */
    public function setContentRules(?ContentRules ...$rules): void
    {
        $this->web->setContentRules(array_map(fn(ContentRules $r) => $r->list, array_values(array_filter($rules))));
    }

    // Developer tools.

    /** Opens the web inspector, docked in the window; nothing unless PageOptions::$devTools turns it on. */
    public function openDevTools(): void
    {
        $this->web->openDevTools();
    }

    public function closeDevTools(): void
    {
        $this->web->closeDevTools();
    }

    public function isDevToolsOpened(): bool
    {
        return $this->web->isDevToolsOpened();
    }

    public function toggleDevTools(): void
    {
        $this->isDevToolsOpened() ? $this->closeDevTools() : $this->openDevTools();
    }

    // Scripts.

    /**
     * Evaluates JavaScript in the page and returns its result, decoded from
     * JSON: an expression's value, promises awaited; code
     * that is no expression runs as the body of an async function, which
     * returns its value with return:
     *
     *     $title = $win->page()->eval('document.title');
     *     $n = $win->page()->eval("const items = document.querySelectorAll('li'); return items.length");
     *
     * The page's Content Security Policy does not apply. It throws an
     * EvalError when the script throws, and returns once the page
     * answered, the run loop turning meanwhile.
     */
    public function eval(string $code): mixed
    {
        $raw = $this->evalRaw($code);
        return $raw === '' ? null : json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
    }

    /** The JSON of the value of $code, '' for undefined. */
    private function evalRaw(string $code): string
    {
        $result = null;
        $this->web->callAsync(sprintf(self::EVAL_EXPR, rtrim($code, " \t\r\n;")), function (
            ?string $r,
            ?string $e,
        ) use (&$result, $code): void {
            if ($e === null || !str_starts_with($e, 'SyntaxError')) {
                $result = [$r, $e]; // one that ran, and threw afterwards or went with the page, is not run twice
                RunLoop::completed();
                return;
            }
            if ($this->destroyed) {
                $result = [null, 'myphp: the page is gone'];
                RunLoop::completed();
                return;
            }
            $this->web->callAsync(sprintf(self::EVAL_BODY, $code), function (?string $r, ?string $e) use (
                &$result,
            ): void {
                $result = [$r, $e];
                RunLoop::completed();
            });
        });
        RunLoop::await(function () use (&$result): bool {
            return $result !== null || $this->destroyed;
        });
        if ($result === null) {
            throw new RuntimeException('myphp: the page is gone');
        }
        [$r, $e] = $result;
        if ($e !== null) {
            throw new RuntimeException($e);
        }
        $out = json_decode((string) $r, true);
        if (!is_array($out) || !array_key_exists('ok', $out)) {
            throw new RuntimeException("myphp: unexpected eval result \"$r\"");
        }
        if (!$out['ok']) {
            throw new EvalError((string) ($out['e'] ?? ''));
        }
        return array_key_exists('v', $out)
            ? json_encode($out['v'], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION)
            : '';
    }

    /**
     * Decides what window.open() and links with target="_blank" open.
     * Isolated iOS pages block popups and reject non-null handlers.
     * $fn gets a WindowOpenRequest and returns window options or null
     * to deny it. Without a handler, untrusted pages cannot open windows.
     * Trusted pages open http(s) URLs in the browser and deny the rest.
     * The new page keeps its opener (window.opener).
     * Chromium preview hands it only a popup a user's gesture opened with
     * window.open's features (a site's sign-in window): the window the
     * handler gives shows the page whole and closes as the page closes
     * itself; other new pages remain the newTabRequested URL-only event.
     */
    public function setWindowOpenHandler(?Closure $fn): void
    {
        if ($this->web instanceof Platform\iOS\Page && $this->untrusted && $fn !== null) {
            throw new Platform\Unsupported('Isolated WebKit pages do not allow popup handlers');
        }
        $this->openHandler = $fn;
        if ($this->web instanceof Plugins\Chromium\LocalPage) {
            $this->web->setWindowOpenRequests($fn !== null);
        }
    }

    /**
     * Decides what the page may use, as the camera and the microphone
     *: return bool or PermissionDecision.
     * Isolated iOS pages reject non-null handlers; native denials
     * cannot be overridden by PHP. Other system defaults remain
     * trusted-only; Chromium opts in to explicit same-origin prompts
     * and never implicitly grants a new permission.
     * Dismiss is distinct from Deny on Chromium prompts. Existing native
     * remembered site settings are not revoked by removing the handler.
     * macOS media access also requires system authorization and usage
     * descriptions in Info.plist.
     */
    public function setPermissionHandler(?Closure $fn): void
    {
        if ($this->web instanceof Platform\iOS\Page && $this->untrusted && $fn !== null) {
            throw new Platform\Unsupported('Isolated WebKit pages do not allow permission handlers');
        }
        $this->permissionHandler = $fn;
        if ($this->web instanceof Plugins\Chromium\LocalPage) {
            $this->web->setPermissionRequests($fn !== null);
        }
    }

    /** Small viewport JPEG for a confirmed visible isolated iOS page, or null. Treat as sensitive. */
    public function viewportThumbnail(string $confirmedURL): ?string
    {
        return !$this->destroyed && $this->web instanceof Platform\iOS\Page
            ? $this->web->viewportThumbnail($confirmedURL)
            : null;
    }

    /** Visible main-frame reading text for the confirmed isolated iOS page, or [] when unavailable.
     * @return list<string> Untrusted plain text, never markup. */
    public function articleParagraphs(string $confirmedURL): array
    {
        return (
            !$this->destroyed && $this->web instanceof Platform\iOS\Page
                ? $this->web->articleParagraphs($confirmedURL)
                : []
        );
    }

    /** Explicit iOS Files export of a live inline PDF. Fetches a fresh copy; see downloadExported. */
    public function downloadCurrentPDF(string $confirmedURL): void
    {
        if (!$this->web instanceof Platform\iOS\Page || $this->destroyed) {
            throw new Platform\Unsupported('An isolated iOS PDF document is required');
        }
        $this->web->downloadCurrentPDF($confirmedURL);
    }

    /**
     * Downloads $url, an HTTP or HTTPS address, with the page's own session (its profile, cookies and proxy), as a
     * click on Save Link in its context menu does: 'willDownload' then asks where to save it and 'downloadProgress'
     * follows it. For a button of the app's that saves what the page shows, as a PDF. Throws when the page has no
     * 'willDownload' listener, or is closing. On isolated iOS WebKit, use only to confirm the current downloadLink or download menu selection
     * after an explicit user action. Files handles export; downloadExported reports the result instead.
     */
    public function downloadURL(string $url): void
    {
        if ($this->web instanceof Platform\iOS\Page) {
            $this->web->downloadURL($url);
            return;
        }
        if (!$this->web instanceof Plugins\Chromium\LocalPage) {
            throw new Platform\Unsupported('Downloading an address requires Chromium or an isolated iOS download link');
        }
        $this->web->downloadURL($url);
    }

    /** Chromium's current-origin resolved site policy in the owning context.
     * @return array<string,SitePermissionState> */
    public function sitePermissions(string $confirmedURL): array
    {
        if (!$this->web instanceof Plugins\Chromium\LocalPage) {
            throw new Platform\Unsupported('Site permission settings require Chromium');
        }
        return $this->web->sitePermissions($confirmedURL);
    }

    /** Reset remembered camera/microphone/location/notification rules for
     * the confirmed current origin. Does not revoke an already active stream. */
    public function resetSitePermissions(string $confirmedURL): void
    {
        if (!$this->web instanceof Plugins\Chromium\LocalPage) {
            throw new Platform\Unsupported('Site permission settings require Chromium');
        }
        $this->web->resetSitePermissions($confirmedURL);
    }

    /**
     * Highlights the occurrences of $text in the page, scrolls to the
     * active one and says how many there are, as a browser's find bar
     *: call it as the user types, and with findNext to
     * go to the next match. Text split by markup, as "my<b>go</b>", is not
     * found.
     */
    public function findInPage(string $text, FindOptions $opts = new FindOptions()): FindResult
    {
        if ($this->web instanceof Plugins\Chromium\LocalPage) {
            throw new Platform\Unsupported('Chromium find is asynchronous; use findInPageAsync');
        }
        if ($this->web instanceof Platform\iOS\Page && $this->untrusted) {
            throw new Platform\Unsupported('Isolated WebKit find is asynchronous; use findInPageAsync');
        }
        $r = $this->eval(
            'window.__myphp.find('
            . json_encode($text, JSON_THROW_ON_ERROR)
            . ', '
            . json_encode(['matchCase' => $opts->matchCase, 'backward' => $opts->backward, 'next' => $opts->findNext])
            . ')',
        );
        return new FindResult((int) ($r['matches'] ?? 0), (int) ($r['active'] ?? 0));
    }

    private int $findSequence = 0;

    /** Search and deliver one final result on the app thread. New searches,
     * stop or document replacement invalidate earlier pending completions.
     * On Chromium and isolated iOS pages, wait for the final result before a findNext command;
     * no webpage JavaScript or PHP bridge is used. */
    public function findInPageAsync(string $text, Closure $completion, FindOptions $opts = new FindOptions()): void
    {
        if (
            $this->web instanceof Plugins\Chromium\LocalPage
            || $this->web instanceof Platform\iOS\Page && $this->untrusted
        ) {
            $this->web->findAsync($text, $completion, $opts);
            return;
        }
        $sequence = ++$this->findSequence;
        App::go(function () use ($sequence, $text, $completion, $opts): void {
            if ($this->destroyed || $sequence !== $this->findSequence) {
                return;
            }
            $result = $this->findInPage($text, $opts);
            if (!$this->destroyed && $sequence === $this->findSequence) {
                $completion($result);
            }
        });
    }

    /** Removes highlights and cancels a pending find result. */
    public function stopFindInPage(): void
    {
        ++$this->findSequence;
        if (
            $this->web instanceof Plugins\Chromium\LocalPage
            || $this->web instanceof Platform\iOS\Page && $this->untrusted
        ) {
            $this->web->stopFind();
            return;
        }
        $this->web->evaluate('window.__myphp && window.__myphp.stopFind()');
    }

    /** Snapshot the committed HTTPS page's certificate chain, leaf first, on isolated iOS 18+ WebKit.
     * Subject summaries are display text, validity dates are Unix seconds, fingerprints uppercase hex.
     * Empty if unavailable or unsupported. Not a trust decision; never use this to bypass TLS checks.
     * @return list<array{subject:string,sha256:string,notBefore:int,notAfter:int}>
     */
    public function certificateChain(): array
    {
        return (
            !$this->destroyed && $this->untrusted && $this->web instanceof Platform\iOS\Page
                ? $this->web->certificateChain()
                : []
        );
    }

    /** Isolated iOS WebKit: current document's camera and microphone prompt preferences.
     * Null when unavailable. Neither choice grants access.
     * @return array{context:int,camera:bool,microphone:bool}|null
     */
    public function mediaCapturePrompts(): ?array
    {
        return !$this->destroyed && $this->untrusted && $this->web instanceof Platform\iOS\Page
            ? $this->web->mediaCapturePrompts()
            : null;
    }

    /** After explicit user action, change Block to Ask (or back) on the current document.
     * Use the context from mediaCapturePrompts(); false if unsupported or stale.
     */
    public function setMediaCapturePrompts(int $context, bool $camera, bool $microphone): bool
    {
        return (
            !$this->destroyed
            && $this->untrusted
            && $this->web instanceof Platform\iOS\Page
            && $this->web->setMediaCapturePrompts($context, $camera, $microphone)
        );
    }

    /** Document token for an explicit popup choice on an isolated, secure iOS 27+ page. Zero if unavailable. */
    public function popupContext(): int
    {
        return !$this->destroyed && $this->untrusted && $this->web instanceof Platform\iOS\Page
            ? $this->web->popupContext()
            : 0;
    }

    /** After user approval only: one same-origin window.open GET with a live opener, within 20 seconds. */
    public function allowNextSameOriginPopup(int $context): bool
    {
        return (
            !$this->destroyed
            && $this->untrusted
            && $this->web instanceof Platform\iOS\Page
            && $this->web->allowNextSameOriginPopup($context)
        );
    }

    /**
     * Replace this isolated iOS view's exact HTTPS host preferences for future main-frame loads.
     * @param array<string, 'desktop'|'mobile'> $modes Up to 64 lowercase DNS names. Omit a host for WebKit's default.
     */
    public function setWebsiteContentModes(array $modes): bool
    {
        return (
            !$this->destroyed
            && $this->untrusted
            && $this->web instanceof Platform\iOS\Page
            && $this->web->setWebsiteContentModes($modes)
        );
    }

    /** Isolated iOS: opt into a host-owned HTTPS link menu with localized labels. Selection only emits linkAction. */
    public function setLinkMenu(
        string $open,
        string $newTab,
        string $background,
        string $copy,
        ?string $download = null,
    ): bool {
        return (
            !$this->destroyed
            && $this->untrusted
            && $this->web instanceof Platform\iOS\Page
            && $this->web->setLinkMenu($open, $newTab, $background, $copy, $download)
        );
    }

    /** Isolated iOS: ask before WebKit resends a POST. Without a prompt resubmissions are refused. */
    public function setFormResubmissionPrompt(string $message, string $cancel, string $send): bool
    {
        return (
            !$this->destroyed
            && $this->untrusted
            && $this->web instanceof Platform\iOS\Page
            && $this->web->setFormResubmissionPrompt($message, $cancel, $send)
        );
    }

    /** Isolated iOS WebKit: the current store's DNS groups, not individual origins or cookie values.
     * @return list<array{displayName:string,hasCookies:bool}>
     */
    public function websiteDataRecords(): array
    {
        if (!$this->web instanceof Platform\iOS\Page || !$this->untrusted || $this->destroyed) {
            throw new Platform\Unsupported('Website data groups require isolated iOS WebKit');
        }
        return $this->web->websiteRecords();
    }

    /** In an app task, remove one exact confirmed WebKit group from this page's store.
     * False if absent. Other pages may immediately create new data.
     */
    public function removeWebsiteDataRecord(string $displayName): bool
    {
        if (!$this->web instanceof Platform\iOS\Page || !$this->untrusted || $this->destroyed) {
            throw new Platform\Unsupported('Website data groups require isolated iOS WebKit');
        }
        return $this->web->websiteRecords($displayName)['removed'] ?? false;
    }

    /** Clear the Chromium storage data for the current HTTP(S) origin.
     * Pass the URL the trusted app confirmed; a changed origin is refused.
     * Completion reports native success, not that live pages cannot write
     * new data. This is not profile-wide cleanup or HTTP cache deletion.
     * System engines are not supported by this preview API. */
    public function clearSiteData(string $url, Closure $completion): void
    {
        if (!$this->web instanceof Plugins\Chromium\LocalPage) {
            throw new Platform\Unsupported('Site data clearing requires Chromium');
        }
        $this->web->clearSiteData($url, $completion);
    }

    /** Shows the print panel for the page, as a sheet of its window. */
    public function print(): void
    {
        $this->web->print($this->window->nativeHandle());
    }

    /** Upserts or removes an isolated CSS stylesheet by ID in the main frame (zero native bridge). */
    public function applyStyle(string $styleId, string $css): void
    {
        if (!$this->destroyed && $this->web instanceof Plugins\Chromium\LocalPage) {
            $this->web->applyStyle($styleId, $css);
        }
    }

    /** Captures the live page surface to a PNG file at $path (Chromium). */
    public function captureToFile(string $path): bool
    {
        return (
            !$this->destroyed
            && $this->web instanceof Plugins\Chromium\LocalPage
            && $this->web->captureToFile($path)
        );
    }

    /** Start Chromium's native Web Store consent and install flow for the currently shown item.
     * Returns false if it cannot start. Completion says success, failure, or null for cancellation.
     * @param Closure(?bool):void $completion */
    public function installWebStoreExtension(string $id, Closure $completion): bool
    {
        return (
            !$this->destroyed
            && $this->web instanceof Plugins\Chromium\LocalPage
            && $this->web->installWebStoreExtension($id, $completion)
        );
    }

    /** Clears cookies for a single URL/origin or the entire RequestContext when $url is empty (Chromium). */
    public function clearCookies(string $url = ''): bool
    {
        return !$this->destroyed && $this->web instanceof Plugins\Chromium\LocalPage && $this->web->clearCookies($url);
    }

    /** Deletes a single named cookie for $url in this page's RequestContext (Chromium). */
    public function deleteCookie(string $url, string $name): bool
    {
        return (
            !$this->destroyed
            && $this->web instanceof Plugins\Chromium\LocalPage
            && $this->web->deleteCookie($url, $name)
        );
    }

    /** Starts an async cookie snapshot for $url in this page's RequestContext (Chromium). */
    public function fetchCookies(string $url): bool
    {
        return !$this->destroyed && $this->web instanceof Plugins\Chromium\LocalPage && $this->web->fetchCookies($url);
    }

    /** Returns the latest visited cookies snapshot for this page (Chromium).
     * @return list<array{name:string,domain:string,path:string,secure:bool,httponly:bool}> */
    public function cookiesSnapshot(): array
    {
        if ($this->destroyed || !$this->web instanceof Plugins\Chromium\LocalPage) {
            return [];
        }
        $raw = json_decode($this->web->cookiesJson(), true);
        return is_array($raw) ? array_values($raw) : [];
    }

    /** Enables or disables interactive Boost Zap element picker on the page (zero native bridge). */
    public function setZapMode(bool $enabled): bool
    {
        return (
            !$this->destroyed
            && $this->web instanceof Plugins\Chromium\LocalPage
            && $this->web->setZapMode($enabled)
        );
    }

    /** Controls HTML5 media playback on the page: 0 = play/pause, 1 = next, -1 = previous. */
    public function mediaControl(int $action): bool
    {
        return (
            !$this->destroyed
            && $this->web instanceof Plugins\Chromium\LocalPage
            && $this->web->mediaControl($action)
        );
    }

    /**
     * The page as a PDF document, laid out for printing (its print style
     * sheets apply) on pages of the size $opts gives:
     * the PDF's bytes.
     *
     *     $pdf = $win->page()->printToPDF(new PDFOptions(PageSize::a4(), background: true));
     */
    public function printToPDF(PDFOptions $opts = new PDFOptions()): string
    {
        $size = $opts->pageSize ?? PageSize::letter();
        $m = $opts->margins ?? new Margins(0.4, 0.4, 0.4, 0.4);
        $result = null;
        $this->web->printToPDF(
            $this->window->nativeHandle(),
            $size->width,
            $size->height,
            $opts->landscape,
            [$m->top, $m->right, $m->bottom, $m->left],
            $opts->background,
            function (?string $pdf, ?string $error) use (&$result): void {
                $result = [$pdf, $error];
                RunLoop::completed();
            },
        );
        RunLoop::await(function () use (&$result): bool {
            return $result !== null || $this->destroyed;
        });
        if ($result === null) {
            throw new RuntimeException('myphp: the page went away while it printed');
        }
        return $result[0] ?? throw new RuntimeException($result[1]);
    }

    /** A PNG of the page as it shows. */
    public function capture(): string
    {
        $result = null;
        $this->web->capture(function (?string $png, ?string $error) use (&$result): void {
            $result = [$png, $error];
            RunLoop::completed();
        });
        RunLoop::await(function () use (&$result): bool {
            return $result !== null || $this->destroyed;
        });
        if ($result === null) {
            throw new RuntimeException('myphp: the page went away');
        }
        return $result[0] ?? throw new RuntimeException($result[1]);
    }

    // Trust.

    /**
     * Whether the page may call the app's bound methods (the reference implementation's trusted
     * pages): the app's own (WindowOptions' html, file:, the frontend and
     * the schemes Protocol serves), the dev server under `myphp dev`, and
     * PageOptions::$trustedOrigins. Documents tell these pages their
     * paths; permissions are theirs by default.
     */
    public function isTrusted(): bool
    {
        return !$this->untrusted && Frontend::isTrusted($this->web->url(), $this->trustedOrigins);
    }

    /** @internal whether pages of $origin ("scheme://host") are trusted here, as for CORS: none in an untrusted page */
    public function trusts(string $origin): bool
    {
        return !$this->untrusted && Frontend::isTrusted($origin, $this->trustedOrigins);
    }

    /**
     * Moves a video of the page into picture in picture, or the one out
     * back into the page, as the button of a video's controls does, for a
     * menu item or a shortcut of the app; the page needs no click (the reference implementation's
     * TogglePictureInPicture). WebKit's private _togglePictureInPicture
     * moves the video WebKit picks for its media controls, where it can (a
     * Mac with a Touch Bar); elsewhere the page's script moves the video
     * playing, else the largest, of its document. Nothing in a page without
     * PageOptions::$pictureInPicture, where WebKit refuses it.
     *
     * $on true or false puts it there or takes it back, null toggles. $automatic is the app's own request, not the user's
     * (Nook's on a tab switched away from): a video not playing, muted, looping or upright (a feed's short) stays. Chromium
     * (CEF, WebView2) runs the page's script with a user's gesture, which knows the video's state.
     */
    public function togglePictureInPicture(?bool $on = null, bool $automatic = false): void
    {
        if (!$this->pip || $this->destroyed) {
            return;
        }
        // Chromium's (CEF's, WebView2's) runs the script, which knows the video's state; WebKit's picks its video itself.
        if ($this->web instanceof Plugins\Chromium\LocalPage || $this->web instanceof Platform\Windows\WebView) {
            $this->web->togglePictureInPicture(self::pipScript($on, $automatic));
            return;
        }
        if ($automatic) {
            throw new Platform\Unsupported(
                'Automatic picture in picture needs Chromium: WebKit picks its video itself',
            );
        }
        if ($on !== null && $on === $this->isPictureInPictureActive()) {
            return;
        }
        $this->web->togglePictureInPicture(self::pipScript(null, false));
    }

    /** Whether a video of the page is in picture in picture, whoever put it there: togglePictureInPicture, the video's controls or the page's script. */
    public function isPictureInPictureActive(): bool
    {
        return !$this->destroyed && ($this->web->pictureInPictureActive() || $this->pip && $this->pipActive);
    }

    /** @internal whether the page is someone else's (PageOptions::$untrusted) */
    public function isUntrusted(): bool
    {
        return $this->untrusted;
    }

    /** @internal the origin of a page at $url, as scheme://host[:port], lower-case; that of the page that made it for a blob: URL */
    public static function origin(string $url): string
    {
        if (strncasecmp($url, 'blob:', 5) === 0) {
            $url = substr($url, 5);
        }
        $u = parse_url($url);
        if ($u === false) {
            return '';
        }
        return strtolower(
            ($u['scheme'] ?? '') . '://' . ($u['host'] ?? '') . (isset($u['port']) ? ":{$u['port']}" : ''),
        );
    }

    // The bridge.

    /** @internal sends an event to the page, held until its DOM is ready */
    public function event(string $name, mixed $payload): void
    {
        if (!$this->bridgeEnabled) {
            return;
        } // the restricted alternate backend has no document bridge
        $msg = ['t' => 'event', 'n' => $name, 'p' => $payload];
        if (!$this->domReady) {
            if (count($this->held) === self::MAX_HELD) {
                array_shift($this->held);
            }
            $this->held[] = $msg;
            return;
        }
        $this->deliver($msg);
    }

    /** @internal hands a bridge message (a reply, an event, a channel's value) to the page */
    public function deliver(array $message): void
    {
        if (!$this->destroyed) {
            $this->web->deliver($message);
        }
    }

    /** @internal the context of the calls of the document shown now (Ipc) */
    public function callContext(): CallContext
    {
        return $this->callContext ??= new CallContext($this->window, $this);
    }

    /** @internal a channel the page passed to a call, by its id */
    public function openChannel(int $id, string $secret): Channel
    {
        return $this->channels[$id] = new Channel(
            fn(array $m) => $this->deliver($m),
            function () use ($id): void {
                unset($this->channels[$id]);
            },
            $id,
            $secret,
        );
    }

    /** @internal */
    public function channel(int $id): ?Channel
    {
        return $this->channels[$id] ?? null;
    }

    /** @internal the page goes with its window or web view */
    public function destroy(): void
    {
        if ($this->destroyed) {
            return;
        }
        $this->endDocument();
        $this->destroyed = true;
        RunLoop::completed();
        $this->web->close();
        $this->session?->detach(); // the last page of an ephemeral session takes its data with it
        if ($this->web instanceof Platform\iOS\Page) {
            $this->listeners = [];
            if ($this->webView instanceof WebView) {
                $this->webView = \WeakReference::create($this->webView);
            }
        }
    }

    /** @internal whether the page went with its window or web view */
    public function isDestroyed(): bool
    {
        return $this->destroyed;
    }

    /** @internal the desktop's preferences or the language the app shows changed: pages loaded later get them at document start, this one by its event */
    public function settingsChanged(bool $locale): void
    {
        $this->refreshScripts();
        if ($locale) {
            $this->event('myphp:locale', self::locale());
        } else {
            $this->event('myphp:preferences', Theme::preferences());
        }
    }

    /** @internal the room of the window controls changed */
    public function sendTitleBar(): void
    {
        if ($this->webView === null && $this->window->hasHiddenTitleBar()) {
            $this->event('myphp:title-bar', $this->titleBar());
        }
    }

    /** @internal files dropped on the page, where: its trusted page hears of them too @param list<string> $paths */
    public function filesDropped(array $paths, float $x, float $y): void
    {
        if ($this->isTrusted()) { // local paths are none of other pages' business
            $this->event('myphp:file-drop', ['paths' => $paths, 'x' => (int) $x, 'y' => (int) $y]);
        }
    }

    /** The scripts pages get at document start: the bridge, the preferences, the room of the title bar, the preload script. @return list<string> */
    private function scripts(): array
    {
        $config =
            [
                'platform' => self::jsPlatform(),
                'windowId' => $this->window->id,
                'version' => App::VERSION,
                'secret' => $this->secret,
            ] + self::locale();
        if ($this->pip) {
            $config['pip'] = true; // the bridge tells whether the document has a video in picture in picture
        }
        if (($fit = $this->fitContent()) !== null) {
            $config['fit'] = $fit->limits($this->zoomNow()); // the bridge lays the root out within them, in the page's CSS pixels
        }
        $tell = fn(string $name, mixed $p) => (
            'window.myphp&&window.myphp.__deliver('
            . json_encode(['t' => 'event', 'n' => $name, 'p' => $p], JSON_THROW_ON_ERROR)
            . ');'
        );
        $scripts = [str_replace(
            '__CONFIG__',
            json_encode($config, JSON_THROW_ON_ERROR),
            (string) file_get_contents(__DIR__ . '/Native/bridge.js'),
        )];
        $scripts[] = $tell('myphp:preferences', Theme::preferences());
        if ($this->webView === null && $this->window->hasHiddenTitleBar()) {
            $scripts[] = $tell('myphp:title-bar', $this->titleBar());
        }
        if ($this->preload !== '') {
            $scripts[] = [$this->preload, $this->preloadAllFrames];
        }
        return $scripts;
    }

    private function refreshScripts(): void
    {
        if ($this->bridgeEnabled && !$this->destroyed) {
            $this->web->setUserScripts($this->scripts());
        }
    }

    /** The room of the window controls in the page's CSS pixels. @return array{height: float, left: float, right: float} */
    private function titleBar(): array
    {
        $zoom = $this->zoomNow();
        return array_map(fn(float $v) => $v / $zoom, $this->window->titleBar());
    }

    /** The page's zoom, its options' before its web view is made. */
    private function zoomNow(): float
    {
        $zoom = isset($this->web) ? $this->web->zoom() : $this->zoom;
        return $zoom > 0 ? $zoom : 1.0;
    }

    /** The limits of the window's size this page takes the size of its content to (FlyoutOptions::$fitContent, WindowOptions::$fitContent): the window's page's alone, null for others. */
    private function fitContent(): ?Native\FitContent
    {
        return $this->webView === null ? $this->window->fitContent() : null;
    }

    /** The system the page tells it runs on, in Node.js' process.platform names. */
    private static function jsPlatform(): string
    {
        return PHP_OS_FAMILY === 'Windows' ? 'win32' : self::goos();
    }

    /** The system as Go's GOOS names it, which session states carry: darwin, linux, windows. */
    private static function goos(): string
    {
        return strtolower(PHP_OS_FAMILY);
    }

    /** @return array{locale: string, dir: string} */
    private static function locale(): array
    {
        $l = App::locale();
        return ['locale' => $l, 'dir' => I18n::direction($l)->value];
    }

    /** A message the page's bridge posted. */
    private function message(string $raw): void
    {
        if ($this->untrusted && strlen($raw) > self::MAX_UNTRUSTED_MESSAGE) {
            return; // what the bridge posts is smaller
        }
        switch ($raw) {
            case '{"t":"theme-color","v":""}':
                $this->setThemeColor(null);
                return;
            case '{"t":"dom-ready"}':
                $this->domReady = true;
                $held = $this->held;
                $this->held = [];
                foreach ($held as $m) {
                    $this->deliver($m);
                }
                $this->sendTitleBar(); // the script at document start may have told a later page the room before a change
                $this->deliver(['t' => 'event', 'n' => 'myphp:locale', 'p' => self::locale()]); // one that started loading as the language changed had the one before
                $this->emit('domReady');
                $this->window->pageReady($this);
                return;
            case '{"t":"escape"}': // an Escape the page left (no handler called preventDefault)
                $this->window->pageEscape($this);
                return;
            case '{"t":"pip","v":true}':
            case '{"t":"pip","v":false}':
                $this->pipActive = $raw === '{"t":"pip","v":true}';
                return;
            case '{"t":"drag"}':
                if (!$this->untrusted) {
                    $this->window->pageDrag(1);
                }
                return;
            case '{"t":"dblclick"}':
                if (!$this->untrusted) {
                    $this->window->pageDrag(2);
                }
                return;
        }
        if (str_starts_with($raw, '{"t":"context-menu",')) {
            // What a context menu about to open was opened on, which WebKit does not tell (an untrusted page's record over 4 KiB, as of a long selection, is dropped with the rest).
            if (($this->listeners['contextMenu'] ?? []) !== [] && is_array($m = json_decode($raw, true))) {
                $this->contextTarget = $m;
            }
            return;
        }
        if (str_starts_with($raw, '{"t":"content-size",')) {
            $c = ($fit = $this->fitContent()) === null
                ? null
                : Native\FitContent::told((array) json_decode($raw, true));
            if ($c !== null) {
                $this->window->fitContentSize($c, $this->zoomNow());
            }
            return;
        }
        if (str_starts_with($raw, '{"t":"post",')) { // a message the page posted to the app, its listeners' alone
            $m = json_decode($raw, true);
            if (is_array($m) && is_string($m['n'] ?? null)) {
                $this->emit('message', $m['n'], $m['d'] ?? null);
            }
            return;
        }
        if (str_starts_with($raw, '{"t":"theme-color","v":"#')) {
            $this->setThemeColor(self::parseThemeColor((string) (json_decode($raw, true)['v'] ?? '')));
            return;
        }
        $reply = Ipc::handle($raw, $this->secret, $this);
        if ($reply !== null) {
            $this->deliver($reply);
        }
    }

    /** The document shown goes: its calls' context ends, its channels close. */
    private function endDocument(): void
    {
        $this->callContext?->cancel();
        $this->callContext = null;
        foreach ($this->channels as $ch) {
            $ch->closedByPage();
        }
        $this->channels = [];
    }

    /** Whether the page's main frame goes to $url: the reload of HTML loadHTML loaded loads it again; the app's own loads go; an untrusted page's no further than its origin without listeners; else 'willNavigate' listeners decide. */
    private function decideNavigation(
        string $url,
        bool $user,
        bool $reload,
        bool $unasked,
        bool $nativeTarget = false,
    ): bool {
        if (
            self::historyStub($url) !== null
            || $this->stubFor !== null
            && in_array(strtolower((string) parse_url($url, PHP_URL_SCHEME)), ['http', 'https'], true)
        ) {
            return true; // a restored history's own documents, and the page one stands for, which it goes to in its place
        }
        $doc = $this->html;
        if ($reload && $doc !== null && $doc[2]) {
            App::later(function () use ($doc): void {
                if ($this->html === $doc && !$this->destroyed) {
                    $this->loadHTML($doc[0], $doc[1]);
                }
            });
            return false;
        }
        if ($unasked) {
            return true;
        }
        if ($this->untrusted && ($this->listeners['willNavigate'] ?? []) === []) {
            // iOS pins server hops and explicit history traversals before asking the app.
            return $nativeTarget && $this->web instanceof Platform\iOS\Page || self::origin($url) === $this->origin;
        }
        $e = new NavigateEvent($url, $user);
        $this->emit('willNavigate', $e);
        return !$e->prevented;
    }

    /**
     * A popup Chromium made with this page as its opener (a sign-in window): the handler decides as it does for the
     * system's, and the window it gives shows the page whole, its own web view; refused, or its handler gone, it goes.
     */
    private function chromiumPopup(int $id, string $url, int $width, int $height): void
    {
        $runtime = Plugins\Chromium\Runtime::current();
        $popup = $runtime->popup($id);
        $refuse = static fn() => $runtime->closePage($popup, static fn() => null);
        try {
            $opts = $this->openHandler === null
                ? null
                : ($this->openHandler)(new WindowOpenRequest($url, '', $width, $height, true));
        } catch (\Throwable $e) {
            $refuse();
            throw $e;
        }
        if ($opts === null) {
            $refuse();
            return;
        }
        $o = clone $opts;
        if ($width > 0 && $height > 0) {
            [$o->width, $o->height] = [$width, $height];
        }
        [$o->url, $o->html] = [null, null];
        $view = null;
        $o->content = UI\Content::view(static function () use (&$view) {
            return $view === null ? \EmptyView() : \WebView($view);
        });
        try {
            $child = new Window($o);
            $view = Plugins\Chromium\Preview::adopting($popup, static fn() => $child->newWebView(new WebViewOptions(
                page: new PageOptions(untrusted: true),
                engine: WebEngine::Chromium,
            )));
        } catch (\Throwable $e) {
            if (isset($child)) {
                $child->close();
            }
            if ($view === null) {
                $refuse();
            }
            throw $e;
        }
        $view->page()->closesWindow = true;
    }

    /** The native web view's hooks. */
    private function wire(): void
    {
        $w = $this->web;
        if ($w instanceof Platform\iOS\Page) {
            $w->onFavicon = fn(string $url, string $png) => $this->emit('faviconChanged', $url, $png);
            $w->onSecurity = fn(string $url, bool $secure) => $this->emit('securityChanged', $url, $secure);
            $w->onBlockedLink = fn(string $url, bool $new) => $this->emit('blockedLink', $url, $new);
            $w->onLinkAction = fn(string $url, string $action) => $this->emit('linkAction', $url, $action);
            $w->onDownloadLink = fn(string $url) => $this->emit('downloadLink', $url);
            $w->onDownloadProgress = fn(DownloadProgress $progress) => $this->emit('downloadProgress', $progress);
            $w->onExport = fn(string $result, ...$details) => $this->emit('downloadExported', $result, ...$details);
            // A reload of base-less HTML must reply to WebKit's pending policy
            // ticket. An unrelated App::later load could outlive Stop.
            $w->htmlForReload = fn(): ?string => $this->html[2] ?? false ? $this->html[0] : null;
        }
        if ($w instanceof Plugins\Chromium\LocalPage || $w instanceof Platform\iOS\Page) {
            $w->onMouseDown = fn() => $this->emit('mouseDown');
            $w->onLoading = fn(bool $loading, bool $back, bool $forward) => $this->emit(
                'loadingChanged',
                $loading,
                $back,
                $forward,
            );
            // An address notification is not a document commit: fragments and
            // history.pushState must not reset DOM readiness or document state.
            $w->onAddress = function (string $url): void {
                if (self::historyStub($url) === null) {
                    $this->emit('addressChanged', $url);
                }
            };
        }
        if ($w instanceof Plugins\Chromium\LocalPage) {
            $w->onNewTab = fn(string $url, bool $background) => $this->emit('newTabRequested', $url, $background);
            $w->onWindowOpen = $this->chromiumPopup(...);
            $w->onPictureInPicture = fn(bool $active, bool $playing) => $this->emit(
                'pictureInPictureChanged',
                $active,
                $playing,
            );
            $w->onFavicon = fn(string $url, string $png) => $this->emit('faviconChanged', $url, $png);
            $w->onDownloadProgress = fn(DownloadProgress $progress) => $this->emit('downloadProgress', $progress);
        }
        $w->onNavigate = function (
            string $url,
            bool $user,
            bool $reload,
            bool $unasked,
            bool $nativeTarget = false,
        ) use ($w): bool {
            $allow = $this->decideNavigation($url, $user, $reload, $unasked, $nativeTarget);
            if ($allow && $this->pip) {
                $w->leavingPage($this->pipActive); // a page leaving with a video in picture in picture is kept out of the back/forward cache
            }
            return $allow;
        };
        $w->onCommit = function (string $url) use ($w): void {
            if (($stub = self::historyStub($url)) !== null) { // a restored history's document: the app sees the page it stands for, when that loads
                $this->stubFor = $stub['url'];
                if ($this->restoreQueue !== []) {
                    $next = array_shift($this->restoreQueue);
                    App::later(function () use ($w, $next): void {
                        if (!$this->destroyed) {
                            $w->loadURL($next);
                        }
                    });
                }
                return;
            }
            $this->stubFor = null;
            ++$this->findSequence;
            if ($this->html !== null) {
                $base = $this->html[1] === '' ? 'about:blank' : $this->html[1];
                $trim = fn(string $u) => rtrim(explode('#', $u, 2)[0], '/');
                // A ticketed iOS reload recommits the same bundled document.
                $reissued = $w instanceof Platform\iOS\Page && $url === 'about:blank';
                if (!$reissued && ($this->html[2] || $this->untrusted && $w instanceof Platform\iOS\Page)) {
                    $this->html = null; // another document replaced it
                } elseif ($trim($url) === $trim($base)) {
                    $this->html[2] = true;
                }
            }
            $this->domReady = false;
            $this->themeColorPending = true;
            if ($this->untrusted) {
                $this->origin = self::origin($url);
            }
            $this->endDocument();
            $this->emit('didNavigate', $url);
        };
        $w->onChange = function (string $key): void {
            if ($key === '_isPlayingAudio') {
                if (($a = $this->web->isAudible()) !== $this->audible) {
                    $this->audible = $a;
                    $this->emit('audibleChanged', $a);
                }
                return;
            }
            foreach (CaptureKind::cases() as $kind) {
                $s = CaptureState::from($this->web->captureState($kind->value));
                if ($s !== ($this->capture[$kind->value] ?? CaptureState::None)) {
                    $this->capture[$kind->value] = $s;
                    $this->emit('captureStateChanged', $kind, $s);
                }
            }
        };
        $w->onFinish = function (): void {
            if ($this->themeColorPending) {
                $this->setThemeColor(null);
            } // no bridge told one
            $this->emit('didFinishLoad');
            $this->window->pageReady($this); // pages without the bridge, as images, never tell their DOM is ready
        };
        $w->onFail = function (string $url, int $code, string $desc, ?string $domain = null): void {
            if ($this->themeColorPending) {
                $this->setThemeColor(null);
            }
            $this->emit('didFailLoad', new LoadError($url, $code, $desc, $domain));
        };
        $w->onGone = fn(string $reason) => $this->emit('renderProcessGone', $reason);
        if ($w instanceof Plugins\Chromium\LocalPage) {
            $w->onStatusMessage = fn(string $text) => $this->emit('statusMessage', $text);
            $w->onFocus = fn() => $this->emit('focus');
            $w->onTopColor = function (string $hex): void {
                if (preg_match('/^#([0-9a-f]{6})$/iD', $hex, $m) !== 1) {
                    throw new RuntimeException("myphp: the page's top color, \"$hex\", is no color");
                }
                if (($c = (int) hexdec($m[1])) === $this->topColor) {
                    return;
                }
                $this->topColor = $c;
                $this->emit('topColorChanged', $c);
            };
        }
        $w->onTitle = function (string $title): void {
            if ($title === '' || $this->stubFor !== null) {
                return;
            }
            $e = new TitleEvent($title);
            $this->emit('pageTitleUpdated', $e);
            if (!$e->prevented && $this->webView === null) {
                $this->window->pageTitled($title);
            }
        };
        $w->onClosedByPage = function (): void {
            if ($this->webView === null || $this->closesWindow) { // a web view's page does not close its window, a popup's does
                App::later($this->window->close(...));
            }
        };
        $w->onOpen = function (string $url, string $frame, int $width, int $height, $configuration, bool $user) {
            if ($this->openHandler === null) {
                if ($this->untrusted) {
                    return null; // neither a window nor the browser, unless the app decides
                }
                $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
                if ($scheme === 'http' || $scheme === 'https') {
                    App::later(fn() => Shell::openExternal($url));
                }
                return null;
            }
            $opts = ($this->openHandler)(new WindowOpenRequest($url, $frame, $width, $height, $user));
            if ($opts === null) {
                return null;
            }
            $child = Window::opened($opts, $width, $height, $configuration);
            return $child->page()->web->handle();
        };
        $w->onPanel = $this->panel(...);
        $w->onContextMenu = function ($menu, $event) use ($w): void {
            if (($this->listeners['contextMenu'] ?? []) === []) {
                $this->contextTarget = null;
                return; // WebKit's menu as it is
            }
            $w->showContextMenu($menu, $event, function (Menu $m, ?array $at): ContextMenuEvent {
                $r = $this->contextTarget;
                $this->contextTarget = null;
                if (
                    $r !== null
                    && !Native\ContextMenus::recordOf(
                        (float) ($r['x'] ?? 0),
                        (float) ($r['y'] ?? 0),
                        $at !== null,
                        $at[0] ?? 0.0,
                        $at[1] ?? 0.0,
                        $this->zoomNow(),
                    )
                ) {
                    $r = null; // another click's: the page's own document hears none of a click in a frame, and one it cancelled opened no menu
                }
                $s = fn(string $k): string => is_string($r[$k] ?? null) ? $r[$k] : '';
                $e = new ContextMenuEvent(
                    $s('l'),
                    $s('lt'),
                    $s('i'),
                    $s('m'),
                    $s('s'),
                    (bool) ($r['e'] ?? false),
                    '',
                    $m,
                );
                $this->emit('contextMenu', $e);
                return $e;
            });
        };
        $w->onPermission = function (array $kinds, string $origin): bool|PermissionDecision {
            if ($this->web instanceof Platform\iOS\Page && $this->untrusted) {
                return false; // Never apply the trusted frontend's opaque-origin default.
            }
            $chromium = $this->web instanceof Plugins\Chromium\LocalPage;
            if ($this->permissionHandler === null) {
                return !$chromium && ($origin === '://' || $this->trusts($origin));
            }
            $answer = ($this->permissionHandler)(new PermissionRequest($kinds, $origin));
            if ($answer instanceof PermissionDecision) {
                return $chromium ? $answer : $answer === PermissionDecision::Allow;
            }
            return $chromium ? $answer === true : (bool) $answer;
        };
        $w->onDownload = function (string $url, string $suggested): ?string {
            if ($this->untrusted && ($this->listeners['willDownload'] ?? []) === []) {
                return null; // nothing, unless the app decides
            }
            $e = new DownloadEvent($url, Download::fileName($suggested), '');
            // Chromium requires an explicit destination from the app's
            // listener. Do not default a web-originated request to a path.
            if (!$this->web instanceof Plugins\Chromium\LocalPage) {
                $dir = getenv('HOME') . '/Downloads';
                if (is_dir($dir) || @mkdir($dir, 0755, true)) {
                    $e->path = Download::uniquePath("$dir/{$e->suggestedName}");
                }
            }
            $this->emit('willDownload', $e);
            return $e->prevented || $e->path === '' ? null : $e->path;
        };
        $w->onDownloadDone = fn(string $url, string $path, ?string $error) => $this->emit(
            'downloadDone',
            new Download($url, $path, $error),
        );
        $w->onScheme = function (array $r, Native\SchemeTask $task): void {
            [$method, $url, $headers, $body] = $r;
            Native\Scheme::serve(
                new ProtocolRequest($method, $url, $headers, $body, $this->window, $this),
                $task,
                $this->trusts(...),
            );
        };
        $w->onSchemeDownload = function (string $url) use ($w): void {
            App::later(fn() => Native\Scheme::download(
                $url,
                new ProtocolRequest('GET', $url, [], '', $this->window, $this),
                $w->onDownload,
                $w->onDownloadDone,
            ));
        };
    }

    /** alert(), confirm(), prompt() and file inputs, as sheets of the window (the reference implementation's jsAlert, jsConfirm, jsPrompt, jsFileInput). */
    private function panel(string $kind, mixed ...$args): mixed
    {
        $t = L10n::in(App::locale());
        switch ($kind) {
            case 'alert':
                Dialog::message(new MessageOptions($this->window, message: $args[0], buttons: [$t->get('ok')]));
                return null;
            case 'confirm':
                return (
                    Dialog::message(
                        new MessageOptions(
                            $this->window,
                            message: $args[0],
                            buttons: [$t->get('ok'), $t->get('cancel')],
                            cancelButton: 1,
                        ),
                    )->button === 0
                );
            case 'prompt':
                return Dialog::prompt($this->window, $args[0], $args[1]);
            default: // 'files'
                return Dialog::chooseForPage($this->window, $args[0], $args[1]);
        }
    }

    /** $path, absolute, or found relative to the working directory, the script's directory or the bundle's Resources. */
    private static function resolveFile(string $path): string
    {
        if (\MyPHP\Native\Paths::isAbsolute($path)) {
            if (!file_exists($path)) {
                throw new RuntimeException("myphp: file \"$path\" not found");
            }
            return $path;
        }
        $dirs = [(string) getcwd(), dirname((string) realpath($_SERVER['argv'][0] ?? '.'))];
        if (($res = Native\Bundle::resources()) !== null) {
            $dirs[] = $res;
        }
        foreach ($dirs as $d) {
            if (file_exists("$d/$path")) {
                return "$d/$path";
            }
        }
        throw new RuntimeException("myphp: file \"$path\" not found");
    }
}
