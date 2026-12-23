<?php

declare(strict_types=1);

namespace MyPHP\Plugins\Chromium;

use Closure;
use FFI;
use MyPHP\App;
use RuntimeException;

/** @internal Typed ownership boundary for one native Chromium page. */
final class PageHandle
{
    private bool $released = false;
    private readonly \FFI\CData $event;
    private ?Closure $listener = null;

    /** @internal Runtime::open() creates the native entry. */
    public function __construct(
        private readonly FFI $ffi,
        public readonly int $id,
        private readonly bool $remote = false,
    ) {
        if ($id <= 0) {
            throw new RuntimeException('Invalid Chromium page handle');
        }
        $this->event = $this->ffi->new('myphp_cef_event_t');
    }

    private function activeId(): int
    {
        if ($this->released) {
            throw new RuntimeException('Chromium page handle has been released');
        }
        return $this->id;
    }

    /** Native host placement in MyPHP's flipped window points. */
    public function place(float $x, float $y, float $width, float $height): bool
    {
        return (bool) $this->ffi->myphp_cef_place($this->activeId(), $x, $y, $width, $height);
    }

    /** @param array{float,float,float,float} $frame @param array{float,float,float,float} $clip */
    public function placeClipped(array $frame, array $clip): bool
    {
        return (bool) $this->ffi->myphp_cef_place_clipped($this->activeId(), ...$frame, ...$clip);
    }

    public function nativeClipView(): mixed
    {
        return $this->ffi->myphp_cef_clip_view($this->activeId());
    }

    public function focus(): void
    {
        $this->ffi->myphp_cef_focus($this->activeId());
    }

    public function setTabRequests(bool $enabled): bool
    {
        return (bool) $this->ffi->myphp_cef_tab_requests($this->activeId(), $enabled ? 1 : 0);
    }

    public function setWindowOpenRequests(bool $enabled): bool
    {
        return (bool) $this->ffi->myphp_cef_window_open_requests($this->activeId(), $enabled ? 1 : 0);
    }

    public function setFileSelectionRequests(bool $enabled): bool
    {
        return (bool) $this->ffi->myphp_cef_file_selection_requests($this->activeId(), $enabled ? 1 : 0);
    }

    public function fileSelectionPending(int $request): bool
    {
        return (bool) $this->ffi->myphp_cef_file_selection_pending($this->activeId(), $request);
    }

