<?php
// Explicit GUI integration smoke, not part of tests/run.php. Run inside the
// development bundle built by scripts/cef-sdk.php smoke. No external sites.
declare(strict_types=1);

use MyPHP\{App, CloseEvent, Logger, PathName, QuitEvent, Window, WindowOptions};
use MyPHP\Native\{Bundle, Mem};
use MyPHP\Platform\Darwin\Window as DarwinWindow;
use MyPHP\UI\Content;

require __DIR__ . '/myphp/src/autoload.php'; // this entry is packaged by myphp build
App::setName('MyPHP CEF Probe');
Logger::console(true);
Logger::setLevel(Logger::INFO);
Logger::logToFile(true); // also keep logs when opened from Finder

final class CefSmoke
{
    private ?Window $window = null;
    private bool $opened = false, $closing = false, $finished = false, $passed = false;
    private float $started, $closeStarted = 0;
    public string $status = 'Starting Chromium…';
    private const TITLE = 'MyPHP Chromium fixture';

    public function __construct(private readonly FFI $cef)
    {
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
                    Spacer(),
                )->padding(16)->frame(width: 220, maxHeight: INF, alignment: Alignment::topLeading),
                Divider(), Spacer(),
            ))));
        $this->window->on('close', function (CloseEvent $e): void {
            if (!$this->finished) { $e->cancel(); $this->close(); }
        });
        App::onBeforeQuit(function (QuitEvent $e): void {
            if (!$this->finished) { $e->cancel(); $this->close(); }
        });
        $this->tick();
    }

    private function close(): void
    {
        if ($this->closing) { return; }
        $this->closing = true;
        $this->closeStarted = microtime(true);
        if ($this->opened) { $this->cef->myphp_cef_close(); }
    }

    private function tick(): void
    {
        $this->cef->myphp_cef_pump();
        if (!$this->opened && !$this->closing && $this->cef->myphp_cef_ready()) {
            $native = $this->window->native();
            if (!$native instanceof DarwinWindow) { throw new RuntimeException('CEF smoke requires Darwin'); }
            $parent = $this->cef->cast('void*', Mem::addr($native->container));
            $html = '<!doctype html><meta charset="utf-8"><title>' . self::TITLE . '</title><h1>Chromium is running</h1><p>This page is rendered by CEF next to MyPHP native UI.</p><input placeholder="Type here">';
            if (!$this->cef->myphp_cef_open($parent, 220, 'data:text/html;charset=utf-8,' . rawurlencode($html))) {
                Logger::error('CEF browser creation failed', 'chromium');
                $this->close();
            } else {
                $this->opened = true;
                Logger::info('CEF browser created in native window', 'chromium');
            }
        }
        if ($this->opened && !$this->closing && !$this->passed && $this->cef->myphp_cef_load_status() === 200 && $this->cef->myphp_cef_title() === self::TITLE) {
            $this->passed = true;
            $this->status = 'Page loaded';
            Logger::info('CEF real page title and load event received', 'chromium');
            App::after(1.0, $this->close(...));
        }
        if (!$this->closing && microtime(true) - $this->started > 20) {
            Logger::error('CEF page timed out, status ' . $this->cef->myphp_cef_load_status(), 'chromium');
            $this->close();
        }
        if ($this->closing && (!$this->opened || $this->cef->myphp_cef_closed())) {
            if (!$this->cef->myphp_cef_shutdown()) { throw new RuntimeException('CEF shutdown failed'); }
            $this->finished = true;
            Logger::info('CEF close callback and shutdown completed', 'chromium');
            App::quit();
            return;
        }
        if ($this->closing && microtime(true) - $this->closeStarted > 10) {
            Logger::error('CEF browser did not close; smoke failed', 'chromium');
            exit(1);
        }
        // Provisional fixed cadence for M0.2; production uses CEF scheduling.
        App::after(0.01, $this->tick(...));
    }

    public function passed(): bool { return $this->passed && $this->finished; }
}

$bundle = Bundle::path() ?? throw new RuntimeException('CEF smoke must run in a MyPHP app bundle');
$cache = $argv[1] ?? App::path(PathName::Cache) . '/smoke-' . bin2hex(random_bytes(6));
if (!is_dir($cache) && !mkdir($cache, 0700, true)) { throw new RuntimeException('CEF smoke cannot create profile'); }
$_SERVER['argv'] = [$argv[0]]; // smoke profile is not a document to open
$cef = FFI::cdef('int myphp_cef_init(const char*, const char*, const char*, const char*); void myphp_cef_pump(void); int myphp_cef_ready(void); int myphp_cef_open(void*, int, const char*); const char* myphp_cef_title(void); int myphp_cef_load_status(void); void myphp_cef_close(void); int myphp_cef_closed(void); int myphp_cef_shutdown(void);', "$bundle/Contents/Frameworks/myphp-cef-host.dylib");
$library = "$bundle/Contents/Frameworks/Chromium Embedded Framework.framework/Chromium Embedded Framework";
Logger::info('Initializing CEF and its Cocoa application', 'chromium');
if (!$cef->myphp_cef_init($library, $bundle, $cache, Bundle::executable())) { throw new RuntimeException('CEF initialization failed'); }
Logger::info('CEF initialized', 'chromium');
$smoke = new CefSmoke($cef);
App::whenReady($smoke->start(...));
App::run();
exit($smoke->passed() ? 0 : 1);
