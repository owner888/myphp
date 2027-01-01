<?php

declare(strict_types=1);

namespace MyPHP\Plugins\Chromium;

use Closure;
use MyPHP\{
    App,
    Download,
    DownloadProgress,
    DownloadStatus,
    FileSelectionRequest,
    FindOptions,
    FindResult,
    Logger,
    PasswordPromptDecision,
    PasswordPromptRequest,
    PermissionDecision,
    PermissionRequest,
    Window
};
use MyPHP\Platform;
use MyPHP\Platform\Unsupported;
use RuntimeException;
use WeakReference;

/** @internal Restricted preview adapter; never injects the PHP bridge. */
final class LocalPage implements Platform\Page
{
    public ?Closure
        $onNavigate = null,
        $onCommit = null,
        $onFinish = null,
        $onFail = null,
        $onGone = null,
        $onTitle = null,
        $onChange = null,
        $onLoading = null,
        $onAddress = null,
        $onNewTab = null,
        $onFavicon = null,
        $onStatusMessage = null,
        $onFocus = null,
        $onMouseDown = null,
        $onTopColor = null,
        $onWindowOpen = null,
        $onPictureInPicture = null
    ;
    public ?Closure
        $onOpen = null,
        $onClosedByPage = null,
        $onPanel = null,
        $onContextMenu = null,
        $onPermission = null,
        $onFiles = null
    ;
    public ?Closure
        $onDownload = null,
        $onDownloadDone = null,
        $onDownloadProgress = null,
        $onScheme = null,
        $onSchemeDownload = null,
        $onAuth = null,
        $onCertificate = null,
        $onPasswordPrompt = null,
        $onManagePasswords = null
    ;
    private bool $closed = false;
    /** Whether the page plays sound, as it last told (setAudibleRequests). */
    private bool $audible = false;
    private bool $pipActive = false; // a video of the page in picture in picture, as the page told (PageEventKind::PictureInPicture)
    private int $findRequest = 0;
    private ?Closure $findCompletion = null;
    private ?string $findText = null;
    private bool $findCase = false;
    private ?FindOptions $findActivation = null;
    private int $siteDataRequest = 0;
    private ?Closure $siteDataCompletion = null;
    private ?Closure $webStoreCompletion = null;
    private int $permissionToken = 0, $authToken = 0, $fileSelectionToken = 0, $passwordPromptToken = 0;
    private WeakReference $window;

    public function __construct(
        public readonly PageHandle $page,
        Window $window,
    ) {
        $this->window = WeakReference::create($window);
        $weak = WeakReference::create($this);
        $page->onEvent(static fn(PageEvent $event) => $weak->get()?->dispatch($event));
    }

    /** @internal its web view moved into $window (WebView::moveTo): $window waits for it to close as it closes */
    public function movedTo(Window $window): void
    {
        $this->window = WeakReference::create($window);
    }

