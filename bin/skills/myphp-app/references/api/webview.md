# webview

Generated for MyPHP 2.4.4. Do not edit generated declarations. `D\` = `MyPHP\UI\Declarative\`; global functions/enums need no import. `&` requires a variable/property. Class method types use their source namespace/imports. Read [verified usage notes](../usage.md) for behavior and test the real app.

## Global functions (`src/UI/Declarative/declarations.php`)
- `function WebView(MyPHP\WebView $page): D\Representable;`
- `function WebLink(string $title, string $destination): D\WebLink;` — SwiftUI's Link, named WebLink (PHP has a link() of its own): WebLink('Docs', destination: 'https://…').

## `MyPHP\Window` (`src/Window.php:22`)
- `public function __construct(WindowOptions $o);`
- `public static function all(): array;`
- `public function back(): void;`
- `public function blur(): void;` — Sends the window behind the others.
- `public function bounds(): Rectangle;` — Where the window is, and its size.
- `public static function byId(int $id): ?Window;` — The open window with id $id, or null.
- `public function cancelDataDrag(): void;` — Cancels the native drag this window sources, if any; its source is told.
- `public function capturePage(): string;` — A PNG of what the window shows: its page as it shows, or its native UI as it is.
- `public function center(): void;` — Moves the window to the center of its screen.
- `public function close(): void;` — Closes the window as a click on its close button would: 'close' listeners can keep it open (CloseEvent::cancel).
- `public function contentBounds(): Rectangle;` — Where the window's content is, and its size.
- `public function contentSize(): array;` — The size of the window's content. @return array{0: int, 1: int}
- `public function destroy(): void;` — Closes the window without asking its 'close' listeners.
- `public function flashFrame(bool $flash): void;` — Draws the user's attention to the window, or stops: the Dock icon bounces while the app is not active.
- `public static function flyout(FlyoutOptions $o): Window;`
- `public function focus(): void;` — Gives the window the keyboard, and the app with it; a panel takes it without activating the app, a flyout shows (the keyboard only when focusable).
- `public static function focused(): ?Window;` — The window that has the keyboard, or null.
- `public function hasShadow(): bool;`
- `public function hide(): void;`
- `public function id(): int;` — The window's id, unique in the app; the page sees it as window.myphp.windowId.
- `public function invalidate(): void;` — Asks for a frame after state changed outside the view function (native UI).
- `public function isAlwaysOnTop(): bool;`
- `public function isClosable(): bool;`
- `public function isDestroyed(): bool;` — Whether the window was closed.
- `public function isDocumentEdited(): bool;`
- `public function isFlyout(): bool;` — Whether Window::flyout() created the window.
- `public function isFocused(): bool;` — Whether the window has the keyboard.
- `public function isFullScreen(): bool;`
- `public function isMaximizable(): bool;`
- `public function isMaximized(): bool;` — Whether the window is zoomed to fill the screen, not in full screen.
- `public function isMinimizable(): bool;`
- `public function isMinimized(): bool;`
- `public function isMovable(): bool;`
- `public function isPanel(): bool;` — Whether the window was created with WindowOptions::$panel.
- `public function isResizable(): bool;`
- `public function isVisible(): bool;`
- `public function maximize(): void;` — Zooms the window to fill the screen (macOS's maximize).
- `public function minimize(): void;`
- `public function nativeHandle();` — The native window (NSWindow), for native code that needs it.
- `public function newWebView(WebViewOptions $o = new WebViewOptions()): WebView;` — Creates a web view for the window's native UI, which shows it where its view places it with Context::webView; it closes with the window. Throws for a window showing a page.
- `public function on(string $event, \Closure $fn): \Closure;`
- `public function opacity(): float;`
- `public function page(): ?Page;` — The web page the window shows, or null for a window showing native UI.
- `public function parent(): ?Window;` — The parent window (WindowOptions::$parent), or null.
- `public function position(): array;` — The window's top-left corner. @return array{0: int, 1: int}
- `public function representedFile(): string;`
- `public function restore(): void;` — Brings a minimized window back.
- `public function setAlwaysOnTop(bool $on): void;` — Keeps the window above the other windows.
- `public function setAnchor(Rectangle $anchor): void;` — Places a flyout against another rectangle of its parent, in points from the top-left of the parent's content, as FlyoutOptions::$anchor; nothing for other windows.
- `public function setAspectRatio(float $ratio): void;` — Keeps the content's width over its height at $ratio as the user resizes the window (Electron's setAspectRatio); 0 lets it go.
- `public function setBackgroundColor(string $color): void;`
- `public function setBounds(Rectangle $r): void;` — Moves and resizes the window.
- `public function setClosable(bool $on): void;`
- `public function setContentBounds(Rectangle $r): void;` — Moves and resizes the window so that its content has bounds $r.
- `public function setContentProtection(bool $on): void;` — Keeps the window's content out of screenshots and screen recordings.
- `public function setContentSize(int $width, int $height): void;` — Resizes the window so that its content has this size; a flyout is placed again at that size.
- `public function setDocumentEdited(bool $edited): void;` — Tells whether the window's document has unsaved changes: a dot in the close button, and the file's icon dimmed.
- `public function setFullScreen(bool $on): void;`
- `public function setFullSizeContentView(bool $on): void;` — Whether the view fills the window under its title bar (NSWindow's fullSizeContentView): a player's plugin's standalone window's property.
- `public function setHasShadow(bool $on): void;`
- `public function setIgnoreMouseEvents(bool $on): void;` — Lets the pointer through the window, to what is under it.
- `public function setMaximizable(bool $on): void;` — Whether the zoom button can maximize the window.
- `public function setMaximumSize(int $width, int $height): void;` — How large the user can make the window; 0 for no limit.
- `public function setMinimizable(bool $on): void;`
- `public function setMinimumSize(int $width, int $height): void;` — How small the user can make the window; 0 for no limit.
- `public function setMovable(bool $on): void;`
- `public function setOpacity(float $v): void;` — The window's opacity, from 0 to 1.
- `public function setPosition(int $x, int $y): void;` — Moves the window's top-left corner.
- `public function setProgressBar(ProgressBar $p): void;` — Shows the progress of a task under the app's Dock icon; the window that set it last wins: new ProgressBar(value: $done / $total), and new ProgressBar() once done.
- `public function setRepresentedFile(string $path): void;` — Tells which file the window shows, '' for none: the title bar shows its icon, which the user can drag, and a Command-click on the title lists the folders it is in.
- `public function setResizable(bool $on): void;`
- `public function setSize(int $width, int $height): void;` — Resizes the window; a flyout is placed again at that size.
- `public function setTitle(string $title): void;`
- `public function setTitleBarHidden(bool $on): void;` — Hides the title bar's look and title, the window moved by its background, or shows them again (IINA's hideTitleBar of a plugin's standalone window).
- `public function setVibrancy(string $material): void;`
- `public function setVisibleOnAllWorkspaces(bool $on): void;`
- `public function setWindowButtonAlpha(float $alpha): void;` — How opaque the window buttons (traffic lights) are, 0...1, as an app fades them with its own chrome (Arc's Library).
- `public function setWindowButtonVisibility(bool $visible): void;` — Shows or hides the traffic lights (Electron's setWindowButtonVisibility): a player hides them with its controls.
- `public function show(): void;`
- `public function showInactive(): void;` — Shows the window without giving it the keyboard.
- `public function size(): array;` — The window's size. @return array{0: int, 1: int}
- `public function startDataDrag(Data $data, DragOptions $o = new DragOptions()): void;`
- `public function themeChanged(): void;` — The theme changed: native UI clears to its background and redraws; a background of a light and a dark color shows the appearance's.
- `public function title(): string;` — The title setTitle set.
- `public function titleBar(): array;`
- `public function toggleFullScreen(): void;`
- `public function toggleMaximize(): void;`
- `public function unmaximize(): void;`
- `public function update(\Closure $fn): void;` — Runs $fn, which changes the state the view shows, and asks for a frame that shows it.

## `MyPHP\WindowOptions` (`src/WindowOptions.php:10`)
Cross-platform window creation options;  Window::flyout() takes FlyoutOptions.
- `public function __construct(  public ?string $title = null,  public int $width = 800, public int $height = 600, public bool $useContentSize = false,  public int $x = 0, public int $y = 0,  public int $minWidth = 0, public int $minHeight = 0, public int $maxWidth = 0, public int $maxHeight = 0,  public bool $hidden = false,  public bool $frameless = false, public bool $disableResize = false, public bool $disableMove = false, public bool $disableMinimize = false, public bool $disableMaximize = false, public bool $disableClose = false, public bool $disableFullScreen = false, public bool $disableShadow = false, public bool $alwaysOnTop = false, public bool $fullScreen = false,  public bool $maximized = false,  public bool $transparent = false,  public string $backgroundColor = '',  public string $vibrancy = '',  public float $opacity = 1.0,  public ?Window $parent = null, public bool $modal = false,  public bool $panel = false,  public ?Content $content = null,  public ?string $html = null, public ?string $url = null,  public PageOptions $page = new PageOptions(),  public bool $fitContent = false,  public string $stateKey = '',  public string $titleBarStyle = 'default',  public ?array $trafficLightPosition = null,  public bool $hideWindowButtons = false,  public ?\Closure $onAndroidFrame = null, );`

## `MyPHP\Page` (`src/Page.php:77`)
The web page a window shows: what it loads, the scripts it runs, its developer tools and its events; Window::page() returns it, null for a window showing native UI.
- `public function allowNextSameOriginPopup(int $context): bool;` — After user approval only: one same-origin window.open GET with a live opener, within 20 seconds.
- `public function applyStyle(string $styleId, string $css): void;` — Upserts or removes an isolated CSS stylesheet by ID in the main frame (zero native bridge).
- `public function articleParagraphs(string $confirmedURL): array;` — Visible main-frame reading text for the confirmed isolated iOS page, or [] when unavailable.
- `public function canGoBack(): bool;`
- `public function canGoForward(): bool;`
- `public function cancelDownload(int $id): bool;` — Cancel a Chromium download or a live isolated iOS export on its owning page by DownloadProgress::$id.
- `public function capture(): string;` — A PNG of the page as it shows.
- `public function captureState(CaptureKind $kind): CaptureState;`
- `public function captureToFile(string $path): bool;` — Captures the live page surface to a PNG file at $path (Chromium).
- `public function certificateChain(): array;`
- `public function clearCookies(string $url = ''): bool;` — Clears cookies for a single URL/origin or the entire RequestContext when $url is empty (Chromium).
- `public function clearSiteData(string $url, Closure $completion): void;`
- `public function closeDevTools(): void;`
- `public function cookiesSnapshot(): array;` — Returns the latest visited cookies snapshot for this page (Chromium).
- `public function deferDownload(int $id): bool;` — Keep the latest paused iOS export in a named session for a new confirmed offer of the same URL. Wait for downloadExported('deferred').
- `public function deleteCookie(string $url, string $name): bool;` — Deletes a single named cookie for $url in this page's RequestContext (Chromium).
- `public function downloadCurrentPDF(string $confirmedURL): void;` — Explicit iOS Files export of a live inline PDF. Fetches a fresh copy; see downloadExported.
- `public function downloadURL(string $url): void;`
- `public function eval(string $code): mixed;`
- `public function fetchCookies(string $url): bool;` — Starts an async cookie snapshot for $url in this page's RequestContext (Chromium).
- `public function findInPage(string $text, FindOptions $opts = new FindOptions()): FindResult;`
- `public function findInPageAsync(string $text, Closure $completion, FindOptions $opts = new FindOptions()): void;`
- `public function goBack(): void;`
- `public function goForward(): void;`
- `public function installWebStoreExtension(string $id, Closure $completion): bool;`
- `public function isAudible(): bool;`
- `public function isAudioMuted(): bool;` — Whether the page is muted (setAudioMuted): false where WebKit cannot mute, and once the page closed.
- `public function isDevToolsOpened(): bool;`
- `public function isLoading(): bool;`
- `public function isPictureInPictureActive(): bool;` — Whether a video of the page is in picture in picture, whoever put it there: togglePictureInPicture, the video's controls or the page's script.
- `public function isTrusted(): bool;`
- `public function loadFile(string $path, string $readAccess = ''): void;`
- `public function loadHTML(string $html, string $baseURL = ''): void;` — Loads $html, whose relative URLs resolve against $baseURL; the page is at $baseURL, or about:blank. Reloading it, by reload() or from the page, loads $html again.
- `public function loadURL(string $url): void;`
- `public function mediaCapturePrompts(): ?array;` — Isolated iOS WebKit: current document's camera and microphone prompt preferences. Null when unavailable. Neither choice grants access.
- `public function mediaControl(int $action): bool;` — Controls HTML5 media playback on the page: 0 = play/pause, 1 = next, -1 = previous.
- `public function navigationHistory(): array;`
- `public function on(string $event, Closure $fn): Closure;` — Calls $fn on $event, one of EVENTS (see the class). Returns a function that removes it.
- `public function openDevTools(): void;` — Opens the web inspector, docked in the window; nothing unless PageOptions::$devTools turns it on.
- `public function pauseDownload(int $id): bool;` — Chromium or a pausable iOS export. Wait for DownloadStatus::Paused before resuming.
- `public function popupContext(): int;` — Document token for an explicit popup choice on an isolated, secure iOS 27+ page. Zero if unavailable.
- `public function print(): void;` — Shows the print panel for the page, as a sheet of its window.
- `public function printToPDF(PDFOptions $opts = new PDFOptions()): string;` — The page as a PDF document, laid out for printing (its print style sheets apply) on pages of the size $opts gives: the PDF's bytes.
- `public function processID(): int;`
- `public function reload(): void;`
- `public function reloadIgnoringCache(): void;` — Reloads the page, the cache bypassed.
- `public function removeWebsiteDataRecord(string $displayName): bool;` — In an app task, remove one exact confirmed WebKit group from this page's store. False if absent. Other pages may immediately create new data.
- `public function resetSitePermissions(string $confirmedURL): void;` — Reset remembered camera/microphone/location/notification rules for the confirmed current origin. Does not revoke an already active stream.
- `public function resetZoom(): void;`
- `public function restoreNavigationHistory(array $entries, int $index): void;`
- `public function resumeDownload(int $id): bool;` — Resume a paused Chromium download or same-page iOS export by its original token.
- `public function sessionState(): string;`
- `public function setAudioMuted(bool $muted): void;`
- `public function setAuthHandler(?Closure $fn): void;`
- `public function setCaptureState(CaptureKind $kind, CaptureState $state): void;`
- `public function setCertificateErrorHandler(?Closure $fn): void;`
- `public function setContentRules(?ContentRules ...$rules): void;`
- `public function setFileSelectionHandler(?Closure $fn): void;`
- `public function setFormResubmissionPrompt(string $message, string $cancel, string $send): bool;` — Isolated iOS: ask before WebKit resends a POST. Without a prompt resubmissions are refused.
- `public function setLinkMenu( string $open, string $newTab, string $background, string $copy, ?string $download = null, ): bool;` — Isolated iOS: opt into a host-owned HTTPS link menu with localized labels. Selection only emits linkAction.
- `public function setManagePasswordsHandler(?Closure $fn): void;` — Receives Chromium's "Manage passwords..." action from the native autofill popup. The handler receives the current page URL. No-op on non-Chromium engines.
- `public function setMediaCapturePrompts(int $context, bool $camera, bool $microphone): bool;` — After explicit user action, change Block to Ask (or back) on the current document. Use the context from mediaCapturePrompts(); false if unsupported or stale.
- `public function setPasswordPromptHandler(?Closure $fn): void;`
- `public function setPermissionHandler(?Closure $fn): void;`
- `public function setUserAgent(string $ua): void;` — Overrides the user agent; '' restores WebKit's.
- `public function setWebsiteContentModes(array $modes): bool;` — Replace this isolated iOS view's exact HTTPS host preferences for future main-frame loads.
- `public function setWindowOpenHandler(?Closure $fn): void;`
- `public function setZapMode(bool $enabled): bool;` — Enables or disables interactive Boost Zap element picker on the page (zero native bridge).
- `public function setZoomFactor(float $f): void;` — Zooms the page; 1 is its own size. The title bar's room follows, in the page's pixels.
- `public function sitePermissions(string $confirmedURL): array;` — Chromium's current-origin resolved site policy in the owning context.
- `public function stop(): void;` — Stops loading.
- `public function stopFindInPage(): void;` — Removes highlights and cancels a pending find result.
- `public function themeColor(): ?array;`
- `public function toggleDevTools(): void;`
- `public function togglePictureInPicture(?bool $on = null, bool $automatic = false): void;`
- `public function topColor(): ?int;`
- `public function url(): string;` — The URL of the page shown, '' before any; about:blank for HTML loaded without a base URL.
- `public function userAgent(): string;`
- `public function viewportThumbnail(string $confirmedURL): ?string;` — Small viewport JPEG for a confirmed visible isolated iOS page, or null. Treat as sensitive.
- `public function webView(): ?WebView;` — The web view whose page this is, null for a window's.
- `public function websiteDataRecords(): array;` — Isolated iOS WebKit: the current store's DNS groups, not individual origins or cookie values.
- `public function window(): Window;` — The window that shows the page: for a web view's, the window it is in.
- `public function zoomFactor(): float;`
- `public function zoomIn(): void;`
- `public function zoomOut(): void;`

## `MyPHP\PageOptions` (`src/PageOptions.php:8`)
What a window's or a web view's page is made with.
- `public function __construct(  public string $preloadScript = '',  public bool $preloadAllFrames = false,  public array $trustedOrigins = [],  public bool $untrusted = false,  public bool $pictureInPicture = false,  public ?Session $session = null,  public DevTools $devTools = DevTools::Auto,  public float $zoomFactor = 1.0,  public string $userAgent = '',  public string $userAgentSuffix = '',  public bool $swipeNavigation = false,  public bool $pinchZoom = false,  public array $contentRules = [],  public Autoplay $autoplay = Autoplay::UserGesture,  public BackgroundThrottling $backgroundThrottling = BackgroundThrottling::On,  public ?string $sessionState = null,  public bool $allowsContentJavaScript = true,  public bool $allowsFileUploads = false,  public bool $swipeNavigationHost = false,  public bool $allowsCrossOriginRedirects = false,  public bool $allowsFormReturn = false,  public bool $allowsCrossOriginFrames = false,  public bool $allowsSameOriginDownloadRedirects = false,  public int $formReturnLimit = 1, );`

## `MyPHP\WebView` (`src/WebView.php:29`)
A web page inside a window's native UI, which the window's view places with Context::webView: a document the web engine renders beside native controls, a page per tab, a preview of HTML the app makes.
- `public function capturePage(): string;` — A PNG of the web view's page.
- `public function destroy(): void;` — Closes the web view and its page; its window no longer shows it where the view still places it.
- `public function engine(): WebEngine;`
- `public function focus(): void;` — Gives the web view the keyboard, once it shows.
- `public function isDestroyed(): bool;` — Whether the web view was destroyed, or its window closed.
- `public function moveTo(Window $window): void;`
- `public function page(): Page;` — The web view's page.
- `public function setAlpha(float $alpha): void;` — Shows the web view at $alpha, 0 to 1: a player's plugin's overlay's opacity.
- `public function setBackgroundColor(string $color): void;` — Sets the color filling the web view until its page paints, as WebViewOptions::$backgroundColor says it; one of light-dark() follows the appearance.
- `public function window(): Window;` — The window the web view is in.

## `MyPHP\WebEngine` (`src/WebEngine.php:8`)
Engine of an embedded WebView. Chromium is an experimental restricted preview.
Cases: System, Chromium
