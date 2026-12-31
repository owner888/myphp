<?php

declare(strict_types=1);

namespace MyPHP\Plugins\Chromium;

use Closure;
use FFI;
use MyPHP\{App, Logger, PathName};
use MyPHP\Native\{Bundle, Mem};
use RuntimeException;
use Throwable;
use WeakMap;
use WeakReference;

/** @internal One native Chromium runtime; the public Page/WebView backend is not yet exposed. */
final class Runtime
{
    private static ?self $active = null; // retains the native callback holder until explicit shutdown
    private bool $stopped = false, $dispatchQueued = false, $quitWaiting = false, $resetProfile = false;
    private ?NamedProfileResetResult $namedReset = null;
    /** @var array<int, array{page: PageHandle, after: Closure}> Strong ownership until native close acknowledgement. */
    private array $closingPages = [];
    /** @var array<string,true> Private window contexts waiting for page release. */
    private array $privateClosing = [];
    /** @var WeakMap<PageHandle, true> */
    private readonly WeakMap $pages;
    private readonly \FFI\CData $wakeHolder;
    private readonly \FFI\CData $runtimeResult;
    private int $nextRuntimeRequest = 1;
    /** @var array<int, Closure> */
    private array $runtimeCallbacks = [];

    private function __construct(
        private readonly FFI $ffi,
        private readonly bool $remote,
        private readonly ?ProfileDirectory $profile,
    ) {
        $this->pages = new WeakMap();
        $this->runtimeResult = $ffi->new('myphp_cef_runtime_result_t');
        $this->wakeHolder = $ffi->new('struct { void (*wake)(void); }');
        $weak = WeakReference::create($this);
        // Only the native pump's post-work main-thread wakeup reaches PHP;
        // actual Page listeners run on a subsequent MyPHP run-loop turn.
        $this->wakeHolder->wake = static function () use ($weak): void {
            try {
                $weak->get()?->queueDispatch();
            } catch (Throwable $e) {
                Logger::error($e->getMessage(), 'chromium');
            }
        };
        $ffi->myphp_cef_set_event_wakeup($this->wakeHolder->wake);
    }