    private function dispatch(PageEvent $e): void
    {
        if ($this->closed) {
            return;
        }
        switch ($e->kind) {
            case PageEventKind::Commit:
                $this->findCompletion = null;
                $this->findText = null;
                $this->findActivation = null;
                $this->onCommit?->__invoke($e->url);
                break;
            case PageEventKind::Title:
                $this->onTitle?->__invoke($e->text);
                break;
            case PageEventKind::StatusMessage:
                $this->onStatusMessage?->__invoke($e->text);
                break;
            case PageEventKind::Focus:
                $this->onFocus?->__invoke();
                break;
            case PageEventKind::MouseDown:
                $this->onMouseDown?->__invoke();
                break;
            case PageEventKind::TopColor:
                $this->onTopColor?->__invoke($e->text);
                break;
            case PageEventKind::Gone:
                $this->onGone?->__invoke($e->text);
                break;
            case PageEventKind::Audible:
                $this->audible = $e->code === 1;
                $this->onChange?->__invoke('_isPlayingAudio');
                break; // as WebKit's KVO of it
            case PageEventKind::Finish:
                $this->onFinish?->__invoke();
                break;
            case PageEventKind::Fail:
                $this->onFail?->__invoke($e->url, $e->code, $e->text);
                break;
            case PageEventKind::Closed:
                $this->onClosedByPage?->__invoke();
                break;
            case PageEventKind::Loading:
                $this->onLoading?->__invoke($e->code !== 0, ($e->flags & 1) !== 0, ($e->flags & 2) !== 0);
                break;
            case PageEventKind::Address:
                $this->onAddress?->__invoke($e->url);
                break;
            case PageEventKind::FindResult:
                if ($e->request === $this->findRequest && $this->findCompletion !== null) {
                    // Some CEF/Chromium initial searches count matches but
                    // have no active ordinal. Ask the engine to select one,
                    // only once, before delivering the final public result.
                    $activation = $this->findActivation;
                    $this->findActivation = null;
                    if (
                        $e->code > 0
                        && $e->flags === 0
                        && $activation !== null
                        && $this->findText !== null
                        && $this->page->find($this->findText, $activation, true, $this->findRequest)
                    ) {
                        break;
                    }
                    $completion = $this->findCompletion;
                    $this->findCompletion = null;
                    $completion(new FindResult($e->code, $e->flags));
                }
                break;
            case PageEventKind::FileSelectionAsked:
                $this->fileSelectionRequested($e);
                break;
            case PageEventKind::FileSelectionCanceled:
                if ($this->fileSelectionToken === $e->request) {
                    $this->fileSelectionToken = 0;
                }
                break;
            case PageEventKind::AuthAsked:
                $this->authRequested($e);
                break;
            case PageEventKind::AuthCanceled:
                if ($this->authToken === $e->request) {
                    $this->authToken = 0;
                }
                break;
            case PageEventKind::PermissionAsked:
                $this->permissionRequested($e);
                break;
            case PageEventKind::PermissionCanceled:
                if ($this->permissionToken === $e->request) {
                    $this->permissionToken = 0;
                }
                break;
            case PageEventKind::PermissionRefused: // the host answered a prompt itself: the app is not asked, so the log says why
                Logger::warn(
                    sprintf(
                        'Chromium answered a site permission request without asking the app (%s, kinds 0x%x): %s',
                        $e->url === '' ? 'no HTTP origin' : $e->url,
                        $e->flags,
                        implode('; ', self::permissionRefusals($e->code)),
                    ),
                    'chromium',
                );
                break;
            case PageEventKind::SiteDataCleared:
                if ($e->request === $this->siteDataRequest) {
                    $this->finishSiteData($e->code === 1);
                }
                break;
            case PageEventKind::Favicon:
                if (
                    str_starts_with($e->bytes, "\x89PNG\r\n\x1a\n")
                    && Runtime::allowsDocumentURL($e->url, Runtime::current()->remoteEnabled())
                ) {
                    Logger::debug('Chromium favicon PNG delivered (' . strlen($e->bytes) . ' bytes)', 'chromium');
                    $this->onFavicon?->__invoke($e->url, $e->bytes);
                }
                break;
            case PageEventKind::DownloadRequest:
                $this->downloadRequested($e);
                break;
            case PageEventKind::DownloadUpdate:
                $status = DownloadStatus::from($e->code);
                $quarantined = $status === DownloadStatus::Completed && $e->flags === 1;
                $this->onDownloadProgress?->__invoke(
                    new DownloadProgress(
                        $e->request,
                        $status,
                        $e->url,
                        $e->text,
                        received: $e->received,
                        total: $e->total,
                        interruptReason: $status === DownloadStatus::Interrupted ? $e->flags : 0,
                        quarantined: $quarantined,
                    ),
                );
                if (!$status->active()) {
                    $error = match ($status) {
                        DownloadStatus::Completed => $quarantined
                            ? null
                            : 'Download completed but macOS quarantine could not be verified',
                        DownloadStatus::Canceled => 'Download canceled',
                        default => 'Download interrupted (' . $e->flags . ')',
                    };
                    $this->onDownloadDone?->__invoke($e->url, $e->text, $error);
                }
                break;
            case PageEventKind::PictureInPicture:
                $this->pipActive = $e->code === 1;
                $this->onPictureInPicture?->__invoke($this->pipActive, ($e->flags & 1) !== 0);
                break;
            case PageEventKind::WindowOpen:
                if ($this->onWindowOpen === null) { // nobody decides: it goes, as a refused popup
                    $runtime = Runtime::current();
                    $runtime->closePage($runtime->popup($e->request), static fn() => null);
                    break;
                }
                ($this->onWindowOpen)($e->request, $e->url, (int) $e->received, (int) $e->total);
                break;
            case PageEventKind::NewTab:
                // Native popup creation is always canceled. Without an app
                // listener, this optional URL-only request has no effect.
                if (
                    Runtime::allowsDocumentURL($e->url, true)
                    && (str_starts_with($e->url, 'https://') || str_starts_with($e->url, 'http://'))
                ) {
                    $this->onNewTab?->__invoke($e->url, ($e->flags & 1) !== 0, ($e->flags & 2) !== 0);
                }
                break;
            case PageEventKind::PasswordPrompt:
                $this->passwordPromptRequested($e);
                break;
            case PageEventKind::PasswordPromptCanceled:
                if ($this->passwordPromptToken === $e->request) {
                    $this->passwordPromptToken = 0;
                }
                break;
            case PageEventKind::ManagePasswords:
                $this->onManagePasswords?->__invoke($e->url);
                break;
            case PageEventKind::WebStoreInstallFinished:
                $completion = $this->webStoreCompletion;
                $this->webStoreCompletion = null;
                $completion?->__invoke(match ($e->code) {
                    1 => true,
                    -1 => null,
                    default => false,
                });
                break;
        }
    }

