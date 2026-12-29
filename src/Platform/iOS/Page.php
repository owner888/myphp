<?php

declare(strict_types=1);

namespace MyPHP\Platform\iOS;

use Closure;
use MyPHP\App;
use MyPHP\{DownloadProgress, DownloadStatus};
use MyPHP\FindOptions;
use MyPHP\FindResult;
use MyPHP\Native\iOS;
use MyPHP\Platform;

/**
 * iOS system WebView page via WKWebView over WebKit.framework.
 */
final class Page implements Platform\Page
{
    /** @var array<int, self> */
    private static array $pages = [];
    public int $scene = 0;

    public static function owner(int $pageId): int
    {
        return self::$pages[$pageId]->scene ?? 0;
    }

    private const EXPORT_LIMIT = 256 * 1024 * 1024;

    private static int $nextId = 1;
    private static int $nextCallId = 1;

    public readonly int $id;
    private bool $closed = false;
    private bool $terminated = false;
    private int $processGeneration = 0;
    private string $url = '';
    private bool $loading = false;
    private bool $back = false;
    private bool $forward = false;
    private int $findTicket = 0;
    private ?Closure $findCompletion = null;

    /** @var ?Closure(): ?string The committed fixture, never a provisional request. */
    public ?Closure $htmlForReload = null;

    public ?Closure $onLoading = null;
    public ?Closure $onAddress = null;

    /** @var ?Closure(string): void */
    public ?Closure $onMessage = null;
    public ?Closure $onNavigate = null;
    public ?Closure $onCommit = null;
    public ?Closure $onFinish = null;
    public ?Closure $onFail = null;
    public ?Closure $onGone = null;
    public ?Closure $onMouseDown = null;
    public ?Closure $onBlockedLink = null;
    public ?Closure $onLinkAction = null;
    public ?Closure $onDownloadLink = null;
    public ?Closure $onExport = null;
    public ?Closure $onDownloadProgress = null;
    private ?DownloadProgress $transfer = null;
    private array $capture = [0, 0];
    public ?Closure $onSecurity = null;
    public ?Closure $onFavicon = null;
    public ?Closure $onTitle = null;
    public ?Closure $onChange = null;
    public ?Closure $onOpen = null;
    public ?Closure $onClosedByPage = null;
    public ?Closure $onPanel = null;
    public ?Closure $onContextMenu = null;
    public ?Closure $onPermission = null;
    public ?Closure $onDownload = null;
    public ?Closure $onDownloadDone = null;
    public ?Closure $onScheme = null;
    public ?Closure $onSchemeDownload = null;
    public ?Closure $onAuth = null;
    public ?Closure $onCertificate = null;
    public mixed $scrollTo = null;

