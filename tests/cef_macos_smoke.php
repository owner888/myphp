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
    public function __construct(private readonly FFI $cef) {}

    public function node(Context $c): Node
    {
        $n = $c->box(0, 0, 0);
        $n->webView = $this;
        $n->self = Node::STRETCH;
        $n->focusable = $n->ownRing = true;
        return $n;
    }

    public function focus(): void { $this->cef->myphp_cef_focus(); }
    public function tabInto(bool $back): void { $this->focus(); } // focus only; full Tab traversal is M1
}

final class CefSmoke
{
    private ?Window $window = null;
    private bool $opened = false, $closing = false, $finished = false, $passed = false, $cyclePassed = false, $stopRequested = false;
    private int $cycle = 0, $statePolls = 0, $idlePumpStart = 0, $idlePollStart = 0;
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
        if ($this->opened) { $this->cef->myphp_cef_close(); }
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
            if (!$this->cef->myphp_cef_open($parent, $below, 220, self::fixtureUrl($this->title()))) {
                Logger::error('CEF browser creation failed', 'chromium');
                $this->close();
            } else {
                $this->opened = true;
                if ($this->composition) { $this->syncPlacement(); }
                Logger::info('CEF browser created in native window (cycle ' . $this->cycle . ')', 'chromium');
            }
        }
        if ($this->opened && !$this->closing && !$this->cyclePassed && $this->cef->myphp_cef_load_status() === 200 && $this->cef->myphp_cef_title() === $this->title()) {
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
                if (!$this->cef->myphp_cef_load(self::fixtureUrl('MyPHP Chromium navigation B'))) { $this->navFail('load B refused'); }
            } elseif (!$this->interactive) { App::after($this->idle ? 15.0 : 1.0, $this->close(...)); }
        }
        if (!$this->closing && $this->navigation && $this->navStep !== 0 && !$this->navPassed) { $this->advanceNavigation(); }
        if (!$this->closing && !$this->cyclePassed && microtime(true) - $this->started > 20) {
            Logger::error('CEF page timed out, status ' . $this->cef->myphp_cef_load_status(), 'chromium');
            $this->close();
        }
        if ($this->closing && (!$this->opened || $this->cef->myphp_cef_closed())) {
            if ($this->opened) {
                Logger::info('CEF browser closed (cycle ' . $this->cycle . '), live page handler objects ' . $this->cef->myphp_cef_live_page_handlers(), 'chromium');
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
        if (!$this->cef->myphp_cef_place(...$frame)) {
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
        if ($this->cef->myphp_cef_is_loading()) { return; }
        $expected = $this->navStep === 2 ? $this->title() : 'MyPHP Chromium navigation B';
        if ($this->cef->myphp_cef_title() !== $expected || rawurldecode($this->cef->myphp_cef_url()) !== rawurldecode(self::fixtureUrl($expected))) { return; }
        if ($this->navStep === 1) {
            if (!$this->cef->myphp_cef_can_go_back()) { $this->navFail('no back history after B'); return; }
            Logger::info('CEF navigation B loaded, back available', 'chromium');
            $this->navStep = 2;
            if (!$this->cef->myphp_cef_go_back()) { $this->navFail('back refused'); }
        } elseif ($this->navStep === 2) {
            if (!$this->cef->myphp_cef_can_go_forward()) { $this->navFail('no forward history after back'); return; }
            Logger::info('CEF navigation back to A, forward available', 'chromium');
            $this->navStep = 3;
            if (!$this->cef->myphp_cef_go_forward()) { $this->navFail('forward refused'); }
        } elseif ($this->navStep === 3) {
            Logger::info('CEF navigation forward to B', 'chromium');
            $this->reloadCount = $this->cef->myphp_cef_load_count();
            $this->navStep = 4;
            if (!$this->cef->myphp_cef_reload()) { $this->navFail('reload refused'); }
        } elseif ($this->navStep === 4 && $this->cef->myphp_cef_load_count() > $this->reloadCount && $this->cef->myphp_cef_load_status() === 200) {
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

$bundle = Bundle::path() ?? throw new RuntimeException('CEF smoke must run in a MyPHP app bundle');
$cache = $argv[1] ?? App::path(PathName::Cache) . '/smoke-' . bin2hex(random_bytes(6));
$idle = ($argv[2] ?? '') === '--idle';
$navigation = ($argv[2] ?? '') === '--navigation';
$composition = $idle || $navigation || ($argv[2] ?? '') === '--composition';
$interactive = !$idle && !$navigation && ($composition || ($argv[2] ?? '') === '--interactive');
if (!is_dir($cache) && !mkdir($cache, 0700, true)) { throw new RuntimeException('CEF smoke cannot create profile'); }
$_SERVER['argv'] = [$argv[0]]; // smoke profile is not a document to open
$cef = FFI::cdef('int myphp_cef_init(const char*, const char*, const char*, const char*); uint64_t myphp_cef_pump_count(void); int myphp_cef_ready(void); int myphp_cef_open(void*, void*, int, const char*); int myphp_cef_place(double, double, double, double); void myphp_cef_focus(void); const char* myphp_cef_title(void); int myphp_cef_load_status(void); uint64_t myphp_cef_load_count(void); int myphp_cef_is_loading(void); int myphp_cef_can_go_back(void); int myphp_cef_can_go_forward(void); const char* myphp_cef_url(void); int myphp_cef_load(const char*); int myphp_cef_go_back(void); int myphp_cef_go_forward(void); int myphp_cef_reload(void); void myphp_cef_close(void); int myphp_cef_closed(void); int myphp_cef_live_page_handlers(void); int myphp_cef_live_runtime_handlers(void); int myphp_cef_shutdown(void);', "$bundle/Contents/Frameworks/myphp-cef-host.dylib");
$library = "$bundle/Contents/Frameworks/Chromium Embedded Framework.framework/Chromium Embedded Framework";
Logger::info('Initializing CEF and its Cocoa application', 'chromium');
if (!$cef->myphp_cef_init($library, $bundle, $cache, Bundle::executable())) { throw new RuntimeException('CEF initialization failed'); }
Logger::info('CEF initialized', 'chromium');
$smoke = new CefSmoke($cef, $interactive, $composition, $idle, $navigation);
App::whenReady($smoke->start(...));
App::run();
exit($smoke->passed() ? 0 : 1);