    private function passwordPromptRequested(PageEvent $e): void
    {
        if ($this->onPasswordPrompt === null || $e->request <= 0) {
            $this->page->decidePassword($e->request, PasswordPromptDecision::DISMISS);
            return;
        }
        $data = json_decode($e->text, true);
        if (!is_array($data)) {
            $this->page->decidePassword($e->request, PasswordPromptDecision::DISMISS);
            return;
        }
        $url = is_string($data['url'] ?? null) ? $data['url'] : '';
        $username = is_string($data['username'] ?? null) ? $data['username'] : '';
        $password = is_string($data['password'] ?? null) ? $data['password'] : '';
        $this->passwordPromptToken = $e->request;
        $weak = WeakReference::create($this);
        $requestId = $e->request;
        $decided = false;
        $decide = static function (PasswordPromptDecision $decision) use ($weak, $requestId, &$decided): bool {
            if ($decided) {
                return false;
            }
            $decided = true;
            $self = $weak->get();
            if ($self === null || $self->closed || $self->passwordPromptToken !== $requestId) {
                return false;
            }
            $self->passwordPromptToken = 0;
            return $self->page->decidePassword(
                $requestId,
                $decision->action,
                $decision->username,
                $decision->password,
            );
        };
        try {
            ($this->onPasswordPrompt)(
                new PasswordPromptRequest($e->url, $url, $username, $password, ($e->flags & 1) !== 0),
                $decide,
            );
        } catch (\Throwable) {
            Logger::warn('Chromium password prompt handler failed', 'chromium');
            $decide(PasswordPromptDecision::dismiss());
        }
    }

    public function setPasswordRequests(bool $enabled): void
    {
        if (!$enabled) {
            $this->passwordPromptToken = 0;
        }
        if (!$this->closed && !$this->page->setPasswordRequests($enabled)) {
            throw new RuntimeException('Chromium password prompt policy refused');
        }
    }