    public function __construct(
        ?Closure $onMessage = null,
        array $scripts = [],
        private readonly bool $isolated = false,
        float $zoom = 1.0,
        bool $scriptless = false,
        EphemeralStore|NamedStore|null $store = null,
        bool $allowsFileUploads = false,
        bool $swipeNavigation = false,
        bool $swipeNavigationHost = false,
        bool $allowsCrossOriginRedirects = false,
        bool $allowsFormReturn = false,
        int $formReturnLimit = 1,
        bool $allowsCrossOriginFrames = false,
        bool $allowsSameOriginDownloadRedirects = false,
    ) {
        if ($allowsFileUploads && !$isolated) {
            throw new Platform\Unsupported('File upload requires isolation');
        }
        if ($store !== null && !$isolated) {
            throw new Platform\Unsupported('Website sessions require isolation');
        }
        $storeId = $store?->bind($scriptless);
        if ($scriptless && !$isolated) {
            throw new Platform\Unsupported('Scriptless pages require isolation');
        }
        if ($isolated && ($onMessage !== null || $scripts !== [])) {
            throw new Platform\Unsupported('Isolated iOS pages have no script bridge');
        }
        $this->id = self::$nextId++;
        $this->onMessage = $onMessage;
        self::$pages[$this->id] = $this;

        if (is_string($storeId)) {
            if (!iOS::ffi()->myphp_ios_create_named_page($this->id, (int) $scriptless, $storeId)) {
                unset(self::$pages[$this->id]);
                throw new Platform\Unsupported('Named iOS website store unavailable');
            }
        } elseif ($storeId !== null) {
            iOS::ffi()->myphp_ios_create_session_page($this->id, (int) $scriptless, $storeId);
        } elseif ($scriptless) {
            iOS::ffi()->myphp_ios_create_scriptless_page($this->id);
        } else {
            iOS::ffi()->myphp_ios_create_page($this->id, (int) $isolated);
        }
        if ($allowsFileUploads) {
            iOS::ffi()->myphp_ios_enable_file_uploads($this->id);
        }
        if ($isolated && $allowsSameOriginDownloadRedirects) {
            iOS::ffi()->myphp_ios_allow_download_redirects($this->id);
        }
        if ($isolated && $allowsCrossOriginFrames) {
            iOS::ffi()->myphp_ios_allow_cross_frames($this->id);
        }
        if ($isolated && $allowsCrossOriginRedirects) {
            iOS::ffi()->myphp_ios_allow_cross_redirects($this->id);
            if ($allowsFormReturn) {
                iOS::ffi()->myphp_ios_allow_form_return($this->id);
                if ($formReturnLimit > 1) {
                    iOS::ffi()->myphp_ios_form_return_limit($this->id, $formReturnLimit);
                }
            }
        }
        if ($isolated && $swipeNavigation) {
            iOS::ffi()->myphp_ios_enable_history_swipes($this->id);
            if ($swipeNavigationHost) {
                iOS::ffi()->myphp_ios_show_history_hosts($this->id);
            }
        }
        if ($zoom > 0 && is_finite($zoom) && $zoom !== 1.0) {
            $this->setZoom($zoom);
        }
        if ($scripts !== []) {
            $this->setUserScripts($scripts);
        }
    }

