<?php
declare(strict_types=1);

namespace MyPHP\Plugins\Chromium;

use Closure;
use MyPHP\Window;
use MyPHP\Platform;
use MyPHP\Platform\Unsupported;
use RuntimeException;
use WeakReference;

/** @internal Restricted preview adapter; never injects the PHP bridge. */
final class LocalPage implements Platform\Page
{
    public ?Closure $onNavigate = null, $onCommit = null, $onFinish = null, $onFail = null, $onGone = null, $onTitle = null, $onChange = null, $onLoading = null, $onAddress = null, $onNewTab = null;
    public ?Closure $onOpen = null, $onClosedByPage = null, $onPanel = null, $onContextMenu = null, $onPermission = null;
    public ?Closure $onDownload = null, $onDownloadDone = null, $onScheme = null, $onSchemeDownload = null, $onAuth = null, $onCertificate = null;
    private bool $closed = false;
    private readonly WeakReference $window;

    public function __construct(public readonly PageHandle $page, Window $window)
    {
        $this->window = WeakReference::create($window);
        $weak = WeakReference::create($this);
        $page->onEvent(static fn(PageEvent $event) => $weak->get()?->dispatch($event));
    }

    private function dispatch(PageEvent $e): void
    {
        if ($this->closed) { return; }
        switch ($e->kind) {
            case PageEventKind::Commit: ($this->onCommit)?->__invoke($e->url); break;
            case PageEventKind::Title: ($this->onTitle)?->__invoke($e->text); break;
            case PageEventKind::Finish: ($this->onFinish)?->__invoke(); break;
            case PageEventKind::Fail: ($this->onFail)?->__invoke($e->url, $e->code, $e->text); break;
            case PageEventKind::Closed: ($this->onClosedByPage)?->__invoke(); break;
            case PageEventKind::Loading:
                ($this->onLoading)?->__invoke($e->code !== 0, ($e->flags & 1) !== 0, ($e->flags & 2) !== 0);
                break;
            case PageEventKind::Address:
                ($this->onAddress)?->__invoke($e->url);
                break;
            case PageEventKind::NewTab:
                // Native popup creation is always canceled. Without an app
                // listener, this optional URL-only request has no effect.
                if (Runtime::allowsDocumentURL($e->url, true) && (str_starts_with($e->url, 'https://') || str_starts_with($e->url, 'http://'))) {
                    ($this->onNewTab)?->__invoke($e->url, ($e->flags & 1) !== 0);
                }
                break;
        }
    }

    private function unsupported(string $operation): never
    {
        throw new Unsupported("Chromium preview does not support $operation yet");
    }

    public function handle(): mixed { return $this->page->nativeClipView(); }
    public function loadURL(string $url): void
    {
        if (!$this->page->load($url)) { throw new RuntimeException('Chromium navigation refused'); }
    }
    public function loadHTML(string $html, string $baseURL = ''): void
    {
        if ($baseURL !== '') { $this->unsupported('HTML base URL'); }
        $this->loadURL('data:text/html;charset=utf-8,' . rawurlencode($html));
    }
    public function url(): string { return $this->page->url(); }
    public function isLoading(): bool { return $this->page->isLoading(); }
    public function canGoBack(): bool { return $this->page->canGoBack(); }
    public function canGoForward(): bool { return $this->page->canGoForward(); }
    public function goBack(): void { if (!$this->page->goBack()) { throw new RuntimeException('Chromium back refused'); } }
    public function goForward(): void { if (!$this->page->goForward()) { throw new RuntimeException('Chromium forward refused'); } }
    public function reload(bool $ignoreCache): void
    {
        if (!$this->page->reload($ignoreCache)) { throw new RuntimeException('Chromium reload refused'); }
    }
    public function close(): void
    {
        if ($this->closed) { return; }
        $this->closed = true;
        $window = $this->window->get();
        $window?->chromiumPageClosing();
        Runtime::current()->closePage($this->page, static fn() => $window?->chromiumPageClosed());
        foreach (get_object_vars($this) as $name => $value) { if ($value instanceof Closure) { $this->$name = null; } }
    }

    public function openDevTools(): void { $this->unsupported('DevTools'); }
    public function closeDevTools(): void { $this->unsupported('DevTools'); }
    public function isDevToolsOpened(): bool { return false; }
    public function setUserScripts(array $scripts): void { $this->unsupported('user scripts'); }
    public function setContentRules(array $lists): void { $this->unsupported('content rules'); }
    public function isAudible(): bool { $this->unsupported('audio state'); }
    public function setAudioMuted(bool $muted): void { $this->unsupported('audio mute'); }
    public function isAudioMuted(): bool { $this->unsupported('audio mute state'); }
    public function captureState(int $kind): int { $this->unsupported('capture state'); }
    public function setCaptureState(int $kind, int $state): void { $this->unsupported('capture state'); }
    public function processID(): int { $this->unsupported('renderer process ID'); }
    public function sessionState(): string { $this->unsupported('session state'); }
    public function restoreSessionState(string $state): bool { $this->unsupported('session restore'); }
    public function stop(): void { if (!$this->page->stop()) { throw new RuntimeException('Chromium stop refused'); } }
    public function zoomStep(int $direction): void { if (!$this->page->zoomStep($direction)) { throw new RuntimeException('Chromium zoom command refused'); } }
    public function setZoom(float $f): void { if (!$this->page->setZoom($f)) { throw new RuntimeException('Chromium zoom refused'); } }
    public function zoom(): float { return $this->page->zoom(); }
    public function setUserAgent(string $ua): void { $this->unsupported('user agent override'); }
    public function userAgent(): string { $this->unsupported('user agent query'); }
    public function loadFile(string $path, string $readAccessDir): void { $this->unsupported('local file access'); }
    public function callAsync(string $body, Closure $done): void { $this->unsupported('PHP JavaScript evaluation'); }
    public function capture(Closure $done): void { $this->unsupported('capture'); }
    public function print($window): void { $this->unsupported('print'); }
    public function printToPDF($window, float $width, float $height, bool $landscape, array $margins, bool $background, Closure $done): void { $this->unsupported('PDF'); }
    public function allowsPictureInPicture(): ?bool { return false; }
    public function togglePictureInPicture(string $script): void { $this->unsupported('picture in picture'); }
    public function pictureInPictureActive(): bool { return false; }
    public function leavingPage(bool $pip): void { if ($pip) { $this->unsupported('picture in picture'); } }
    public function evaluate(string $js, $completion = null): void { $this->unsupported('PHP JavaScript evaluation'); }
    public function deliver(array $message): void { $this->unsupported('PHP bridge'); }
    public function showContextMenu($menu, $event, Closure $listen): void { $this->unsupported('context menu customization'); }
}
