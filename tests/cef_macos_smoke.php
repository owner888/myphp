<?php
// Explicit GUI integration smoke, not part of tests/run.php. Run inside the
// development bundle built by scripts/cef-sdk.php smoke. No external sites.
declare(strict_types=1);

use MyPHP\{App, CloseEvent, Logger, PathName, QuitEvent, Window, WindowOptions};
use MyPHP\Native\{Bundle, Mem, ObjC};
use MyPHP\Platform\Darwin\Window as DarwinWindow;
use MyPHP\UI\{Content, Context, Node};

require __DIR__ . '/myphp/src/autoload.php'; // this entry is packaged by myphp build
App::setName('MyPHP CEF Probe');
Logger::console(true);
Logger::setLevel(Logger::INFO);
Logger::logToFile(true); // also keep logs when opened from Finder

// Test-only surface marker. Reuse the existing native-hole and hit-test IR;
// the public Page/WebView adapter is deliberately not created in this smoke.
final class CefSmokeSurface
{
    public int $page = 0;
    public function __construct(private readonly FFI $cef) {}

    public function node(Context $c): Node
    {
        $n = $c->box(0, 0, 0);
        $n->webView = $this;
        $n->self = Node::STRETCH;
        $n->focusable = $n->ownRing = true;
        return $n;
    }

    public function focus(): void { if ($this->page !== 0) { $this->cef->myphp_cef_focus($this->page); } }
    public function tabInto(bool $back): void { $this->focus(); } // focus only; full Tab traversal is M1
}

final class CefSmoke
{
    private ?Window $window = null;
    private bool $opened = false, $closing = false, $finished = false, $passed = false, $cyclePassed = false, $stopRequested = false;
    private int $page = 0, $cycle = 0, $statePolls = 0, $idlePumpStart = 0, $idlePollStart = 0;
    private bool $tickPending = false;
    private int $navStep = 0, $reloadCount = 0;
    private bool $navPassed = false;
    private float $navStarted = 0.0;
    private float $idleStarted = 0.0, $cpuStarted = 0.0;
    private float $started, $closeStarted = 0;
    public string $status = 'Starting Chromium…', $nativeText = '';
    public bool $modal = false;
    private const CYCLES = 3;
    private readonly CefSmokeSurface $surface;
    private ?array $placed = null;
    private int $placedFrames = 0, $placementMismatches = 0;
    private ?Closure $placementCallback = null;

    public function __construct(private readonly FFI $cef, private readonly bool $interactive, private readonly bool $composition, private readonly bool $idle, private readonly bool $navigation)
    {
        $this->surface = new CefSmokeSurface($cef);
        $this->started = microtime(true);
    }

    public function start(): void
    {
        $this->window = new Window(new WindowOptions(title: 'MyPHP Chromium smoke', width: 900, height: 600,
            minWidth: 500, content: Content::view(fn() => HStack(spacing: 0)(
                VStack(alignment: HorizontalAlignment::leading, spacing: 12)(
                    Text('MyPHP')->font(Font::title2)->bold(),
                    Label('Chromium', systemImage: 'globe'),
                    Text(verbatim: $this->status)->foregroundStyle(Color::secondary),
                    $this->interactive ? Text('Resize the window, try the page input and close when done.')->font(Font::caption)->foregroundStyle(Color::secondary) : null,
                    $this->composition ? Button('Show native sheet', action: fn() => $this->modal = true) : null,
                    Spacer(),
                )->padding(16)->frame(width: 220, maxHeight: INF, alignment: Alignment::topLeading),
                Divider(), $this->composition ? Representable($this->surface->node(...), fills: true)->cornerRadius(12) : Spacer(),
            )->sheet(isPresented: $this->modal, content: fn() => VStack(spacing: 16)(
                Text('Native sheet over Chromium')->font(Font::title2),
                TextField('Native input', text: $this->nativeText),
                Button('Done', action: fn() => $this->modal = false)->buttonStyle(ButtonStyle::borderedProminent),
            )->padding(24)->frame(width: 420)))));
        if ($this->composition) {
            $native = $this->window->native();
            if (!$native instanceof DarwinWindow) { throw new RuntimeException('CEF smoke requires Darwin'); }
            ObjC::msg('v:b', ObjC::msg('p:', $native->contentView(), 'layer'), 'setOpaque:', false);
            $runtime = $this->window->runtime;
            $surface = $this->surface;
            $native->passThrough(static fn(float $x, float $y) => $runtime->webViewAt($x / $runtime->frameZoom, $y / $runtime->frameZoom) === $surface);
            // AppKit live resize draws a fresh frame synchronously, while
            // default-mode timers may pause. Place the native page in that
            // same frame turn, not in the CEF polling timer.
            $weak = WeakReference::create($this);
            $this->placementCallback = static function () use ($weak): void { $weak->get()?->framePlaced(); };
            $runtime->afterFrame($this->placementCallback);
        }
        $this->window->on('close', function (CloseEvent $e): void {
            if (!$this->finished) { $e->cancel(); $this->stopRequested = true; $this->close(); }
        });
        App::onBeforeQuit(function (QuitEvent $e): void {
            if (!$this->finished) { $e->cancel(); $this->stopRequested = true; $this->close(); }
        });
        $this->tick();
    }