    /** Native events are marked by the launcher, never by a field in script-controlled JSON. */
    public static function dispatch(int $pageId, bool $native, string $message): void
    {
        $page = self::$pages[$pageId] ?? null;
        if ($page === null) {
            return;
        }
        if (!$native) {
            if (!$page->isolated) {
                $page->onMessage?->__invoke($message);
            }
            return;
        }
        $event = json_decode($message, true, flags: JSON_THROW_ON_ERROR);
        if ($event[0] === 'state') {
            [, $page->loading, $page->back, $page->forward] = $event;
            $page->onLoading?->__invoke($page->loading, $page->back, $page->forward);
            return;
        }
        if (!$page->isolated) {
            return;
        }
        switch ($event[0]) {
            case 'favicon':
                if (!$page->terminated && $page->url === $event[1] && strlen($event[2]) <= 16384) {
                    $png = base64_decode($event[2], true);
                    if ($png !== false && str_starts_with($png, "\x89PNG\r\n\x1a\n")) {
                        $page->onFavicon?->__invoke($event[1], $png);
                    }
                }
                break;
            case 'security':
                if (!$page->terminated && $page->url === $event[1]) {
                    $page->onSecurity?->__invoke($event[1], $event[2]);
                }
                break;
            case 'downloadLink':
                if ($page->isolated && !$page->terminated && $page->url === $event[1]) {
                    $page->onDownloadLink?->__invoke($event[2]);
                }
                break;
            case 'capture':
                if (
                    !$page->terminated
                    && in_array($event[1] ?? null, [0, 1, 2], true)
                    && in_array($event[2] ?? null, [0, 1, 2], true)
                ) {
                    $page->capture = [$event[1], $event[2]];
                    $page->onChange?->__invoke('cameraCaptureState');
                }
                break;
            case 'transfer':
                $page->transferChanged($event);
                break;
            case 'export':
                if ($page->isolated && in_array($event[1], ['saved', 'cancel', 'fail', 'deferred'], true)) {
                    if (
                        $event[1] === 'saved'
                        && is_string($event[2] ?? null)
                        && preg_match('/^Download\.(pdf|png|jpg|txt|zip|bin)$/D', $event[2])
                        && is_int($event[3] ?? null)
                        && $event[3] > 0
                        && $event[3] <= self::EXPORT_LIMIT
                    ) {
                        $page->onExport?->__invoke('saved', $event[2], $event[3]);
                    } else {
                        $page->onExport?->__invoke($event[1]);
                    }
                }
                break;
            case 'linkAction':
                if (
                    !$page->terminated
                    && !$page->loading
                    && $page->isolated
                    && $page->url === ($event[1] ?? null)
                    && is_string($event[2] ?? null)
                    && strlen($event[2]) <= 4096
                    && str_starts_with($event[2], 'https://')
                    && in_array($event[3] ?? null, ['open', 'new', 'background', 'copy', 'download'], true)
                ) {
                    $page->onLinkAction?->__invoke($event[2], $event[3]);
                }
                break;
            case 'blockedLink':
                if (!$page->terminated && $page->url === $event[1]) {
                    $page->onBlockedLink?->__invoke($event[2], $event[3]);
                }
                break;
            case 'press':
                if (!$page->terminated) {
                    $page->onMouseDown?->__invoke();
                }
                break;
            case 'policy':
                $allow = false;
                $html = null;
                try {
                    $html = $event[4] ? $page->htmlForReload?->__invoke() : null;
                    if ($html === null) {
                        // Native-only: pinned redirect or exact host history traversal.
                        $nativeTarget = ($event[5] ?? false) || ($event[6] ?? false);
                        $allow =
                            $page->onNavigate?->__invoke($event[2], $event[3], $event[4], false, $nativeTarget)
                            === true;
                    }
                } finally {
                    iOS::ffi()->myphp_ios_resolve_navigation(
                        $pageId,
                        $event[1],
                        (int) ($allow && !$page->closed),
                        $page->closed ? null : $html,
                    );
                }
                break;
            case 'find':
                if ($event[1] === $page->findTicket && $page->findCompletion !== null) {
                    $done = $page->findCompletion;
                    $page->findCompletion = null;
                    $done(new FindResult($event[2], $event[3]));
                }
                break;
            case 'commit':
                $page->terminated = false;
                $page->findCompletion = null;
                $page->url = $event[1];
                $page->onCommit?->__invoke($page->url);
                break;
            case 'address':
                $page->url = $event[1];
                $page->onAddress?->__invoke($page->url);
                break;
            case 'title':
                $page->onTitle?->__invoke($event[1]);
                break;
            case 'finish':
                $page->onFinish?->__invoke();
                break;
            case 'fail':
                $page->onFail?->__invoke($event[1], $event[2], $event[3], $event[4] ?? null);
                break;
            case 'gone':
                $page->capture = [0, 0];
                $page->onChange?->__invoke('cameraCaptureState');
                $page->transfer = null;
                ++$page->processGeneration;
                $page->terminated = true;
                $page->findCompletion = null;
                if ($page->loading) {
                    $page->loading = false;
                    $page->onLoading?->__invoke(false, $page->back, $page->forward);
                }
                if (!$page->closed) {
                    $page->onGone?->__invoke('terminated');
                }
                break;
        }
    }

    public function handle(): mixed
    {
        return $this->id;
    }

    public function openDevTools(): void {}

    public function closeDevTools(): void {}

    public function isDevToolsOpened(): bool
    {
        return false;
    }

    public function setUserScripts(array $scripts): void
    {
        if ($this->closed || $this->isolated) {
            return;
        }
        $f = iOS::ffi();
        $n = count($scripts);
        if ($n === 0) {
            $f->myphp_ios_set_user_scripts($this->id, null, null, 0);
            return;
        }
        $arr = $f->new("char*[$n]");
        $frames = $f->new("int[$n]");
        $keep = [];
        foreach ($scripts as $i => $s) {
            [$src, $all] = is_array($s) ? [$s[0], $s[1]] : [$s, false];
            $keep[] = $buf = $f->new('char[' . (strlen($src) + 1) . ']');
            \FFI::memcpy($buf, $src, strlen($src));
            $arr[$i] = $f->cast('char*', \FFI::addr($buf));
            $frames[$i] = $all ? 1 : 0;
        }
        $f->myphp_ios_set_user_scripts($this->id, \FFI::addr($arr[0]), \FFI::addr($frames[0]), $n);
    }

