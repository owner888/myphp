<?php

declare(strict_types=1);

namespace MyPHP\Platform\Android;

use FFI;
use MyPHP\Native\Android;
use MyPHP\{Platform, RunLoop};
use MyPHP\Platform\PhoneHost;
use MyPHP\Platform\{AppHandler, Menu, MenuItem, TrayHandler};

final class Backend implements Platform\Backend
{
    private ?Platform\Symbols $symbols = null;
    private ?AppController $app = null;
    private ?Theme $theme = null;
    private ?Screen $screen = null;
    private ?Fonts $fonts = null;
    private ?Dialogs $dialogs = null;
    private ?Clipboard $clipboard = null;
    private ?Shell $shell = null;
    private ?Power $power = null;
    private ?Network $network = null;
    private mixed $event = null;
    /** @var array{0: int, 1: int, 2: int, 3: int, 4: int} latest [topPx, bottomPx, leftPx, rightPx, keyboardPx] */
    public array $lastInsetsPx = [0, 0, 0, 0, 0];

    public function __construct(
        public readonly AppHandler $h,
    ) {}

    public function name(): string
    {
        return 'android/egl';
    }

    private bool $readyCalled = false;

    public function init(\MyPHP\ActivationPolicy $policy): void {}

    public function run(): void
    {
        PhoneHost::start($this->step(...), $this->present(...), $this->h->terminating(...));
        RunLoop::timer(3.0, Android::started(...)); // an app that draws no frame of its own, as one whose window is a page
        if (!$this->readyCalled) {
            $this->readyCalled = true;
            $this->h->ready();
        }
    }

    public function quit(): void
    {
        if ($this->h->quitRequested()) {
            PhoneHost::stop();
        }
    }

    public function signal(): void
    {
        Android::ffi()->myphp_signal_backend();
    }

    public function armTimer(?int $at): void
    {
        PhoneHost::$deadline = $at;
    }

    public function step(): void
    {
        // Process native events
        $f = Android::ffi();
        $ev = $this->event ??= $f->new('MyphpEvent');
        while ($f->myphp_read_event(FFI::addr($ev)) > 0) {
            $win = Window::instance();
            try {
                if ($ev->type === Android::EVENT_MODAL) {
                    $win?->modalEvent($ev);
                    continue;
                }
                if ($ev->modal && match ($ev->type) {
                    Android::EVENT_TOUCH, Android::EVENT_MAGNIFY, Android::EVENT_KEY, Android::EVENT_BACK, Android::EVENT_ACCESS,
                    Android::EVENT_IME_COMMIT, Android::EVENT_IME_COMPOSE, Android::EVENT_IME_DELETE,
                    Android::EVENT_DIALOG_RESULT => true,
                    default => false,
                }) {
                    $win = $win?->modalWindow($ev->modal);
                }
                switch ($ev->type) {
                    case Android::EVENT_SURFACE_CREATED:
                        $win?->initEgl();
                        $win?->requestFrame();
                        break;
                    case Android::EVENT_SURFACE_CHANGED:
                        $win?->onSurfaceChanged();
                        break;
                    case Android::EVENT_SURFACE_DESTROYED:
                        $win?->destroySurface();
                        break;
                    case Android::EVENT_TOUCH:
                        $win?->onTouch((int) $ev->action, (float) $ev->x, (float) $ev->y, (int) $ev->time_ms);
                        break;
                    case Android::EVENT_MAGNIFY:
                        $win?->onMagnify($ev->action, $ev->x, $ev->y, $ev->factor, $ev->time_ms);
                        break;
                    case Android::EVENT_IME_COMMIT:
                        $win?->onImeCommit(\FFI::string($ev->text));
                        break;
                    case Android::EVENT_IME_COMPOSE:
                        $win?->onImeCompose(\FFI::string($ev->text));
                        break;
                    case Android::EVENT_IME_DELETE:
                        $win?->onImeDelete();
                        break;
                    case Android::EVENT_KEY:
                        $win?->onKeyEvent((int) $ev->width, (int) $ev->action, (int) $ev->height);
                        break;
                    case Android::EVENT_PAUSE:
                        $win?->onPause();
                        $this->h->didResignActive(); // App::onDidResignActive: an app keeps what a person set when it goes to the background
                        break;
                    case Android::EVENT_STOP:
                        \MyPHP\Native\BackgroundTasks::suspend();
                        break;
                    case Android::EVENT_RESUME:
                        \MyPHP\Native\BackgroundTasks::resume();
                        $win?->onResume();
                        $this->h->didBecomeActive();
                        break;
                    case Android::EVENT_CONFIGURATION:
                        $this->lastInsetsPx = [
                            (int) $ev->insets[0],
                            (int) $ev->insets[1],
                            (int) $ev->insets[2],
                            (int) $ev->insets[3],
                            (int) $ev->keyboard,
                        ];
                        $this->theme()->setConfiguration(
                            (bool) $ev->night_mode,
                            (float) $ev->font_scale,
                            (bool) $ev->reduce_motion,
                        );
                        $this->h->themeChanged(); // App::systemChanged: the theme follows night mode, the font size and animations anew, unless the app set its own
                        $win?->setInsets(
                            (int) $ev->insets[0],
                            (int) $ev->insets[1],
                            (int) $ev->insets[2],
                            (int) $ev->insets[3],
                            (int) $ev->keyboard,
                        );
                        break;
                    case Android::EVENT_DIALOG_RESULT:
                        if ($ev->width < 0) {
                            $win?->onViewDialogResult((int) $ev->width, (int) $ev->action);
                        } else {
                            Dialogs::onDialogResult((int) $ev->width, (int) $ev->action);
                        }
                        break;
                    case Android::EVENT_BACK:
                        $win?->onBack();
                        break;
                    case Android::EVENT_ACCESS:
                        $win?->onAccessAction((int) $ev->time_ms, (int) $ev->action, (int) $ev->width);
                        break;
                    case Android::EVENT_FILES_RESULT:
                        Dialogs::onFilesResult((int) $ev->width);
                        break;
                    case Android::EVENT_WEB_MESSAGE:
                        $msg = $f->myphp_take_web_message(); // whole, however long
                        Page::onWebMessage((int) $ev->action, \FFI::string($msg));
                        $f->myphp_free_web_message($msg);
                        break;
                    case Android::EVENT_SIGNAL:
                        if (\MyPHP\Native\PhoneMedia::$active) {
                            \MyPHP\Native\PhoneMedia::drain();
                        }
                        $this->h->dispatch();
                        $win?->requestFrame();
                        break;
                }
            } catch (\Throwable $e) {
                \MyPHP\Logger::error(
                    'Exception in event dispatch: ' . $e->getMessage() . "\n" . $e->getTraceAsString(),
                    'android',
                );
                throw $e;
            }
        }

        if ($f->myphp_take_access_on() > 0) { // a screen reader is on: the frames describe themselves for it from now on
            Window::instance()?->onAccessOn();
        }
    }