    private function close(): void
    {
        if ($this->closing) { return; }
        if ($this->idleStarted > 0) {
            $elapsed = microtime(true) - $this->idleStarted;
            $pumps = $this->cef->myphp_cef_pump_count() - $this->idlePumpStart;
            $cpu = self::cpuSeconds() - $this->cpuStarted;
            Logger::info(sprintf('CEF loaded interval %.2fs, %d native pumps (%.1f/s), %d PHP state polls, browser-process CPU %.2fs (%.2f%% of one core)', $elapsed, $pumps, $pumps / $elapsed, $this->statePolls - $this->idlePollStart, $cpu, 100 * $cpu / $elapsed), 'chromium');
            $this->idleStarted = 0.0;
        }
        if ($this->composition) { Logger::info('CEF placement summary: ' . $this->placedFrames . ' matched frames, ' . $this->placementMismatches . ' mismatches', 'chromium'); }
        $this->closing = true;
        $this->closeStarted = microtime(true);
        if ($this->opened) { $this->cef->myphp_cef_close($this->page); }
        $this->scheduleTick();
    }

    private function scheduleTick(): void
    {
        if (!$this->tickPending && !$this->finished) {
            $this->tickPending = true;
            App::after(0.01, $this->tick(...)); // only wait for state transitions, never pump CEF here
        }
    }