    public function setContentRules(array $lists): void
    {
        if ($this->closed) {
            return;
        }
        foreach ($lists as $list) {
            if (!$list instanceof ContentRuleList) {
                throw new \InvalidArgumentException('Expected a compiled iOS WebKit rule list');
            }
        }
        $ffi = iOS::ffi();
        $count = count($lists);
        $tickets = $count ? $ffi->new("int[$count]") : null;
        foreach ($lists as $i => $list) {
            $tickets[$i] = $list->handle;
        }
        if (!$ffi->myphp_ios_set_content_rules($this->id, $tickets, $count)) {
            throw new \RuntimeException('Cannot install an unavailable WebKit rule list');
        }
    }

    public function isAudible(): bool
    {
        return false;
    }

    public function setAudioMuted(bool $muted): void {}

    public function isAudioMuted(): bool
    {
        return false;
    }

    public function captureState(int $kind): int
    {
        return $this->capture[$kind] ?? 0;
    }

    public function setCaptureState(int $kind, int $state): void
    {
        if ($this->isolated && !$this->closed && $state === 0 && ($kind === 0 || $kind === 1)) {
            iOS::ffi()->myphp_ios_stop_capture($this->id, $kind);
        }
    }

    public function certificateChain(): array
    {
        if (
            !$this->isolated
            || $this->closed
            || $this->terminated
            || $this->loading
            || !str_starts_with($this->url, 'https://')
        ) {
            return [];
        }
        $ffi = iOS::ffi();
        $ptr = $ffi->myphp_ios_certificate_chain($this->id, $this->url);
        if ($ptr === null) {
            return [];
        }
        try {
            return json_decode(\FFI::string($ptr), true, 4, JSON_THROW_ON_ERROR);
        } finally {
            $ffi->myphp_ios_free_string($ptr);
        }
    }

    public function mediaCapturePrompts(): ?array
    {
        if (
            !$this->isolated
            || $this->closed
            || $this->terminated
            || $this->loading
            || !str_starts_with($this->url, 'https://')
        ) {
            return null;
        }
        $ffi = iOS::ffi();
        $mask = $ffi->new('int');
        $token = $ffi->myphp_ios_media_context($this->id, $this->url, \FFI::addr($mask));
        return (
            $token > 0
                ? [
                    'context' => $token,
                    'camera' => (bool) ($mask->cdata & 1),
                    'microphone' => (bool) ($mask->cdata & 2),
                ] : null
        );
    }

    public function popupContext(): int
    {
        if (!$this->isolated || $this->closed || $this->url === '' || str_contains($this->url, "\0")) {
            return 0;
        }
        return iOS::ffi()->myphp_ios_popup_context($this->id, $this->url);
    }

    public function allowNextSameOriginPopup(int $context): bool
    {
        return (
            $this->isolated
            && !$this->closed
            && $context > 0
            && $context <= 2147483647
            && (bool) iOS::ffi()->myphp_ios_allow_popup($this->id, $context)
        );
    }

    public function setWebsiteContentModes(array $modes): bool
    {
        if (!$this->isolated || $this->closed || count($modes) > 64) {
            return false;
        }
        foreach ($modes as $host => $mode) {
            if (
                !is_string($host)
                || !preg_match('/^[a-z0-9.-]+\.[a-z][a-z-]+$/D', $host)
                || !filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
                || !in_array($mode, ['desktop', 'mobile'], true)
            ) {
                return false;
            }
        }
        iOS::ffi()->myphp_ios_content_modes($this->id, json_encode((object) $modes, JSON_THROW_ON_ERROR));
        return true;
    }