    public function setManagePasswordRequests(bool $enabled): void
    {
        if (!$this->closed && !$this->page->setManagePasswordRequests($enabled)) {
            throw new RuntimeException('Chromium manage passwords policy refused');
        }
    }

    private function fileSelectionRequested(PageEvent $e): void
    {
        if (!$this->page->fileSelectionPending($e->request)) {
            return;
        }
        $extensions = $e->text === '' ? [] : explode(';', $e->text);
        $request = new FileSelectionRequest($e->url, ($e->flags & 1) !== 0, $extensions);
        $this->fileSelectionToken = $e->request;
        $weak = WeakReference::create($this);
        App::go(static function () use ($weak, $e, $request): void {
            $self = $weak->get();
            if (
                $self === null
                || $self->closed
                || $self->fileSelectionToken !== $e->request
                || !$self->page->fileSelectionPending($e->request)
            ) {
                return;
            }
            $paths = [];
            try {
                $answer = $self->onFiles?->__invoke($request);
                if (is_array($answer)) {
                    $paths = $answer;
                }
            } catch (\Throwable) {
                Logger::warn('Chromium file selection handler failed', 'chromium');
            }
            if ($self->closed || $self->fileSelectionToken !== $e->request) {
                return;
            }
            $self->fileSelectionToken = 0;
            if (!$self->page->decideFileSelection($e->request, $paths)) {
                Logger::debug('Chromium stale file selection discarded', 'chromium');
            }
        });
    }

    public function setFileSelectionRequests(bool $enabled): void
    {
        if (!$enabled) {
            $this->fileSelectionToken = 0;
        }
        if (!$this->closed && !$this->page->setFileSelectionRequests($enabled)) {
            throw new RuntimeException('Chromium file selection policy refused');
        }
    }

    private function authRequested(PageEvent $e): void
    {
        if (!$this->page->authPending($e->request)) {
            return;
        }
        $host = parse_url($e->url, PHP_URL_HOST);
        $scheme = match ($e->flags) {
            1 => 'basic',
            2 => 'digest',
            default => '',
        };
        if (!is_string($host) || $host === '' || $scheme === '' || $e->code <= 0 || $e->code > 65535) {
            $this->page->decideAuth($e->request, '', '');
            return;
        }
        $this->authToken = $e->request;
        $weak = WeakReference::create($this);
        App::go(static function () use ($weak, $e, $host, $scheme): void {
            $self = $weak->get();
            if (
                $self === null
                || $self->closed
                || $self->authToken !== $e->request
                || !$self->page->authPending($e->request)
            ) {
                return;
            }
            $user = $password = '';
            try {
                $answer = $self->onAuth?->__invoke($host, $e->code, $e->text, $scheme, false, $e->url);
                if (is_array($answer) && is_string($answer[0] ?? null) && is_string($answer[1] ?? null)) {
                    [$user, $password] = $answer;
                }
            } catch (\Throwable) {
                Logger::warn('Chromium authentication handler failed', 'chromium');
            }
            unset($answer);
            if ($self->closed || $self->authToken !== $e->request) {
                return;
            }
            $self->authToken = 0;
            if (!$self->page->decideAuth($e->request, $user, $password)) {
                Logger::debug('Chromium stale authentication answer discarded', 'chromium');
            }
        });
    }

    public function setAuthRequests(bool $enabled): void
    {
        if (!$enabled) {
            $this->authToken = 0;
        }
        if (!$this->closed && !$this->page->setAuthRequests($enabled)) {
            throw new RuntimeException('Chromium authentication policy refused');
        }
    }

    /** Why the host answered a permission prompt without asking the app, from PermissionRefused's code (the host's PermissionRefusal). @return list<string> */
    public static function permissionRefusals(int $why): array
    {
        $said = [];
        foreach ([
            1 => 'permission requests are off for the page, or it is closing',
            2 => 'another request is waiting, or the page\'s events overflowed',
            4 => 'the origin may not ask (neither HTTPS nor loopback over HTTP)',
            8 => 'the origin is not the main page\'s',
            16 => 'a kind the host does not pass on',
        ] as $bit => $text) {
            if ($why & $bit) {
                $said[] = $text;
            }
        }
        return $said === [] ? ["reason $why"] : $said;
    }

