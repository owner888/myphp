<?php

// Explicit GUI integration smoke, not part of tests/run.php. Run inside the
// development bundle built by scripts/cef-sdk.php smoke. No external sites.
declare(strict_types=1);

use MyPHP\App;
use MyPHP\AuthRequest;
use MyPHP\AuthResponse;
use MyPHP\CloseEvent;
use MyPHP\FileSelectionRequest;
use MyPHP\FindOptions;
use MyPHP\FindResult;
use MyPHP\LoadError;
use MyPHP\Logger;
use MyPHP\Native\Bundle;
use MyPHP\Native\ObjC;
use MyPHP\PageOptions;
use MyPHP\PathName;
use MyPHP\PermissionDecision;
use MyPHP\PermissionRequest;
use MyPHP\Platform\Darwin\Window as DarwinWindow;
use MyPHP\Plugins\Chromium\PageEvent;
use MyPHP\Plugins\Chromium\PageEventKind;
use MyPHP\Plugins\Chromium\PageHandle;
use MyPHP\Plugins\Chromium\PrivateProfile;
use MyPHP\Plugins\Chromium\Profile;
use MyPHP\Plugins\Chromium\Runtime as ChromiumRuntime;
use MyPHP\QuitEvent;
use MyPHP\SitePermissionState;
use MyPHP\TitleEvent;
use MyPHP\UI\Content;
use MyPHP\UI\Context;
use MyPHP\UI\Node;
use MyPHP\WebEngine;
use MyPHP\WebView as AppWebView;
use MyPHP\WebViewOptions;
use MyPHP\Window;
use MyPHP\WindowOptions;

require __DIR__ . '/myphp/src/autoload.php'; // this entry is packaged by myphp build
App::setName('MyPHP CEF Probe');
Logger::console(true);
Logger::setLevel(Logger::INFO);
Logger::logToFile(true); // also keep logs when opened from Finder

// Test-only surface marker. Reuse the existing native-hole and hit-test IR;
// the public Page/WebView adapter is deliberately not created in this smoke.
final class CefSmokeSurface
{
    public ?PageHandle $page = null;

    public function node(Context $c): Node
    {
        $n = $c->box(0, 0, 0);
        $n->webView = $this;
        $n->self = Node::STRETCH;
        $n->focusable = $n->ownRing = true;
        return $n;
    }

    public function focus(): void
    {
        $this->page?->focus();
    }

    public function tabInto(bool $back): void
    {
        $this->focus();
    } // focus only; full Tab traversal is M1
}

final class CefSmoke
{
    private ?Window $window = null;
    private bool
        $opened = false,
        $closing = false,
        $finished = false,
        $passed = false,
        $cyclePassed = false,
        $stopRequested = false
    ;
    private ?PageHandle $page = null;
    private int $cycle = 0, $statePolls = 0, $idlePumpStart = 0, $idlePollStart = 0;
    private bool $tickPending = false;
    private int $navStep = 0, $reloadCount = 0;
    private array $eventCounts = [], $eventCommits = [], $eventTitles = [];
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

    public function __construct(
        private readonly ChromiumRuntime $cef,
        private readonly bool $interactive,
        private readonly bool $composition,
        private readonly bool $idle,
        private readonly bool $navigation,
    ) {
        $this->surface = new CefSmokeSurface();
        $this->started = microtime(true);
    }

    public function start(): void
    {
        $this->window = new Window(new WindowOptions(
            title: 'MyPHP Chromium smoke',
            width: 900,
            height: 600,
            minWidth: 500,
            content: Content::view(fn() => HStack(spacing: 0)(
                VStack(alignment: HorizontalAlignment::leading, spacing: 12)(
                    Text('MyPHP')->font(Font::title2)->bold(),
                    Label('Chromium', systemImage: 'globe'),
                    Text(verbatim: $this->status)->foregroundStyle(Color::secondary),
                    $this->interactive
                        ? Text('Resize the window, try the page input and close when done.')
                            ->font(Font::caption)
                            ->foregroundStyle(Color::secondary)
                        : null,
                    $this->composition ? Button('Show native sheet', action: fn() => $this->modal = true) : null,
                    Spacer(),
                )
                    ->padding(16)
                    ->frame(width: 220, maxHeight: INF, alignment: Alignment::topLeading),
                Divider(),
                $this->composition ? Representable($this->surface->node(...), fills: true)->cornerRadius(12) : Spacer(),
            )->sheet(isPresented: $this->modal, content: fn() => VStack(spacing: 16)(
                Text('Native sheet over Chromium')->font(Font::title2),
                TextField('Native input', text: $this->nativeText),
                Button('Done', action: fn() => $this->modal = false)->buttonStyle(ButtonStyle::borderedProminent),
            )
                ->padding(24)
                ->frame(width: 420))),
        ));
        if ($this->composition) {
            $native = $this->window->native();
            if (!$native instanceof DarwinWindow) {
                throw new RuntimeException('CEF smoke requires Darwin');
            }
            ObjC::msg('v:b', ObjC::msg('p:', $native->contentView(), 'layer'), 'setOpaque:', false);
            $runtime = $this->window->runtime;
            $surface = $this->surface;
            $native->passThrough(
                static fn(float $x, float $y) => (
                    $runtime->webViewAt($x / $runtime->frameZoom, $y / $runtime->frameZoom) === $surface
                ),
            );
            // AppKit live resize draws a fresh frame synchronously, while
            // default-mode timers may pause. Place the native page in that
            // same frame turn, not in the CEF polling timer.
            $weak = WeakReference::create($this);
            $this->placementCallback = static function () use ($weak): void {
                $weak->get()?->framePlaced();
            };
            $runtime->afterFrame($this->placementCallback);
        }
        $this->window->on('close', function (CloseEvent $e): void {
            if (!$this->finished) {
                $e->cancel();
                $this->stopRequested = true;
                $this->close();
            }
        });
        App::onBeforeQuit(function (QuitEvent $e): void {
            if (!$this->finished) {
                $e->cancel();
                $this->stopRequested = true;
                $this->close();
            }
        });
        $this->tick();
    }

    private function close(): void
    {
        if ($this->closing) {
            return;
        }
        if ($this->idleStarted > 0) {
            $elapsed = microtime(true) - $this->idleStarted;
            $pumps = $this->cef->pumpCount() - $this->idlePumpStart;
            $cpu = self::cpuSeconds() - $this->cpuStarted;
            Logger::info(
                sprintf(
                    'CEF loaded interval %.2fs, %d native pumps (%.1f/s), %d PHP state polls, browser-process CPU %.2fs (%.2f%% of one core)',
                    $elapsed,
                    $pumps,
                    $pumps / $elapsed,
                    $this->statePolls - $this->idlePollStart,
                    $cpu,
                    (100 * $cpu) / $elapsed,
                ),
                'chromium',
            );
            $this->idleStarted = 0.0;
        }
        if ($this->composition) {
            Logger::info(
                'CEF placement summary: '
                . $this->placedFrames
                . ' matched frames, '
                . $this->placementMismatches
                . ' mismatches',
                'chromium',
            );
        }
        $this->closing = true;
        $this->closeStarted = microtime(true);
        if ($this->opened) {
            $this->page->close();
        }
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
        if (
            !$this->opened
            && !$this->closing
            && $this->cef->ready()
            && (!$this->composition || $this->placement() !== null)
        ) {
            $this->cycle++;
            $this->status = "Loading page {$this->cycle}";
            $native = $this->window->native();
            if (!$native instanceof DarwinWindow) {
                throw new RuntimeException('CEF smoke requires Darwin');
            }
            try {
                $this->page = $this->cef->open(
                    $native->container,
                    $this->composition ? $native->contentView() : null,
                    220,
                    self::fixtureUrl($this->title()),
                );
                $this->opened = true;
                $this->eventCounts = $this->eventCommits = $this->eventTitles = [];
                $weak = WeakReference::create($this);
                $this->page->onEvent(static function (PageEvent $event) use ($weak): void {
                    $weak->get()?->recordEvent($event);
                });
                $this->surface->page = $this->page;
                if ($this->composition) {
                    $this->syncPlacement();
                }
                Logger::info('CEF browser created in native window (cycle ' . $this->cycle . ')', 'chromium');
            } catch (RuntimeException $e) {
                Logger::error($e->getMessage(), 'chromium');
                $this->close();
            }
        }
        if (
            $this->opened
            && !$this->closing
            && !$this->cyclePassed
            && $this->page->loadStatus() === 200
            && $this->page->title() === $this->title()
        ) {
            $this->cyclePassed = true;
            $this->status = "Page {$this->cycle} loaded";
            Logger::info('CEF real page title and load event received (cycle ' . $this->cycle . ')', 'chromium');
            $this->idleStarted = microtime(true);
            $this->idlePumpStart = $this->cef->pumpCount();
            $this->idlePollStart = $this->statePolls;
            $this->cpuStarted = self::cpuSeconds();
            if ($this->navigation) {
                Logger::info('CEF navigation A loaded', 'chromium');
                $this->navStarted = microtime(true);
                $this->navStep = 1;
                if (!$this->page->load(self::fixtureUrl('MyPHP Chromium navigation B'))) {
                    $this->navFail('load B refused');
                }
            } elseif (!$this->interactive) {
                App::after($this->idle ? 15.0 : 1.0, $this->close(...));
            }
        }
        if (!$this->closing && $this->navigation && $this->navStep !== 0 && !$this->navPassed) {
            $this->advanceNavigation();
        }
        if (!$this->closing && !$this->cyclePassed && (microtime(true) - $this->started) > 20) {
            Logger::error('CEF page timed out, status ' . ($this->page?->loadStatus() ?? 0), 'chromium');
            $this->close();
        }
        if (
            $this->closing
            && (
                !$this->opened
                || $this->page->closed()
                && ($this->eventCounts[PageEventKind::Closed->value] ?? 0) === 1
            )
        ) {
            if ($this->opened) {
                Logger::info(
                    'CEF browser closed (cycle ' . $this->cycle . '), live page handler objects '
                        . $this->cef->livePageHandlers(),
                    'chromium',
                );
                $this->page->release();
                $this->page = $this->surface->page = null;
            }
            if (
                $this->cyclePassed
                && !$this->stopRequested
                && !$this->interactive
                && !$this->idle
                && !$this->navigation
                && $this->cycle < self::CYCLES
            ) {
                // Create the next view on a later Cocoa turn, after before_close.
                $this->opened = $this->closing = $this->cyclePassed = false;
                $this->started = microtime(true);
                $this->scheduleTick();
                return;
            }
            $this->passed =
                $this->cyclePassed
                && (
                    $this->navigation
                        ? $this->navPassed
                        : $this->interactive
                        || $this->idle
                        || $this->cycle === self::CYCLES
                );
            Logger::info(
                'CEF shutdown requested; live page/runtime handler objects ' . $this->cef->livePageHandlers() . '/'
                    . $this->cef->liveRuntimeHandlers(),
                'chromium',
            );
            $this->cef->shutdown();
            Logger::info(
                'CEF shutdown returned; live page/runtime handler objects ' . $this->cef->livePageHandlers() . '/'
                    . $this->cef->liveRuntimeHandlers(),
                'chromium',
            );
            $this->finished = true;
            Logger::info('CEF close callback and shutdown completed', 'chromium');
            App::quit();
            return;
        }
        if ($this->closing && (microtime(true) - $this->closeStarted) > 10) {
            Logger::error('CEF browser did not close; smoke failed', 'chromium');
            exit(1);
        }
        // Once loaded, native CEF drives its own message pump. Do not keep
        // polling PHP while the user reads the page; close() resumes polling.
        if (!$this->cyclePassed || $this->closing || $this->navigation && !$this->navPassed) {
            $this->scheduleTick();
        }
    }

    private function framePlaced(): void
    {
        if ($this->finished || $this->closing) {
            return;
        }
        $this->syncPlacement();
        $this->window->runtime->afterFrame($this->placementCallback);
    }

    private function syncPlacement(): void
    {
        if (!$this->opened || $this->closing) {
            return;
        }
        $frame = $this->placement() ?? [0.0, 0.0, 0.0, 0.0];
        // Native y is relative to the host height; include it when deciding
        // whether an otherwise unchanged flipped rect needs repositioning.
        $native = $this->window->native();
        $height = (float) ObjC::msg('r:', $native->container, 'bounds')->h;
        $key = [...$frame, $height];
        if ($key === $this->placed) {
            return;
        }
        if (!$this->page->place(...$frame)) {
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
            if ($p['view'] === $this->surface) {
                return $runtime->windowRect($p['frame']);
            }
        }
        return null;
    }

    private static function fixtureUrl(string $title): string
    {
        $html =
            '<!doctype html><meta charset="utf-8"><title>'
            . htmlspecialchars($title)
            . '</title><h1>Chromium is running</h1><p>This page is rendered by CEF next to MyPHP native UI.</p><label>Keyboard / IME: <input placeholder="Type here"></label><p>Resize the native window to check the page viewport.</p><p id="viewport"></p><script>function size(){document.getElementById("viewport").textContent="Viewport: "+innerWidth+" × "+innerHeight}window.addEventListener("resize",size);size()</script>';
        return 'data:text/html;charset=utf-8,' . rawurlencode($html);
    }

    private function navFail(string $reason): void
    {
        Logger::error('CEF navigation failed: ' . $reason, 'chromium');
        $this->close();
    }

    private function recordEvent(PageEvent $event): void
    {
        $kind = $event->kind->value;
        $this->eventCounts[$kind] = ($this->eventCounts[$kind] ?? 0) + 1;
        if ($event->kind === PageEventKind::Commit) {
            $this->eventCommits[rawurldecode($event->url)] = true;
        }
        if ($event->kind === PageEventKind::Title) {
            $this->eventTitles[$event->text] = true;
        }
    }