    /** Explicit, bundled runtime only. Must run before Cocoa's shared application is created. */
    public static function start(
        string $hostLibrary,
        string $cefLibrary,
        string $bundle,
        string $cache,
        string $executable,
        bool $fixtureKeychain = false,
        bool $remote = false,
        string $keychainService = 'MyPHP CEF Probe Safe Storage',
        string $keychainAccount = 'MyPHP CEF Probe',
    ): self {
        if ($fixtureKeychain && $remote) {
            throw new RuntimeException('Chromium remote browsing requires the real keychain');
        }
        if ($keychainService === '' || $keychainAccount === '') {
            throw new RuntimeException('Chromium requires an app-specific keychain identity');
        }
        if (PHP_OS_FAMILY !== 'Darwin' || php_uname('m') !== 'arm64') {
            throw new RuntimeException('Chromium prototype requires macOS arm64');
        }
        if (self::$active !== null) {
            throw new RuntimeException('Chromium runtime is already initialized');
        }
        if (App::running()) {
            throw new RuntimeException('Chromium must initialize before App::run');
        }
        if (!is_file($hostLibrary) || !is_file($cefLibrary)) {
            throw new RuntimeException('Chromium runtime is missing from the app bundle');
        }
        if ($fixtureKeychain && (!is_dir($cache) || count(scandir($cache) ?: []) !== 2)) {
            throw new RuntimeException('Chromium fixture keychain requires a new empty test profile');
        }
        $profile = $remote ? ProfileDirectory::open($cache) : null;
        if ($profile !== null) {
            $cache = $profile->path;
        }
        $ffi = FFI::cdef(<<<'C'
        int myphp_cef_init(const char*, const char*, const char*, const char*, const char*, const char*, int, int);
        int myphp_cef_init_exit_code(void);
        uint64_t myphp_cef_pump_count(void);
        void myphp_cef_set_event_wakeup(void (*wake)(void));
        int myphp_cef_ready(void);
        int myphp_cef_prepare_profile(const char*, int);
        int myphp_cef_release_private_profile(const char*);
        int myphp_cef_private_profile_count(void);
        int myphp_cef_tab_requests(uint64_t, int);
        int myphp_cef_window_open_requests(uint64_t, int);
        int myphp_cef_adopt(uint64_t, void*, void*);
        int myphp_cef_file_selection_requests(uint64_t, int);
        int myphp_cef_file_selection_pending(uint64_t, uint64_t);
        int myphp_cef_decide_file_selection(uint64_t, uint64_t, const char*);
        int myphp_cef_auth_requests(uint64_t, int);
        int myphp_cef_auth_pending(uint64_t, uint64_t);
        int myphp_cef_decide_auth(uint64_t, uint64_t, const char*, const char*);
        int myphp_cef_permission_requests(uint64_t, int);
        int myphp_cef_permission_pending(uint64_t, uint64_t);
        int myphp_cef_site_permission_state(uint64_t, const char*, int);
        int myphp_cef_reset_site_permissions(uint64_t, const char*);
        int myphp_cef_decide_permission(uint64_t, uint64_t, int);
        int myphp_cef_download_requests(uint64_t, int);
        int myphp_cef_download_url(uint64_t, const char*);
        int myphp_cef_favicon_requests(uint64_t, int);
        int myphp_cef_top_color_requests(uint64_t, int);
        int myphp_cef_audible_requests(uint64_t, int);
        int myphp_cef_picture_in_picture_requests(uint64_t, int);
        int myphp_cef_set_menu_labels(const char*);
        int myphp_cef_clear_site_data(uint64_t, const char*, uint64_t);
        int myphp_cef_download_decide(uint64_t, uint32_t, const char*);
        int myphp_cef_download_control(uint64_t, uint32_t, int);
        uint64_t myphp_cef_open(void*, void*, int, const char*, const char*, int);
        int myphp_cef_place(uint64_t, double, double, double, double);
        int myphp_cef_place_clipped(uint64_t, double, double, double, double, double, double, double, double);
        void* myphp_cef_clip_view(uint64_t);
        void myphp_cef_focus(uint64_t);
        const char* myphp_cef_title(uint64_t);
        int myphp_cef_load_status(uint64_t);
        uint64_t myphp_cef_load_count(uint64_t);
        int myphp_cef_is_loading(uint64_t);
        int myphp_cef_can_go_back(uint64_t);
        int myphp_cef_can_go_forward(uint64_t);
        const char* myphp_cef_url(uint64_t);
        int myphp_cef_load(uint64_t, const char*);
        int myphp_cef_go_back(uint64_t);
        int myphp_cef_go_forward(uint64_t);
        int myphp_cef_reload(uint64_t, int);
        int myphp_cef_stop(uint64_t);
        int myphp_cef_zoom_step(uint64_t, int);
        int myphp_cef_set_zoom_level(uint64_t, double);
        double myphp_cef_get_zoom_level(uint64_t);
        int myphp_cef_find(uint64_t, const char*, int, int, int, uint64_t);
        int myphp_cef_stop_find(uint64_t);
        int myphp_cef_open_devtools(uint64_t);
        int myphp_cef_close_devtools(uint64_t);
        int myphp_cef_is_devtools_opened(uint64_t);
        int myphp_cef_set_audio_muted(uint64_t, int);
        int myphp_cef_is_audio_muted(uint64_t);
        int myphp_cef_print(uint64_t);
        int myphp_cef_set_content_blocker(int, const char*, const char*);
        int myphp_cef_apply_style(uint64_t, const char*, const char*);
        int myphp_cef_capture_png(uint64_t, const char*);
        int myphp_cef_clear_cookies(uint64_t, const char*);
        int myphp_cef_delete_cookie(uint64_t, const char*, const char*);
        int myphp_cef_fetch_cookies(uint64_t, const char*);
        const char* myphp_cef_cookies_json(uint64_t);
        const char* myphp_cef_navigation_history(uint64_t);
        int myphp_cef_set_zap_mode(uint64_t, int);
        int myphp_cef_set_default_browser(void);
        int myphp_cef_generate_noise_tile(int, int, uint8_t*);
        void myphp_cef_filter_reset(void);
        int myphp_cef_filter_parse(const char*, size_t);
        int myphp_cef_filter_replace(const char*, size_t);
        int myphp_cef_filter_rule_count(void);
        const char* myphp_cef_filter_cosmetic_css(const char*);
        int myphp_cef_media_control(uint64_t, int);
        int myphp_cef_picture_in_picture(uint64_t, const char*);
        int myphp_cef_is_quit_key_held(void);
        int myphp_cef_show_quit_hud(const char*, double);
        int myphp_cef_passwords_supported(void);
        int myphp_cef_webstore_supported(void);
        int myphp_cef_webstore_items(const char*, char*, size_t);
        int myphp_cef_webstore_manage(const char*, const char*, int);
        int myphp_cef_webstore_install(uint64_t, const char*);
        int myphp_cef_load_bundled_blocker(const char*);
        int myphp_cef_blocker_policy(const char*, const char*, const char*);
        int myphp_cef_password_requests(uint64_t, int);
        int myphp_cef_manage_password_requests(uint64_t, int);
        int myphp_cef_decide_password(uint64_t, uint64_t, int, const char*, const char*);
        int myphp_cef_passwords_get_prefs(const char*, int*, int*);
        int myphp_cef_passwords_set_prefs(const char*, int, int);
        int myphp_cef_passwords_list(const char*, uint64_t);
        int myphp_cef_passwords_add(const char*, const char*, const char*, const char*, const char*, const char*, uint64_t);
        int myphp_cef_passwords_update(const char*, const char*, const char*, const char*, const char*, const char*, const char*, const char*, const char*, uint64_t);
        int myphp_cef_passwords_remove(const char*, const char*, const char*, const char*, const char*, const char*, int, uint64_t);
        int myphp_cef_authenticate_user(const char*, uint64_t);
        typedef struct { uint64_t request; int kind, ok; const char* payload; } myphp_cef_runtime_result_t;
        int myphp_cef_take_runtime_result(myphp_cef_runtime_result_t*);
        void myphp_cef_close(uint64_t);
        int myphp_cef_closed(uint64_t);
        int myphp_cef_release_page(uint64_t);
        int myphp_cef_page_count(void);
        typedef struct { int kind, code, flags; const char* url; const char* text; uint64_t request; int64_t received, total; const void* bytes; uint64_t bytes_size; } myphp_cef_event_t;
        int myphp_cef_take_event(uint64_t, myphp_cef_event_t*);
        int myphp_cef_live_page_handlers(void);
        int myphp_cef_live_runtime_handlers(void);
        int myphp_cef_shutdown(void);
        C, $hostLibrary);
        $result = $ffi->myphp_cef_init(
            $cefLibrary,
            $bundle,
            $cache,
            $executable,
            $keychainService,
            $keychainAccount,
            $fixtureKeychain ? 1 : 0,
            $remote ? 1 : 0,
        );
        if ($result === 2) {
            throw new AlreadyRunning('Chromium forwarded the launch to the existing browser session');
        }
        if ($result !== 1) {
            throw new RuntimeException(
                'Chromium initialization failed (CEF result ' . $ffi->myphp_cef_init_exit_code() . ')',
            );
        }
        $runtime = self::$active = new self($ffi, $remote, $profile);
        // A page's context menu says the app's language, and the language it changes to. Before the app is ready the language
        // is not known yet (Locales::start reads the saved one and the user's), so the menu is told once it is.
        if (App::isReady()) {
            $runtime->sayMenu();
        } else {
            App::onReady(static function (): void {
                self::$active?->sayMenu();
            });
        }
        App::onLocaleChanged(static function (): void {
            self::$active?->sayMenu();
        });
        return $runtime;
    }