    private function permissionRequested(PageEvent $e): void
    {
        if (!$this->page->permissionPending($e->request)) {
            return;
        }
        $kinds = [];
        foreach ([
            1 => PermissionRequest::CAMERA,
            2 => PermissionRequest::MICROPHONE,
            4 => PermissionRequest::GEOLOCATION,
            8 => PermissionRequest::NOTIFICATIONS,
            16 => PermissionRequest::LOCAL_NETWORK,
            32 => PermissionRequest::LOOPBACK_NETWORK,
        ] as $bit => $kind) {
            if ($e->code & $bit) {
                $kinds[] = $kind;
            }
        }
        if ($kinds === [] || ($e->code & ~63) !== 0) {
            $this->page->decidePermission($e->request, PermissionDecision::Deny);
            return;
        }
        $this->permissionToken = $e->request;
        $weak = WeakReference::create($this);
        App::go(static function () use ($weak, $e, $kinds): void {
            $self = $weak->get();
            if (
                $self === null
                || $self->closed
                || $self->permissionToken !== $e->request
                || !$self->page->permissionPending($e->request)
            ) {
                return;
            }
            $decision = PermissionDecision::Deny;
            try {
                $answer = $self->onPermission?->__invoke($kinds, $e->url);
                $decision = $answer instanceof PermissionDecision
                    ? $answer
                    : ($answer === true ? PermissionDecision::Allow : PermissionDecision::Deny);
            } catch (\Throwable) {
                Logger::warn('Chromium permission decision handler failed', 'chromium');
            }
            if ($self->closed || $self->permissionToken !== $e->request) {
                return;
            }
            $self->permissionToken = 0;
            if (!$self->page->decidePermission($e->request, $decision)) {
                Logger::debug('Chromium stale permission answer discarded', 'chromium');
            }
        });
    }

    public function setPermissionRequests(bool $enabled): void
    {
        if (!$enabled) {
            $this->permissionToken = 0;
        }
        if (!$this->closed && !$this->page->setPermissionRequests($enabled)) {
            throw new RuntimeException('Chromium permission policy refused');
        }
    }

    private function downloadRequested(PageEvent $e): void
    {
        $name = Download::fileName($e->text);
        try {
            $this->onDownloadProgress?->__invoke(
                new DownloadProgress(
                    $e->request,
                    DownloadStatus::AwaitingDestination,
                    $e->url,
                    suggestedName: $name,
                    total: $e->total,
                ),
            );
        } catch (\Throwable $error) {
            Logger::warn('Chromium download request listener failed', 'chromium');
            $this->page->decideDownload($e->request, null);
            return;
        }
        $weak = WeakReference::create($this);
        // A save panel can suspend a fiber. Never nest the CEF pump or call
        // PHP from the native download callback; the native decision is kept.
        App::go(static function () use ($weak, $e, $name): void {
            $self = $weak->get();
            if ($self === null || $self->closed) {
                return;
            }
            $path = null;
            try {
                $path = $self->onDownload?->__invoke($e->url, $name);
            } catch (\Throwable $error) {
                Logger::warn('Chromium download destination decision failed', 'chromium');
            }
            if ($self->closed) {
                return;
            }
            try {
                $self->page->decideDownload($e->request, $path);
            } catch (\Throwable $error) {
                Logger::warn('Chromium download destination refused', 'chromium');
                $self->page->decideDownload($e->request, null);
            }
        });
    }

    public function setDownloadRequests(bool $enabled): void
    {
        if (!$this->closed && !$this->page->setDownloadRequests($enabled)) {
            throw new RuntimeException('Chromium download request policy refused');
        }
    }