    private function advanceNavigation(): void
    {
        if ((microtime(true) - $this->navStarted) > 20) {
            $this->navFail('timed out at step ' . $this->navStep);
            return;
        }
        if ($this->page->isLoading()) {
            return;
        }
        $expected = $this->navStep === 2 ? $this->title() : 'MyPHP Chromium navigation B';
        if (
            $this->page->title() !== $expected
            || rawurldecode($this->page->url()) !== rawurldecode(self::fixtureUrl($expected))
        ) {
            return;
        }
        if ($this->navStep === 1) {
            if (!$this->page->canGoBack()) {
                $this->navFail('no back history after B');
                return;
            }
            Logger::info('CEF navigation B loaded, back available', 'chromium');
            $this->navStep = 2;
            if (!$this->page->goBack()) {
                $this->navFail('back refused');
            }
        } elseif ($this->navStep === 2) {
            if (!$this->page->canGoForward()) {
                $this->navFail('no forward history after back');
                return;
            }
            Logger::info('CEF navigation back to A, forward available', 'chromium');
            $this->navStep = 3;
            if (!$this->page->goForward()) {
                $this->navFail('forward refused');
            }
        } elseif ($this->navStep === 3) {
            Logger::info('CEF navigation forward to B', 'chromium');
            $this->reloadCount = $this->page->loadCount();
            $this->navStep = 4;
            if (!$this->page->reload()) {
                $this->navFail('reload refused');
            }
        } elseif (
            $this->navStep === 4
            && $this->page->loadCount() > $this->reloadCount
            && $this->page->loadStatus() === 200
        ) {
            if (
                !isset(
                    $this->eventCommits[rawurldecode(self::fixtureUrl($this->title()))],
                    $this->eventCommits[rawurldecode(self::fixtureUrl('MyPHP Chromium navigation B'))],
                )
                || !isset($this->eventTitles[$this->title()], $this->eventTitles['MyPHP Chromium navigation B'])
                || ($this->eventCounts[PageEventKind::Finish->value] ?? 0) < 3
            ) {
                return; // the later PHP event dispatch may not have run yet
            }
            $this->navPassed = true;
            Logger::info('CEF native navigation event stream passed', 'chromium');
            Logger::info('CEF navigation reload B and history smoke passed', 'chromium');
            $this->close();
        }
    }

    private static function cpuSeconds(): float
    {
        $r = getrusage();
        return (
            $r['ru_utime.tv_sec']
            + $r['ru_stime.tv_sec']
            + (($r['ru_utime.tv_usec'] + $r['ru_stime.tv_usec']) / 1_000_000)
        );
    }

    private function title(): string
    {
        return 'MyPHP Chromium fixture ' . $this->cycle;
    }

    public function passed(): bool
    {
        return $this->passed && $this->finished;
    }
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
    private array $placed = [], $titles = [], $closeEvents = [];

    public function __construct(
        private readonly ChromiumRuntime $cef,
    ) {
        $this->left = new CefSmokeSurface();
        $this->right = new CefSmokeSurface();
    }

    public function start(): void
    {
        $this->started = microtime(true);
        $this->window = new Window(new WindowOptions(
            title: 'MyPHP Chromium multi-page smoke',
            width: 1000,
            height: 600,
            content: Content::view(fn() => HStack(spacing: 0)(
                $this->showLeft ? Representable($this->left->node(...), fills: true)->id('left') : null,
                $this->showLeft ? Divider()->id('separator') : null,
                Representable($this->right->node(...), fills: true)->id('right'),
            )),
        ));
        $native = $this->window->native();
        if (!$native instanceof DarwinWindow) {
            throw new RuntimeException('CEF smoke requires Darwin');
        }
        ObjC::msg('v:b', ObjC::msg('p:', $native->contentView(), 'layer'), 'setOpaque:', false);
        $runtime = $this->window->runtime;
        $native->passThrough(
            static fn(float $x, float $y) => (
                $runtime->webViewAt($x / $runtime->frameZoom, $y / $runtime->frameZoom) instanceof CefSmokeSurface
            ),
        );
        $weak = WeakReference::create($this);
        $this->placementCallback = static function () use ($weak): void {
            $weak->get()?->framePlaced();
        };
        $runtime->afterFrame($this->placementCallback);
        $this->window->on('close', function (CloseEvent $e): void {
            if (!$this->finished) {
                $e->cancel();
                $this->fail('closed early');
            }
        });
        App::onBeforeQuit(function (QuitEvent $e): void {
            if (!$this->finished) {
                $e->cancel();
                $this->fail('quit early');
            }
        });
        $this->tick();
    }

    private static function url(string $title): string
    {
        return 'data:text/html;charset=utf-8,'
        . rawurlencode('<!doctype html><meta charset="utf-8"><title>' . $title . '</title><h1>' . $title . '</h1>');
    }

    private function frame(CefSmokeSurface $surface): ?array
    {
        $rt = $this->window->runtime;
        foreach ($rt->webPlaces as $p) {
            if ($p['view'] === $surface) {
                return $rt->windowRect($p['frame']);
            }
        }
        return null;
    }

    private function framePlaced(): void
    {
        if ($this->finished) {
            return;
        }
        foreach ([$this->left, $this->right] as $surface) {
            $this->place($surface);
        }
        $this->window->runtime->afterFrame($this->placementCallback);
    }

    private function place(CefSmokeSurface $surface): void
    {
        if ($surface->page === null || $surface->page->closed()) {
            return;
        }
        $frame = $this->frame($surface) ?? [0.0, 0.0, 0.0, 0.0];
        $height = (float) ObjC::msg('r:', $this->window->native()->container, 'bounds')->h;
        $key = [...$frame, $height];
        if (($this->placed[$surface->page->id] ?? null) === $key) {
            return;
        }
        if ($surface->page->place(...$frame)) {
            $this->placed[$surface->page->id] = $key;
        }
    }

    private function loaded(CefSmokeSurface $surface, string $title): bool
    {
        return (
            $surface->page !== null
            && !$surface->page->isLoading()
            && $surface->page->loadStatus() === 200
            && $surface->page->title() === $title
        );
    }

    private function fail(string $reason): void
    {
        if ($this->failed) {
            return;
        }
        $this->failed = true;
        $this->phase = 5;
        $this->started = microtime(true);
        Logger::error('CEF multi-page failed: ' . $reason, 'chromium');
        foreach ([$this->left, $this->right] as $surface) {
            $surface->page?->close();
        }
    }

    private function listen(PageHandle $page): void
    {
        $weak = WeakReference::create($this);
        $id = $page->id;
        $page->onEvent(static function (PageEvent $event) use ($weak, $id): void {
            $weak->get()?->recordEvent($id, $event);
        });
    }

    private function recordEvent(int $id, PageEvent $event): void
    {
        if ($event->kind === PageEventKind::Title) {
            $this->titles[$id][$event->text] = true;
        }
        if ($event->kind === PageEventKind::Closed) {
            $this->closeEvents[$id] = true;
        }
    }

    private function releaseClosed(CefSmokeSurface $surface): bool
    {
        if ($surface->page === null) {
            return true;
        }
        if (!$surface->page->closed()) {
            return false;
        }
        if (!isset($this->closeEvents[$surface->page->id])) {
            return false;
        } // wait for the scheduled PHP event
        try {
            $surface->page->release();
        } catch (RuntimeException $e) {
            $this->fail($e->getMessage());
            return false;
        }
        unset($this->placed[$surface->page->id]);
        $surface->page = null;
        return true;
    }

    private function tick(): void
    {
        if ((microtime(true) - $this->started) > 20) {
            if ($this->failed) {
                Logger::error('CEF multi-page cleanup timed out', 'chromium');
                exit(1);
            }
            $this->fail('timed out at phase ' . $this->phase);
        }
        if (
            $this->phase === 0
            && $this->cef->ready()
            && $this->frame($this->left) !== null
            && $this->frame($this->right) !== null
        ) {
            $native = $this->window->native();
            try {
                $this->left->page = $this->cef->open(
                    $native->container,
                    $native->contentView(),
                    0,
                    self::url('Page A'),
                );
                $this->listen($this->left->page);
                $this->right->page = $this->cef->open(
                    $native->container,
                    $native->contentView(),
                    0,
                    self::url('Page B'),
                );
                $this->listen($this->right->page);
                if ($this->left->page->id === $this->right->page->id) {
                    $this->fail('two distinct pages required');
                } else {
                    $this->place($this->left);
                    $this->place($this->right);
                    $this->phase = 1;
                }
            } catch (RuntimeException $e) {
                $this->fail($e->getMessage());
            }
        } elseif ($this->phase === 1 && $this->loaded($this->left, 'Page A') && $this->loaded($this->right, 'Page B')) {
            if ($this->cef->pageCount() !== 2) {
                $this->fail('two active handles required');
            } else {
                Logger::info('CEF multi-page both documents loaded with distinct handles', 'chromium');
                $this->phase = 2;
                if (!$this->left->page->load(self::url('Page A2'))) {
                    $this->fail('navigate A refused');
                }
            }
        } elseif (
            $this->phase === 2
            && $this->loaded($this->left, 'Page A2')
            && isset($this->titles[$this->left->page->id]['Page A2'], $this->titles[$this->right->page->id]['Page B'])
        ) {
            if (
                !$this->loaded($this->right, 'Page B')
                || !$this->left->page->canGoBack()
                || $this->right->page->canGoBack()
                || isset($this->titles[$this->right->page->id]['Page A2'])
            ) {
                $this->fail('navigation or event crossed page state');
            } else {
                Logger::info('CEF multi-page independent title, history and native event stream passed', 'chromium');
                $this->phase = 3;
                $this->left->page->close();
            }
        } elseif ($this->phase === 3 && $this->releaseClosed($this->left)) {
            $this->showLeft = false;
            $this->window->invalidate();
            if ($this->cef->pageCount() !== 1 || !$this->loaded($this->right, 'Page B')) {
                $this->fail('closing A affected B');
            } else {
                $this->phase = 4;
                if (!$this->right->page->load(self::url('Page B2'))) {
                    $this->fail('navigate B refused');
                }
            }
        } elseif ($this->phase === 4 && $this->loaded($this->right, 'Page B2')) {
            Logger::info('CEF multi-page remaining page still navigates after closing sibling', 'chromium');
            $this->phase = 5;
            $this->right->page->close();
        }
        if ($this->phase === 5 && $this->releaseClosed($this->left) && $this->releaseClosed($this->right)) {
            if ($this->cef->pageCount() !== 0) {
                throw new RuntimeException('CEF multi-page shutdown refused');
            }
            $this->cef->shutdown();
            $this->finished = true;
            $pageHandlers = $this->cef->livePageHandlers();
            $runtimeHandlers = $this->cef->liveRuntimeHandlers();
            Logger::info(
                "CEF multi-page shutdown: zero handles, live handler objects $pageHandlers/$runtimeHandlers",
                'chromium',
            );
            if ($pageHandlers !== 0 || $runtimeHandlers !== 0) {
                $this->failed = true;
                Logger::error('CEF multi-page native handlers remain', 'chromium');
            }
            if (!$this->failed) {
                Logger::info('CEF multi-page smoke passed; runtime shutdown complete', 'chromium');
            }
            App::quit();
            return;
        }
        App::after(0.01, $this->tick(...));
    }

    public function passed(): bool
    {
        return $this->finished && !$this->failed;
    }
}

// M1.6: exercise the existing public Page/WebView layout and events, with
// the explicitly restricted local-document Chromium backend.
final class CefApiSmoke
{
    private ?Window $window = null;
    public ?AppWebView $left = null, $right = null;
    private array
        $titles = [],
        $commits = [],
        $addresses = [],
        $commitCounts = [],
        $finishedLoads = [],
        $loadingTransitions = []
    ;
    private int $phase = 0, $addressCommitCount = 0, $firstMatch = 0;
    private ?FindResult $findResult = null;
    private float $started = 0;
    private bool $finished = false, $failed = false;

    public function __construct(
        private readonly ChromiumRuntime $runtime,
    ) {}

    private static function url(string $title): string
    {
        return 'data:text/html;charset=utf-8,'
        . rawurlencode(
            '<!doctype html><meta charset="utf-8"><title>'
            . $title
            . '</title><h1>'
            . $title
            . '</h1><input placeholder="CEF input">',
        );
    }

    private static function addressFixture(): string
    {
        return 'data:text/html;charset=utf-8,'
        . rawurlencode(
            '<!doctype html><title>Address fixture</title><h1 id="part">Address fixture</h1><p>needle needle NEEDLE 中文 中文</p><script>addEventListener("load",()=>setTimeout(()=>{location.hash="part"},500))</script>',
        );
    }

    public function start(): void
    {
        $this->started = microtime(true);
        $this->window = new Window(new WindowOptions(
            title: 'MyPHP Chromium WebView preview',
            width: 1000,
            height: 600,
            content: Content::view(fn() => HStack(spacing: 0)(
                VStack(alignment: HorizontalAlignment::leading)(
                    Text('MyPHP')->font(Font::title2),
                    Text('WebView API'),
                    Spacer(),
                )
                    ->padding(16)
                    ->frame(width: 220, maxHeight: INF),
                Divider(),
                $this->left !== null ? WebView($this->left)->id('left') : null,
                $this->right !== null ? WebView($this->right)->id('right') : Spacer(),
            )),
        ));
        $this->window->on('close', function (CloseEvent $e): void {
            if (!$this->finished) {
                $e->cancel();
                $this->fail('closed early');
            }
        });
        App::onBeforeQuit(function (QuitEvent $e): void {
            if (!$this->finished) {
                $e->cancel();
                $this->fail('quit early');
            }
        });
        $this->left = $this->create('A');
        $this->right = $this->create('B');
        $this->window->invalidate();
        $this->tick();
    }

    private function create(string $key): AppWebView
    {
        $view = $this->window->newWebView(new WebViewOptions(
            url: self::url('Page ' . $key),
            page: new PageOptions(untrusted: true),
            engine: WebEngine::Chromium,
        ));
        if ($view->engine() !== WebEngine::Chromium || !$view->page()->isUntrusted()) {
            throw new RuntimeException('CEF public preview selected wrong engine or trust mode');
        }
        $weak = WeakReference::create($this);
        $view->page()->on('pageTitleUpdated', static function (TitleEvent $e) use ($weak, $key): void {
            $weak->get()?->titled($key, $e->title);
        });
        $view->page()->on('didNavigate', static function (string $url) use ($weak, $key): void {
            $weak->get()?->committed($key, $url);
        });
        $view->page()->on('addressChanged', static function (string $url) use ($weak, $key): void {
            $weak->get()?->addressed($key, $url);
        });
        $view->page()->on('loadingChanged', static function (bool $loading, bool $back, bool $forward) use (
            $weak,
            $key,
        ): void {
            $weak->get()?->loading($key, $loading);
        });
        $weakView = WeakReference::create($view);
        $view->page()->on('didFinishLoad', static function () use ($weak, $weakView, $key): void {
            $v = $weakView->get();
            if ($v !== null) {
                $weak->get()?->loaded($key, $v->page()->url());
            }
        });
        return $view;
    }

    private function titled(string $key, string $title): void
    {
        $this->titles[$key] = $title;
    }