    public function setLinkMenu(
        string $open,
        string $newTab,
        string $background,
        string $copy,
        ?string $download = null,
    ): bool {
        if (!$this->isolated || $this->closed) {
            return false;
        }
        $labels = [$open, $newTab, $background, $copy];
        if ($download !== null) {
            $labels[] = $download;
        }
        foreach ($labels as $label) {
            if (
                trim($label) === ''
                || strlen($label) > 256
                || str_contains($label, "\0")
                || !preg_match('//u', $label)
            ) {
                return false;
            }
        }
        if (count(array_unique(array_map('trim', $labels))) !== count($labels)) {
            return false;
        }
        iOS::ffi()->myphp_ios_link_menu($this->id, $open, $newTab, $background, $copy);
        if ($download !== null) {
            iOS::ffi()->myphp_ios_link_download_label($this->id, $download);
        }
        return true;
    }

    public function setFormResubmissionPrompt(string $message, string $cancel, string $send): bool
    {
        if (!$this->isolated || $this->closed || trim($cancel) === trim($send)) {
            return false;
        }
        foreach ([$message, $cancel, $send] as $text) {
            if (trim($text) === '' || strlen($text) > 2048 || str_contains($text, "\0") || !preg_match('//u', $text)) {
                return false;
            }
        }
        iOS::ffi()->myphp_ios_repost_prompt($this->id, $message, $cancel, $send);
        return true;
    }

    public function setMediaCapturePrompts(int $context, bool $camera, bool $microphone): bool
    {
        return (
            $this->isolated
            && !$this->closed
            && !$this->terminated
            && $context > 0
            && $context <= 2147483647
            && iOS::ffi()->myphp_ios_change_media($this->id, $context, (int) $camera | ((int) $microphone << 1)) !== 0
        );
    }

    public function processID(): int
    {
        return getmypid();
    }

    public function sessionState(): string
    {
        return '';
    }

    public function restoreSessionState(string $state): bool
    {
        return false;
    }

    /** Commands match the launcher's myphp_ios_navigate switch. */
    public function setFaviconRequests(bool $enabled): void
    {
        if (!$this->closed && $this->isolated) {
            iOS::ffi()->myphp_ios_favicon_requests($this->id, (int) $enabled);
        }
    }

    private function navigate(int $action): void
    {
        if (!$this->closed) {
            iOS::ffi()->myphp_ios_navigate($this->id, $action);
        }
    }

    public function reload(bool $ignoreCache): void
    {
        // After process loss WebKit has no history item for base-less HTML
        // and reload() may never ask for policy. Only replay a committed source.
        if ($this->terminated && !$this->closed && ($html = $this->htmlForReload?->__invoke()) !== null) {
            $this->loadHTML($html);
            return;
        }
        $this->navigate($ignoreCache ? 4 : 3);
    }

    public function stop(): void
    {
        $this->navigate(5);
    }

    public function goBack(): void
    {
        $this->navigate(1);
    }

    public function goForward(): void
    {
        $this->navigate(2);
    }

    public function canGoBack(): bool
    {
        return !$this->closed && $this->back;
    }

    public function canGoForward(): bool
    {
        return !$this->closed && $this->forward;
    }

    public function isLoading(): bool
    {
        return !$this->closed && $this->loading;
    }

    public function findAsync(string $text, Closure $completion, FindOptions $opts): void
    {
        if ($this->closed) {
            throw new \RuntimeException('myphp: the page is gone');
        }
        if (str_contains($text, "\0") || preg_match('//u', $text) !== 1) {
            throw new \InvalidArgumentException('Find text must be UTF-8 without NUL');
        }
        if ($text === '') {
            $this->stopFind();
            $completion(new FindResult());
            return;
        }
        if ($opts->findNext && $this->findCompletion !== null) {
            throw new \LogicException('Wait for the current WebKit find result before advancing');
        }
        $this->findCompletion = null;
        if (!iOS::ffi()->myphp_ios_find(
            $this->id,
            ++$this->findTicket,
            $text,
            (int) $opts->matchCase,
            (int) $opts->backward,
            (int) $opts->findNext,
        )) {
            throw new Platform\Unsupported('No searchable WebKit document');
        }
        $this->findCompletion = $completion;
    }