    public function downloadURL(string $url): void
    {
        if ($this->closed || !$this->page->downloadURL($url)) {
            throw new RuntimeException('Chromium download refused: the page takes no download requests, or is closing');
        }
    }

    public function setFaviconRequests(bool $enabled): void
    {
        if (!$this->closed && !$this->page->setFaviconRequests($enabled)) {
            throw new RuntimeException('Chromium favicon request policy refused');
        }
    }

    /** The color along the page's top edge, told as it changes (onTopColor, #rrggbb), read from the drawn page at most once a second. */
    /** While audibleChanged has a listener: the page tells whether it plays sound. */
    public function setAudibleRequests(bool $enabled): void
    {
        if (!$this->closed && !$this->page->setAudibleRequests($enabled)) {
            throw new RuntimeException('Chromium audible requests refused');
        }
        if (!$enabled) {
            $this->audible = false;
        }
    }

    public function setTopColorRequests(bool $enabled): void
    {
        if (!$this->closed && !$this->page->setTopColorRequests($enabled)) {
            throw new RuntimeException('Chromium top color requests refused');
        }
    }

    public function controlDownload(int $id, int $action): bool
    {
        return !$this->closed && $this->page->controlDownload($id, $action);
    }

    public function sitePermissions(string $url): array
    {
        if ($this->closed) {
            throw new RuntimeException('Chromium page is closed');
        }
        return $this->page->sitePermissions($url);
    }

    public function resetSitePermissions(string $url): void
    {
        if ($this->closed || !$this->page->resetSitePermissions($url)) {
            throw new RuntimeException('Chromium site permission reset refused');
        }
        $this->permissionToken = 0;
    }

    /** One origin clear at a time; result delivered outside native callbacks. */
    public function clearSiteData(string $url, Closure $completion): void
    {
        if ($this->closed || $this->siteDataCompletion !== null) {
            throw new RuntimeException('Chromium site data operation unavailable or pending');
        }
        $request = ++$this->siteDataRequest;
        if (!$this->page->clearSiteData($url, $request)) {
            throw new RuntimeException('Chromium site data clear refused (site changed or operation pending)');
        }
        $this->siteDataCompletion = $completion;
        $weak = WeakReference::create($this);
        App::after(15, static function () use ($weak, $request): void {
            $self = $weak->get();
            if ($self !== null && $self->siteDataRequest === $request) {
                $self->finishSiteData(false);
            }
        });
    }

    private function finishSiteData(bool $ok): void
    {
        $completion = $this->siteDataCompletion;
        $this->siteDataCompletion = null;
        $completion?->__invoke($ok);
    }

    private function unsupported(string $operation): never
    {
        throw new Unsupported("Chromium preview does not support $operation yet");
    }

    public function handle(): mixed
    {
        return $this->page->nativeClipView();
    }

    public function setPictureInPictureRequests(bool $enabled): void
    {
        if (!$this->closed && !$this->page->setPictureInPictureRequests($enabled)) {
            throw new RuntimeException('Chromium picture in picture request policy refused');
        }
    }

    public function setWindowOpenRequests(bool $enabled): void
    {
        if (!$this->closed && !$this->page->setWindowOpenRequests($enabled)) {
            throw new RuntimeException('Chromium window open policy refused');
        }
    }

    public function setTabRequests(bool $enabled): void
    {
        if (!$this->closed && !$this->page->setTabRequests($enabled)) {
            throw new RuntimeException('Chromium tab request policy refused');
        }
    }

    public function loadURL(string $url): void
    {
        if (!$this->page->load($url)) {
            throw new RuntimeException('Chromium navigation refused');
        }
    }

    public function loadHTML(string $html, string $baseURL = ''): void
    {
        if ($baseURL !== '') {
            $this->unsupported('HTML base URL');
        }
        $this->loadURL('data:text/html;charset=utf-8,' . rawurlencode($html));
    }

    public function url(): string
    {
        return $this->page->url();
    }

    public function isLoading(): bool
    {
        return $this->page->isLoading();
    }