    private function committed(string $key, string $url): void
    {
        $this->commits[$key] = $url;
        $this->commitCounts[$key] = ($this->commitCounts[$key] ?? 0) + 1;
    }

    private function addressed(string $key, string $url): void
    {
        $this->addresses[$key] = $url;
    }

    private function findQuery(string $text, FindOptions $opts = new FindOptions()): void
    {
        $this->findResult = null;
        $weak = WeakReference::create($this);
        $this->right->page()->findInPageAsync(
            $text,
            static function (FindResult $result) use ($weak): void {
                if (($self = $weak->get()) !== null) {
                    $self->findResult = $result;
                }
            },
            $opts,
        );
    }

    private function loaded(string $key, string $url): void
    {
        $this->finishedLoads[$key] = $url;
    }

    private function loading(string $key, bool $loading): void
    {
        $this->loadingTransitions[$key][$loading ? 1 : 0] = true;
    }

    private function ready(string $key, string $title): bool
    {
        return (
            ($this->titles[$key] ?? '') === $title
            && rawurldecode($this->commits[$key] ?? '') === rawurldecode(self::url($title))
            && rawurldecode($this->finishedLoads[$key] ?? '') === rawurldecode(self::url($title))
        );
    }

    private function fail(string $reason): void
    {
        if ($this->failed) {
            return;
        }
        $this->failed = true;
        Logger::error('CEF public preview failed: ' . $reason, 'chromium');
    }

    private function tick(): void
    {
        if ((microtime(true) - $this->started) > 20) {
            $this->fail('timed out at phase ' . $this->phase);
        }
        if (!$this->failed && $this->phase === 0 && $this->ready('A', 'Page A') && $this->ready('B', 'Page B')) {
            $blocked = false;
            try {
                $this->left->page()->loadURL('https://example.invalid/');
            } catch (RuntimeException $e) {
                $blocked = str_contains($e->getMessage(), 'local fixture');
            }
            if (!$blocked || $this->runtime->pageCount() !== 2) {
                $this->fail('external URL not explicitly refused or page count wrong');
            } else {
                Logger::info(
                    'CEF public WebView created two Chromium pages; Page::on events and local-only guard passed',
                    'chromium',
                );
                $this->phase = 1;
                $this->left->page()->loadURL(self::url('Page A2'));
            }
        } elseif (!$this->failed && $this->phase === 1 && $this->ready('A', 'Page A2')) {
            if (
                !$this->left->page()->canGoBack()
                || $this->right->page()->canGoBack()
                || !$this->ready('B', 'Page B')
            ) {
                $this->fail('public page history crossed');
            } else {
                $this->left->destroy();
                $this->left = null;
                $this->window->invalidate();
                $this->phase = 2;
            }
        } elseif (!$this->failed && $this->phase === 2 && $this->runtime->pageCount() === 1) {
            $this->phase = 3;
            $this->right->page()->loadURL(self::url('Page B2'));
        } elseif (!$this->failed && $this->phase === 3 && $this->ready('B', 'Page B2')) {
            Logger::info('CEF public WebView surviving page navigates after sibling destroy', 'chromium');
            $page = $this->right->page();
            $page->setZoomFactor(1.25);
            if (abs($page->zoomFactor() - 1.25) > 0.001) {
                $this->fail('page zoom factor differs');
            } else {
                $page->setZoomFactor(1.0);
                if (abs($page->zoomFactor() - 1.0) > 0.001) {
                    $this->fail('page zoom reset differs');
                } else {
                    $page->zoomIn();
                    $first = $page->zoomFactor();
                    $page->zoomIn();
                    $second = $page->zoomFactor();
                    $page->zoomOut();
                    $third = $page->zoomFactor();
                    $page->resetZoom();
                    if (
                        $first <= 1.0
                        || $second <= $first
                        || abs($third - $first) > 0.001
                        || abs($page->zoomFactor() - 1.0) > 0.001
                    ) {
                        $this->fail('consecutive native zoom commands did not advance/reset');
                    } else {
                        Logger::info('CEF public zoom, consecutive native zoom commands and reset passed', 'chromium');
                        $this->finishedLoads['B'] = '';
                        $this->loadingTransitions['B'] = [];
                        $this->phase = 4;
                        $page->reloadIgnoringCache();
                    }
                }
            }
        } elseif (
            !$this->failed
            && $this->phase === 4
            && $this->ready('B', 'Page B2')
            && isset($this->loadingTransitions['B'][0], $this->loadingTransitions['B'][1])
        ) {
            $this->right->page()->stop(); // command accepted; smoke-stop checks cancellation
            Logger::info('CEF public reload ignoring cache, loading events and stop command passed', 'chromium');
            $this->addressCommitCount = $this->commitCounts['B'] + 1;
            $this->phase = 5;
            $this->right->page()->loadURL(self::addressFixture());
        } elseif (
            !$this->failed
            && $this->phase === 5
            && rawurldecode($this->addresses['B'] ?? '') === rawurldecode(self::addressFixture() . '#part')
        ) {
            if (
                $this->commitCounts['B'] !== $this->addressCommitCount
                || rawurldecode($this->commits['B']) !== rawurldecode(self::addressFixture())
            ) {
                $this->fail('fragment address event was treated as a new document');
            } elseif (!$this->right->page()->canGoBack()) {
                $this->fail('fragment history missing');
            } else {
                $this->phase = 6;
                $this->right->page()->goBack();
            }
        } elseif (
            !$this->failed
            && $this->phase === 6
            && rawurldecode($this->addresses['B'] ?? '') === rawurldecode(self::addressFixture())
        ) {
            if ($this->commitCounts['B'] !== $this->addressCommitCount || !$this->right->page()->canGoForward()) {
                $this->fail('fragment back unexpectedly committed or lost forward history');
            } else {
                $this->phase = 7;
                $this->right->page()->goForward();
            }
        } elseif (
            !$this->failed
            && $this->phase === 7
            && rawurldecode($this->addresses['B'] ?? '') === rawurldecode(self::addressFixture() . '#part')
        ) {
            if ($this->commitCounts['B'] !== $this->addressCommitCount) {
                $this->fail('fragment forward unexpectedly committed');
            } else {
                Logger::info('CEF public same-document address and history smoke passed', 'chromium');
                $this->phase = 8;
                $this->findQuery('needle');
            }
        } elseif (!$this->failed && $this->phase === 8 && $this->findResult !== null) {
            if ($this->findResult->matches !== 3 || $this->findResult->active < 1) {
                $this->fail('native find count or active match differs');
            } else {
                $this->firstMatch = $this->findResult->active;
                $this->phase = 9;
                $this->findQuery('needle', new FindOptions(findNext: true));
            }
        } elseif (!$this->failed && $this->phase === 9 && $this->findResult !== null) {
            if ($this->findResult->matches !== 3 || $this->findResult->active !== (($this->firstMatch % 3) + 1)) {
                $this->fail('native find next differs');
            } else {
                $this->phase = 10;
                $this->findQuery('needle', new FindOptions(backward: true, findNext: true));
            }
        } elseif (!$this->failed && $this->phase === 10 && $this->findResult !== null) {
            if ($this->findResult->active !== $this->firstMatch) {
                $this->fail('native find previous differs');
            } else {
                $this->phase = 11;
                $this->findQuery('needle', new FindOptions(matchCase: true));
            }
        } elseif (!$this->failed && $this->phase === 11 && $this->findResult !== null) {
            if ($this->findResult->matches !== 2) {
                $this->fail('native match-case count differs');
            } else {
                $this->phase = 12;
                $this->findQuery('中文');
            }
        } elseif (!$this->failed && $this->phase === 12 && $this->findResult !== null) {
            if ($this->findResult->matches !== 2) {
                $this->fail('native Unicode find count differs');
            } else {
                $this->phase = 13;
                $this->findQuery('no-match-fixture');
            }
        } elseif (!$this->failed && $this->phase === 13 && $this->findResult !== null) {
            if ($this->findResult->matches !== 0 || $this->findResult->active !== 0) {
                $this->fail('native no-match result differs');
            } else {
                $weak = WeakReference::create($this);
                $this->right->page()->findInPageAsync('no-match-fixture', static fn(
                    FindResult $r,
                ) => $weak->get()?->fail('superseded query callback ran'));
                $this->phase = 14;
                $this->findQuery('needle');
            }
        } elseif (!$this->failed && $this->phase === 14 && $this->findResult !== null) {
            if ($this->findResult->matches !== 3) {
                $this->fail('superseding query count differs');
            } else {
                $weak = WeakReference::create($this);
                $this->right->page()->findInPageAsync('no-match-fixture', static fn(
                    FindResult $r,
                ) => $weak->get()?->fail('stopped query callback ran'));
                $this->right->page()->stopFindInPage();
                $this->phase = 15;
                $this->findQuery('中文');
            }
        } elseif (!$this->failed && $this->phase === 15 && $this->findResult !== null) {
            if ($this->findResult->matches !== 2) {
                $this->fail('fresh find after stop differs');
            } else {
                $this->right->page()->stopFindInPage();
                Logger::info(
                    'CEF native find count, next/previous, case, Unicode, no-match, superseding query and stop/restart passed',
                    'chromium',
                );
                $this->phase = 16;
            }
        }
        if ($this->failed || $this->phase === 16) {
            $this->left?->destroy();
            $this->right?->destroy();
            $this->left = $this->right = null;
            if ($this->runtime->pageCount() !== 0) {
                App::after(0.01, $this->tick(...));
                return;
            }
            Logger::info('CEF shutdown requested; public preview zero page handles', 'chromium');
            $this->runtime->shutdown();
            Logger::info(
                'CEF shutdown returned; live page/runtime handler objects ' . $this->runtime->livePageHandlers() . '/'
                    . $this->runtime->liveRuntimeHandlers(),
                'chromium',
            );
            $this->finished = true;
            if (
                !$this->failed
                && $this->runtime->livePageHandlers() === 0
                && $this->runtime->liveRuntimeHandlers() === 0
            ) {
                Logger::info('CEF public WebView API smoke passed', 'chromium');
            } else {
                $this->failed = true;
            }
            App::quit();
            return;
        }
        App::after(0.01, $this->tick(...));
    }

    public function passed(): bool
    {
        return $this->finished && !$this->failed;
    }
}

// M1.7: explicit restricted HTTP(S) preview, no real account or credential input.
final class CefHttpSmoke
{
    private ?Window $window = null;
    public ?AppWebView $web = null;
    public string $title = 'Loading HTTPS…';
    private string $committed = '', $loaded = '';
    private int $phase = 0;
    private bool $failed = false, $finished = false;
    private float $started = 0;

    private const HTTPS = 'https://example.com/';
    private const LOCAL = 'data:text/html;charset=utf-8,%3Ctitle%3ELocal%20after%20HTTPS%3C%2Ftitle%3E%3Ch1%3ELocal%20after%20HTTPS%3C%2Fh1%3E';

    public function __construct(
        private readonly ChromiumRuntime $runtime,
    ) {}

    public function start(): void
    {
        $this->started = microtime(true);
        $this->window = new Window(new WindowOptions(
            title: 'MyPHP Chromium HTTP(S) preview',
            width: 900,
            height: 600,
            content: Content::view(fn() => HStack(spacing: 0)(
                VStack(alignment: HorizontalAlignment::leading)(
                    Text('MyPHP')->font(Font::title2),
                    Text(verbatim: $this->title),
                    Spacer(),
                )
                    ->padding(16)
                    ->frame(width: 220, maxHeight: INF),
                Divider(),
                $this->web === null ? Spacer() : WebView($this->web),
            )),
        ));
        $this->window->on('close', function (CloseEvent $e): void {
            if (!$this->finished) {
                $e->cancel();
                $this->fail('closed early');
            }
        });
        App::onBeforeQuit(function (QuitEvent $e): void {
            if (!$this->finished) {
                $e->cancel();
                $this->fail('quit early');
            }
        });
        $this->web = $this->window->newWebView(new WebViewOptions(
            url: self::HTTPS,
            page: new PageOptions(untrusted: true),
            engine: WebEngine::Chromium,
        ));
        $weak = WeakReference::create($this);
        $this->web->page()->on('pageTitleUpdated', static function (TitleEvent $e) use ($weak): void {
            $weak->get()?->titled($e->title);
        });
        $this->web->page()->on('didNavigate', static function (string $url) use ($weak): void {
            $weak->get()?->committed($url);
        });
        $this->web->page()->on('didFinishLoad', static function () use ($weak): void {
            $weak->get()?->loaded();
        });
        $this->web->page()->on('didFailLoad', static function (LoadError $e) use ($weak): void {
            if ($e->getCode() !== -3) {
                $weak->get()?->fail('page load failed: ' . $e->description);
            }
        });
        $this->window->invalidate();
        $this->tick();
    }

    private function titled(string $title): void
    {
        $this->title = $title;
    }

    private function committed(string $url): void
    {
        $this->committed = $url;
    }

    private function loaded(): void
    {
        if ($this->web !== null) {
            $this->loaded = $this->web->page()->url();
        }
    }

    private function ready(string $url, string $title): bool
    {
        return (
            $this->title === $title
            && rawurldecode($this->committed) === rawurldecode($url)
            && rawurldecode($this->loaded) === rawurldecode($url)
            && !$this->web->page()->isLoading()
        );
    }

    private function fail(string $reason): void
    {
        if (!$this->failed) {
            $this->failed = true;
            Logger::error('CEF HTTP preview failed: ' . $reason, 'chromium');
        }
    }