    /** The words of a page's context menu, in the order of the host's MenuLabel, from MyPHP's strings in the app's language. */
    public const MENU_LABELS = [
        'pageOpenLinkInNewTab',
        'pageCopyLinkAddress',
        'pageSaveLinkAs',
        'pageOpenImageInNewTab',
        'pageSaveImageAs',
        'pageCopyImage',
        'pageCopyImageAddress',
        'pageOpenVideoInNewTab',
        'pageSaveVideoAs',
        'pageCopyVideoAddress',
        'pageOpenAudioInNewTab',
        'pageSaveAudioAs',
        'pageCopyAudioAddress',
        'menuUndo',
        'menuRedo',
        'menuCut',
        'menuCopy',
        'menuPaste',
        'menuDelete',
        'menuSelectAll',
        'pageBack',
        'pageForward',
        'pageReload',
        'pageStopLoading',
        'pageCopyPageAddress',
        'pageInspectElement',
    ];

    private function sayMenu(): void
    {
        if ($this->stopped) {
            return;
        }
        $words = \MyPHP\L10n::in(App::locale());
        $labels = implode("\n", array_map(static fn(string $key): string => str_replace(
            "\n",
            ' ',
            $words->get($key),
        ), self::MENU_LABELS));
        if ($this->ffi->myphp_cef_set_menu_labels($labels) !== 1) {
            throw new RuntimeException('Chromium refused the context menu\'s words');
        }
    }

    /** @internal App::run only for an explicitly opted-in static app bundle. */
    public static function startBundled(): void
    {
        $bundle = Bundle::path() ?? throw new RuntimeException('Chromium requires a bundled MyPHP application');
        $identifier = Bundle::info('CFBundleIdentifier') ?? throw new RuntimeException(
            'Chromium requires an app bundle identifier',
        );
        // Persistent website data must not live in the OS-evictable cache.
        // The old preview root held installation data only; leave it intact.
        $cache = App::path(PathName::UserData) . '/Chromium';
        $frameworks = "$bundle/Contents/Frameworks";
        try {
            $runtime = self::start(
                "$frameworks/myphp-cef-host.dylib",
                "$frameworks/Chromium Embedded Framework.framework/Chromium Embedded Framework",
                $bundle,
                $cache,
                Bundle::executable(),
                remote: true,
                keychainService: "$identifier Safe Storage",
                keychainAccount: $identifier,
            );
        } catch (AlreadyRunning $e) {
            Logger::info($e->getMessage(), 'chromium');
            exit(0); // CEF explicitly requires immediate exit after singleton forwarding
        }
        Logger::debug('Chromium bundled runtime initialized', 'chromium');
        // A tab may already be closing when the user asks the system to
        // quit. Do not enter CEF shutdown until that acknowledgement arrives.
        App::onBeforeQuit(static function (\MyPHP\QuitEvent $event) use ($runtime): void {
            if ($runtime->closingPages !== []) {
                $runtime->quitWaiting = true;
                $event->cancel();
            }
        });
        App::onQuit(static function () use ($runtime): void {
            if (self::$active === $runtime) {
                $runtime->shutdown();
                Logger::info(
                    'Chromium bundled runtime shutdown complete; handles '
                        . $runtime->pageCount()
                        . ', live handlers '
                        . $runtime->livePageHandlers()
                        . '/'
                        . $runtime->liveRuntimeHandlers(),
                    'chromium',
                );
            }
        });
    }