    private function tick(): void
    {
        $this->tickPending = false;
        $this->statePolls++;
        if (!$this->opened && !$this->closing && $this->cef->myphp_cef_ready() && (!$this->composition || $this->placement() !== null)) {
            $this->cycle++;
            $this->status = "Loading page {$this->cycle}";
            $native = $this->window->native();
            if (!$native instanceof DarwinWindow) { throw new RuntimeException('CEF smoke requires Darwin'); }
            $parent = $this->cef->cast('void*', Mem::addr($native->container));
            $below = $this->composition ? $this->cef->cast('void*', Mem::addr($native->contentView())) : null;
            $this->page = $this->cef->myphp_cef_open($parent, $below, 220, self::fixtureUrl($this->title()));
            if ($this->page === 0) {
                Logger::error('CEF browser creation failed', 'chromium');
                $this->close();
            } else {
                $this->opened = true;
                $this->surface->page = $this->page;
                if ($this->composition) { $this->syncPlacement(); }
                Logger::info('CEF browser created in native window (cycle ' . $this->cycle . ')', 'chromium');
            }
        }
        if ($this->opened && !$this->closing && !$this->cyclePassed && $this->cef->myphp_cef_load_status($this->page) === 200 && $this->cef->myphp_cef_title($this->page) === $this->title()) {
            $this->cyclePassed = true;
            $this->status = "Page {$this->cycle} loaded";
            Logger::info('CEF real page title and load event received (cycle ' . $this->cycle . ')', 'chromium');
            $this->idleStarted = microtime(true);
            $this->idlePumpStart = $this->cef->myphp_cef_pump_count();
            $this->idlePollStart = $this->statePolls;
            $this->cpuStarted = self::cpuSeconds();
            if ($this->navigation) {
                Logger::info('CEF navigation A loaded', 'chromium');
                $this->navStarted = microtime(true);
                $this->navStep = 1;
                if (!$this->cef->myphp_cef_load($this->page, self::fixtureUrl('MyPHP Chromium navigation B'))) { $this->navFail('load B refused'); }
            } elseif (!$this->interactive) { App::after($this->idle ? 15.0 : 1.0, $this->close(...)); }
        }
        if (!$this->closing && $this->navigation && $this->navStep !== 0 && !$this->navPassed) { $this->advanceNavigation(); }
        if (!$this->closing && !$this->cyclePassed && microtime(true) - $this->started > 20) {
            Logger::error('CEF page timed out, status ' . $this->cef->myphp_cef_load_status($this->page), 'chromium');
            $this->close();
        }
        if ($this->closing && (!$this->opened || $this->cef->myphp_cef_closed($this->page))) {
            if ($this->opened) {
                Logger::info('CEF browser closed (cycle ' . $this->cycle . '), live page handler objects ' . $this->cef->myphp_cef_live_page_handlers(), 'chromium');
                if (!$this->cef->myphp_cef_release_page($this->page)) { throw new RuntimeException('CEF page release refused'); }
                $this->page = $this->surface->page = 0;
            }
            if ($this->cyclePassed && !$this->stopRequested && !$this->interactive && !$this->idle && !$this->navigation && $this->cycle < self::CYCLES) {
                // Create the next view on a later Cocoa turn, after before_close.
                $this->opened = $this->closing = $this->cyclePassed = false;
                $this->started = microtime(true);
                $this->scheduleTick();
                return;
            }
            $this->passed = $this->cyclePassed && ($this->navigation ? $this->navPassed : ($this->interactive || $this->idle || $this->cycle === self::CYCLES));
            Logger::info('CEF shutdown requested; live page/runtime handler objects ' . $this->cef->myphp_cef_live_page_handlers() . '/' . $this->cef->myphp_cef_live_runtime_handlers(), 'chromium');
            if (!$this->cef->myphp_cef_shutdown()) { throw new RuntimeException('CEF shutdown failed'); }
            Logger::info('CEF shutdown returned; live page/runtime handler objects ' . $this->cef->myphp_cef_live_page_handlers() . '/' . $this->cef->myphp_cef_live_runtime_handlers(), 'chromium');
            $this->finished = true;
            Logger::info('CEF close callback and shutdown completed', 'chromium');
            App::quit();
            return;
        }
        if ($this->closing && microtime(true) - $this->closeStarted > 10) {
            Logger::error('CEF browser did not close; smoke failed', 'chromium');
            exit(1);
        }
        // Once loaded, native CEF drives its own message pump. Do not keep
        // polling PHP while the user reads the page; close() resumes polling.
        if (!$this->cyclePassed || $this->closing || ($this->navigation && !$this->navPassed)) { $this->scheduleTick(); }
    }

    private function framePlaced(): void
    {
        if ($this->finished || $this->closing) { return; }
        $this->syncPlacement();
        $this->window->runtime->afterFrame($this->placementCallback);
    }

    private function syncPlacement(): void
    {
        if (!$this->opened || $this->closing) { return; }
        $frame = $this->placement() ?? [0.0, 0.0, 0.0, 0.0];
        // Native y is relative to the host height; include it when deciding
        // whether an otherwise unchanged flipped rect needs repositioning.
        $native = $this->window->native();
        $height = (float)ObjC::msg('r:', $native->container, 'bounds')->h;
        $key = [...$frame, $height];
        if ($key === $this->placed) { return; }
        if (!$this->cef->myphp_cef_place($this->page, ...$frame)) {
            $this->placementMismatches++;
            Logger::warn('CEF test surface frame mismatch ' . implode(' ', $frame), 'chromium');
            return;
        }
        $this->placed = $key;
        $this->placedFrames++;
        Logger::debug('CEF test surface placed ' . implode(' ', $frame) . '; native frame matched', 'chromium');
    }

    private function placement(): ?array
    {
        $runtime = $this->window->runtime;
        foreach ($runtime->webPlaces as $p) {
            if ($p['view'] === $this->surface) { return $runtime->windowRect($p['frame']); }
        }
        return null;
    }

    private static function fixtureUrl(string $title): string
    {
        $html = '<!doctype html><meta charset="utf-8"><title>' . htmlspecialchars($title) . '</title><h1>Chromium is running</h1><p>This page is rendered by CEF next to MyPHP native UI.</p><label>Keyboard / IME: <input placeholder="Type here"></label><p>Resize the native window to check the page viewport.</p><p id="viewport"></p><script>function size(){document.getElementById("viewport").textContent="Viewport: "+innerWidth+" × "+innerHeight}window.addEventListener("resize",size);size()</script>';
        return 'data:text/html;charset=utf-8,' . rawurlencode($html);
    }

    private function navFail(string $reason): void
    {
        Logger::error('CEF navigation failed: ' . $reason, 'chromium');
        $this->close();
    }