    public function stopFind(): void
    {
        $this->findCompletion = null;
        if (!$this->closed) {
            iOS::ffi()->myphp_ios_stop_find($this->id);
        }
    }

    public function setZoom(float $f): void
    {
        if (!is_finite($f) || $f <= 0) {
            throw new \InvalidArgumentException('myphp: the zoom factor must be finite and positive');
        }
        if (!$this->closed) {
            iOS::ffi()->myphp_ios_set_page_zoom($this->id, $f);
        }
    }

    public function zoom(): float
    {
        return $this->closed ? 1.0 : iOS::ffi()->myphp_ios_page_zoom($this->id);
    }

    public function setUserAgent(string $ua): void {}

    public function userAgent(): string
    {
        return '';
    }

    public function loadFile(string $path, string $readAccessDir): void
    {
        $this->loadURL('file://' . $path);
    }

    public function callAsync(string $body, Closure $done): void
    {
        if ($this->closed) {
            $done(null, 'myphp: the page is gone');
            return;
        }
        if ($this->terminated) {
            $done(null, 'myphp: the web content process terminated');
            return;
        }
        if (\Fiber::getCurrent() === null) {
            App::go(fn() => $this->callAsync($body, $done));
            return;
        }
        $f = iOS::ffi();
        $generation = $this->processGeneration;
        $callId = self::$nextCallId++;
        $f->myphp_ios_call_async($this->id, $body, $callId);
        $this->awaitReply($callId, $generation, $done);
    }

    /** @return list<string> */
    public function articleParagraphs(string $confirmedURL): array
    {
        if (
            !$this->isolated
            || $this->closed
            || $this->terminated
            || $confirmedURL !== $this->url
            || !str_starts_with($confirmedURL, 'https://')
            || str_contains($confirmedURL, "\0")
        ) {
            return [];
        }
        \MyPHP\RunLoop::task();
        $callId = self::$nextCallId++;
        $generation = $this->processGeneration;
        if (!iOS::ffi()->myphp_ios_article($this->id, $confirmedURL, $callId)) {
            return [];
        }
        $rows = [];
        $this->awaitReply($callId, $generation, static function (?string $value, ?string $error) use (&$rows): void {
            if ($error === null && $value) {
                $rows = json_decode($value, true, 3, JSON_INVALID_UTF8_SUBSTITUTE);
            }
        });
        return (
            is_array($rows)
            && array_is_list($rows)
            && count($rows) <= 512
            && array_all($rows, static fn($row) => is_string($row))
                ? $rows
                : []
        );
    }

    public function viewportThumbnail(string $confirmedURL): ?string
    {
        if (
            !$this->isolated
            || $this->closed
            || $this->terminated
            || $confirmedURL !== $this->url
            || !str_starts_with($confirmedURL, 'https://')
            || str_contains($confirmedURL, "\0")
        ) {
            return null;
        }
        \MyPHP\RunLoop::task();
        $callId = self::$nextCallId++;
        $generation = $this->processGeneration;
        if (!iOS::ffi()->myphp_ios_thumbnail($this->id, $confirmedURL, $callId)) {
            return null;
        }
        $jpeg = null;
        $this->awaitReply($callId, $generation, static function (?string $value, ?string $error) use (&$jpeg): void {
            if ($error === null && $value && strlen($value) <= 131072) {
                $jpeg = base64_decode($value, true) ?: null;
            }
        });
        return $jpeg;
    }

    private function awaitReply(int $callId, int $generation, Closure $done): void
    {
        $f = iOS::ffi();
        $valPtr = $f->new('char*');
        $errPtr = $f->new('char*');
        \MyPHP\RunLoop::await(function () use ($f, $callId, $valPtr, $errPtr, $generation): bool {
            return (
                $this->closed
                || $this->processGeneration !== $generation
                || $f->myphp_ios_poll_eval_result($callId, \FFI::addr($valPtr), \FFI::addr($errPtr)) > 0
            );
        });
        // RunLoop may consume the pointers and defer the Fiber resume past close.
        $val = $valPtr !== null && !\FFI::isNull($valPtr) ? \FFI::string($valPtr) : null;
        $err = $errPtr !== null && !\FFI::isNull($errPtr) ? \FFI::string($errPtr) : null;
        if ($val !== null) {
            $f->myphp_ios_free_string($valPtr);
        }
        if ($err !== null) {
            $f->myphp_ios_free_string($errPtr);
        }
        if ($this->closed) {
            $done(null, 'myphp: the page is gone');
        } elseif ($this->processGeneration !== $generation) {
            $done(null, 'myphp: the web content process terminated');
        } else {
            $done($val, $err);
        }
    }

