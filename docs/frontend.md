# Embedded WebViews & Custom Protocols

While MyPHP applications build their primary user interface in pure PHP using
SwiftUI-style declarative views, you can embed a native system `WebView`
anywhere inside your declarative view tree to display external web pages (such
as OAuth sign-in flows, terms of service, documentation, or payment pages) or
local HTML content, and serve custom URL schemes via `MyPHP\Protocol`.

## 1. Embedding a `WebView` in a Declarative View

Create a `WebView` from your `Window` once (`$win->newWebView()`), and place
`WebView($this->page)` inside any `VStack`, `HStack`, `TabView`, or sheet:

<!-- no-test -->
```php
use MyPHP\{App, WebView, WebViewOptions, Window, WindowOptions};
use MyPHP\UI\Content;

final class BrowserState
{
    public ?WebView $web = null;
}

$app = new BrowserState();
App::whenReady(function () use ($app) {
    $win = new Window(new WindowOptions(
        title: 'Embedded WebView',
        width: 960,
        height: 680,
        content: Content::file(__DIR__ . '/view.php', $app),
    ));
    $app->web = $win->newWebView(new WebViewOptions(url: 'https://myphp.ai/docs'));
});
App::run();
```

In `view.php`:

<!-- no-test -->
```php
return fn() => VStack(spacing: 0)(
    HStack(spacing: 8)(
        Button('Back', action: fn() => $this->web?->page()->goBack()),
        Button('Reload', action: fn() => $this->web?->page()->reload()),
        Spacer(),
    )->padding(8),
    Divider(),
    $this->web !== null ? WebView($this->web) : ProgressView(),
);
```

## 2. Controlling the Page and Running JavaScript (`$page->eval`)

`$this->web->page()` returns the underlying `MyPHP\Page` instance:

- **`$page->loadURL(string $url)` / `$page->loadHTML(string $html)`**: Navigate
  to a URL or render an HTML string.
- **`$page->eval(string $code): mixed`**: Evaluates a JavaScript expression or
  async statement block inside the page and returns its JSON-decoded result to
  PHP:
  <!-- no-test -->
  ```php
  $title = $this->web->page()->eval('document.title');
  ```
- **`$page->on('didFinishLoad', fn() => ...)` / `$page->on('willNavigate', ...)`**:
  Listen to navigation and lifecycle events. The Chromium preview additionally emits `loadingChanged` with `(bool loading, bool canGoBack, bool canGoForward)` from CEF, and `addressChanged` with the main-frame URL including same-document changes (not a new-document `didNavigate`), and `focus` when the page gets the focus (a click in it, the keyboard, `WebView::focus()`; Electron's webContents `focus`), and `mouseDown` when a mouse button is pressed in the page (as an NSView's `mouseDown`: a click, not the focus moving by itself); system backends retain their existing events and `isLoading()`/history queries. Chromium `newTabRequested` optionally offers a validated user-gesture main-frame HTTP(S) URL, background flag and plain primary-click hint; native popup creation stays canceled, and the application may create its own independent tab. No listener means no open; no opener or form replay. Native Chromium `findInPageAsync($text, $completion, new FindOptions(...))` delivers a final `FindResult` (matches/active); `stopFindInPage()` clears and cancels. The system synchronous API remains available. Chromium has a restricted CEF native context menu for page/history, link/image URL copy/open and selection/editing; `newTabRequested` listeners opt in to Open in New Tab. `contextMenu` custom PHP actions are still system-engine only. Native Chromium downloads require a `willDownload` listener and an explicit absolute destination; `downloadProgress` supplies id/status/bytes, pause/resume/cancel use the owning Page; never automatically execute downloaded content. Chromium `faviconChanged` optionally delivers document URL and bounded native PNG bytes without cookies; decode once outside the view and reuse a bitmap Label.

## 3. Custom URL Schemes (`MyPHP\Protocol`)

`Protocol::handle($scheme, $handler)` registers a custom in-app protocol
(such as `myapp://...` or `thumbs://...`) served directly by PHP without opening
a network port:

<!-- no-test -->
```php
use MyPHP\{Protocol, ProtocolRequest, ProtocolResponse};

Protocol::handle('thumbs', function (ProtocolRequest $req): ProtocolResponse {
    return new ProtocolResponse(
        status: 200,
        headers: ['Content-Type' => 'text/plain; charset=utf-8'],
        body: 'Served directly from PHP for ' . $req->url,
    );
});
```