    private function tick(): void
    {
        if ((microtime(true) - $this->started) > 30) {
            $this->fail('timed out at phase ' . $this->phase);
        }
        if (!$this->failed && $this->phase === 0 && $this->ready(self::HTTPS, 'Example Domain')) {
            Logger::info('CEF public HTTPS title, commit and finish passed', 'chromium');
            $blocked = 0;
            foreach (['file:///fixture-not-allowed', 'https://user@example.invalid/'] as $url) {
                try {
                    $this->web->page()->loadURL($url);
                } catch (RuntimeException $e) {
                    if (str_contains($e->getMessage(), 'policy')) {
                        $blocked++;
                    }
                }
            }
            if ($blocked !== 2) {
                $this->fail('forbidden URL not refused');
            } else {
                Logger::info('CEF public HTTP preview refused file and credential URL', 'chromium');
                $this->phase = 1;
                $this->web->page()->loadURL(self::LOCAL);
            }
        } elseif (!$this->failed && $this->phase === 1 && $this->ready(self::LOCAL, 'Local after HTTPS')) {
            if (!$this->web->page()->canGoBack()) {
                $this->fail('HTTPS history missing');
            } else {
                $this->phase = 2;
                $this->web->page()->goBack();
            }
        } elseif (
            !$this->failed
            && $this->phase === 2
            && $this->title === 'Example Domain'
            && $this->web->page()->url() === self::HTTPS
            && !$this->web->page()->isLoading()
            && $this->web->page()->canGoForward()
        ) {
            Logger::info('CEF public HTTP preview returned to HTTPS by history', 'chromium');
            $this->phase = 3;
        }
        if ($this->failed || $this->phase === 3) {
            $this->web?->destroy();
            $this->web = null;
            if ($this->runtime->pageCount() !== 0) {
                App::after(0.01, $this->tick(...));
                return;
            }
            Logger::info('CEF shutdown requested; HTTP preview zero page handles', 'chromium');
            $this->runtime->shutdown();
            Logger::info(
                'CEF shutdown returned; live page/runtime handler objects ' . $this->runtime->livePageHandlers() . '/'
                    . $this->runtime->liveRuntimeHandlers(),
                'chromium',
            );
            $this->finished = true;
            if (
                !$this->failed
                && $this->runtime->pageCount() === 0
                && $this->runtime->livePageHandlers() === 0
                && $this->runtime->liveRuntimeHandlers() === 0
            ) {
                Logger::info('CEF public HTTP(S) preview smoke passed', 'chromium');
            } else {
                $this->failed = true;
            }
            App::quit();
            return;
        }
        App::after(0.01, $this->tick(...));
    }

    public function passed(): bool
    {
        return $this->finished && !$this->failed;
    }
}

// Verify an early rendering opportunity (not merely title/commit), then
// either complete the response or keep the partial document after Stop.
final class CefStreamingSmoke
{
    private ?Window $window = null;
    public ?AppWebView $web = null;
    private string $title = '', $commit = '';
    private bool
        $requested = false,
        $partial = false,
        $stopped = false,
        $loading = false,
        $failed = false,
        $finished = false,
        $verified = false
    ;
    private float $started = 0, $stoppedAt = 0;

    public function __construct(
        private readonly ChromiumRuntime $runtime,
        private readonly string $url,
        private readonly bool $stop,
    ) {
        if (!preg_match('~^http://127\\.0\\.0\\.1:[0-9]+/$~D', $url)) {
            throw new RuntimeException('Streaming smoke requires the local streaming fixture');
        }
    }

    public function start(): void
    {
        $this->started = microtime(true);
        $this->window = new Window(new WindowOptions(
            title: 'MyPHP Chromium streaming fixture',
            width: 900,
            height: 600,
            content: Content::view(fn() => $this->web === null ? ProgressView() : WebView($this->web)),
        ));
        $this->window->on('close', function (CloseEvent $e): void {
            if (!$this->finished) {
                $e->cancel();
                $this->fail('closed early');
            }
        });
        App::onBeforeQuit(function (QuitEvent $e): void {
            if (!$this->finished) {
                $e->cancel();
                $this->fail('quit early');
            }
        });
        $this->web = $this->window->newWebView(new WebViewOptions(
            url: 'about:blank',
            page: new PageOptions(untrusted: true),
            engine: WebEngine::Chromium,
        ));
        $weak = WeakReference::create($this);
        $this->web->page()->on('pageTitleUpdated', static function (TitleEvent $e) use ($weak): void {
            $weak->get()?->titled($e->title);
        });
        $this->web->page()->on('didNavigate', static function (string $url) use ($weak): void {
            $weak->get()?->committed($url);
        });
        $this->web->page()->on('loadingChanged', static function (bool $loading, bool $back, bool $forward) use (
            $weak,
        ): void {
            $weak->get()?->loading($loading);
        });
        $this->window->invalidate();
        $this->tick();
    }

    private function titled(string $title): void
    {
        $this->title = $title;
    }

    private function committed(string $url): void
    {
        $this->commit = $url;
    }

    private function loading(bool $loading): void
    {
        $this->loading = $loading;
    }

    private function fail(string $reason): void
    {
        if (!$this->failed) {
            $this->failed = true;
            Logger::error('CEF streaming fixture failed: ' . $reason, 'chromium');
        }
    }

    private function tick(): void
    {
        if ((microtime(true) - $this->started) > 20) {
            $this->fail('timed out');
        }
        if (!$this->failed && $this->web !== null) {
            $page = $this->web->page();
            $visible =
                $this->window->isVisible()
                && !ObjC::msg('b:', $this->web->native()->clipView(), 'isHiddenOrHasHiddenAncestor');
            if (!$this->requested && $visible && !$page->isLoading()) {
                // Start only after native placement: isolate CEF rendering from
                // application placeholder/visibility policy in this test.
                $this->requested = true;
                Logger::info('CEF streaming fixture surface shown before navigation', 'chromium');
                $page->loadURL($this->url);
            } elseif ($this->requested && !$visible) {
                $this->fail('streaming surface hidden during navigation');
            } elseif (
                !$this->partial
                && $this->title === 'Partial frame ready'
                && $this->commit === $this->url
                && $page->isLoading()
            ) {
                $this->partial = true;
                Logger::info('CEF partial document animation frames before load completion', 'chromium');
                if ($this->stop) {
                    $this->stopped = true;
                    $this->stoppedAt = microtime(true);
                    $page->stop();
                }
            } elseif ($this->title === 'Complete fixture' && (!$this->partial || $this->stop)) {
                $this->fail('final response arrived before early rendering opportunity or after Stop');
            } elseif (!$this->stop && $this->partial && $this->title === 'Complete fixture' && !$page->isLoading()) {
                $this->verified = true;
            } elseif (
                $this->stopped
                && !$this->loading
                && !$page->isLoading()
                && (microtime(true) - $this->stoppedAt) >= 6
            ) {
                // Keep the same document past the fixture's delayed final chunk.
                if ($this->title !== 'Partial frame ready' || $page->url() !== $this->url) {
                    $this->fail('committed partial document changed');
                } else {
                    $this->verified = true;
                    Logger::info('CEF public stop-load preserves partial document', 'chromium');
                }
            }
        }
        if ($this->failed || $this->verified) {
            $this->web?->destroy();
            $this->web = null;
        }
        if ($this->web === null && $this->runtime->pageCount() === 0) {
            Logger::info('CEF shutdown requested; streaming fixture zero page handles', 'chromium');
            $this->runtime->shutdown();
            Logger::info(
                'CEF shutdown returned; live page/runtime handler objects ' . $this->runtime->livePageHandlers() . '/'
                    . $this->runtime->liveRuntimeHandlers(),
                'chromium',
            );
            $this->finished = true;
            if ($this->runtime->livePageHandlers() !== 0 || $this->runtime->liveRuntimeHandlers() !== 0) {
                $this->failed = true;
            }
            if (!$this->failed && $this->verified) {
                Logger::info(
                    $this->stop ? 'CEF public stop-load smoke passed' : 'CEF public progressive-load smoke passed',
                    'chromium',
                );
            }
            App::quit();
            return;
        }
        App::after(0.01, $this->tick(...));
    }

    public function passed(): bool
    {
        return $this->finished && !$this->failed && $this->verified;
    }
}

// CEF #4372: match counts/ordinals can be correct without scrolling. The
// synthetic document itself reports scrollY through its title; no PHP bridge,
// injected script, CDP or simulated wheel event is used to make it move.
final class CefFindScrollSmoke
{
    private ?Window $window = null;
    public ?AppWebView $web = null;
    private string $title = '';
    private ?FindResult $result = null;
    private bool $loaded = false, $failed = false, $finished = false;
    private int $phase = 0;
    private float $deadline = 0;

    private const QUERY = 'scrollfixturematch';

    public function __construct(
        private readonly ChromiumRuntime $runtime,
    ) {}

    private static function url(): string
    {
        return 'data:text/html;charset=utf-8,' . rawurlencode(<<<'HTML'
        <!doctype html><meta charset="utf-8"><title>Find scroll top</title>
        <style>body{margin:24px;font:24px system-ui}section+section{margin-top:2400px}</style>
        <section><h1>First scrollfixturematch</h1></section>
        <section><h1>Second scrollfixturematch</h1><p>This match starts far below the viewport.</p></section>
        <script>addEventListener('scroll',()=>{if(scrollY>1000)document.title='Find scroll bottom';else if(scrollY<100)document.title='Find scroll top'})</script>
        HTML);
    }

    public function start(): void
    {
        $this->deadline = microtime(true) + 20;
        $this->window = new Window(new WindowOptions(
            title: 'MyPHP native Find scroll fixture',
            width: 900,
            height: 600,
            content: Content::view(fn() => $this->web === null ? ProgressView() : WebView($this->web)),
        ));
        $this->window->on('close', function (CloseEvent $e): void {
            if (!$this->finished) {
                $e->cancel();
                $this->fail('closed early');
            }
        });
        App::onBeforeQuit(function (QuitEvent $e): void {
            if (!$this->finished) {
                $e->cancel();
                $this->fail('quit early');
            }
        });
        $this->web = $this->window->newWebView(new WebViewOptions(
            url: self::url(),
            page: new PageOptions(untrusted: true),
            engine: WebEngine::Chromium,
        ));
        $weak = WeakReference::create($this);
        $this->web->page()->on('pageTitleUpdated', static function (TitleEvent $e) use ($weak): void {
            if (($s = $weak->get()) !== null) {
                $s->title = $e->title;
            }
        });
        $this->web->page()->on('didFinishLoad', static function () use ($weak): void {
            if (($s = $weak->get()) !== null) {
                $s->loaded = true;
            }
        });
        $this->window->invalidate();
        $this->tick();
    }

    private function query(bool $next = false, bool $backward = false): void
    {
        $this->result = null;
        $weak = WeakReference::create($this);
        $this->web->page()->findInPageAsync(
            self::QUERY,
            static function (FindResult $r) use ($weak): void {
                if (($s = $weak->get()) !== null) {
                    $s->result = $r;
                }
            },
            new FindOptions(backward: $backward, findNext: $next),
        );
    }

    private function fail(string $reason): void
    {
        if (!$this->failed) {
            $this->failed = true;
            Logger::error('CEF find scroll fixture failed: ' . $reason, 'chromium');
        }
    }

    private function tick(): void
    {
        if (!$this->failed && $this->phase < 4 && microtime(true) > $this->deadline) {
            $this->fail(
                $this->phase === 2 && $this->result?->active === 2
                    ? 'active match advanced to 2, but viewport did not scroll (see CEF #4372)'
                    : 'timed out at phase ' . $this->phase,
            );
        }
        if (
            !$this->failed
            && $this->phase === 0
            && $this->loaded
            && $this->title === 'Find scroll top'
            && !$this->web->page()->isLoading()
        ) {
            $this->phase = 1;
            $this->query();
        } elseif (!$this->failed && $this->phase === 1 && $this->result !== null) {
            if ($this->result->matches !== 2 || $this->result->active !== 1) {
                $this->fail('initial match count/ordinal differs');
            } else {
                $this->phase = 2;
                $this->deadline = microtime(true) + 5;
                $this->query(true);
            }
        } elseif (!$this->failed && $this->phase === 2 && $this->result !== null) {
            if ($this->result->matches !== 2 || $this->result->active !== 2) {
                $this->fail('next match count/ordinal differs');
            } elseif ($this->title === 'Find scroll bottom') {
                Logger::info('CEF next match scrolled below the fold', 'chromium');
                $this->phase = 3;
                $this->deadline = microtime(true) + 5;
                $this->query(true, true);
            }
        } elseif (!$this->failed && $this->phase === 3 && $this->result !== null) {
            if ($this->result->matches !== 2 || $this->result->active !== 1) {
                $this->fail('previous match count/ordinal differs');
            } elseif ($this->title === 'Find scroll top') {
                Logger::info('CEF previous match scrolled back to the top', 'chromium');
                $this->phase = 4;
            }
        }
        if ($this->failed || $this->phase === 4) {
            if ($this->web !== null) {
                $this->web->page()->stopFindInPage();
                $this->web->destroy();
                $this->web = null;
            }
            if ($this->runtime->pageCount() !== 0) {
                App::after(0.01, $this->tick(...));
                return;
            }
            $this->runtime->shutdown();
            Logger::info(
                'CEF find scroll shutdown returned; live page/runtime handler objects '
                    . $this->runtime->livePageHandlers()
                    . '/'
                    . $this->runtime->liveRuntimeHandlers(),
                'chromium',
            );
            $this->finished = true;
            if (
                !$this->failed
                && $this->runtime->livePageHandlers() === 0
                && $this->runtime->liveRuntimeHandlers() === 0
            ) {
                Logger::info('CEF native find scroll smoke passed', 'chromium');
            } else {
                $this->failed = true;
            }
            App::quit();
            return;
        }
        App::after(0.01, $this->tick(...));
    }

    public function passed(): bool
    {
        return $this->finished && !$this->failed && $this->phase === 4;
    }
}

// Local HTTP fixture with two distinct icon URLs; verifies real CEF-decoded
// PNG bytes and document association, not a placeholder or PHP HTTP fetch.
final class CefFaviconSmoke
{
    private ?Window $window = null;
    public ?AppWebView $web = null;
    private array $icons = [];
    private string $committed = '';
    private bool $failed = false, $finished = false;
    private int $phase = 0;
    private float $deadline = 0;

    public function __construct(
        private readonly ChromiumRuntime $runtime,
        private readonly string $url,
    ) {
        if (!preg_match('~^http://127\\.0\\.0\\.1:[0-9]+/$~D', $url)) {
            throw new RuntimeException('Favicon smoke requires loopback fixture');
        }
    }

    public function start(): void
    {
        $this->deadline = microtime(true) + 20;
        $this->window = new Window(new WindowOptions(
            title: 'MyPHP native favicon fixture',
            width: 900,
            height: 600,
            content: Content::view(fn() => $this->web === null ? ProgressView() : WebView($this->web)),
        ));
        $this->window->on('close', function (CloseEvent $e): void {
            if (!$this->finished) {
                $e->cancel();
                $this->fail('closed early');
            }
        });
        App::onBeforeQuit(function (QuitEvent $e): void {
            if (!$this->finished) {
                $e->cancel();
                $this->fail('quit early');
            }
        });
        $this->web = $this->window->newWebView(new WebViewOptions(
            page: new PageOptions(untrusted: true),
            engine: WebEngine::Chromium,
        ));
        $weak = WeakReference::create($this);
        $this->web->page()->on('didNavigate', static function (string $url) use ($weak): void {
            if (($s = $weak->get()) !== null) {
                $s->committed = $url;
            }
        });
        $this->web->page()->on('faviconChanged', static function (string $url, string $png) use ($weak): void {
            if (($s = $weak->get()) !== null) {
                $s->receive($url, $png);
            }
        });
        $this->web->page()->loadURL($this->url);
        $this->window->invalidate();
        $this->tick();
    }