    public function capture(Closure $done): void
    {
        $done(null, 'myphp: page capture is not supported on iOS');
    }

    public function loadHTML(string $html, string $baseURL = ''): void
    {
        if (!$this->closed) {
            if (!$this->isolated) {
                $this->url = $baseURL !== '' ? $baseURL : 'about:blank';
            } elseif ($baseURL !== '') {
                throw new Platform\Unsupported('Isolated iOS HTML has no base URL');
            }
            iOS::ffi()->myphp_ios_load_html($this->id, $html, $baseURL);
        }
    }

    public function url(): string
    {
        return $this->url;
    }

    /** @internal A null target lists groups; any other target must identify an exact group. */
    public function websiteRecords(?string $remove = null): array
    {
        if (!$this->isolated || $this->terminated || $this->closed) {
            throw new Platform\Unsupported('A live isolated iOS page is required');
        }
        if ($remove !== null && (strlen($remove) > 253 || !preg_match('/^[a-z0-9.-]+\.[a-z0-9-]+$/D', $remove))) {
            throw new \InvalidArgumentException('An exact WebKit website group is required');
        }
        \MyPHP\RunLoop::task();
        $generation = $this->processGeneration;
        $ticket = self::$nextCallId++;
        $ffi = iOS::ffi();
        $result = $ffi->new('char*');
        $ffi->myphp_ios_web_records($this->id, $ticket, $remove);
        \MyPHP\RunLoop::await(static fn() => $ffi->myphp_ios_poll_web_records($ticket, \FFI::addr($result)) !== 0);
        if (\FFI::isNull($result)) {
            throw new \RuntimeException('Missing website data reply');
        }
        try {
            $records = json_decode(\FFI::string($result), true, flags: JSON_THROW_ON_ERROR);
            if ($this->closed || $generation !== $this->processGeneration || !is_array($records)) {
                throw new \RuntimeException('Website data operation not confirmed');
            }
            return $records;
        } finally {
            $ffi->myphp_ios_free_string($result);
        }
    }

    private function transferChanged(array $event): void
    {
        if (
            $this->closed
            || $this->terminated
            || !(count($event) === 5 || count($event) === 6 && is_bool($event[5]))
            || !is_int($event[1])
            || !is_int($event[2])
            || !is_int($event[3])
            || !is_int($event[4])
        ) {
            return;
        }
        [, $id, $received, $total, $status] = $event;
        $pausable = $event[5] ?? false;
        $old = $this->transfer;
        if (
            $id <= 0
            || !in_array($status, [1, 2, 3, 4, 5], true)
            || $pausable && $status !== 1
            || ($status === 2 || $pausable) && ($received < 1 || $received >= $total)
            || $status === 2 && (!$old?->canPause || $received !== $old->received)
            || $old?->status === DownloadStatus::Paused && !in_array($status, [1, 4, 5], true)
            || $received < 0
            || $received > max(0, $total)
            || $total !== -1 && ($total < 1 || $total > self::EXPORT_LIMIT)
            || $status === 3 && $received !== $total
        ) {
            return;
        }
        if ($old?->status->active()) {
            if ($id !== $old->id || $received < $old->received || $old->total > 0 && $old->total !== $total) {
                return;
            }
        } elseif ($id <= ($old?->id ?? 0) || $status !== 1 || $received !== 0 || $total !== -1) {
            return;
        }
        $this->transfer = new DownloadProgress(
            $id,
            DownloadStatus::from($status),
            '',
            received: $received,
            total: $total,
            canPause: $pausable,
        );
        $this->onDownloadProgress?->__invoke($this->transfer);
    }