    public static function current(): self
    {
        return (
            self::$active ?? throw new RuntimeException(
                'Chromium preview needs an explicitly initialized bundled runtime before App::run',
            )
        );
    }

    public static function allowsFixtureURL(string $url): bool
    {
        return $url === 'about:blank' || str_starts_with($url, 'data:text/html;charset=utf-8,');
    }

    public static function allowsDocumentURL(string $url, bool $remote): bool
    {
        if (self::allowsFixtureURL($url)) {
            return true;
        }
        if (
            !$remote
            || !str_starts_with($url, 'https://') && !str_starts_with($url, 'http://')
            || preg_match('/[\x00-\x20\x7f]/', $url)
        ) {
            return false;
        }
        $parts = parse_url($url);
        return is_array($parts) && ($parts['host'] ?? '') !== '' && !isset($parts['user']) && !isset($parts['pass']);
    }

    /** @internal App::ready waits before calling application whenReady listeners. */
    public function awaitReady(): void
    {
        $deadline = microtime(true) + 10;
        App::wait(fn() => $this->ready() || microtime(true) >= $deadline);
        if (!$this->ready()) {
            throw new RuntimeException('Chromium context initialization timed out');
        }
    }

    public function remoteEnabled(): bool
    {
        return $this->remote;
    }

    public function ready(): bool
    {
        return !$this->stopped && (bool) $this->ffi->myphp_cef_ready();
    }

    public function pumpCount(): int
    {
        return $this->ffi->myphp_cef_pump_count();
    }

    public function pageCount(): int
    {
        return $this->ffi->myphp_cef_page_count();
    }

    public function livePageHandlers(): int
    {
        return $this->ffi->myphp_cef_live_page_handlers();
    }

    public function liveRuntimeHandlers(): int
    {
        return $this->ffi->myphp_cef_live_runtime_handlers();
    }

    /** @internal Named contexts initialize asynchronously in CEF. This
     * wait must suspend a Fiber, never enter a nested native run loop. */
    public function prepareProfile(string $id): void
    {
        $this->prepareContext($id, false);
    }

    public function preparePrivateProfile(string $id): void
    {
        $this->prepareContext($id, true);
    }

    private function prepareContext(string $id, bool $ephemeral): void
    {
        if (!$this->ready() || !$this->remote || $this->profile === null || !Profile::validId($id)) {
            throw new RuntimeException('No eligible Chromium runtime or valid profile identity');
        }
        if (\Fiber::getCurrent() === null) {
            throw new RuntimeException('Prepare Chromium profiles inside App::go or whenReady');
        }
        if (!$ephemeral) {
            $this->profile->prepareNamed($id);
        }
        $deadline = microtime(true) + 25;
        while ($this->ready()) {
            $status = $this->ffi->myphp_cef_prepare_profile($id, $ephemeral ? 1 : 0);
            if ($status === 1) {
                return;
            }
            if ($status < 0) {
                throw new RuntimeException('Chromium profile initialization refused (' . $status . ')');
            }
            if (microtime(true) >= $deadline) {
                break;
            }
            App::sleep(0.02);
        }
        throw new RuntimeException('Chromium profile initialization did not complete');
    }

    /** @internal A private window may close before a native page's final
     * acknowledgement; retain the context until the last handle is released. */
    public function closePrivateProfile(string $id): void
    {
        if (!$this->ready()) {
            return;
        }
        $status = $this->ffi->myphp_cef_release_private_profile($id);
        if ($status === 1) {
            unset($this->privateClosing[$id]);
            return;
        }
        if ($status === 0) {
            $this->privateClosing[$id] = true;
            return;
        }
        throw new RuntimeException('Chromium private context release refused');
    }

    public function privateProfileCount(): int
    {
        return $this->ffi->myphp_cef_private_profile_count();
    }

    /** The two native NSView pointers are imported by address into this FFI instance. */
    public function open(
        mixed $container,
        mixed $below,
        int $sidebarWidth,
        string $url,
        ?string $profileId = null,
        ?PrivateProfile $private = null,
    ): PageHandle {
        if (!$this->ready()) {
            throw new RuntimeException('Chromium is not ready');
        }
        if (!self::allowsDocumentURL($url, $this->remote)) {
            throw new RuntimeException('Chromium preview URL is outside the enabled local fixture/HTTP(S) policy');
        }
        if ($private !== null) {
            if ($profileId !== null || !$this->remote) {
                throw new RuntimeException('Private Chromium context cannot be combined with a persistent profile');
            }
            $profileId = $private->idFor($this);
            if (isset($this->privateClosing[$profileId])) {
                throw new RuntimeException('Chromium private context is closing');
            }
        } elseif ($profileId !== null && ($this->profile === null || !Profile::validId($profileId))) {
            throw new RuntimeException('Named Chromium profiles require a valid persistent ID');
        }
        $parent = $this->ffi->cast('void*', Mem::addr($container));
        $under = $below !== null ? $this->ffi->cast('void*', Mem::addr($below)) : null;
        $id = $this->ffi->myphp_cef_open($parent, $under, $sidebarWidth, $url, $profileId, $private !== null ? 1 : 0);
        if ($id === 0) {
            throw new RuntimeException(
                $profileId === null
                    ? 'Chromium browser creation failed'
                    : 'Chromium named browser creation failed; prepare its profile first',
            );
        }
        $page = new PageHandle($this->ffi, $id, $this->remote);
        $this->pages[$page] = true;
        return $page;
    }

