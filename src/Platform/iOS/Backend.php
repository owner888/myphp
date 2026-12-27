<?php

declare(strict_types=1);

namespace MyPHP\Platform\iOS;

use Closure;
use MyPHP\Native\{CoreText, iOS, ObjC};
use MyPHP\Platform;
use MyPHP\Platform\{AppHandler, Menu, MenuItem, TrayHandler};
use MyPHP\Platform\PhoneHost;

final class Backend implements Platform\Backend
{
    private ?AppController $app = null;
    private ?Theme $theme = null;
    private ?Screen $screen = null;
    private ?Platform\Fonts $fonts = null;
    private ?Dialogs $dialogs = null;
    private ?Clipboard $clipboard = null;
    private ?Shell $shell = null;
    private ?Power $power = null;
    private ?Network $network = null;
    private mixed $urlBuf = null;
    private mixed $pageIdBuf = null;
    private mixed $nativeBuf = null;

    public function __construct(
        public readonly AppHandler $h,
    ) {}

    public function name(): string
    {
        return 'ios/metal';
    }

    private bool $signaled = false;

    private bool $readyCalled = false;

    public function init(\MyPHP\ActivationPolicy $policy): void
    {
        ObjC::boot(['UIKit']);
        date_default_timezone_set(ObjC::phpStr(ObjC::msg(
            'p:',
            ObjC::msg('p:', ObjC::cls('NSTimeZone'), 'localTimeZone'),
            'name',
        )));
    }

    public function run(): void
    {
        PhoneHost::start($this->step(...), $this->present(...), $this->h->terminating(...));
        $this->readyWithScene();
    }

    private function readyWithScene(): void
    {
        // System jobs can run without ever connecting a scene.
        if (!$this->readyCalled && iOS::ffi()->myphp_ios_get_view() !== null) {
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
        $this->signaled = true;
        iOS::ffi()->myphp_ios_signal();
    }

    public function armTimer(?int $at): void
    {
        PhoneHost::$deadline = $at;
    }

    public function step(): void
    {
        if (!$this->readyCalled) {
            $this->readyWithScene();
        }
        if ($this->signaled) {
            $this->signaled = false;
            $this->h->dispatch();
        }

        if (\MyPHP\Native\PhoneMedia::$active) {
            \MyPHP\Native\PhoneMedia::drain();
        }

        // Poll native touch events
        Window::instance()?->pollEvents();

        // Poll external deep link URLs and notification clicks
        $f = \MyPHP\Native\iOS::ffi();
        $urlBuf = $this->urlBuf ??= $f->new('char[512]');
        while ($f->myphp_ios_poll_open_url($f->cast('char*', \FFI::addr($urlBuf)), 512) > 0) {
            $urlStr = \FFI::string($urlBuf);
            if ($urlStr !== '') {
                $this->h->openURLs([$urlStr]);
            }
        }
        while ($f->myphp_ios_poll_notification_click($f->cast('char*', \FFI::addr($urlBuf)), 256) > 0) {
            $id = \FFI::string($urlBuf);
            if ($id !== '') {
                $this->h->notificationClicked($id);
            }
        }
        if ($f->myphp_ios_poll_locale_changed() > 0) {
            $this->h->localeChanged();
        }
        if ($f->myphp_ios_poll_network_changed() > 0 && $this->network !== null && $this->network->watching) {
            $this->h->networkChanged($this->network->status());
        }

        // Native page events and document IPC share order, never authority.
        $pageId = $this->pageIdBuf ??= $f->new('int');
        $native = $this->nativeBuf ??= $f->new('int');
        while (($msg = $f->myphp_ios_poll_page_event(\FFI::addr($pageId), \FFI::addr($native))) !== null) {
            $msgStr = \FFI::string($msg);
            $f->myphp_ios_free_web_message($msg);
            Page::dispatch((int) $pageId->cdata, (bool) $native->cdata, $msgStr);
        }

        // Apply queued page interactions before an observer decides what to release.
        if ($f->myphp_ios_poll_memory_warning() > 0) {
            \MyPHP\UI\Declarative\AsyncImage::clearCache();
            \MyPHP\App::memoryPressureChanged(\MyPHP\MemoryPressure::Warning);
            gc_collect_cycles();
            gc_mem_caches();
        }

        while (($generation = $f->myphp_ios_poll_activity()) > 0) {
            if ($generation & 1) {
                $this->h->didBecomeActive();
            } else {
                try {
                    $this->h->didResignActive();
                } finally {
                    $f->myphp_ios_finish_resign_active($generation);
                }
            }
        }
    }

    private function present(int $frameMs): void
    {
        Window::instance()?->onFrame();
    }

    public function app(): Platform\AppController
    {
        return $this->app ??= new AppController();
    }

    public function setApplicationMenu(?Menu $m): void {}

    public function popupMenu(Menu $m, ?\MyPHP\Window $w, ?array $at): void
    {
        throw new Platform\Unsupported('Context menus are not supported on iOS: use a node\'s contextMenu()');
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
        Closure $onMessage,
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
        return new Page($onMessage, $scripts, zoom: $zoom);
    }

    public function focusedWindow(): ?\MyPHP\Window
    {
        return Window::instance()?->w;
    }

    public function doubleClickInterval(): float
    {
        return 0.3;
    }

    public function newTray(TrayHandler $h): Platform\Tray
    {
        throw new Platform\Unsupported('Tray is not supported on iOS');
    }

    private static ?\MyPHP\Native\Metal $metal = null;

    /** The one Metal renderer, with the text's atlases, as Darwin's. */
    public static function metal(): \MyPHP\Native\Metal
    {
        if (self::$metal === null) {
            $text = \MyPHP\App::text();
            self::$metal = new \MyPHP\Native\Metal();
            self::$metal->attachAtlas($text->atlas, $text->scale());
            self::$metal->attachImages($text->images);
        }
        return self::$metal;
    }

    public function fonts(): Platform\Fonts
    {
        return $this->fonts ??= new CoreText(max(1.0, (float) iOS::ffi()->myphp_ios_get_screen_scale()));
    }

    public function rescaled(float $scale): void
    {
        if ($this->fonts !== null) {
            $this->fonts->scale = $scale;
        }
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

    public function theme(): Platform\Theme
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
        throw new Platform\Unsupported('NowPlaying not implemented on iOS');
    }

    private ?Media $media = null;

    public function media(): Platform\Media
    {
        return $this->media ??= new Media();
    }

    private ?Symbols $symbols = null;

    public function symbols(): Platform\Symbols
    {
        return $this->symbols ??= new Symbols();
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
        throw new Platform\Unsupported('Global shortcuts are not supported on iOS');
    }

    public function unregisterHotkey(int $id): void {}

    public function notificationsSupported(): bool
    {
        return true;
    }

    public function showNotification(\MyPHP\Notification $n): void
    {
        iOS::ffi()->myphp_ios_show_notification(
            $n->title,
            $n->body,
            $n->id !== '' ? $n->id : null,
        );
    }

    public function removeNotification(string $id): void
    {
        iOS::ffi()->myphp_ios_remove_notification($id);
    }

    public function removeAllNotifications(): void
    {
        iOS::ffi()->myphp_ios_remove_all_notifications();
    }

    public function webViewAvailable(): bool
    {
        return true;
    }
}