    public function canGoBack(): bool
    {
        return $this->page->canGoBack();
    }

    public function canGoForward(): bool
    {
        return $this->page->canGoForward();
    }

    public function goBack(): void
    {
        if (!$this->page->goBack()) {
            throw new RuntimeException('Chromium back refused');
        }
    }

    public function goForward(): void
    {
        if (!$this->page->goForward()) {
            throw new RuntimeException('Chromium forward refused');
        }
    }

    public function reload(bool $ignoreCache): void
    {
        if (!$this->page->reload($ignoreCache)) {
            throw new RuntimeException('Chromium reload refused');
        }
    }

    public function close(): void
    {
        if ($this->closed) {
            return;
        }
        $this->closed = true;
        $this->permissionToken = 0;
        $this->authToken = 0;
        $this->fileSelectionToken = 0;
        if (($completion = $this->siteDataCompletion) !== null) {
            $this->siteDataCompletion = null;
            App::later(static fn() => $completion(false));
        }
        $window = $this->window->get();
        $window?->chromiumPageClosing();
        Runtime::current()->closePage($this->page, static fn() => $window?->chromiumPageClosed());
        foreach (get_object_vars($this) as $name => $value) {
            if ($value instanceof Closure) {
                $this->$name = null;
            }
        }
    }

    public function openDevTools(): void
    {
        if (!$this->closed && !$this->page->openDevTools()) {
            throw new RuntimeException('Chromium DevTools open refused');
        }
    }

    public function closeDevTools(): void
    {
        if (!$this->closed) {
            $this->page->closeDevTools();
        }
    }

    public function isDevToolsOpened(): bool
    {
        return !$this->closed && $this->page->isDevToolsOpened();
    }

    public function setUserScripts(array $scripts): void
    {
        $this->unsupported('user scripts');
    }

    public function setContentRules(array $lists): void
    {
        $this->unsupported('content rules');
    }

    public function isAudible(): bool
    {
        return !$this->closed && $this->audible;
    }

    public function setAudioMuted(bool $muted): void
    {
        if (!$this->closed) {
            $this->page->setAudioMuted($muted);
        }
    }

    public function isAudioMuted(): bool
    {
        return !$this->closed && $this->page->isAudioMuted();
    }

    public function captureState(int $kind): int
    {
        $this->unsupported('capture state');
    }

    public function setCaptureState(int $kind, int $state): void
    {
        $this->unsupported('capture state');
    }

    public function processID(): int
    {
        $this->unsupported('renderer process ID');
    }

    public function sessionState(): string
    {
        $this->unsupported('session state');
    }

    public function restoreSessionState(string $state): bool
    {
        $this->unsupported('session restore');
    }

    public function stop(): void
    {
        if (!$this->page->stop()) {
            throw new RuntimeException('Chromium stop refused');
        }
    }

    public function findAsync(string $text, Closure $completion, FindOptions $opts): void
    {
        $text = str_replace("\r", '', $text); // Chromium removes carriage returns
        if (str_contains($text, "\0") || preg_match('//u', $text) !== 1) {
            throw new \InvalidArgumentException('Find text must be UTF-8 without NUL');
        }
        if ($text === '') {
            $this->stopFind();
            $completion(new FindResult());
            return;
        }
        $next = $opts->findNext && $this->findText === $text && $this->findCase === $opts->matchCase;
        if ($next && $this->findCompletion !== null) {
            throw new \LogicException('Wait for the current Chromium find result before advancing');
        }
        $this->findCompletion = $completion;
        $this->findText = $text;
        $this->findCase = $opts->matchCase;
        $this->findActivation = $next ? null : clone $opts;
        if (!$this->page->find($text, $opts, $next, ++$this->findRequest)) {
            $this->findCompletion = null;
            $this->findText = null;
            $this->findActivation = null;
            throw new RuntimeException('Chromium find refused');
        }
    }