    /** @internal The popup Chromium made as page $id (PageEventKind::WindowOpen), outside any window until adopt() or closePage(). */
    public function popup(int $id): PageHandle
    {
        $page = new PageHandle($this->ffi, $id, $this->remote);
        $this->pages[$page] = true;
        return $page;
    }

    /** @internal Popup $page into $container under $below, hidden, as open() puts a page there (Preview::make). */
    public function adopt(PageHandle $page, mixed $container, mixed $below): void
    {
        $parent = $this->ffi->cast('void*', Mem::addr($container));
        $under = $this->ffi->cast('void*', Mem::addr($below));
        if (!$this->ffi->myphp_cef_adopt($page->id, $parent, $under)) {
            throw new RuntimeException('Chromium popup adoption failed');
        }
    }

    /** @internal Initiate asynchronous destruction without spinning a Cocoa loop inside a native delegate. */
    public function closePage(PageHandle $page, Closure $after): void
    {
        $id = $page->id;
        if (isset($this->closingPages[$id])) {
            throw new RuntimeException('Chromium page is already queued for close');
        }
        $this->closingPages[$id] = ['page' => $page, 'after' => $after];
        $weak = WeakReference::create($this);
        $page->onEvent(null); // the document's UI listener is no longer alive
        if ($page->closed()) {
            App::later(static fn() => $weak->get()?->finishClose($id));
        } else {
            if (!$page->place(0, 0, 0, 0)) {
                Logger::debug('Chromium closing page is no longer placeable', 'chromium');
            }
            $page->close();
        }
        App::after(10, static function () use ($weak, $id): void {
            if (isset($weak->get()?->closingPages[$id])) {
                Logger::warn('Chromium page still closing; waiting for native acknowledgement', 'chromium');
            }
        });
    }

    private function finishClose(int $id): void
    {
        $pending = $this->closingPages[$id] ?? null;
        if ($pending === null || !$pending['page']->closed()) {
            return;
        }
        try {
            $pending['page']->release();
        } catch (Throwable $e) {
            Logger::error($e->getMessage(), 'chromium');
            return;
        }
        unset($this->closingPages[$id]);
        foreach (array_keys($this->privateClosing) as $privateId) {
            try {
                $this->closePrivateProfile($privateId);
            } catch (Throwable $e) {
                Logger::error($e->getMessage(), 'chromium');
            }
        }
        try {
            $pending['after']();
        } catch (Throwable $e) {
            Logger::error($e->getMessage(), 'chromium');
        }
        if ($this->quitWaiting && $this->closingPages === []) {
            $this->quitWaiting = false;
            App::later(App::quit(...));
        }
    }

    private function queueDispatch(): void
    {
        if ($this->stopped || $this->dispatchQueued || !App::running()) {
            return;
        }
        $this->dispatchQueued = true;
        App::later($this->dispatch(...));
    }

    private function dispatch(): void
    {
        $this->dispatchQueued = false;
        if ($this->stopped) {
            return;
        }
        // Closed is an authoritative native state, even if its ordinary
        // document event queue overflowed. The native wakeup drives this.
        foreach ($this->closingPages as $id => $pending) {
            if ($pending['page']->closed()) {
                $this->finishClose($id);
            }
        }
        foreach ($this->pages as $page => $_) {
            $page->dispatchEvents();
        }
        $this->dispatchRuntimeResults();
    }

    private function dispatchRuntimeResults(): void
    {
        while (!$this->stopped && $this->ffi->myphp_cef_take_runtime_result(FFI::addr($this->runtimeResult)) === 1) {
            $req = (int) $this->runtimeResult->request;
            $kind = (int) $this->runtimeResult->kind;
            $ok = $this->runtimeResult->ok !== 0;
            $raw = $this->runtimeResult->payload;
            $payload = is_string($raw) ? $raw : ($raw === null || FFI::isNull($raw) ? '' : FFI::string($raw));
            $cb = $this->runtimeCallbacks[$req] ?? null;
            unset($this->runtimeCallbacks[$req]);
            if ($cb === null) {
                continue;
            }
            try {
                if ($kind === 1) {
                    if (!$ok) {
                        $cb(null);
                    } else {
                        $decoded = json_decode($payload, true);
                        $entries = [];
                        if (is_array($decoded)) {
                            foreach ($decoded as $row) {
                                if (is_array($row)) {
                                    $entries[] = PasswordEntry::fromArray($row);
                                }
                            }
                        }
                        $cb($entries);
                    }
                } else {
                    $cb($ok);
                }
            } catch (Throwable $e) {
                Logger::error($e->getMessage(), 'chromium');
            }
        }
    }