    private function receive(string $url, string $png): void
    {
        if (!str_starts_with($png, "\x89PNG\r\n\x1a\n") || strlen($png) > 131072) {
            $this->fail('invalid favicon PNG');
            return;
        }
        if ($this->committed === $this->url . 'favicon-second' && $url === $this->url) {
            $this->fail('stale first-document icon after second navigation');
            return;
        }
        $this->icons[$url] = hash('sha256', $png);
    }

    private function fail(string $reason): void
    {
        if (!$this->failed) {
            $this->failed = true;
            Logger::error('CEF favicon fixture failed: ' . $reason, 'chromium');
        }
    }

    private function tick(): void
    {
        if (!$this->failed && $this->phase < 2 && microtime(true) > $this->deadline) {
            $this->fail('timed out at phase ' . $this->phase);
        }
        if (
            !$this->failed
            && $this->phase === 0
            && isset($this->icons[$this->url])
            && !$this->web->page()->isLoading()
        ) {
            Logger::info('CEF first document favicon PNG delivered', 'chromium');
            $this->phase = 1;
            $this->web->page()->loadURL($this->url . 'favicon-second');
        } elseif (!$this->failed && $this->phase === 1 && isset($this->icons[$this->url . 'favicon-second'])) {
            if ($this->icons[$this->url] === $this->icons[$this->url . 'favicon-second']) {
                $this->fail('different icon URLs yielded same image');
            } else {
                Logger::info('CEF second document distinct favicon PNG delivered', 'chromium');
                $this->phase = 2;
            }
        }
        if ($this->failed || $this->phase === 2) {
            $this->web?->destroy();
            $this->web = null;
            if ($this->runtime->pageCount() !== 0) {
                App::after(0.01, $this->tick(...));
                return;
            }
            $this->runtime->shutdown();
            Logger::info(
                'CEF favicon shutdown returned; live page/runtime handler objects '
                    . $this->runtime->livePageHandlers()
                    . '/'
                    . $this->runtime->liveRuntimeHandlers(),
                'chromium',
            );
            $this->finished = true;
            if (
                !$this->failed
                && $this->runtime->livePageHandlers() === 0
                && $this->runtime->liveRuntimeHandlers() === 0
            ) {
                Logger::info('CEF native favicon smoke passed', 'chromium');
            } else {
                $this->failed = true;
            }
            App::quit();
            return;
        }
        App::after(0.01, $this->tick(...));
    }

    public function passed(): bool
    {
        return $this->finished && !$this->failed && $this->phase === 2;
    }
}

// Two independent browser processes use the same real profile and loopback
// origin. The website itself proves HTTP-only cookie and LocalStorage state.
final class CefProfileSmoke
{
    private ?Window $window = null;
    public ?AppWebView $web = null;
    private string $title = '';
    private float $deadline = 0;
    private bool $finished = false, $ok = false, $resetResultOk = true;

    public function __construct(
        private readonly ChromiumRuntime $runtime,
        private readonly string $url,
        private readonly string $phase,
    ) {
        if (
            !preg_match('~^http://127\\.0\\.0\\.1:[0-9]+/$~D', $url)
            || !in_array($phase, ['seed', 'restore', 'empty', 'reset', 'reset-check'], true)
        ) {
            throw new RuntimeException('Profile smoke requires a loopback fixture and known phase');
        }
    }

    public function start(): void
    {
        $this->deadline = microtime(true) + 25;
        if ($this->phase === 'reset-check') {
            $this->resetResultOk = Profile::takeResetResult() === true && Profile::takeResetResult() === null;
        }
        $this->window = new Window(new WindowOptions(
            title: 'MyPHP profile fixture',
            width: 800,
            height: 500,
            content: Content::view(fn() => $this->web === null ? ProgressView() : WebView($this->web)),
        ));
        $this->web = $this->window->newWebView(new WebViewOptions(
            page: new PageOptions(untrusted: true),
            engine: WebEngine::Chromium,
        ));
        $weak = WeakReference::create($this);
        $this->web->page()->on('pageTitleUpdated', static function (TitleEvent $event) use ($weak): void {
            if (($s = $weak->get()) !== null) {
                $s->title = $event->title;
            }
        });
        $this->web
            ->page()
            ->loadURL(
                $this->url . match ($this->phase) {
                    'seed' => 'seed',
                    'reset' => 'site-seed',
                    'reset-check' => 'site-check',
                    default => 'check',
                },
            );
        $this->window->invalidate();
        $this->tick();
    }

    private function tick(): void
    {
        if ($this->web !== null) {
            $reset = $this->phase === 'reset' || $this->phase === 'reset-check';
            $expected = match ($this->phase) {
                'empty' => 'Profile 000',
                'reset' => 'Site 111111',
                'reset-check' => 'Site 000000',
                default => 'Profile 111',
            };
            if (
                $this->web->page()->url() === $this->url . ($reset ? 'site-check' : 'check')
                && !$this->web->page()->isLoading()
                && preg_match($reset ? '/^Site [01]{6}$/D' : '/^Profile [01]{3}$/D', $this->title)
            ) {
                $this->ok = $this->title === $expected && $this->resetResultOk;
                Logger::info('CEF profile ' . $this->phase . ': ' . $this->title, 'chromium');
                if ($this->ok && $this->phase === 'reset') {
                    Profile::resetOnQuit();
                    Profile::cancelResetOnQuit();
                    $this->ok = !Profile::resetPending();
                    Profile::resetOnQuit();
                    $refused = false;
                    try {
                        $this->runtime->shutdown();
                    } catch (RuntimeException) {
                        $refused = true;
                    }
                    $this->ok = $this->ok && $refused && Profile::resetPending();
                    if (!$this->ok) {
                        Profile::cancelResetOnQuit();
                    }
                }
            } elseif (microtime(true) <= $this->deadline) {
                App::after(0.05, $this->tick(...));
                return;
            } else {
                Logger::error(
                    'CEF profile ' . $this->phase . ' did not reach expected state: ' . $this->title,
                    'chromium',
                );
            }
            $this->web->destroy();
            $this->web = null;
        }
        if ($this->runtime->pageCount() !== 0) {
            App::after(0.05, $this->tick(...));
            return;
        }
        $this->runtime->shutdown();
        $this->finished = true;
        $handlers = $this->runtime->livePageHandlers() . '/' . $this->runtime->liveRuntimeHandlers();
        $this->ok = $this->ok && $handlers === '0/0';
        Logger::info(
            'CEF profile ' . $this->phase . ($this->ok ? ' passed' : ' failed') . '; handlers ' . $handlers,
            'chromium',
        );
        App::quit();
    }

    public function passed(): bool
    {
        return $this->finished && $this->ok;
    }
}

final class CefSiteDataSmoke
{
    private ?Window $window = null;
    public ?AppWebView $web = null;
    private string $title = '';
    private float $deadline = 0;
    private int $step = 0;
    private bool $finished = false, $failed = false;
    private readonly string $other;

    public function __construct(
        private readonly ChromiumRuntime $runtime,
        private readonly string $url,
    ) {
        if (!preg_match('~^http://127\\.0\\.0\\.1:[0-9]+/$~D', $url)) {
            throw new RuntimeException('Site data smoke requires loopback fixture');
        }
        $this->other = str_replace('127.0.0.1', 'localhost', $url);
    }

    public function start(): void
    {
        $this->deadline = microtime(true) + 30;
        $this->window = new Window(new WindowOptions(
            title: 'MyPHP site data fixture',
            width: 800,
            height: 500,
            content: Content::view(fn() => $this->web === null ? ProgressView() : WebView($this->web)),
        ));
        $this->web = $this->window->newWebView(new WebViewOptions(
            page: new PageOptions(untrusted: true),
            engine: WebEngine::Chromium,
        ));
        $weak = WeakReference::create($this);
        $this->web->page()->on('pageTitleUpdated', static function (TitleEvent $event) use ($weak): void {
            if (($s = $weak->get()) !== null) {
                $s->title = $event->title;
            }
        });
        $this->web->page()->loadURL($this->other . 'site-seed');
        $this->window->invalidate();
        $this->tick();
    }

    private function fail(string $reason): void
    {
        if (!$this->failed) {
            Logger::error('CEF site data fixture: ' . $reason, 'chromium');
            $this->failed = true;
        }
    }

    private function tick(): void
    {
        if (!$this->failed && $this->step < 5 && microtime(true) > $this->deadline) {
            $this->fail('timeout step ' . $this->step . ': ' . $this->title);
        }
        if (!$this->failed && $this->web !== null) {
            $p = $this->web->page();
            if (!$p->isLoading() && preg_match('/^Site [01]{6}$/D', $this->title)) {
                $location = $p->url();
                if ($this->step === 0 && $location === $this->other . 'site-check') {
                    if ($this->title !== 'Site 111111') {
                        $this->fail('other origin seed ' . $this->title);
                    } else {
                        $this->step = 1;
                        $this->title = '';
                        $p->loadURL($this->url . 'site-seed');
                    }
                } elseif ($this->step === 1 && $location === $this->url . 'site-check') {
                    if ($this->title !== 'Site 111111') {
                        $this->fail('target seed ' . $this->title);
                    } else {
                        Logger::info('CEF site data both origins seeded: 111111', 'chromium');
                        $this->step = 2;
                        try {
                            $refused = false;
                            try {
                                $p->clearSiteData($this->other, static fn(bool $ok) => null);
                            } catch (RuntimeException) {
                                $refused = true;
                            }
                            if (!$refused) {
                                $this->fail('stale origin accepted');
                            } else {
                                $p->clearSiteData($location, function (bool $ok): void {
                                    if (!$ok) {
                                        $this->fail('native clear failed');
                                        return;
                                    }
                                    $this->step = 3;
                                    $this->title = '';
                                    $this->web?->page()->reloadIgnoringCache();
                                });
                                $refused = false;
                                try {
                                    $p->clearSiteData($location, static fn(bool $ok) => null);
                                } catch (RuntimeException) {
                                    $refused = true;
                                }
                                if (!$refused) {
                                    $this->fail('duplicate pending clear accepted');
                                }
                            }
                        } catch (Throwable $e) {
                            $this->fail($e->getMessage());
                        }
                    }
                } elseif ($this->step === 3 && $location === $this->url . 'site-check') {
                    Logger::info('CEF cleared origin: ' . $this->title, 'chromium');
                    if ($this->title !== 'Site 000000') {
                        $this->fail('site data remains');
                    } else {
                        $this->step = 4;
                        $this->title = '';
                        $p->loadURL($this->other . 'site-check');
                    }
                } elseif ($this->step === 4 && $location === $this->other . 'site-check') {
                    Logger::info('CEF untouched origin: ' . $this->title, 'chromium');
                    if ($this->title !== 'Site 111111') {
                        $this->fail('other origin data changed');
                    } else {
                        $this->step = 5;
                    }
                }
            }
        }
        if ($this->failed || $this->step === 5) {
            $this->web?->destroy();
            $this->web = null;
            if ($this->runtime->pageCount() !== 0) {
                App::after(0.05, $this->tick(...));
                return;
            }
            $this->runtime->shutdown();
            $this->finished = true;
            $this->failed =
                $this->failed
                || $this->runtime->livePageHandlers() !== 0
                || $this->runtime->liveRuntimeHandlers() !== 0;
            if (!$this->failed) {
                Logger::info('CEF site data smoke passed; handlers 0/0', 'chromium');
            }
            App::quit();
            return;
        }
        App::after(0.05, $this->tick(...));
    }

    public function passed(): bool
    {
        return $this->finished && !$this->failed && $this->step === 5;
    }
}

// Same origin in three distinct native request contexts. The second view of
// A must share A, not the default or B. Restart repeats the persisted reads.
final class CefProfileIsolationSmoke
{
    private ?Window $window = null;
    private array $views = [], $titles = [], $steps;
    private ?AppWebView $active = null;
    private int $step = 0;
    private float $deadline = 0;
    private bool $failed = false, $finished = false, $preparing = false;

    public function __construct(
        private readonly ChromiumRuntime $runtime,
        private readonly string $url,
        private readonly string $phase,
    ) {
        if (
            !preg_match('~^http://127\\.0\\.0\\.1:[0-9]+/$~D', $url)
            || !in_array(
                $phase,
                ['seed', 'restore', 'reset', 'empty', 'named-reset', 'named-delete', 'named-check'],
                true,
            )
        ) {
            throw new RuntimeException('Profile isolation requires loopback fixture and known phase');
        }
        $this->steps = match ($phase) {
            'named-reset' => [
                ['default', 'storage-seed', 'site-check', 'Site 001111'],
                ['a',       'storage-seed', 'site-check', 'Site 001111'],
                ['b',       'local-seed',   'site-check', 'Site 001000'],
            ],
            'named-delete' => [
                ['default', 'site-check', 'site-check', 'Site 001111'],
                ['a',       'site-check', 'site-check', 'Site 000000'],
                ['b',       'site-check', 'site-check', 'Site 001000'],
                ['a',       'local-seed', 'site-check', 'Site 001000'],
            ],
            'named-check' => [
                ['default', 'site-check', 'site-check', 'Site 001111'],
                ['b',       'site-check', 'site-check', 'Site 001000'],
            ],
            'restore', 'empty' => [
                ['default', 'site-check', 'site-check', $phase === 'empty' ? 'Site 000000' : 'Site 111111'],
                ['a', 'site-check', 'site-check', $phase === 'empty' ? 'Site 000000' : 'Site 111000'],
                ['b', 'site-check', 'site-check', $phase === 'empty' ? 'Site 000000' : 'Site 001000'],
            ],
            default => [
                ['default', 'site-seed',  'site-check', 'Site 111111'],
                ['a',       'site-check', 'site-check', 'Site 000000'],
                ['a',       'seed',       'check',      'Profile 111'],
                ['a',       'site-check', 'site-check', 'Site 111000'],
                ['b',       'site-check', 'site-check', 'Site 000000'],
                ['b',       'local-seed', 'site-check', 'Site 001000'],
                ['a2',      'site-check', 'site-check', 'Site 111000'],
                ['a2',      'clear',      'site-check', 'Site 000000'],
                ['a',       'site-check', 'site-check', 'Site 000000'],
                ['default', 'site-check', 'site-check', 'Site 111111'],
                ['b',       'site-check', 'site-check', 'Site 001000'],
                ['a',       'seed',       'check',      'Profile 111'],
                ['a',       'site-check', 'site-check', 'Site 111000'],
            ],
        };
    }