    private function advanceNavigation(): void
    {
        if (microtime(true) - $this->navStarted > 20) { $this->navFail('timed out at step ' . $this->navStep); return; }
        if ($this->cef->myphp_cef_is_loading($this->page)) { return; }
        $expected = $this->navStep === 2 ? $this->title() : 'MyPHP Chromium navigation B';
        if ($this->cef->myphp_cef_title($this->page) !== $expected || rawurldecode($this->cef->myphp_cef_url($this->page)) !== rawurldecode(self::fixtureUrl($expected))) { return; }
        if ($this->navStep === 1) {
            if (!$this->cef->myphp_cef_can_go_back($this->page)) { $this->navFail('no back history after B'); return; }
            Logger::info('CEF navigation B loaded, back available', 'chromium');
            $this->navStep = 2;
            if (!$this->cef->myphp_cef_go_back($this->page)) { $this->navFail('back refused'); }
        } elseif ($this->navStep === 2) {
            if (!$this->cef->myphp_cef_can_go_forward($this->page)) { $this->navFail('no forward history after back'); return; }
            Logger::info('CEF navigation back to A, forward available', 'chromium');
            $this->navStep = 3;
            if (!$this->cef->myphp_cef_go_forward($this->page)) { $this->navFail('forward refused'); }
        } elseif ($this->navStep === 3) {
            Logger::info('CEF navigation forward to B', 'chromium');
            $this->reloadCount = $this->cef->myphp_cef_load_count($this->page);
            $this->navStep = 4;
            if (!$this->cef->myphp_cef_reload($this->page)) { $this->navFail('reload refused'); }
        } elseif ($this->navStep === 4 && $this->cef->myphp_cef_load_count($this->page) > $this->reloadCount && $this->cef->myphp_cef_load_status($this->page) === 200) {
            $this->navPassed = true;
            Logger::info('CEF navigation reload B and history smoke passed', 'chromium');
            $this->close();
        }
    }

    private static function cpuSeconds(): float
    {
        $r = getrusage();
        return $r['ru_utime.tv_sec'] + $r['ru_stime.tv_sec'] + ($r['ru_utime.tv_usec'] + $r['ru_stime.tv_usec']) / 1_000_000;
    }

    private function title(): string { return 'MyPHP Chromium fixture ' . $this->cycle; }

    public function passed(): bool { return $this->passed && $this->finished; }
}

// M1.1: two simultaneous pages, then close one and keep the other alive.
final class CefMultiSmoke
{
    private ?Window $window = null;
    private readonly CefSmokeSurface $left, $right;
    private int $phase = 0;
    private bool $finished = false, $failed = false;
    private float $started = 0;
    public bool $showLeft = true;
    private ?Closure $placementCallback = null;
    private array $placed = [];

    public function __construct(private readonly FFI $cef)
    {
        $this->left = new CefSmokeSurface($cef);
        $this->right = new CefSmokeSurface($cef);
    }

    public function start(): void
    {
        $this->started = microtime(true);
        $this->window = new Window(new WindowOptions(title: 'MyPHP Chromium multi-page smoke', width: 1000, height: 600,
            content: Content::view(fn() => HStack(spacing: 0)(
                $this->showLeft ? Representable($this->left->node(...), fills: true)->id('left') : null,
                $this->showLeft ? Divider()->id('separator') : null,
                Representable($this->right->node(...), fills: true)->id('right'),
            ))));
        $native = $this->window->native();
        if (!$native instanceof DarwinWindow) { throw new RuntimeException('CEF smoke requires Darwin'); }
        ObjC::msg('v:b', ObjC::msg('p:', $native->contentView(), 'layer'), 'setOpaque:', false);
        $runtime = $this->window->runtime;
        $native->passThrough(static fn(float $x, float $y) => $runtime->webViewAt($x / $runtime->frameZoom, $y / $runtime->frameZoom) instanceof CefSmokeSurface);
        $weak = WeakReference::create($this);
        $this->placementCallback = static function () use ($weak): void { $weak->get()?->framePlaced(); };
        $runtime->afterFrame($this->placementCallback);
        $this->window->on('close', function (CloseEvent $e): void { if (!$this->finished) { $e->cancel(); $this->fail('closed early'); } });
        App::onBeforeQuit(function (QuitEvent $e): void { if (!$this->finished) { $e->cancel(); $this->fail('quit early'); } });
        $this->tick();
    }