    public function deferDownload(int $id): bool
    {
        return (
            $this->isolated
            && !$this->closed
            && !$this->terminated
            && $this->transfer?->id === $id
            && $this->transfer->status === DownloadStatus::Paused
            && iOS::ffi()->myphp_ios_defer_download($this->id, $id) !== 0
        );
    }

    public function changeDownload(int $id, bool $resume): bool
    {
        return (
            $this->isolated
            && !$this->closed
            && !$this->terminated
            && $this->transfer?->id === $id
            && ($resume ? $this->transfer->status === DownloadStatus::Paused : $this->transfer->canPause)
            && iOS::ffi()->myphp_ios_control_download($this->id, $id, (int) $resume) !== 0
        );
    }

    public function cancelDownload(int $id): bool
    {
        return (
            $this->isolated
            && !$this->closed
            && !$this->terminated
            && $this->transfer?->id === $id
            && $this->transfer->status->active()
            && iOS::ffi()->myphp_ios_cancel_download($this->id, $id) !== 0
        );
    }

    public function downloadCurrentPDF(string $confirmedURL): void
    {
        if (
            !$this->isolated
            || $this->closed
            || $this->terminated
            || $confirmedURL !== $this->url
            || !str_starts_with($confirmedURL, 'https://')
            || str_contains($confirmedURL, "\0")
        ) {
            throw new Platform\Unsupported('A current isolated PDF document is required');
        }
        iOS::ffi()->myphp_ios_save_pdf($this->id, $confirmedURL);
    }

    public function downloadURL(string $url): void
    {
        if (
            !$this->isolated
            || $this->closed
            || $this->terminated
            || !str_starts_with($url, 'https://')
            || str_contains($url, "\0")
        ) {
            throw new Platform\Unsupported('Only a live isolated iOS download link can be exported');
        }
        iOS::ffi()->myphp_ios_export_download($this->id, $url);
    }

    public function loadURL(string $url): void
    {
        if (!$this->closed) {
            if (!$this->isolated) {
                $this->url = $url;
            } elseif (str_contains($url, "\0")) {
                throw new \InvalidArgumentException('A URL cannot contain a null byte');
            }
            iOS::ffi()->myphp_ios_load_url($this->id, $url);
        }
    }

    public function print($window): void
    {
        if (
            !$this->isolated
            || $this->closed
            || $this->terminated
            || !str_starts_with($this->url, 'https://')
            || !iOS::ffi()->myphp_ios_print($this->id, $this->url)
        ) {
            throw new Platform\Unsupported(
                'Printing requires an active isolated HTTPS document and an available print panel',
            );
        }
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
        $done(null, 'myphp: printToPDF is not supported on iOS');
    }

    public function allowsPictureInPicture(): ?bool
    {
        return false;
    }

    public function togglePictureInPicture(string $script): void {}

    public function pictureInPictureActive(): bool
    {
        return false;
    }

    public function leavingPage(bool $pip): void {}

    public function evaluate(string $js, $completion = null): void
    {
        if (!$this->closed && !$this->terminated) {
            iOS::ffi()->myphp_ios_eval_js($this->id, $js);
        }
    }

    public function deliver(array $message): void
    {
        $json = json_encode($message, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $script = "if(window.myphp&&window.myphp.__deliver){window.myphp.__deliver({$json});}";
        $this->evaluate($script);
    }

    public function showContextMenu($menu, $event, Closure $listen): void {}

    public function close(): void
    {
        if (!$this->closed) {
            $this->closed = true;
            unset(self::$pages[$this->id]);
            iOS::ffi()->myphp_ios_destroy_web_view($this->id);
        }
        // Every closure here is a page hook or completion. Some capture both the public
        // page and this backend. No event can target the retired ID after unregistering.
        foreach ($this as $name => $callback) {
            if ($callback instanceof Closure) {
                $this->$name = null;
            }
        }
    }
}