    private function present(int $frameNs): void
    {
        Window::instance()?->onFrame($frameNs);
    }

    public function app(): Platform\AppController
    {
        return $this->app ??= new AppController();
    }

    public function setApplicationMenu(?Menu $m): void
    {
        // No top menu bar on Android
    }

    public function popupMenu(Menu $m, ?\MyPHP\Window $w, ?array $at): void
    {
        throw new Platform\Unsupported('Context menus not implemented on Android yet');
    }

    public function updateMenuItem(MenuItem $it): void {}

    public function replaceSubmenu(int $id, Menu $m): void {}

    public function newWindow(\MyPHP\Window $w, \MyPHP\WindowOptions $o, bool $panel): Platform\Window
    {
        return new Window($this, $w, $o, $panel);
    }

    public function newPage(
        int $width,
        int $height,
        array $scripts,
        \Closure $onMessage,
        bool $devTools = false,
        $configuration = null,
        string $userAgent = '',
        float $zoom = 1.0,
        string $suffix = '',
        bool $swipe = false,
        bool $pinch = false,
        bool $autoplay = false,
        bool $throttle = true,
        bool $pip = false,
        $dataStore = null,
    ): Platform\Page {
        return new Page($onMessage, $scripts);
    }

    public function focusedWindow(): ?\MyPHP\Window
    {
        $owner = Window::instance();
        return ($owner?->modalWindow() ?? $owner)?->w;
    }

    public function doubleClickInterval(): float
    {
        return 0.3;
    }

    public function newTray(TrayHandler $h): Platform\Tray
    {
        throw new Platform\Unsupported('System tray not supported on Android');
    }

    public function fonts(): Platform\Fonts
    {
        $f = Android::ffi();
        $scale = max(1.0, $f->myphp_get_density());
        return $this->fonts ??= new Fonts($scale);
    }

    public function rescaled(float $scale): void
    {
        $this->fonts()?->setScale($scale);
    }

    public function dialogs(): Platform\Dialogs
    {
        return $this->dialogs ??= new Dialogs();
    }

    public function clipboard(): Platform\Clipboard
    {
        return $this->clipboard ??= new Clipboard();
    }

    public function shell(): Platform\Shell
    {
        return $this->shell ??= new Shell();
    }

    public function screen(): Platform\Screen
    {
        return $this->screen ??= new Screen();
    }

    public function theme(): Theme
    {
        return $this->theme ??= new Theme();
    }

    public function power(): Platform\Power
    {
        return $this->power ??= new Power();
    }

    public function network(): Platform\Network
    {
        return $this->network ??= new Network();
    }

    public function nowPlaying(): Platform\NowPlaying
    {
        throw new Platform\Unsupported('NowPlaying not implemented on Android yet');
    }

    public function media(): Platform\Media
    {
        return new Media();
    }

    public function symbols(): Platform\Symbols
    {
        return $this->symbols ??= new Symbols(); // Material Symbols for SF Symbol names
    }

    private ?Secrets $secrets = null;

    public function secrets(): Platform\Secrets
    {
        return $this->secrets ??= new Secrets();
    }

    public function applications(): array
    {
        return [];
    }

    public function registerHotkey(int $id, string $accelerator): void
    {
        throw new Platform\Unsupported('Global hotkeys not supported on Android');
    }

    public function unregisterHotkey(int $id): void {}

    public function notificationsSupported(): bool
    {
        return true;
    }

    public function showNotification(\MyPHP\Notification $n): void
    {
        $id = crc32($n->id !== '' ? $n->id : $n->title);
        \MyPHP\RunLoop::main(static fn() => Android::ffi()->myphp_show_notification($n->title, $n->body, $id));
    }

    public function removeNotification(string $id): void {}

    public function removeAllNotifications(): void {}

    public function webViewAvailable(): bool
    {
        return true;
    }

    public function destroySession(string $id): void {}

    public function defaultDataStore(): ?Platform\DataStore
    {
        return null;
    }
}
