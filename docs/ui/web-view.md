# WebView in native UI

`WebView($page)` embeds a system web view (`MyPHP\WebView`, created once on the window via `$window->newWebView()`) inside a declarative native UI layout, taking the room it is given, as SwiftUI's `WebView`:

<!-- no-test -->
```php
$view = fn() => VStack(spacing: 0)(
    HStack(spacing: 8)(
        Text('Documentation')->font(Font::headline),
        Spacer(),
        Button('Reload', action: fn() => $this->web->page()->reload()),
    )->padding(12),
    Divider(),
    WebView($this->web),
);
```

## Engine selection (experimental Chromium preview)

`WebViewOptions::$engine` defaults to `WebEngine::System`, so existing system
WebViews and their bridge behave as before. The experimental
`WebEngine::Chromium` selection currently requires an explicitly initialized
bundled macOS arm64 CEF development runtime and **untrusted documents**.
The local fixture test mode accepts `about:blank` or
`data:text/html;charset=utf-8,`; an explicitly remote-enabled runtime adds
restricted HTTP(S), with real keychain required. Set `"chromium": true` in
`myphp.json` to build the experimental macOS arm64 static app with CEF and
automatic runtime bootstrap (`myphp run -d macos`, ad-hoc development only).
It is not a complete browser backend or production distribution yet.
The bundled remote runtime uses one persistent Chromium profile under `App::path(PathName::UserData)/Chromium`, with CEF's native session cookie persistence. `smoke-profile` uses synthetic loopback data and three independent processes (seed, restore, fresh-root control); A background session without encryption failed cookie restoration, then the logged-in macOS real-keychain retest passed both cookie types and LocalStorage. The test may prompt on each process launch; encryption at rest and stable signing/authorization remain pending. Do not enter real credentials. Local-only fixtures remain ephemeral; no public multiple-profile or private-browsing API yet.
`Page::clearSiteData($confirmedURL, fn(bool $ok) => …)` asynchronously clears Chromium stored data for the current HTTP(S) origin; a different origin, unsupported engine or already-pending clear is refused. Confirm the exact origin with the user before calling. The native fixed Storage.clearDataForOrigin operation does not expose general DevTools or page IPC. False means completion was not confirmed (e.g. close/timeout), not that no data changed. Shared domain cookies can affect related sites and live pages can recreate data; no automatic reload, HTTP cache, all-profile, partition-wide or forensic erasure claim. `smoke-site-data` passed real two-origin cookie/LocalStorage/IndexedDB/CacheStorage/Service Worker cleanup; the developer confirmed product cancel preserves 111111 and clear yields 000000. Encrypted restart remains pending.
For the single bundled persistent profile, `MyPHP\Plugins\Chromium\Profile::resetOnQuit()` schedules removal of the entire Chromium engine root after successful normal shutdown and zero native handlers; confirm with the user before calling and then `App::quit()`. `resetPending()` and `cancelResetOnQuit()` control the in-process request if quit is delayed. Abnormal exit does not apply it. A cooperative lifetime lock excludes concurrent reset/start; retired data is unlinked without following symlinks or crossing filesystems. `takeResetResult(): ?bool` consumes the previous outcome on the next launch (false if incomplete, null if no result). It is not forensic erasure; application data, downloaded files and system Safe Storage key outside the root are not removed. Do not launch an older preview against the same root during reset. `smoke-profile-reset` passed isolated seed/reset/relaunch with all six fixture data types, root removed and sibling kept.
The test host uses the existing `Window::newWebView()`, `WebView($web)` layout
and `Page::on('pageTitleUpdated' / 'didNavigate' / 'didFinishLoad' / 'didFailLoad')`
with navigation/history and explicit destruction. The preview supports `stop()`, `reloadIgnoringCache()`, `setZoomFactor()` / `zoomFactor()` (0.25–5), native step commands `zoomIn()` / `zoomOut()` / `resetZoom()` (system engines use standard factor steps), and real `Page::on('loadingChanged', fn(bool $loading, bool $back, bool $forward))` events on Chromium; initial zoom options and full browser permissions remain unqualified. Chromium also emits `Page::on('addressChanged', fn(string $url) => …)` for main-frame address changes, including fragment and SPA history state. This is separate from `didNavigate` (new document commit); do not reset document state on an address-only change. System backends retain their existing events. Stop cancels pending loading without requesting a new document; keep the WebView mounted and preserve the committed URL on canceled navigation. Include the WebView in the selected tab's layout from navigation request, not `didFinishLoad` or committed URL (which may still be `about:blank`). Hidden native surfaces cannot progressively paint on screen. `smoke-progressive` and `smoke-stop` exercise a slow loopback fixture with an early animation-frame marker, then completion or cancellation; the macOS `smoke-progressive` early-frame/completion checks have passed, but visible paint must still be verified interactively. Chromium preview adds optional `Page::on('newTabRequested', fn(string $url, bool $background) => …)` for main-frame user-gesture HTTP(S) tab/new-window dispositions in remote mode. This cancels native popup creation and offers an app-owned URL-only navigation; no listener means no open. No automatic popup, iframe request, opener/POST/form replay or popup sizing. System `setWindowOpenHandler` remains unchanged. Native Chromium find uses `Page::findInPageAsync($text, fn(FindResult $result) => …, new FindOptions(...))`; wait for its final result before `findNext: true`, new query supersedes previous, `stopFindInPage()` cancels and clears highlighting. Document commit invalidates pending completions. No synchronous bridge/JavaScript find is supported on Chromium. **Known pinned CEF M158 limitation:** [CEF #4372](https://github.com/chromiumembedded/cef/issues/4372) disables scrolling to the active match even while count/ordinal/highlights update; `smoke-find-scroll` gates actual viewport movement. Await a verified fixed SDK. Chromium's default right-click menu is a restricted native CEF menu built from hit-test/edit flags: Back/Forward, Reload/Stop, Copy Page Address, Copy Link/Image Address, Open Link/Image in New Tab (remote main frame, only when `newTabRequested` has a listener), selection Copy, and native editing commands. It never executes unsupported default/custom commands; app-specific `Page::on('contextMenu')` customization remains system-only. No PHP callback in menu tracking. Chromium downloads are opt-in via `Page::on('willDownload', ...)`: remote user-initiated HTTP(S) GET or explicit Save Link As; `DownloadEvent::$path` starts empty and must be set to a user-confirmed absolute destination (use `Dialog::save`), or cancel. `downloadProgress` emits native `DownloadProgress` id/status/bytes, with `pauseDownload`/`resumeDownload`/`cancelDownload` on the owning page. Completion verifies macOS quarantine, never opens files. Keep source page alive until terminal; closing cancels, independent post-close transfers and production safety/persistence remain unqualified. `Page::on('faviconChanged', fn(string $documentURL, string $png) => …)` opts in to native bounded CEF favicon images (cookie-free `download_image`, no PHP HTTP or page script). The PNG belongs to its document URL; decode/cache outside view builds, reject stale tab/origin results. No PHP bridge/preload,
file/custom-scheme navigation, credential URLs, native popups, unattended downloads, page
permission grants or local file chooser are enabled; external requests
require remote mode. Unsupported options/operations throw. No silent
fallback to the system engine. Chromium destruction is asynchronous: destroying a WebView removes/hides it immediately, and native ownership is retained until CEF acknowledges close. Window and app quit defer native teardown until all CEF pages acknowledge; do not spin a nested Cocoa event loop waiting for pages. See the [browser roadmap](../browser-roadmap.md)
and `examples/chromium-preview` (`myphp run -d macos examples/chromium-preview --smoke`) for normal CLI packaging/HTTPS verification; `scripts/cef-sdk.php` still supplies internal fixture tests.

## Creating and controlling a `WebView`

Create the `MyPHP\WebView` instance once in your state or `App::whenReady` callback (not inside the per-frame view closure) with `$window->newWebView(new WebViewOptions(url: 'https://…'))`.

- **Native overlays above web content**: Menus, popovers, sheets, alerts, and toasts declared in your SwiftUI view tree render cleanly above the embedded web view.
- **Full IPC bridge**: `$web->page()` is a standard `MyPHP\Page` — it supports `loadURL()`, `loadHTML()`, `eval()`, `on('didNavigate', …)`, custom protocols, and `window.myphp.call()` RPC bindings (see [`examples/embed-webview`](../../examples/embed-webview)).
- **Tab switching**: When a `WebView` is not built in the current frame (for example, while another tab is selected), it hides automatically while keeping its live DOM and scroll state in memory.
