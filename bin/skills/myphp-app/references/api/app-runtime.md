# app-runtime

Generated for MyPHP 2.3.18. Do not edit generated declarations. `D\` = `MyPHP\UI\Declarative\`; global functions/enums need no import. `&` requires a variable/property. Class method types use their source namespace/imports. Read [verified usage notes](../usage.md) for behavior and test the real app.

Global aliases: `BGAppRefreshTask` = `MyPHP\BGAppRefreshTask`, `BGAppRefreshTaskRequest` = `MyPHP\BGAppRefreshTaskRequest`, `BGProcessingTask` = `MyPHP\BGProcessingTask`, `BGProcessingTaskRequest` = `MyPHP\BGProcessingTaskRequest`, `BGTask` = `MyPHP\BGTask`, `BGTaskRequest` = `MyPHP\BGTaskRequest`, `BGTaskScheduler` = `MyPHP\BGTaskScheduler`, `UIApplication` = `MyPHP\UIApplication`, `UIBackgroundTaskIdentifier` = `MyPHP\UIBackgroundTaskIdentifier`.

## `MyPHP\UIApplication` (`src/UIApplication.php:11`)
Short, process-local execution time for finishing work already in progress.
- `public function beginBackgroundTask( ?string $withName = null, ?Closure $expirationHandler = null, ): UIBackgroundTaskIdentifier;` — Request time, not a worker. Always pair a valid identifier with endBackgroundTask.
- `public function endBackgroundTask(UIBackgroundTaskIdentifier $identifier): void;`
- `public static function shared(): self;`

## `MyPHP\UIBackgroundTaskIdentifier` (`src/UIBackgroundTaskIdentifier.php:8`)
Opaque process-local identifier; do not persist it or pass it to UIKit directly.
- `public function __construct(public int $rawValue);`
- `public static function invalid(): self;`

## `MyPHP\BGTaskScheduler` (`src/BGTaskScheduler.php:12`)
System-scheduled work, distinct from UIApplication's short execution requests.
- `public function cancel(string $taskRequestWithIdentifier): void;` — Cancel pending work only. Already delivered tasks must still report completion.
- `public function cancelAllTaskRequests(): void;`
- `public function register(string $forTaskWithIdentifier, null $using, Closure $launchHandler): bool;` — Register once at startup before App::run(). Only using: null is supported; PHP runs on the app thread.
- `public static function shared(): self;`
- `public function submit(BGTaskRequest $taskRequest): void;` — Replace the pending request for this identifier. A rejection throws.

## `MyPHP\BGTask` (`src/BGTask.php:10`)
A single system delivery. Complete it even when the operation fails.
- `public function setTaskCompleted(bool $success): void;`

## `MyPHP\BGTaskRequest` (`src/BGTaskRequest.php:7`)
- `public function __construct(public readonly string $identifier);`

## `MyPHP\App` (`src/App.php:16`)
The application: one per process. run() starts the native event loop on the main thread and blocks; windows are created from whenReady() callbacks, which run once the app has finished launching.
- `public static function activationPolicy(): ActivationPolicy;` — How the app shows in the Dock and the app switcher: Regular unless setActivationPolicy() changed it.
- `public static function addRecentDocument(string $path): void;`
- `public static function after(float $seconds, Closure $fn): int;` — Starts $fn in a task after $seconds. Returns the timer id for cancelTimer().
- `public static function cancelTimer(int $id): void;` — Cancels a pending after() callback. Has no effect once the task has started.
- `public static function clearBrowsingData(): void;`
- `public static function clearRecentDocuments(): void;` — Empties recentDocuments() and the app's recent documents of the system.
- `public static function exit(int $code): never;` — Ends the process with $code at once, without the quit events or asking the windows; the windows' state is saved.
- `public static function focus(): void;` — Brings the app to the front, as a click on its Dock icon does.
- `public static function go(Closure $fn): void;`
- `public static function hide(): void;` — Hides the app's windows, as Cmd+H does.
- `public static function isActive(): bool;` — Whether the app is the active one, in front.
- `public static function isAndroid(): bool;`
- `public static function isApple(): bool;` — Whether the current OS is any Apple platform (iOS, iPadOS, macOS, tvOS, visionOS).
- `public static function isDev(): bool;`
- `public static function isHidden(): bool;` — Whether the app is hidden.
- `public static function isIOS(): bool;`
- `public static function isIdleTimerDisabled(): bool;` — Whether the app has requested disabling its idle timer, not other power requests or system settings.
- `public static function isMacOS(): bool;`
- `public static function isPackaged(): bool;` — Whether the app runs from an app bundle that `myphp build` made, rather than from its project.
- `public static function isReady(): bool;`
- `public static function isTaskCancelled(): bool;` — Whether the current view task disappeared or was superseded. Check after asynchronous I/O.
- `public static function isTvOS(): bool;`
- `public static function isURLSchemeRegistered(string $scheme): bool;` — Whether the system opens URLs of $scheme with this app.
- `public static function isVisionOS(): bool;`
- `public static function languages(): array;`
- `public static function later(Closure $fn): void;` — Runs $fn on the main stack next turn. For work that waits, use go() or after().
- `public static function locale(): string;` — The language the app shows (Locales::locale), a tag of the languages it is written in.
- `public static function memoryPressure(): MemoryPressure;` — The system's memory pressure as last told (onMemoryPressure), Normal until then.
- `public static function menu(): ?Menu;`
- `public static function name(): string;`
- `public static function notificationClicked(string $id): void;`
- `public static function onActivate(Closure $fn): Closure;`
- `public static function onBeforeQuit(Closure $fn): Closure;`
- `public static function onDidBecomeActive(Closure $fn): Closure;` — Calls $fn when the app becomes the active one. Returns a function that removes it.
- `public static function onDidResignActive(Closure $fn): Closure;` — Calls $fn when the app stops being the active one. Returns a function that removes it.
- `public static function onLocaleChanged(Closure $fn): Closure;`
- `public static function onMemoryPressure(Closure $fn): Closure;`
- `public static function onNotificationClick(Closure $fn): void;` — Calls $fn with the notification's id when the user clicks one, also one shown by an earlier run.
- `public static function onOpenFile(Closure $fn): Closure;`
- `public static function onOpenURL(Closure $fn): Closure;`
- `public static function onQuit(Closure $fn): Closure;` — Calls $fn as the app quits, after its windows' state is saved. Returns a function that removes it.
- `public static function onReady(Closure $fn): Closure;` — Calls $fn once the app finished launching, before the whenReady() callbacks, in a fiber of its own as they are. Returns a function that removes it.
- `public static function onRegionChanged(Closure $fn): Closure;`
- `public static function onSecondInstance(Closure $fn): Closure;`
- `public static function onWillQuit(Closure $fn): Closure;` — Calls $fn(QuitEvent) once the windows closed as the app quits, right before it does: QuitEvent::cancel() keeps it running. Returns a function that removes it.
- `public static function onWindowAllClosed(Closure $fn): Closure;`
- `public static function onWindowCreated(Closure $fn): Closure;` — Calls $fn(Window) for every new window. Returns a function that removes it.
- `public static function openAtLogin(): bool;` — Whether the app starts when the user logs in.
- `public static function path(PathName $name): string;`
- `public static function preferences(): UI\Preferences;` — The settings of the desktop that controls follow: the accent color, Reduce Motion, Increase Contrast; read once until they change.
- `public static function preferredLanguages(): array;` — The languages the user reads, most preferred first (Locales::preferredLanguages). @return list<string>
- `public static function quit(): void;`
- `public static function recentDocuments(): array;`
- `public static function reduceMotion(): bool;`
- `public static function region(): Region;` — The user's regional formats (Locales::region).
- `public static function registerURLScheme(string $scheme): void;`
- `public static function relabelMenus(): void;` — Installs the menu bar again: its roles' labels in the language the app shows, its Open Recent menus' documents as they are now.
- `public static function relaunch(): void;`
- `public static function requestSingleInstanceLock(): bool;`
- `public static function rescale(): void;`
- `public static function run(): void;`
- `public static function scale(): float;` — The display's backing scale text is rasterized at.
- `public static function setActivationPolicy(ActivationPolicy $p): void;` — Changes how the app shows in the Dock and the app switcher; before run() too, which starts it so. Regular brings it to the front.
- `public static function setBadgeCount(int $n): void;` — Shows $n on the app's icon; 0 clears it.
- `public static function setColorScheme(?bool $dark): void;`
- `public static function setFrontend(?string $dir): void;`
- `public static function setIdleTimerDisabled(bool $disabled): void;` — As UIApplication.isIdleTimerDisabled: keep the display awake until enabled again or the app quits. Call when ready.
- `public static function setLanguages(string ...$tags): void;` — The languages the app is written in, its own first (Locales::setLanguages).
- `public static function setLocale(string $tag): void;` — Makes the app show the language of $tag, or '' to follow the user's languages again (Locales::setLocale).
- `public static function setMenu(Menu $menu): void;`
- `public static function setName(string $name): void;` — Overrides the application name; call it before run().
- `public static function setOpenAtLogin(bool $open): void;`
- `public static function setPath(PathName $name, string $path): void;` — Overrides a directory path() returns.
- `public static function setTextScale(?float $scale): void;` — Makes the app's text $scale times its usual size whatever the system's text size, or null to follow it again, as SwiftUI's dynamicTypeSize (DynamicTypeSize::scale).
- `public static function setTheme(?Theme $theme): void;` — Fixes the theme; null returns to following the system.
- `public static function setVersion(string $version): void;` — Overrides the version of the app.
- `public static function setWindowStateStore(?WindowStateStore $store): void;`
- `public static function show(): void;` — Shows the app's windows again after hide().
- `public static function showAboutPanel(AboutPanelOptions $opts = new AboutPanelOptions()): void;` — Shows the standard about panel, with what $opts says in place of the bundle's.
- `public static function sleep(float $seconds): void;`
- `public static function text(): Text;` — The text engine every window measures and paints with, rasterizing at the main display's scale to begin with.
- `public static function theme(): Theme;` — The theme windows draw with: light or dark after the system's appearance, with its accent color, unless setTheme() fixed one.
- `public static function undoManager(): UndoManager;`
- `public static function unregisterURLScheme(string $scheme): void;` — Undoes registerURLScheme(): not on macOS, where the scheme belongs to the bundle; it throws.
- `public static function use(Plugin ...$plugins): void;`
- `public static function version(): string;` — The version of the app: that of the bundle it runs from (myphp.json's "version", which `myphp build` writes in Info.plist), or what setVersion() set; "" when neither says.
- `public static function wait(Closure $until): void;`
- `public static function wasOpenedAtLogin(): bool;` — Whether the system started the app because the user logged in, as to start it in the background.
- `public static function watchFiles(string $path, FileWatchOptions $opts = new FileWatchOptions()): FileWatcher;`
- `public static function webViewAvailable(): bool;` — Whether windows can show web pages: WKWebView is part of macOS, so wherever the app runs.
- `public static function whenReady(Closure $fn): void;`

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