    public function decideFileSelection(int $request, #[\SensitiveParameter] array $paths): bool
    {
        if (!array_is_list($paths) || count($paths) > 128) {
            $paths = [];
        }
        foreach ($paths as $path) {
            if (
                !is_string($path)
                || !str_starts_with($path, '/')
                || strlen($path) > 4096
                || str_contains($path, "\0")
            ) {
                $paths = [];
                break;
            }
        }
        $json = json_encode($paths, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        return (bool) $this->ffi->myphp_cef_decide_file_selection(
            $this->activeId(),
            $request,
            is_string($json) ? $json : '[]',
        );
    }

    public function setAuthRequests(bool $enabled): bool
    {
        return (bool) $this->ffi->myphp_cef_auth_requests($this->activeId(), $enabled ? 1 : 0);
    }

    public function setPasswordRequests(bool $enabled): bool
    {
        return (bool) $this->ffi->myphp_cef_password_requests($this->activeId(), $enabled ? 1 : 0);
    }

    public function setManagePasswordRequests(bool $enabled): bool
    {
        return (bool) $this->ffi->myphp_cef_manage_password_requests($this->activeId(), $enabled ? 1 : 0);
    }

    public function decidePassword(
        int $request,
        int $action,
        ?string $username = null,
        #[\SensitiveParameter]
        ?string $password = null,
    ): bool {
        if ($request <= 0 || $action < 0 || $action > 2) {
            return false;
        }
        if (
            $username !== null && (strlen($username) > 4096 || str_contains($username, "\0"))
            || $password !== null && (strlen($password) > 4096 || str_contains($password, "\0"))
        ) {
            return false;
        }
        return (bool) $this->ffi->myphp_cef_decide_password(
            $this->activeId(),
            $request,
            $action,
            $username,
            $password,
        );
    }

    public function authPending(int $request): bool
    {
        return (bool) $this->ffi->myphp_cef_auth_pending($this->activeId(), $request);
    }

    public function decideAuth(
        int $request,
        #[\SensitiveParameter]
        string $username,
        #[\SensitiveParameter]
        string $password,
    ): bool {
        if (
            strlen($username) > 4096
            || strlen($password) > 4096
            || str_contains($username, "\0")
            || str_contains($password, "\0")
        ) {
            return (bool) $this->ffi->myphp_cef_decide_auth($this->activeId(), $request, null, null);
        }
        return (bool) $this->ffi->myphp_cef_decide_auth($this->activeId(), $request, $username, $password);
    }

    public function setPermissionRequests(bool $enabled): bool
    {
        return (bool) $this->ffi->myphp_cef_permission_requests($this->activeId(), $enabled ? 1 : 0);
    }

    public function permissionPending(int $request): bool
    {
        return (bool) $this->ffi->myphp_cef_permission_pending($this->activeId(), $request);
    }

    public function decidePermission(int $request, \MyPHP\PermissionDecision $decision): bool
    {
        return (bool) $this->ffi->myphp_cef_decide_permission($this->activeId(), $request, $decision->value);
    }

    public function setDownloadRequests(bool $enabled): bool
    {
        return (bool) $this->ffi->myphp_cef_download_requests($this->activeId(), $enabled ? 1 : 0);
    }

    public function downloadURL(string $url): bool
    {
        $this->requireHttpURL($url);
        return (bool) $this->ffi->myphp_cef_download_url($this->activeId(), $url);
    }

    public function setFaviconRequests(bool $enabled): bool
    {
        return (bool) $this->ffi->myphp_cef_favicon_requests($this->activeId(), $enabled ? 1 : 0);
    }

    public function setPictureInPictureRequests(bool $enabled): bool
    {
        return (bool) $this->ffi->myphp_cef_picture_in_picture_requests($this->activeId(), $enabled ? 1 : 0);
    }

    public function setAudibleRequests(bool $enabled): bool
    {
        return (bool) $this->ffi->myphp_cef_audible_requests($this->activeId(), $enabled ? 1 : 0);
    }

    public function setTopColorRequests(bool $enabled): bool
    {
        return (bool) $this->ffi->myphp_cef_top_color_requests($this->activeId(), $enabled ? 1 : 0);
    }

    private function requireHttpURL(string $url): void
    {
        if (
            !Runtime::allowsDocumentURL($url, $this->remote)
            || !str_starts_with($url, 'http://') && !str_starts_with($url, 'https://')
        ) {
            throw new \InvalidArgumentException('Chromium site operation requires an HTTP(S) document URL');
        }
    }

    public function clearSiteData(string $url, int $request): bool
    {
        $this->requireHttpURL($url);
        return (bool) $this->ffi->myphp_cef_clear_site_data($this->activeId(), $url, $request);
    }

    /** @return array<string,\MyPHP\SitePermissionState> */
    public function sitePermissions(string $url): array
    {
        $this->requireHttpURL($url);
        $states = [];
        foreach ([
            1 => \MyPHP\PermissionRequest::CAMERA,
            2 => \MyPHP\PermissionRequest::MICROPHONE,
            4 => \MyPHP\PermissionRequest::GEOLOCATION,
            8 => \MyPHP\PermissionRequest::NOTIFICATIONS,
            16 => \MyPHP\PermissionRequest::LOCAL_NETWORK,
            32 => \MyPHP\PermissionRequest::LOOPBACK_NETWORK,
        ] as $bit => $kind) {
            $value = $this->ffi->myphp_cef_site_permission_state($this->activeId(), $url, $bit);
            if ($value < 0) {
                throw new RuntimeException('Chromium site permission query refused (site changed or unavailable)');
            }
            $states[$kind] = match ($value) {
                0 => \MyPHP\SitePermissionState::Default,
                1 => \MyPHP\SitePermissionState::Allow,
                2 => \MyPHP\SitePermissionState::Block,
                3 => \MyPHP\SitePermissionState::Ask,
                default => \MyPHP\SitePermissionState::Unknown,
            };
        }
        return $states;
    }

    public function resetSitePermissions(string $url): bool
    {
        $this->requireHttpURL($url);
        return (bool) $this->ffi->myphp_cef_reset_site_permissions($this->activeId(), $url);
    }

    public function decideDownload(int $id, ?string $path): bool
    {
        if ($path !== null && (str_contains($path, "\0") || !str_starts_with($path, '/'))) {
            throw new \InvalidArgumentException('Download destination must be an absolute path without NUL');
        }
        return (bool) $this->ffi->myphp_cef_download_decide($this->activeId(), $id, $path);
    }

    public function controlDownload(int $id, int $action): bool
    {
        return (bool) $this->ffi->myphp_cef_download_control($this->activeId(), $id, $action);
    }

    public function title(): string
    {
        return $this->ffi->myphp_cef_title($this->activeId());
    }

    public function url(): string
    {
        return $this->ffi->myphp_cef_url($this->activeId());
    }

    public function loadStatus(): int
    {
        return $this->ffi->myphp_cef_load_status($this->activeId());
    }

    public function loadCount(): int
    {
        return $this->ffi->myphp_cef_load_count($this->activeId());
    }

    public function isLoading(): bool
    {
        return (bool) $this->ffi->myphp_cef_is_loading($this->activeId());
    }

    public function canGoBack(): bool
    {
        return (bool) $this->ffi->myphp_cef_can_go_back($this->activeId());
    }

    public function canGoForward(): bool
    {
        return (bool) $this->ffi->myphp_cef_can_go_forward($this->activeId());
    }

    public function load(string $url): bool
    {
        if (!Runtime::allowsDocumentURL($url, $this->remote)) {
            throw new RuntimeException('Chromium preview URL is outside the enabled local fixture/HTTP(S) policy');
        }
        return (bool) $this->ffi->myphp_cef_load($this->activeId(), $url);
    }

    public function goBack(): bool
    {
        return (bool) $this->ffi->myphp_cef_go_back($this->activeId());
    }

    public function goForward(): bool
    {
        return (bool) $this->ffi->myphp_cef_go_forward($this->activeId());
    }

    public function reload(bool $ignoreCache = false): bool
    {
        return (bool) $this->ffi->myphp_cef_reload($this->activeId(), $ignoreCache ? 1 : 0);
    }

    public function stop(): bool
    {
        return (bool) $this->ffi->myphp_cef_stop($this->activeId());
    }

    // Chromium's blink/common/page/page_zoom converts a level with base 1.2;
    // Page's public API is a factor, with 1.0 meaning the default size.
    public static function zoomLevel(float $factor): float
    {
        if (!is_finite($factor) || $factor < 0.25 || $factor > 5.0) {
            throw new \InvalidArgumentException('Chromium zoom factor must be between 0.25 and 5');
        }
        return log($factor, 1.2);
    }

    public static function zoomFactor(float $level): float
    {
        return pow(1.2, $level);
    }

    public function zoomStep(int $direction): bool
    {
        return (bool) $this->ffi->myphp_cef_zoom_step($this->activeId(), $direction);
    }

    public function setZoom(float $factor): bool
    {
        return (bool) $this->ffi->myphp_cef_set_zoom_level($this->activeId(), self::zoomLevel($factor));
    }

    public function zoom(): float
    {
        return self::zoomFactor($this->ffi->myphp_cef_get_zoom_level($this->activeId()));
    }

    public function find(string $text, \MyPHP\FindOptions $opts, bool $next, int $request): bool
    {
        return (bool) $this->ffi->myphp_cef_find(
            $this->activeId(),
            $text,
            $opts->backward ? 1 : 0,
            $opts->matchCase ? 1 : 0,
            $next ? 1 : 0,
            $request,
        );
    }

    public function stopFind(): bool
    {
        return (bool) $this->ffi->myphp_cef_stop_find($this->activeId());
    }

    public function openDevTools(): bool
    {
        return (bool) $this->ffi->myphp_cef_open_devtools($this->activeId());
    }

    public function closeDevTools(): bool
    {
        return (bool) $this->ffi->myphp_cef_close_devtools($this->activeId());
    }

    public function isDevToolsOpened(): bool
    {
        return (bool) $this->ffi->myphp_cef_is_devtools_opened($this->activeId());
    }

    public function setAudioMuted(bool $muted): bool
    {
        return (bool) $this->ffi->myphp_cef_set_audio_muted($this->activeId(), $muted ? 1 : 0);
    }

    public function isAudioMuted(): bool
    {
        return (bool) $this->ffi->myphp_cef_is_audio_muted($this->activeId());
    }

    public function printPage(): bool
    {
        return (bool) $this->ffi->myphp_cef_print($this->activeId());
    }

    public function applyStyle(string $styleId, string $css): bool
    {
        return (bool) $this->ffi->myphp_cef_apply_style($this->activeId(), $styleId, $css);
    }

    public function capturePng(string $path): bool
    {
        return (bool) $this->ffi->myphp_cef_capture_png($this->activeId(), $path);
    }

    public function installWebStoreExtension(string $id): bool
    {
        return (bool) $this->ffi->myphp_cef_webstore_install($this->activeId(), $id);
    }

    public function clearCookies(string $url = ''): bool
    {
        return (bool) $this->ffi->myphp_cef_clear_cookies($this->activeId(), $url);
    }

    public function deleteCookie(string $url, string $name): bool
    {
        return (bool) $this->ffi->myphp_cef_delete_cookie($this->activeId(), $url, $name);
    }

    public function fetchCookies(string $url): bool
    {
        return (bool) $this->ffi->myphp_cef_fetch_cookies($this->activeId(), $url);
    }

    public function cookiesJson(): string
    {
        return (string) $this->ffi->myphp_cef_cookies_json($this->activeId());
    }

    /** The back/forward list as the host gives it: {"index":…,"entries":[{"url":…,"title":…}]}. */
    public function navigationHistory(): string
    {
        return (string) $this->ffi->myphp_cef_navigation_history($this->activeId());
    }

    public function setZapMode(bool $enabled): bool
    {
        return (bool) $this->ffi->myphp_cef_set_zap_mode($this->activeId(), $enabled ? 1 : 0);
    }

    public function mediaControl(int $action): bool
    {
        return (bool) $this->ffi->myphp_cef_media_control($this->activeId(), $action);
    }

    /** Runs Page's picture in picture script with a user's gesture, which requestPictureInPicture needs. */
    public function pictureInPicture(string $script): bool
    {
        return (bool) $this->ffi->myphp_cef_picture_in_picture($this->activeId(), $script);
    }

    public function close(): void
    {
        $this->ffi->myphp_cef_close($this->activeId());
    }

    public function closed(): bool
    {
        return (bool) $this->ffi->myphp_cef_closed($this->activeId());
    }

    /** Ordered native events; copies strings before the next drain invalidates them. */
    public function nextEvent(): ?PageEvent
    {
        $result = $this->ffi->myphp_cef_take_event($this->activeId(), FFI::addr($this->event));
        if ($result === 0) {
            return null;
        }
        if ($result !== 1) {
            throw new RuntimeException(
                $result === -2 ? 'Chromium page event queue overflow' : 'Chromium page event drain refused',
            );
        }
        $size = $this->event->bytes_size;
        if ($size > 131072) {
            throw new RuntimeException('Chromium favicon event exceeds its byte limit');
        }
        $bytes = $size > 0 ? FFI::string($this->event->bytes, $size) : '';
        return new PageEvent(
            PageEventKind::from($this->event->kind),
            $this->event->code,
            $this->event->flags,
            self::copyString($this->event->url),
            self::copyString($this->event->text),
            $this->event->request,
            $this->event->received,
            $this->event->total,
            $bytes,
        );
    }

    /** @param ?Closure(PageEvent): void $listener Internal adapter consumer. */
    public function onEvent(?Closure $listener): void
    {
        $this->activeId();
        $this->listener = $listener;
        if ($listener !== null) {
            App::later($this->dispatchEvents(...));
        }
    }

    /** Runtime calls this only on a later PHP run-loop turn, never a CEF callback. */
    public function dispatchEvents(): void
    {
        while (!$this->released && $this->listener !== null && ($event = $this->nextEvent()) !== null) {
            ($this->listener)($event);
        }
    }

    private static function copyString(mixed $value): string
    {
        return is_string($value) ? $value : ($value === null || FFI::isNull($value) ? '' : FFI::string($value));
    }

    /** Close is asynchronous: release only after CEF delivers on_before_close. */
    public function release(): void
    {
        if (!$this->ffi->myphp_cef_release_page($this->activeId())) {
            throw new RuntimeException('Chromium page release refused: wait for close');
        }
        $this->released = true;
        $this->listener = null;
    }
}