    public function start(): void
    {
        $this->deadline = microtime(true) + 40;
        if (in_array($this->phase, ['named-delete', 'named-check'], true)) {
            $result = Profile::namedResetResult();
            if (
                $result === null
                || !$result->completed
                || $result->id !== str_repeat('a', 32)
                || $result->deleteIdentity !== ($this->phase === 'named-check')
            ) {
                $this->failed = true;
            } else {
                Profile::ackNamedResetResult($result->token);
                if (Profile::namedResetResult() !== null) {
                    $this->failed = true;
                }
            }
        }
        if ($this->phase === 'empty' && (Profile::takeResetResult() !== true || Profile::takeResetResult() !== null)) {
            $this->failed = true;
        }
        $this->window = new Window(new WindowOptions(
            title: 'MyPHP profile isolation fixture',
            width: 800,
            height: 500,
            content: Content::view(fn() => $this->active === null ? ProgressView() : WebView($this->active)),
        ));
        $this->loadStep();
        $this->tick();
    }

    private function loadStep(): void
    {
        $step = $this->step;
        [$key, $path] = $this->steps[$step];
        $this->preparing = true;
        App::go(function () use ($step, $key, $path): void {
            try {
                if (!isset($this->views[$key])) {
                    $id = match ($key) {
                        'default' => null,
                        'a', 'a2' => str_repeat('a', 32),
                        'b' => str_repeat('b', 32),
                    };
                    if ($id !== null) {
                        Profile::prepare($id);
                    }
                    if ($step !== $this->step) {
                        return;
                    }
                    $view = $this->window->newWebView(new WebViewOptions(
                        page: new PageOptions(untrusted: true),
                        engine: WebEngine::Chromium,
                        chromiumProfile: $id,
                    ));
                    $this->views[$key] = $view;
                    $weak = WeakReference::create($this);
                    $view->page()->on('pageTitleUpdated', static function (TitleEvent $event) use ($weak, $key): void {
                        if (($s = $weak->get()) !== null) {
                            $s->titles[$key] = $event->title;
                        }
                    });
                }
                $this->active = $this->views[$key];
                $this->titles[$key] = '';
                if ($path === 'clear') {
                    $this->active->page()->clearSiteData($this->url . 'site-check', function (bool $ok) use (
                        $step,
                        $key,
                    ): void {
                        if ($step !== $this->step) {
                            return;
                        }
                        if (!$ok) {
                            $this->failed = true;
                            $this->step = count($this->steps);
                            return;
                        }
                        $this->views[$key]->page()->reloadIgnoringCache();
                    });
                } else {
                    $this->active->page()->loadURL($this->url . $path);
                }
                $this->window->invalidate();
            } catch (Throwable $e) {
                Logger::error('CEF profile isolation load failed: ' . $e->getMessage(), 'chromium');
                $this->failed = true;
                $this->step = count($this->steps);
            } finally {
                $this->preparing = false;
            }
        });
    }

    private function tick(): void
    {
        if ($this->step < count($this->steps)) {
            [$key, , $path, $expected] = $this->steps[$this->step];
            $title = $this->titles[$key] ?? '';
            $page = $this->active?->page();
            if (
                !$this->preparing
                && $page !== null
                && $page->url() === $this->url . $path
                && !$page->isLoading()
                && preg_match('/^(Site [01]{6}|Profile [01]{3})$/D', $title)
            ) {
                Logger::info("CEF context $key: $title (expected $expected)", 'chromium');
                $this->failed = $this->failed || $title !== $expected;
                if (++$this->step < count($this->steps)) {
                    $this->loadStep();
                }
            } elseif (microtime(true) > $this->deadline) {
                Logger::error('CEF profile isolation timed out at step ' . $this->step . ': ' . $title, 'chromium');
                $this->failed = true;
                $this->step = count($this->steps);
            }
        }
        if ($this->step === count($this->steps)) {
            if (!$this->failed && $this->views !== []) {
                if ($this->phase === 'reset') {
                    Profile::resetOnQuit();
                } elseif ($this->phase === 'named-reset' || $this->phase === 'named-delete') {
                    $id = str_repeat('a', 32);
                    Profile::resetNamedOnQuit($id);
                    Profile::cancelResetOnQuit();
                    if (Profile::resetPending()) {
                        $this->failed = true;
                    } else {
                        if ($this->phase === 'named-delete') {
                            Profile::deleteNamedOnQuit($id);
                        } else {
                            Profile::resetNamedOnQuit($id);
                        }
                        $refused = false;
                        try {
                            $this->runtime->shutdown();
                        } catch (RuntimeException) {
                            $refused = true;
                        }
                        if (!$refused) {
                            $this->failed = true;
                        }
                    }
                }
            }
            foreach ($this->views as $view) {
                $view->destroy();
            }
            $this->views = [];
            $this->active = null;
            if ($this->runtime->pageCount() !== 0) {
                App::after(0.05, $this->tick(...));
                return;
            }
            $this->runtime->shutdown();
            $this->finished = true;
            $handlers = $this->runtime->livePageHandlers() . '/' . $this->runtime->liveRuntimeHandlers();
            $this->failed = $this->failed || $handlers !== '0/0';
            Logger::info(
                'CEF profile isolation ' . ($this->failed ? 'failed' : 'passed') . '; handlers ' . $handlers,
                'chromium',
            );
            App::quit();
            return;
        }
        App::after(0.05, $this->tick(...));
    }

    public function passed(): bool
    {
        return $this->finished && !$this->failed;
    }
}

final class CefPrivateSmoke
{
    private ?Window $window = null;
    private ?AppWebView $active = null;
    private array $views = [], $titles = [], $contexts = [];
    private bool $ok = false;

    public function __construct(
        private readonly ChromiumRuntime $runtime,
        private readonly string $url,
    ) {
        if (!preg_match('~^http://127\\.0\\.0\\.1:[0-9]+/$~D', $url)) {
            throw new RuntimeException('Private smoke requires loopback fixture');
        }
    }

    private function waitFor(Closure $done, string $failure): void
    {
        $deadline = microtime(true) + 15;
        while (!$done()) {
            if (microtime(true) >= $deadline) {
                throw new RuntimeException($failure);
            }
            App::sleep(0.025);
        }
    }

    private function open(string $key, ?PrivateProfile $context = null): void
    {
        $view = $this->window->newWebView(new WebViewOptions(
            page: new PageOptions(untrusted: true),
            engine: WebEngine::Chromium,
            chromiumPrivate: $context,
        ));
        $this->views[$key] = $view;
        $weak = WeakReference::create($this);
        $view->page()->on('pageTitleUpdated', static function (TitleEvent $event) use ($weak, $key): void {
            if (($s = $weak->get()) !== null) {
                $s->titles[$key] = $event->title;
            }
        });
    }

    private function visit(string $key, string $path, string $title): void
    {
        $this->active = $this->views[$key];
        $this->titles[$key] = '';
        $page = $this->active->page();
        $page->loadURL($this->url . $path);
        $this->window->invalidate();
        $this->waitFor(
            fn() => (
                $page->url() === $this->url . 'site-check'
                && !$page->isLoading()
                && ($this->titles[$key] ?? '') === $title
            ),
            'Unexpected private fixture state ' . $key,
        );
        Logger::info("CEF $key: $title", 'chromium');
    }

    private function drop(string ...$keys): void
    {
        foreach ($keys as $key) {
            $this->views[$key]->destroy();
            unset($this->views[$key]);
        }
        $this->active = $this->views['default'] ?? null;
        $this->window->invalidate();
    }

    public function start(): void
    {
        try {
            $this->window = new Window(new WindowOptions(
                title: 'MyPHP private fixture',
                width: 800,
                height: 500,
                content: Content::view(fn() => $this->active === null ? ProgressView() : WebView($this->active)),
            ));
            $this->open('default');
            $this->visit('default', 'site-seed', 'Site 111111');
            $baseline = $this->runtime->liveRuntimeHandlers();
            $a = $this->contexts[] = PrivateProfile::create();
            $this->open('private A', $a);
            $this->visit('private A', 'site-check', 'Site 000000');
            $this->visit('private A', 'site-seed', 'Site 111111');
            $this->open('private A2', $a);
            $this->visit('private A2', 'site-check', 'Site 111111');
            $b = $this->contexts[] = PrivateProfile::create();
            $this->open('private B', $b);
            $this->visit('private B', 'site-check', 'Site 000000');
            $this->visit('private B', 'local-seed', 'Site 001000');
            $a->close();
            if ($this->runtime->privateProfileCount() !== 2) {
                throw new RuntimeException('Private owner released before live pages closed');
            }
            $refused = false;
            try {
                $this->open('invalid', $a);
            } catch (\MyPHP\Platform\Unsupported) {
                $refused = true;
            }
            if (!$refused) {
                throw new RuntimeException('Closed private context accepted a new page');
            }
            $this->drop('private A', 'private A2');
            $this->waitFor(fn() => $this->runtime->privateProfileCount() === 1, 'Private A owner not released');
            $this->visit('private B', 'site-check', 'Site 001000');
            $this->visit('default', 'site-check', 'Site 111111');
            $c = $this->contexts[] = PrivateProfile::create();
            $this->open('private C', $c);
            $this->visit('private C', 'site-check', 'Site 000000');
            $b->close();
            $c->close();
            $this->drop('private B', 'private C');
            $this->waitFor(
                fn() => $this->runtime->privateProfileCount() === 0,
                'Private contexts retained after last pages',
            );
            $this->waitFor(
                fn() => $this->runtime->liveRuntimeHandlers() === $baseline,
                'CEF private context handlers remained after close',
            );
            Logger::info('CEF private contexts and handlers released while regular page remains open', 'chromium');
            $this->ok = true;
        } catch (Throwable $e) {
            Logger::error('CEF private smoke failed: ' . $e->getMessage(), 'chromium');
        }
        foreach ($this->contexts as $context) {
            $context->close();
        }
        foreach ($this->views as $view) {
            $view->destroy();
        }
        $this->views = [];
        $this->active = null;
        $this->waitFor(fn() => $this->runtime->pageCount() === 0, 'Private fixture page close timed out');
        $this->runtime->shutdown();
        $this->ok =
            $this->ok && $this->runtime->livePageHandlers() === 0 && $this->runtime->liveRuntimeHandlers() === 0;
        if ($this->ok) {
            Logger::info('CEF private browsing smoke passed; handlers 0/0', 'chromium');
        }
        App::quit();
    }

    public function passed(): bool
    {
        return $this->ok;
    }
}

final class CefPermissionSmoke
{
    private ?Window $window = null;
    private ?AppWebView $active = null;
    private array $views = [], $titles = [], $requests = [];
    private ?PrivateProfile $private = null;
    private bool $ok = false, $unexpectedRequest = false;

    public function __construct(
        private readonly ChromiumRuntime $runtime,
        private readonly string $url,
        private readonly string $phase,
    ) {
        if (!preg_match('~^http://127\\.0\\.0\\.1:[0-9]+/$~D', $url) || !in_array($phase, ['seed', 'restore'], true)) {
            throw new RuntimeException('Permission smoke requires loopback fixture and known phase');
        }
    }

    private function waitFor(Closure $condition, string $failure): void
    {
        $deadline = microtime(true) + 15;
        while (!$condition()) {
            if (microtime(true) >= $deadline) {
                throw new RuntimeException($failure);
            }
            App::sleep(0.025);
        }
    }

    private function open(string $key, ?string $profile = null, ?PrivateProfile $private = null): AppWebView
    {
        $view = $this->window->newWebView(new WebViewOptions(
            page: new PageOptions(untrusted: true),
            engine: WebEngine::Chromium,
            chromiumProfile: $profile,
            chromiumPrivate: $private,
        ));
        $this->views[$key] = $view;
        $weak = WeakReference::create($this);
        $view->page()->on('pageTitleUpdated', static function (TitleEvent $event) use ($weak, $key): void {
            if (($s = $weak->get()) !== null) {
                $s->titles[$key] = $event->title;
            }
        });
        return $view;
    }

    private function visit(string $key, string $path, string $expected): void
    {
        $this->active = $this->views[$key];
        $this->titles[$key] = '';
        $page = $this->active->page();
        $page->loadURL($this->url . $path);
        $this->window->invalidate();
        $deadline = microtime(true) + 15;
        do {
            App::sleep(0.025);
            if (
                $page->url() === $this->url . $path
                && !$page->isLoading()
                && ($this->titles[$key] ?? '') === $expected
            ) {
                Logger::info("CEF permission $key: $expected", 'chromium');
                return;
            }
        } while (microtime(true) < $deadline);
        throw new RuntimeException('Unexpected permission fixture ' . $key . ': ' . ($this->titles[$key] ?? ''));
    }

    private function state(string $key, string $kind, SitePermissionState $expected): void
    {
        $page = $this->views[$key]->page();
        $actual = $page->sitePermissions($page->url())[$kind];
        if ($actual !== $expected) {
            throw new RuntimeException("Unexpected $key $kind site policy: " . $actual->value);
        }
    }

    private function answer(string $key, PermissionDecision $answer): void
    {
        $this->views[$key]
            ->page()
            ->setPermissionHandler(function (PermissionRequest $r) use ($key, $answer): PermissionDecision {
                if (
                    rtrim($r->origin, '/') !== rtrim($this->url, '/')
                    || count($r->permissions) !== 1
                    || $answer === PermissionDecision::Allow && $r->permissions !== [PermissionRequest::NOTIFICATIONS]
                ) {
                    $this->unexpectedRequest = true;
                    throw new RuntimeException('Wrong permission origin or kind');
                }
                $this->requests[] = [$key, $r->permissions[0], $answer];
                return $answer;
            });
    }

    public function start(): void
    {
        try {
            $this->window = new Window(new WindowOptions(
                title: 'MyPHP permission fixture',
                width: 800,
                height: 500,
                content: Content::view(fn() => $this->active === null ? ProgressView() : WebView($this->active)),
            ));
            $d = $this->open('default');
            if ($this->phase === 'restore') {
                $this->verifyRestored();
            } else {
                $this->verifyDecisions($d);
            }
            $this->ok = true;
        } catch (Throwable $e) {
            Logger::error('CEF permission smoke failed: ' . $e->getMessage(), 'chromium');
        }
        $this->private?->close();
        foreach ($this->views as $view) {
            $view->destroy();
        }
        $this->views = [];
        $this->active = null;
        $this->waitFor(fn() => $this->runtime->pageCount() === 0, 'Permission fixture page close timed out');
        $this->runtime->shutdown();
        $this->ok =
            $this->ok && $this->runtime->livePageHandlers() === 0 && $this->runtime->liveRuntimeHandlers() === 0;
        if ($this->ok) {
            Logger::info('CEF permission smoke passed; handlers 0/0', 'chromium');
        }
        App::quit();
    }