    private static function url(string $title): string
    {
        return 'data:text/html;charset=utf-8,' . rawurlencode('<!doctype html><meta charset="utf-8"><title>' . $title . '</title><h1>' . $title . '</h1>');
    }

    private function frame(CefSmokeSurface $surface): ?array
    {
        $rt = $this->window->runtime;
        foreach ($rt->webPlaces as $p) { if ($p['view'] === $surface) { return $rt->windowRect($p['frame']); } }
        return null;
    }

    private function framePlaced(): void
    {
        if ($this->finished) { return; }
        foreach ([$this->left, $this->right] as $surface) { $this->place($surface); }
        $this->window->runtime->afterFrame($this->placementCallback);
    }

    private function place(CefSmokeSurface $surface): void
    {
        if ($surface->page === 0 || $this->cef->myphp_cef_closed($surface->page)) { return; }
        $frame = $this->frame($surface) ?? [0.0, 0.0, 0.0, 0.0];
        $height = (float)ObjC::msg('r:', $this->window->native()->container, 'bounds')->h;
        $key = [...$frame, $height];
        if (($this->placed[$surface->page] ?? null) === $key) { return; }
        if ($this->cef->myphp_cef_place($surface->page, ...$frame)) { $this->placed[$surface->page] = $key; }
    }

    private function loaded(CefSmokeSurface $surface, string $title): bool
    {
        return $surface->page !== 0 && !$this->cef->myphp_cef_is_loading($surface->page)
            && $this->cef->myphp_cef_load_status($surface->page) === 200 && $this->cef->myphp_cef_title($surface->page) === $title;
    }

    private function fail(string $reason): void
    {
        if ($this->failed) { return; }
        $this->failed = true;
        $this->phase = 5;
        $this->started = microtime(true);
        Logger::error('CEF multi-page failed: ' . $reason, 'chromium');
        foreach ([$this->left, $this->right] as $surface) { if ($surface->page !== 0) { $this->cef->myphp_cef_close($surface->page); } }
    }

    private function releaseClosed(CefSmokeSurface $surface): bool
    {
        if ($surface->page === 0) { return true; }
        if (!$this->cef->myphp_cef_closed($surface->page)) { return false; }
        if (!$this->cef->myphp_cef_release_page($surface->page)) { $this->fail('page release refused'); return false; }
        unset($this->placed[$surface->page]);
        $surface->page = 0;
        return true;
    }

    private function tick(): void
    {
        if (microtime(true) - $this->started > 20) {
            if ($this->failed) { Logger::error('CEF multi-page cleanup timed out', 'chromium'); exit(1); }
            $this->fail('timed out at phase ' . $this->phase);
        }
        if ($this->phase === 0 && $this->cef->myphp_cef_ready() && $this->frame($this->left) !== null && $this->frame($this->right) !== null) {
            $native = $this->window->native();
            $parent = $this->cef->cast('void*', Mem::addr($native->container));
            $below = $this->cef->cast('void*', Mem::addr($native->contentView()));
            $this->left->page = $this->cef->myphp_cef_open($parent, $below, 0, self::url('Page A'));
            $this->right->page = $this->cef->myphp_cef_open($parent, $below, 0, self::url('Page B'));
            if ($this->left->page === 0 || $this->right->page === 0 || $this->left->page === $this->right->page) { $this->fail('two distinct pages required'); }
            else { $this->place($this->left); $this->place($this->right); $this->phase = 1; }
        } elseif ($this->phase === 1 && $this->loaded($this->left, 'Page A') && $this->loaded($this->right, 'Page B')) {
            if ($this->cef->myphp_cef_page_count() !== 2) { $this->fail('two active handles required'); }
            else {
                Logger::info('CEF multi-page both documents loaded with distinct handles', 'chromium');
                $this->phase = 2;
                if (!$this->cef->myphp_cef_load($this->left->page, self::url('Page A2'))) { $this->fail('navigate A refused'); }
            }
        } elseif ($this->phase === 2 && $this->loaded($this->left, 'Page A2')) {
            if (!$this->loaded($this->right, 'Page B') || !$this->cef->myphp_cef_can_go_back($this->left->page) || $this->cef->myphp_cef_can_go_back($this->right->page)) { $this->fail('navigation crossed page state'); }
            else {
                Logger::info('CEF multi-page independent title and history passed', 'chromium');
                $this->phase = 3;
                $this->cef->myphp_cef_close($this->left->page);
            }
        } elseif ($this->phase === 3 && $this->releaseClosed($this->left)) {
            $this->showLeft = false;
            $this->window->invalidate();
            if ($this->cef->myphp_cef_page_count() !== 1 || !$this->loaded($this->right, 'Page B')) { $this->fail('closing A affected B'); }
            else { $this->phase = 4; if (!$this->cef->myphp_cef_load($this->right->page, self::url('Page B2'))) { $this->fail('navigate B refused'); } }
        } elseif ($this->phase === 4 && $this->loaded($this->right, 'Page B2')) {
            Logger::info('CEF multi-page remaining page still navigates after closing sibling', 'chromium');
            $this->phase = 5;
            $this->cef->myphp_cef_close($this->right->page);
        }
        if ($this->phase === 5 && $this->releaseClosed($this->left) && $this->releaseClosed($this->right)) {
            if ($this->cef->myphp_cef_page_count() !== 0 || !$this->cef->myphp_cef_shutdown()) { throw new RuntimeException('CEF multi-page shutdown refused'); }
            $this->finished = true;
            $pageHandlers = $this->cef->myphp_cef_live_page_handlers();
            $runtimeHandlers = $this->cef->myphp_cef_live_runtime_handlers();
            Logger::info("CEF multi-page shutdown: zero handles, live handler objects $pageHandlers/$runtimeHandlers", 'chromium');
            if ($pageHandlers !== 0 || $runtimeHandlers !== 0) { $this->failed = true; Logger::error('CEF multi-page native handlers remain', 'chromium'); }
            if (!$this->failed) { Logger::info('CEF multi-page smoke passed; runtime shutdown complete', 'chromium'); }
            App::quit();
            return;
        }
        App::after(0.01, $this->tick(...));
    }