    /** Whether the installed CEF build carries the native Web Store installer. */
    public static function webStoreSupported(): bool
    {
        $rt = self::$active;
        return $rt !== null && !$rt->stopped && (bool) $rt->ffi->myphp_cef_webstore_supported();
    }

    /** Only items installed by Chromium from the Web Store, in a prepared regular profile.
     * @return ?list<array{id:string,name:string,version:string,manifestVersion:int,enabled:bool}>
     */
    public static function webStoreItems(?string $profileId = null): ?array
    {
        $rt = self::$active;
        if ($rt === null || !self::webStoreSupported() || $profileId !== null && !Profile::validId($profileId)) {
            return null;
        }
        $buffer = $rt->ffi->new('char[524288]');
        $size = $rt->ffi->myphp_cef_webstore_items($profileId ?? '', $buffer, 524288);
        return $size > 0 ? json_decode(FFI::string($buffer, $size), true, flags: JSON_THROW_ON_ERROR) : null;
    }

    /** Chromium refuses policy-controlled changes and re-enabling after a permission increase.
     * @param 'disable'|'enable'|'remove' $action
     */
    public static function manageWebStoreItem(?string $profileId, string $id, string $action): bool
    {
        $rt = self::$active;
        $code = ['disable' => 1, 'enable' => 2, 'remove' => 3][$action] ?? null;
        return (
            $rt !== null
            && self::webStoreSupported()
            && $code !== null
            && ($profileId === null || Profile::validId($profileId))
            && preg_match('/^[a-p]{32}$/D', $id) === 1
            && (bool) $rt->ffi->myphp_cef_webstore_manage($profileId ?? '', $id, $code)
        );
    }

    /** Loads the pinned signed-bundle blocker in a prepared regular Chromium profile only. */
    public static function loadBundledBlocker(?string $profileId = null): bool
    {
        $rt = self::$active;
        return (
            $rt !== null
            && !$rt->stopped
            && ($profileId === null || Profile::validId($profileId))
            && (bool) $rt->ffi->myphp_cef_load_bundled_blocker($profileId ?? '')
        );
    }

    /** Acknowledge only once the pinned component's live network and cosmetic engines have applied this generation.
     * @param list<string> $exceptions Plain hosts, never arbitrary filter expressions.
     * @return ?bool null while starting, false if unsupported or invalid
     */
    public static function bundledBlockerPolicy(
        ?string $profileId,
        string $generation,
        bool $enabled,
        array $exceptions,
    ): ?bool {
        $rt = self::$active;
        if (
            $rt === null
            || $rt->stopped
            || $profileId !== null && !Profile::validId($profileId)
            || !preg_match('/^[a-f0-9]{32}$/D', $generation)
            || !array_is_list($exceptions)
        ) {
            return false;
        }
        foreach ($exceptions as $host) {
            if (!is_string($host) || !preg_match('/^[a-z0-9._:\[\]-]{1,253}$/D', $host)) {
                return false;
            }
        }
        $payload = json_encode(['enabled' => $enabled, 'hosts' => $exceptions], JSON_THROW_ON_ERROR);
        return match ($rt->ffi->myphp_cef_blocker_policy($profileId ?? '', $generation, $payload)) {
            1 => true,
            0 => null,
            default => false,
        };
    }

    public static function passwordsSupported(): bool
    {
        $rt = self::$active;
        return $rt !== null && !$rt->stopped && (bool) $rt->ffi->myphp_cef_passwords_supported();
    }

    /** @return array{offerToSave: bool, autoSignIn: bool} */
    public static function passwordsGetPrefs(?string $profileId = null): array
    {
        $rt = self::$active;
        if ($rt === null || $rt->stopped) {
            return ['offerToSave' => true, 'autoSignIn' => true];
        }
        $offer = $rt->ffi->new('int');
        $auto = $rt->ffi->new('int');
        if (!$rt->ffi->myphp_cef_passwords_get_prefs($profileId ?? '', FFI::addr($offer), FFI::addr($auto))) {
            return ['offerToSave' => true, 'autoSignIn' => true];
        }
        return ['offerToSave' => $offer->cdata !== 0, 'autoSignIn' => $auto->cdata !== 0];
    }

    public static function passwordsSetPrefs(?string $profileId, bool $offerToSave, bool $autoSignIn): bool
    {
        $rt = self::$active;
        if ($rt === null || $rt->stopped) {
            return false;
        }
        return (bool) $rt->ffi->myphp_cef_passwords_set_prefs(
            $profileId ?? '',
            $offerToSave ? 1 : 0,
            $autoSignIn ? 1 : 0,
        );
    }

    /** @param Closure(?list<PasswordEntry>): void $done */
    public static function passwordsList(?string $profileId, Closure $done): bool
    {
        $rt = self::$active;
        if ($rt === null || $rt->stopped || !$rt->ffi->myphp_cef_passwords_supported()) {
            return false;
        }
        $req = $rt->nextRuntimeRequest++;
        $rt->runtimeCallbacks[$req] = $done;
        if (!$rt->ffi->myphp_cef_passwords_list($profileId ?? '', $req)) {
            unset($rt->runtimeCallbacks[$req]);
            return false;
        }
        return true;
    }