    private function verifyRestored(): void
    {
        $this->visit('default', 'check', 'Permissions denied/granted');
        $this->state('default', PermissionRequest::NOTIFICATIONS, SitePermissionState::Allow);
        $this->state('default', PermissionRequest::GEOLOCATION, SitePermissionState::Block);
        Profile::prepare(str_repeat('a', 32));
        $this->open('named', str_repeat('a', 32));
        $this->visit('named', 'check', 'Permissions prompt/denied');
        $this->state('named', PermissionRequest::NOTIFICATIONS, SitePermissionState::Block);
        $this->private = PrivateProfile::create();
        $this->open('private', private: $this->private);
        $this->visit('private', 'blank', 'Permission fixture blank');
        $this->state('private', PermissionRequest::NOTIFICATIONS, SitePermissionState::Ask);
        $d = $this->views['default']->page();
        $d->resetSitePermissions($d->url());
        $this->visit('default', 'check', 'Permissions prompt/prompt');
        $this->state('named', PermissionRequest::NOTIFICATIONS, SitePermissionState::Block);
        Logger::info('CEF independent persisted site permission settings restored and reset', 'chromium');
    }

    private function verifyDecisions(AppWebView $d): void
    {
        $this->visit('default', 'notify', 'Notification denied');
        $d->page()->resetSitePermissions($d->page()->url());
        $this->state('default', PermissionRequest::NOTIFICATIONS, SitePermissionState::Ask);
        $this->answer('default', PermissionDecision::Allow);
        $this->visit('default', 'notify', 'Notification granted');
        $this->state('default', PermissionRequest::NOTIFICATIONS, SitePermissionState::Allow);
        $refused = false;
        try {
            $d->page()->resetSitePermissions(str_replace('127.0.0.1', 'localhost', $this->url));
        } catch (RuntimeException) {
            $refused = true;
        }
        if (!$refused) {
            throw new RuntimeException('Stale origin permission reset accepted');
        }
        $this->answer('default', PermissionDecision::Deny);
        $this->visit('default', 'geo', 'Location error 1');
        $this->state('default', PermissionRequest::GEOLOCATION, SitePermissionState::Block);
        Profile::prepare(str_repeat('a', 32));
        $this->open('named', str_repeat('a', 32));
        $this->visit('named', 'check', 'Permissions prompt/prompt');
        $this->answer('named', PermissionDecision::Dismiss);
        $this->visit('named', 'notify', 'Notification default');
        $this->state('named', PermissionRequest::NOTIFICATIONS, SitePermissionState::Ask);
        $this->answer('named', PermissionDecision::Deny);
        $this->visit('named', 'notify', 'Notification denied');
        $this->state('named', PermissionRequest::NOTIFICATIONS, SitePermissionState::Block);
        $this->state('default', PermissionRequest::NOTIFICATIONS, SitePermissionState::Allow);
        $this->private = PrivateProfile::create();
        $this->open('private', private: $this->private);
        $this->visit('private', 'blank', 'Permission fixture blank');
        $this->state('private', PermissionRequest::NOTIFICATIONS, SitePermissionState::Ask);
        $d->page()->resetSitePermissions($d->page()->url());
        $this->state('default', PermissionRequest::NOTIFICATIONS, SitePermissionState::Ask);
        $this->state('default', PermissionRequest::GEOLOCATION, SitePermissionState::Ask);
        $this->state('named', PermissionRequest::NOTIFICATIONS, SitePermissionState::Block);
        // A frame of another origin the page handed the permission to (allow="geolocation") asks in the page's name, as in Chromium: the app is asked.
        $this->answer('default', PermissionDecision::Dismiss);
        $this->visit('default', 'cross', 'Child location error 1');
        // Leave independent real native choices for the restart check. Run
        // repeated dismissal tests in another store: Chromium may embargo
        // repeated prompts, and the smoke must not override that policy.
        $this->answer('default', PermissionDecision::Allow);
        $this->visit('default', 'notify', 'Notification granted');
        $this->answer('default', PermissionDecision::Deny);
        $this->visit('default', 'geo', 'Location error 1');
        $this->verifyCancellation();
        $this->state('default', PermissionRequest::NOTIFICATIONS, SitePermissionState::Allow);
        $this->state('named', PermissionRequest::NOTIFICATIONS, SitePermissionState::Block);
        if (
            $this->unexpectedRequest
            || $this->requests !== [
                ['default',       PermissionRequest::NOTIFICATIONS, PermissionDecision::Allow],
                ['default',       PermissionRequest::GEOLOCATION,   PermissionDecision::Deny],
                ['named',         PermissionRequest::NOTIFICATIONS, PermissionDecision::Dismiss],
                ['named',         PermissionRequest::NOTIFICATIONS, PermissionDecision::Deny],
                ['default',       PermissionRequest::GEOLOCATION,   PermissionDecision::Dismiss],
                ['default',       PermissionRequest::NOTIFICATIONS, PermissionDecision::Allow],
                ['default',       PermissionRequest::GEOLOCATION,   PermissionDecision::Deny],
                ['stale',         PermissionRequest::NOTIFICATIONS, PermissionDecision::Allow],
                ['close',         PermissionRequest::NOTIFICATIONS, PermissionDecision::Allow],
                ['sibling-reset', PermissionRequest::NOTIFICATIONS, PermissionDecision::Allow],
            ]
        ) {
            throw new RuntimeException(
                'Unexpected permission requests: '
                . json_encode(array_map(static fn($r) => [$r[0], $r[1], $r[2]->name], $this->requests))
                . '; invalid='
                . (int) $this->unexpectedRequest,
            );
        }
        Logger::info(
            'CEF permission decisions, a delegated frame asking in the page\'s name, isolation, reset and stale/close cancellation verified',
            'chromium',
        );
    }

    private function verifyCancellation(): void
    {
        $id = str_repeat('b', 32);
        Profile::prepare($id);
        $d = $this->open('cancel', $id);
        $this->visit('cancel', 'blank', 'Permission fixture blank');
        $d->page()->setPermissionHandler(function (PermissionRequest $r) use ($d): PermissionDecision {
            if ($r->permissions !== [PermissionRequest::NOTIFICATIONS]) {
                return PermissionDecision::Deny;
            }
            $this->requests[] = ['stale', $r->permissions[0], PermissionDecision::Allow];
            App::later(fn() => $d->page()->loadURL($this->url . 'blank'));
            App::sleep(0.2);
            return PermissionDecision::Allow;
        });
        $this->active = $d;
        $this->titles['cancel'] = '';
        $d->page()->loadURL($this->url . 'notify');
        $this->window->invalidate();
        $this->waitFor(
            fn() => ($this->titles['cancel'] ?? '') === 'Permission fixture blank',
            'Stale permission navigation did not finish',
        );
        App::sleep(0.3);
        $this->state('cancel', PermissionRequest::NOTIFICATIONS, SitePermissionState::Ask);
        $count = $this->runtime->pageCount();
        $d->page()->setPermissionHandler(function (PermissionRequest $r) use ($d): PermissionDecision {
            if ($r->permissions !== [PermissionRequest::NOTIFICATIONS]) {
                return PermissionDecision::Deny;
            }
            $this->requests[] = ['close', $r->permissions[0], PermissionDecision::Allow];
            App::later($d->destroy(...));
            App::sleep(0.2);
            return PermissionDecision::Allow;
        });
        $d->page()->loadURL($this->url . 'notify');
        $this->waitFor(fn() => $this->runtime->pageCount() === ($count - 1), 'Pending permission page did not close');
        App::sleep(0.3);
        $second = $this->open('cancel2', $id);
        $this->visit('cancel2', 'blank', 'Permission fixture blank');
        $this->state('cancel2', PermissionRequest::NOTIFICATIONS, SitePermissionState::Ask);
        $sibling = $this->open('sibling', $id);
        $this->visit('sibling', 'blank', 'Permission fixture blank');
        $second
            ->page()
            ->setPermissionHandler(function (PermissionRequest $r) use ($sibling): PermissionDecision {
                if ($r->permissions !== [PermissionRequest::NOTIFICATIONS]) {
                    return PermissionDecision::Deny;
                }
                $this->requests[] = ['sibling-reset', $r->permissions[0], PermissionDecision::Allow];
                App::later(fn() => $sibling->page()->resetSitePermissions($sibling->page()->url()));
                App::sleep(0.2);
                return PermissionDecision::Allow;
            });
        $this->visit('cancel2', 'notify', 'Notification default');
        App::sleep(0.25);
        $this->state('cancel2', PermissionRequest::NOTIFICATIONS, SitePermissionState::Ask);
    }

    public function passed(): bool
    {
        return $this->ok;
    }
}

final class CefAuthSmoke
{
    private ?Window $window = null;
    private ?AppWebView $active = null;
    private array $views = [], $titles = [], $calls = [], $privateContexts = [];
    private bool $ok = false, $unexpected = false;

    public function __construct(
        private readonly ChromiumRuntime $runtime,
        private readonly string $url,
    ) {
        if (!preg_match('~^http://127\\.0\\.0\\.1:[0-9]+/$~D', $url)) {
            throw new RuntimeException('Authentication smoke requires loopback fixture');
        }
    }

    private function waitFor(Closure $condition, string $failure): void
    {
        $deadline = microtime(true) + 15;
        while (!$condition()) {
            if (microtime(true) >= $deadline) {
                throw new RuntimeException($failure);
            }
            App::sleep(0.025);
        }
    }

    private function open(string $key, ?string $profile = null, ?PrivateProfile $private = null): AppWebView
    {
        $view = $this->window->newWebView(new WebViewOptions(
            page: new PageOptions(untrusted: true),
            engine: WebEngine::Chromium,
            chromiumProfile: $profile,
            chromiumPrivate: $private,
        ));
        $this->views[$key] = $view;
        $weak = WeakReference::create($this);
        $view->page()->on('pageTitleUpdated', static function (TitleEvent $event) use ($weak, $key): void {
            if (($s = $weak->get()) !== null) {
                $s->titles[$key] = $event->title;
            }
        });
        return $view;
    }

    private function visit(string $key, string $path, string $expected): void
    {
        $this->active = $this->views[$key];
        $this->titles[$key] = '';
        $page = $this->active->page();
        $page->loadURL($this->url . $path);
        $this->window->invalidate();
        $deadline = microtime(true) + 15;
        do {
            App::sleep(0.025);
            if (
                $page->url() === $this->url . $path
                && !$page->isLoading()
                && ($this->titles[$key] ?? '') === $expected
            ) {
                Logger::info("CEF auth $key: $expected", 'chromium');
                return;
            }
        } while (microtime(true) < $deadline);
        throw new RuntimeException('Unexpected auth fixture ' . $key . ': ' . ($this->titles[$key] ?? ''));
    }

    private function answer(string $key, string $scheme, string $realm, Closure $answer): void
    {
        $this->views[$key]
            ->page()
            ->setAuthHandler(function (AuthRequest $r) use ($key, $scheme, $realm, $answer): AuthResponse {
                if (
                    $r->host !== '127.0.0.1'
                    || $r->port !== parse_url($this->url, PHP_URL_PORT)
                    || $r->isProxy
                    || $r->scheme !== $scheme
                    || $r->realm !== 'MyPHP fixture ' . $realm
                    || rtrim($r->origin, '/') !== rtrim($this->url, '/')
                ) {
                    $this->unexpected = true;
                    return new AuthResponse();
                }
                $this->calls[] = [$key, $r->scheme, $realm];
                return $answer();
            });
    }

    public function start(): void
    {
        $valid = static fn() => new AuthResponse('fixture-user', 'fixture-password');
        try {
            $this->window = new Window(new WindowOptions(
                title: 'MyPHP auth fixture',
                width: 800,
                height: 500,
                content: Content::view(fn() => $this->active === null ? ProgressView() : WebView($this->active)),
            ));
            $d = $this->open('default');
            $this->visit('default', 'basic', 'Auth required');
            $this->answer('default', 'basic', 'basic', $valid);
            $this->visit('default', 'basic', 'Auth granted');
            $this->open('same');
            $this->visit('same', 'basic', 'Auth granted');
            Profile::prepare(str_repeat('a', 32));
            $this->open('named', str_repeat('a', 32));
            $this->visit('named', 'basic', 'Auth required');
            $attempt = 0;
            $this->answer('named', 'basic', 'basic', function () use (&$attempt, $valid): AuthResponse {
                return ++$attempt === 1 ? new AuthResponse('fixture-user', 'incorrect-fixture') : $valid();
            });
            $this->visit('named', 'basic', 'Auth granted');
            if ($attempt !== 2) {
                throw new RuntimeException('Rejected credentials did not request a retry');
            }
            $private = $this->privateContexts[] = PrivateProfile::create();
            $p = $this->open('private', private: $private);
            $this->visit('private', 'basic', 'Auth required');
            $this->answer('private', 'basic', 'basic', $valid);
            $this->visit('private', 'basic', 'Auth granted');
            $private->close();
            $p->destroy();
            $this->active = $d;
            $this->window->invalidate();
            $this->waitFor(fn() => $this->runtime->privateProfileCount() === 0, 'Private auth context close timed out');
            $fresh = $this->privateContexts[] = PrivateProfile::create();
            $this->open('fresh', private: $fresh);
            $this->visit('fresh', 'basic', 'Auth required');
            $this->answer('default', 'digest', 'digest', $valid);
            $this->visit('default', 'digest', 'Digest granted');
            $this->answer('default', 'basic', 'cancel', static fn() => new AuthResponse());
            $this->visit('default', 'cancel', 'Auth required');
            $d->page()->setAuthHandler(function (AuthRequest $r): AuthResponse {
                $this->unexpected = true;
                return new AuthResponse();
            });
            $this->visit('default', 'cross', 'Cross frame loaded');
            $this->answer('default', 'basic', 'stale', function () use ($d): AuthResponse {
                App::later(fn() => $d->page()->loadURL($this->url . 'blank'));
                App::sleep(0.2);
                return new AuthResponse('fixture-user', 'fixture-password-stale');
            });
            $this->active = $d;
            $this->titles['default'] = '';
            $d->page()->loadURL($this->url . 'stale');
            $this->waitFor(
                fn() => ($this->titles['default'] ?? '') === 'Auth fixture blank',
                'Stale auth navigation did not complete',
            );
            App::sleep(0.3);
            $this->open('stale-check');
            $this->visit('stale-check', 'stale', 'Auth required');
            $count = $this->runtime->pageCount();
            $this->answer('default', 'basic', 'close', function () use ($d): AuthResponse {
                App::later($d->destroy(...));
                App::sleep(0.2);
                return new AuthResponse('fixture-user', 'fixture-password-close');
            });
            $this->active = $d;
            $d->page()->loadURL($this->url . 'close');
            $this->window->invalidate();
            $this->waitFor(
                fn() => $this->runtime->pageCount() === ($count - 1),
                'Pending authentication page did not close',
            );
            App::sleep(0.3);
            $this->open('close-check');
            $this->visit('close-check', 'close', 'Auth required');
            if (
                $this->unexpected
                || $this->calls !== [
                    ['default', 'basic',  'basic'],
                    ['named',   'basic',  'basic'],
                    ['named',   'basic',  'basic'],
                    ['private', 'basic',  'basic'],
                    ['default', 'digest', 'digest'],
                    ['default', 'basic',  'cancel'],
                    ['default', 'basic',  'stale'],
                    ['default', 'basic',  'close'],
                ]
            ) {
                throw new RuntimeException('Unexpected authentication callbacks: ' . json_encode($this->calls));
            }
            Logger::info(
                'CEF basic/digest, retry/cancel, same-context cache, private isolation, cross-origin and stale/close auth verified',
                'chromium',
            );
            $this->ok = true;
        } catch (Throwable $e) {
            Logger::error('CEF auth smoke failed: ' . $e->getMessage(), 'chromium');
        }
        foreach ($this->privateContexts as $context) {
            $context->close();
        }
        foreach ($this->views as $view) {
            $view->destroy();
        }
        $this->views = [];
        $this->active = null;
        $this->waitFor(fn() => $this->runtime->pageCount() === 0, 'Auth fixture page close timed out');
        $this->runtime->shutdown();
        $this->ok =
            $this->ok && $this->runtime->livePageHandlers() === 0 && $this->runtime->liveRuntimeHandlers() === 0;
        if ($this->ok) {
            Logger::info('CEF authentication smoke passed; handlers 0/0', 'chromium');
        }
        App::quit();
    }