    public function passed(): bool { return $this->finished && !$this->failed; }
}

$bundle = Bundle::path() ?? throw new RuntimeException('CEF smoke must run in a MyPHP app bundle');
$cache = $argv[1] ?? App::path(PathName::Cache) . '/smoke-' . bin2hex(random_bytes(6));
$idle = ($argv[2] ?? '') === '--idle';
$navigation = ($argv[2] ?? '') === '--navigation';
$composition = $idle || $navigation || ($argv[2] ?? '') === '--composition';
$interactive = !$idle && !$navigation && ($composition || ($argv[2] ?? '') === '--interactive');
if (!is_dir($cache) && !mkdir($cache, 0700, true)) { throw new RuntimeException('CEF smoke cannot create profile'); }
$_SERVER['argv'] = [$argv[0]]; // smoke profile is not a document to open
$cef = FFI::cdef('int myphp_cef_init(const char*, const char*, const char*, const char*); uint64_t myphp_cef_pump_count(void); int myphp_cef_ready(void); uint64_t myphp_cef_open(void*, void*, int, const char*); int myphp_cef_place(uint64_t, double, double, double, double); void myphp_cef_focus(uint64_t); const char* myphp_cef_title(uint64_t); int myphp_cef_load_status(uint64_t); uint64_t myphp_cef_load_count(uint64_t); int myphp_cef_is_loading(uint64_t); int myphp_cef_can_go_back(uint64_t); int myphp_cef_can_go_forward(uint64_t); const char* myphp_cef_url(uint64_t); int myphp_cef_load(uint64_t, const char*); int myphp_cef_go_back(uint64_t); int myphp_cef_go_forward(uint64_t); int myphp_cef_reload(uint64_t); void myphp_cef_close(uint64_t); int myphp_cef_closed(uint64_t); int myphp_cef_release_page(uint64_t); int myphp_cef_page_count(void); int myphp_cef_live_page_handlers(void); int myphp_cef_live_runtime_handlers(void); int myphp_cef_shutdown(void);', "$bundle/Contents/Frameworks/myphp-cef-host.dylib");
$library = "$bundle/Contents/Frameworks/Chromium Embedded Framework.framework/Chromium Embedded Framework";
Logger::info('Initializing CEF and its Cocoa application', 'chromium');
if (!$cef->myphp_cef_init($library, $bundle, $cache, Bundle::executable())) { throw new RuntimeException('CEF initialization failed'); }
Logger::info('CEF initialized', 'chromium');
$smoke = ($argv[2] ?? '') === '--multi' ? new CefMultiSmoke($cef) : new CefSmoke($cef, $interactive, $composition, $idle, $navigation);
App::whenReady($smoke->start(...));
App::run();
exit($smoke->passed() ? 0 : 1);