    /** @param ?Closure(bool): void $done */
    public static function passwordsAdd(
        ?string $profileId,
        string $url,
        string $username,
        #[\SensitiveParameter]
        string $password,
        string $note = '',
        ?string $signonRealm = null,
        ?Closure $done = null,
    ): bool {
        $rt = self::$active;
        if ($rt === null || $rt->stopped || !$rt->ffi->myphp_cef_passwords_supported()) {
            return false;
        }
        $req = $rt->nextRuntimeRequest++;
        if ($done !== null) {
            $rt->runtimeCallbacks[$req] = $done;
        }
        if (!$rt->ffi->myphp_cef_passwords_add(
            $profileId ?? '',
            $url,
            $signonRealm ?? '',
            $username,
            $password,
            $note,
            $req,
        )) {
            unset($rt->runtimeCallbacks[$req]);
            return false;
        }
        return true;
    }

    /** @param ?Closure(bool): void $done */
    public static function passwordsUpdate(
        ?string $profileId,
        PasswordEntry $entry,
        string $newUsername,
        #[\SensitiveParameter]
        string $newPassword,
        string $newNote = '',
        ?Closure $done = null,
    ): bool {
        $rt = self::$active;
        if ($rt === null || $rt->stopped || !$rt->ffi->myphp_cef_passwords_supported()) {
            return false;
        }
        $req = $rt->nextRuntimeRequest++;
        if ($done !== null) {
            $rt->runtimeCallbacks[$req] = $done;
        }
        if (!$rt->ffi->myphp_cef_passwords_update(
            $profileId ?? '',
            $entry->signonRealm,
            $entry->url,
            $entry->username,
            $entry->usernameElement,
            $entry->passwordElement,
            $newUsername,
            $newPassword,
            $newNote,
            $req,
        )) {
            unset($rt->runtimeCallbacks[$req]);
            return false;
        }
        return true;
    }

    /** @param ?Closure(bool): void $done */
    public static function passwordsRemove(?string $profileId, PasswordEntry $entry, ?Closure $done = null): bool
    {
        $rt = self::$active;
        if ($rt === null || $rt->stopped || !$rt->ffi->myphp_cef_passwords_supported()) {
            return false;
        }
        $req = $rt->nextRuntimeRequest++;
        if ($done !== null) {
            $rt->runtimeCallbacks[$req] = $done;
        }
        if (!$rt->ffi->myphp_cef_passwords_remove(
            $profileId ?? '',
            $entry->signonRealm,
            $entry->url,
            $entry->username,
            $entry->usernameElement,
            $entry->passwordElement,
            $entry->blockedByUser ? 1 : 0,
            $req,
        )) {
            unset($rt->runtimeCallbacks[$req]);
            return false;
        }
        return true;
    }

    /** @param Closure(bool): void $done */
    public static function authenticateUser(string $reason, Closure $done): bool
    {
        $rt = self::$active;
        if ($rt === null || $rt->stopped) {
            return false;
        }
        $req = $rt->nextRuntimeRequest++;
        $rt->runtimeCallbacks[$req] = $done;
        if (!$rt->ffi->myphp_cef_authenticate_user($reason, $req)) {
            unset($rt->runtimeCallbacks[$req]);
            return false;
        }
        return true;
    }

    /** @internal Profile is the trusted application's reset API. */
    public function requestProfileReset(bool $reset): void
    {
        if ($this->profile === null || !$this->ready()) {
            throw new RuntimeException('No persistent Chromium profile is running');
        }
        if ($reset && ($this->namedReset !== null || $this->profile->namedResetResult() !== null)) {
            throw new RuntimeException('A named profile reset is pending acknowledgement');
        }
        $this->resetProfile = $reset;
        if (!$reset) {
            $this->namedReset = null;
        }
    }

    public function requestNamedProfileReset(string $id, bool $deleteIdentity): void
    {
        if ($this->profile === null || !$this->ready() || !Profile::validId($id)) {
            throw new RuntimeException('A valid named persistent Chromium profile is required');
        }
        if ($this->profileResetPending() || $this->profile->namedResetResult() !== null) {
            throw new RuntimeException('A Chromium profile reset is already pending or unacknowledged');
        }
        $this->namedReset = new NamedProfileResetResult($id, Profile::newId(), $deleteIdentity, false);
    }

    public function profileResetPending(): bool
    {
        return $this->resetProfile || $this->namedReset !== null;
    }

    public function takeProfileResetResult(): ?bool
    {
        return $this->profile?->takeResetResult();
    }

    public function namedProfileResetResult(): ?NamedProfileResetResult
    {
        return $this->profile?->namedResetResult();
    }

    public function ackNamedProfileResetResult(string $token): void
    {
        if ($this->profile === null || !$this->ready()) {
            throw new RuntimeException('No persistent Chromium profile is running');
        }
        $this->profile->ackNamedResetResult($token);
    }