    public function stopFind(): void
    {
        $this->findCompletion = null;
        $this->findText = null;
        $this->findActivation = null;
        if (!$this->page->stopFind()) {
            throw new RuntimeException('Chromium stop find refused');
        }
    }

    public function zoomStep(int $direction): void
    {
        if (!$this->page->zoomStep($direction)) {
            throw new RuntimeException('Chromium zoom command refused');
        }
    }

    public function setZoom(float $f): void
    {
        if (!$this->page->setZoom($f)) {
            throw new RuntimeException('Chromium zoom refused');
        }
    }

    public function zoom(): float
    {
        return $this->page->zoom();
    }

    public function setUserAgent(string $ua): void
    {
        $this->unsupported('user agent override');
    }

    public function userAgent(): string
    {
        $this->unsupported('user agent query');
    }

    public function loadFile(string $path, string $readAccessDir): void
    {
        $this->unsupported('local file access');
    }

    public function callAsync(string $body, Closure $done): void
    {
        $this->unsupported('PHP JavaScript evaluation');
    }

    public function capture(Closure $done): void
    {
        $this->unsupported('capture');
    }

    public function print($window): void
    {
        if (!$this->closed && !$this->page->printPage()) {
            throw new RuntimeException('Chromium print refused');
        }
    }

    public function applyStyle(string $styleId, string $css): void
    {
        if (!$this->closed) {
            $this->page->applyStyle($styleId, $css);
        }
    }

    public function captureToFile(string $path): bool
    {
        return !$this->closed && $this->page->capturePng($path);
    }

    /** @param Closure(?bool):void $completion */
    public function installWebStoreExtension(string $id, Closure $completion): bool
    {
        if ($this->closed || $this->webStoreCompletion !== null || preg_match('/^[a-p]{32}$/D', $id) !== 1) {
            return false;
        }
        $this->webStoreCompletion = $completion;
        if ($this->page->installWebStoreExtension($id)) {
            return true;
        }
        $this->webStoreCompletion = null;
        return false;
    }

    public function clearCookies(string $url = ''): bool
    {
        return !$this->closed && $this->page->clearCookies($url);
    }

    public function deleteCookie(string $url, string $name): bool
    {
        return !$this->closed && $this->page->deleteCookie($url, $name);
    }

    public function fetchCookies(string $url): bool
    {
        return !$this->closed && $this->page->fetchCookies($url);
    }

    public function cookiesJson(): string
    {
        return $this->closed ? '[]' : $this->page->cookiesJson();
    }

    public function navigationHistoryJson(): string
    {
        return $this->closed ? '{"index":-1,"entries":[]}' : $this->page->navigationHistory();
    }

    public function setZapMode(bool $enabled): bool
    {
        return !$this->closed && $this->page->setZapMode($enabled);
    }

    public function mediaControl(int $action): bool
    {
        return !$this->closed && $this->page->mediaControl($action);
    }

    public function printToPDF(
        $window,
        float $width,
        float $height,
        bool $landscape,
        array $margins,
        bool $background,
        Closure $done,
    ): void {
        $this->unsupported('PDF');
    }

    public function allowsPictureInPicture(): ?bool
    {
        return false;
    }

    public function togglePictureInPicture(string $script): void
    {
        if (!$this->closed && !$this->page->pictureInPicture($script)) {
            throw new \RuntimeException('Chromium did not take the picture in picture request');
        }
    }

    public function pictureInPictureActive(): bool
    {
        return $this->pipActive;
    }

    public function leavingPage(bool $pip): void
    {
        if ($pip) {
            $this->unsupported('picture in picture');
        }
    }

    public function evaluate(string $js, $completion = null): void
    {
        $this->unsupported('PHP JavaScript evaluation');
    }

    public function deliver(array $message): void
    {
        $this->unsupported('PHP bridge');
    }

    public function showContextMenu($menu, $event, Closure $listen): void
    {
        $this->unsupported('context menu customization');
    }
}
