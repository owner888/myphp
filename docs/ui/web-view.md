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
The default preview mode accepts local fixtures (`about:blank` or
`data:text/html;charset=utf-8,`); an explicitly remote-enabled runtime adds
restricted HTTP(S), with real keychain required. It is not a general browser
backend or automatic CEF packager yet.
The test host uses the existing `Window::newWebView()`, `WebView($web)` layout
and `Page::on('pageTitleUpdated' / 'didNavigate' / 'didFinishLoad' / 'didFailLoad')`
with navigation/history and explicit destruction. No PHP bridge/preload,
file/custom-scheme navigation, credential URLs, popups, downloads, page
permission grants or local file chooser are enabled; external requests
require remote mode. Unsupported options/operations throw. No silent
fallback to the system engine. See the [browser roadmap](../browser-roadmap.md)
and `scripts/cef-sdk.php smoke-api` / `smoke-http` for integration tests.

## Creating and controlling a `WebView`

Create the `MyPHP\WebView` instance once in your state or `App::whenReady` callback (not inside the per-frame view closure) with `$window->newWebView(new WebViewOptions(url: 'https://…'))`.

- **Native overlays above web content**: Menus, popovers, sheets, alerts, and toasts declared in your SwiftUI view tree render cleanly above the embedded web view.
- **Full IPC bridge**: `$web->page()` is a standard `MyPHP\Page` — it supports `loadURL()`, `loadHTML()`, `eval()`, `on('didNavigate', …)`, custom protocols, and `window.myphp.call()` RPC bindings (see [`examples/embed-webview`](../../examples/embed-webview)).
- **Tab switching**: When a `WebView` is not built in the current frame (for example, while another tab is selected), it hides automatically while keeping its live DOM and scroll state in memory.