    /** Updates the native CEF IO-thread domain content blocker (no-op when runtime is not active).
     * @param list<string> $blockedDomains @param list<string> $allowedDomains */
    public static function configureContentBlocker(bool $enabled, array $blockedDomains, array $allowedDomains): void
    {
        $rt = self::$active;
        if ($rt === null || $rt->stopped) {
            return;
        }
        $rt->ffi->myphp_cef_set_content_blocker(
            $enabled ? 1 : 0,
            implode("\n", $blockedDomains),
            implode("\n", $allowedDomains),
        );
    }

    /** Requests macOS to register this app bundle as the default http/https handler. */
    public static function setAsDefaultBrowser(): bool
    {
        $rt = self::$active;
        if ($rt === null || $rt->stopped) {
            return false;
        }
        return (bool) $rt->ffi->myphp_cef_set_default_browser();
    }

    /** Returns true while physical ⌘+Q is currently held down (macOS). */
    public static function isQuitKeyHeld(): bool
    {
        $rt = self::$active;
        if ($rt === null || $rt->stopped) {
            return false;
        }
        return (bool) $rt->ffi->myphp_cef_is_quit_key_held();
    }

    /** Shows a native Chromium-style screen-centered borderless floating HUD window with smooth fade-out. */
    public static function showQuitHud(string $text = 'Hold ⌘Q to Quit', float $duration = 1.5): bool
    {
        $rt = self::$active;
        if ($rt === null || $rt->stopped) {
            return false;
        }
        return (bool) $rt->ffi->myphp_cef_show_quit_hud($text, $duration);
    }

    public static function hasNativeFilter(): bool
    {
        return self::$active !== null && !self::$active->stopped;
    }

    public static function generateNoiseTile(string $kind, int $size): ?string
    {
        $rt = self::$active;
        if ($rt === null || $rt->stopped || $size <= 0 || $size > 512) {
            return null;
        }
        $k = match ($kind) {
            'sand' => 1,
            'denim' => 2,
            'tweed' => 3,
            default => 0,
        };
        $bytes = $size * $size * 4;
        $buf = $rt->ffi->new("uint8_t[$bytes]");
        if (!$rt->ffi->myphp_cef_generate_noise_tile($k, $size, $buf)) {
            return null;
        }
        return FFI::string($buf, $bytes);
    }

    public static function filterReset(): void
    {
        $rt = self::$active;
        if ($rt !== null && !$rt->stopped) {
            $rt->ffi->myphp_cef_filter_reset();
        }
    }

    public static function filterParse(string $text): ?int
    {
        $rt = self::$active;
        if ($rt === null || $rt->stopped) {
            return null;
        }
        return (int) $rt->ffi->myphp_cef_filter_parse($text, strlen($text));
    }

    /** Replace all subscription rules at once without altering the base blocker or site allowlist. */
    public static function filterReplace(string $text): ?int
    {
        $rt = self::$active;
        if ($rt === null || $rt->stopped) {
            return null;
        }
        return (int) $rt->ffi->myphp_cef_filter_replace($text, strlen($text));
    }

    public static function filterCosmeticCss(string $host): ?string
    {
        $rt = self::$active;
        if ($rt === null || $rt->stopped) {
            return null;
        }
        return (string) $rt->ffi->myphp_cef_filter_cosmetic_css($host);
    }

    private function assertProfileTeardown(): void
    {
        if ($this->pageCount() !== 0 || $this->livePageHandlers() !== 0 || $this->liveRuntimeHandlers() !== 0) {
            throw new RuntimeException('Chromium profile reset refused: native handlers remain');
        }
    }

    /** Explicit shutdown; the native registry refuses outstanding handles. */
    public function shutdown(): void
    {
        if ($this->stopped) {
            throw new RuntimeException('Chromium runtime is already shut down');
        }
        if (!$this->ffi->myphp_cef_shutdown()) {
            throw new RuntimeException('Chromium shutdown refused: close and release all pages first');
        }
        $this->stopped = true;
        self::$active = null;
        if ($this->profile !== null) {
            try {
                if ($this->resetProfile) {
                    $complete = false;
                    try {
                        $this->assertProfileTeardown();
                        $this->profile->resetAfterShutdown();
                        $complete = true;
                        Logger::info('Chromium profile reset complete after native shutdown', 'chromium');
                    } catch (Throwable $e) {
                        Logger::error('Chromium profile reset incomplete: ' . $e->getMessage(), 'chromium');
                    }
                    try {
                        $this->profile->recordResetResult($complete);
                    } catch (Throwable $e) {
                        Logger::error('Chromium profile reset outcome could not be recorded', 'chromium');
                    }
                } elseif ($this->namedReset !== null) {
                    try {
                        $this->assertProfileTeardown();
                        $this->profile->resetNamedAfterShutdown($this->namedReset);
                        Logger::info('Chromium named profile reset complete after native shutdown', 'chromium');
                    } catch (Throwable $e) {
                        Logger::error('Chromium named profile reset incomplete: ' . $e->getMessage(), 'chromium');
                        try {
                            $this->profile->recordNamedResetResult($this->namedReset);
                        } catch (Throwable $error) {
                            Logger::error('Chromium named profile reset outcome could not be recorded', 'chromium');
                        }
                    }
                }
            } finally {
                $this->profile->close();
            }
        }
    }
}