    public function passed(): bool
    {
        return $this->ok;
    }
}

final class CefCertificateSmoke
{
    private ?Window $window = null;
    private ?AppWebView $web = null;
    private ?int $error = null;
    private bool $ok = false, $authCalled = false;

    public function __construct(
        private readonly ChromiumRuntime $runtime,
        private readonly string $url,
    ) {
        if (!preg_match('~^https://127\\.0\\.0\\.1:[0-9]+/$~D', $url)) {
            throw new RuntimeException('Certificate smoke requires isolated loopback TLS fixture');
        }
    }

    public function start(): void
    {
        try {
            $this->window = new Window(new WindowOptions(
                title: 'MyPHP certificate fixture',
                width: 800,
                height: 500,
                content: Content::view(fn() => $this->web === null ? ProgressView() : WebView($this->web)),
            ));
            $this->web = $this->window->newWebView(new WebViewOptions(
                page: new PageOptions(untrusted: true),
                engine: WebEngine::Chromium,
            ));
            $page = $this->web->page();
            $refused = false;
            try {
                $page->setCertificateErrorHandler(static fn() => true);
            } catch (\MyPHP\Platform\Unsupported) {
                $refused = true;
            }
            if (!$refused) {
                throw new RuntimeException('Chromium accepted a certificate exception callback');
            }
            $page->setCertificateErrorHandler(null);
            $page->setAuthHandler(function (): AuthResponse {
                $this->authCalled = true;
                return new AuthResponse();
            });
            $page->on('didFailLoad', function (LoadError $error): void {
                if ($error->url === $this->url && $error->getCode() <= -200 && $error->getCode() > -220) {
                    $this->error = $error->getCode();
                }
            });
            $page->loadURL($this->url);
            $this->window->invalidate();
            $deadline = microtime(true) + 15;
            while ($this->error === null && microtime(true) < $deadline) {
                App::sleep(0.025);
            }
            if ($this->error === null || $this->authCalled) {
                throw new RuntimeException('Invalid TLS certificate was not rejected before authentication');
            }
            Logger::info(
                'CEF invalid self-signed TLS certificate refused (' . $this->error . '); no exception or auth request',
                'chromium',
            );
            $this->ok = true;
        } catch (Throwable $e) {
            Logger::error('CEF certificate smoke failed: ' . $e->getMessage(), 'chromium');
        }
        $this->web?->destroy();
        $this->web = null;
        $deadline = microtime(true) + 15;
        while ($this->runtime->pageCount() !== 0 && microtime(true) < $deadline) {
            App::sleep(0.025);
        }
        $this->runtime->shutdown();
        $this->ok =
            $this->ok && $this->runtime->livePageHandlers() === 0 && $this->runtime->liveRuntimeHandlers() === 0;
        if ($this->ok) {
            Logger::info('CEF strict certificate smoke passed; handlers 0/0', 'chromium');
        }
        App::quit();
    }

    public function passed(): bool
    {
        return $this->ok;
    }
}

final class CefUploadSmoke
{
    private ?Window $window = null;
    private ?AppWebView $web = null;
    private string $title = '';
    private array $requests = [];
    private bool $ok = false;
    private readonly string $fixture;

    public function __construct(
        private readonly ChromiumRuntime $runtime,
        private readonly string $url,
        string $fixture,
    ) {
        $path = realpath($fixture);
        if (
            !preg_match('~^http://127\\.0\\.0\\.1:[0-9]+/$~D', $url)
            || $path === false
            || basename($path) !== 'upload-fixture'
            || !preg_match('/^myphp-cef-smoke-[a-f0-9]{12}$/D', basename(dirname($path)))
        ) {
            throw new RuntimeException('Upload smoke requires isolated loopback files');
        }
        $this->fixture = $path;
    }

    private function waitFor(Closure $done, string $failure): void
    {
        $deadline = microtime(true) + 15;
        while (!$done()) {
            if (microtime(true) >= $deadline) {
                throw new RuntimeException($failure . ': ' . $this->title);
            }
            App::sleep(0.025);
        }
    }

    private function visit(string $path): void
    {
        $this->title = '';
        $page = $this->web->page();
        $page->loadURL($this->url . $path);
        $this->waitFor(
            fn() => $page->url() === $this->url . $path && !$page->isLoading() && $this->title === 'Upload ready',
            'Upload page not ready',
        );
        App::sleep(0.05);
        $this->web->focus();
    }

    private function answer(bool $multiple, Closure $paths): void
    {
        $this->web
            ->page()
            ->setFileSelectionHandler(function (FileSelectionRequest $request) use ($multiple, $paths): array {
                if (
                    rtrim($request->origin, '/') !== rtrim($this->url, '/')
                    || $request->multiple !== $multiple
                    || !in_array('txt', $request->extensions, true)
                ) {
                    $this->requests[] = 'invalid';
                    return [];
                }
                $this->requests[] = $multiple ? 'multiple' : 'single';
                return $paths();
            });
    }

    public function start(): void
    {
        require_once __DIR__ . '/cef_smoke_file_input.php';
        try {
            $this->window = new Window(new WindowOptions(
                title: 'MyPHP upload fixture',
                width: 800,
                height: 500,
                content: Content::view(fn() => $this->web === null ? ProgressView() : WebView($this->web)),
            ));
            $this->web = $this->window->newWebView(new WebViewOptions(
                page: new PageOptions(untrusted: true),
                engine: WebEngine::Chromium,
            ));
            $page = $this->web->page();
            $page->on('pageTitleUpdated', function (TitleEvent $event): void {
                $this->title = $event->title;
            });
            $this->window->invalidate();
            $one = $this->fixture . '/fixture-one.txt';
            $two = $this->fixture . '/fixture-two.txt';
            $this->visit('upload');
            clickSyntheticFileInput($page);
            App::sleep(0.2);
            if ($this->title !== 'Upload ready') {
                throw new RuntimeException('Default file chooser was not canceled');
            }
            $this->answer(false, static fn() => [$one]);
            clickSyntheticFileInput($page);
            $this->waitFor(fn() => $this->title === 'Upload 1 passed', 'Single multipart upload failed');
            Logger::info('CEF single file multipart content verified', 'chromium');
            $this->visit('upload-multiple');
            $this->answer(true, static fn() => [$one, $two]);
            clickSyntheticFileInput($page);
            $this->waitFor(fn() => $this->title === 'Upload 2 passed', 'Multiple multipart upload failed');
            Logger::info('CEF multiple file multipart content verified', 'chromium');
            $this->visit('upload');
            $this->answer(false, static fn() => []);
            clickSyntheticFileInput($page);
            $this->waitFor(fn() => count($this->requests) === 3, 'Cancel callback missing');
            App::sleep(0.2);
            if ($this->title !== 'Upload ready') {
                throw new RuntimeException('Canceled chooser uploaded data');
            }
            $this->visit('upload');
            $this->answer(false, fn() => [$this->fixture]);
            clickSyntheticFileInput($page);
            $this->waitFor(fn() => count($this->requests) === 4, 'Invalid file callback missing');
            App::sleep(0.2);
            if ($this->title !== 'Upload ready') {
                throw new RuntimeException('Directory passed as regular file');
            }
            $this->visit('upload-folder');
            clickSyntheticFileInput($page);
            App::sleep(0.2);
            if (count($this->requests) !== 4 || $this->title !== 'Upload ready') {
                throw new RuntimeException('Unsupported folder dialog reached application');
            }
            $this->visit('upload');
            $this->answer(false, function () use ($page, $one): array {
                App::later(fn() => $page->loadURL($this->url . 'blank'));
                App::sleep(0.2);
                return [$one];
            });
            clickSyntheticFileInput($page);
            $this->waitFor(
                fn() => $this->title === 'Upload fixture blank',
                'Stale chooser navigation did not complete',
            );
            App::sleep(0.25);
            $this->visit('upload');
            $this->answer(false, function () use ($one): array {
                App::later(fn() => $this->web?->destroy());
                App::sleep(0.2);
                return [$one];
            });
            clickSyntheticFileInput($page);
            $this->waitFor(fn() => $this->runtime->pageCount() === 0, 'Pending file chooser page did not close');
            App::sleep(0.25);
            if ($this->requests !== ['single', 'multiple', 'single', 'single', 'single', 'single']) {
                throw new RuntimeException('Unexpected file selection requests');
            }
            Logger::info(
                'CEF file selection default deny/cancel/invalid/folder/stale navigation/close verified',
                'chromium',
            );
            $this->ok = true;
        } catch (Throwable $e) {
            Logger::error('CEF upload smoke failed: ' . $e->getMessage(), 'chromium');
        }
        $this->web?->destroy();
        $this->web = null;
        $this->waitFor(fn() => $this->runtime->pageCount() === 0, 'Upload page close timed out');
        $this->runtime->shutdown();
        $this->ok =
            $this->ok && $this->runtime->livePageHandlers() === 0 && $this->runtime->liveRuntimeHandlers() === 0;
        if ($this->ok) {
            Logger::info('CEF file upload smoke passed; handlers 0/0', 'chromium');
        }
        App::quit();
    }

    public function passed(): bool
    {
        return $this->ok;
    }
}

$bundle = Bundle::path() ?? throw new RuntimeException('CEF smoke must run in a MyPHP app bundle');
$cache = $argv[1] ?? App::path(PathName::Cache) . '/smoke-' . bin2hex(random_bytes(6));
$idle = ($argv[2] ?? '') === '--idle';
$navigation = ($argv[2] ?? '') === '--navigation';
$composition = $idle || $navigation || ($argv[2] ?? '') === '--composition';
$interactive = !$idle && !$navigation && ($composition || ($argv[2] ?? '') === '--interactive');
$fixtureKeychain = in_array('--fixture-keychain', array_slice($argv, 2), true);
$remote = in_array(
    $argv[2] ?? '',
    [
        '--http',
        '--stop',
        '--progressive',
        '--favicon',
        '--profile',
        '--site-data',
        '--profiles',
        '--private',
        '--permissions',
        '--auth',
        '--certificates',
        '--upload',
    ],
    true,
);
if (!is_dir($cache) && !mkdir($cache, 0700, true)) {
    throw new RuntimeException('CEF smoke cannot create profile');
}
$_SERVER['argv'] = [$argv[0]]; // smoke profile is not a document to open
$library = "$bundle/Contents/Frameworks/Chromium Embedded Framework.framework/Chromium Embedded Framework";
Logger::info('Initializing CEF and its Cocoa application', 'chromium');
$cef = ChromiumRuntime::start(
    "$bundle/Contents/Frameworks/myphp-cef-host.dylib",
    $library,
    $bundle,
    $cache,
    Bundle::executable(),
    $fixtureKeychain,
    $remote,
);
Logger::info('CEF initialized', 'chromium');
$smoke = match ($argv[2] ?? '') {
    '--multi' => new CefMultiSmoke($cef),
    '--api' => new CefApiSmoke($cef),
    '--find-scroll' => new CefFindScrollSmoke($cef),
    '--favicon' => new CefFaviconSmoke($cef, $argv[3] ?? ''),
    '--profile' => new CefProfileSmoke($cef, $argv[3] ?? '', $argv[4] ?? ''),
    '--site-data' => new CefSiteDataSmoke($cef, $argv[3] ?? ''),
    '--profiles' => new CefProfileIsolationSmoke($cef, $argv[3] ?? '', $argv[4] ?? 'seed'),
    '--private' => new CefPrivateSmoke($cef, $argv[3] ?? ''),
    '--permissions' => new CefPermissionSmoke($cef, $argv[3] ?? '', $argv[4] ?? 'seed'),
    '--auth' => new CefAuthSmoke($cef, $argv[3] ?? ''),
    '--certificates' => new CefCertificateSmoke($cef, $argv[3] ?? ''),
    '--upload' => new CefUploadSmoke($cef, $argv[3] ?? '', $argv[4] ?? ''),
    '--http' => new CefHttpSmoke($cef),
    '--stop', '--progressive' => new CefStreamingSmoke($cef, $argv[3] ?? '', $argv[2] === '--stop'),
    default => new CefSmoke($cef, $interactive, $composition, $idle, $navigation),
};
App::whenReady($smoke->start(...));
App::run();
exit($smoke->passed() ? 0 : 1);
