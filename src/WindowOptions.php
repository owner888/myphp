<?php

declare(strict_types=1);

namespace MyPHP;

use MyPHP\UI\Content;

/** Cross-platform window creation options;  Window::flyout() takes FlyoutOptions. */
final class WindowOptions
{
    public function __construct(
        /** Defaults to the application name. */
        public ?string $title = null,
        /** Size of the window in points, or of its content with $useContentSize. */
        public int $width = 800,
        public int $height = 600,
        public bool $useContentSize = false,
        /** Top-left corner, from the top-left corner of the primary screen; the window is centered when both are zero. */
        public int $x = 0,
        public int $y = 0,
        /** How small and how large the user can make it; 0 for no limit. */
        public int $minWidth = 0,
        public int $minHeight = 0,
        public int $maxWidth = 0,
        public int $maxHeight = 0,
        /** Creates the window without showing it; call Window::show(), on 'readyToShow' to show no blank window. */
        public bool $hidden = false,
        /** Removes the title bar and the window controls: native UI drags the window by Node::dragWindow, a page by --app-region: drag. */
        public bool $frameless = false,
        public bool $disableResize = false,
        public bool $disableMove = false,
        public bool $disableMinimize = false,
        public bool $disableMaximize = false,
        public bool $disableClose = false,
        public bool $disableFullScreen = false,
        public bool $disableShadow = false,
        public bool $alwaysOnTop = false,
        public bool $fullScreen = false,
        /** Creates the window maximized. */
        public bool $maximized = false,
        /** Makes the window's background transparent: a page without a background, or native UI whose root's background is taken away, shows the desktop through. */
        public bool $transparent = false,
        /** Fills the window until the page paints, around native UI where it draws nothing (Window::setBackgroundColor): a CSS color, "#1e1e1e", "rgb(30 30 30)", or "light-dark(#f5f5f7, #1e1e1e)" for one that follows the appearance; '' for the system's. */
        public string $backgroundColor = '',
        /** A translucent, blurred material behind a page without a background, or native UI where it draws none (Window::setVibrancy): 'sidebar', 'window', 'content', 'header', 'titlebar', 'under-window', 'under-page', 'menu', 'popover', 'hud', 'sheet', 'tooltip', 'selection', 'fullscreen-ui'; '' for none. */
        public string $vibrancy = '',
        /** The window's opacity, from 0 to 1 (1 when not set). */
        public float $opacity = 1.0,
        /** Makes the window a child that stays above $parent; $modal makes it a sheet of it. */
        public ?Window $parent = null,
        public bool $modal = false,
        /** Makes the window a panel, as the windows of launchers and quick entry are: it floats above the windows of all apps, on whichever Space the user is on, over full screen apps too, out of the window cycle; it cannot be minimized, zoomed or go full screen. Showing or focusing it gives it the keyboard without activating the app, so the app the user was in gets it back when the panel hides; it closes on an Escape its content leaves. */
        public bool $panel = false,
        /** Native UI drawn by MyPHP: make it with Content::view(). */
        public ?Content $content = null,
        /** A web page instead: HTML to show, or a URL to load: http(s), file:, a scheme Protocol serves, or one without a scheme, "/" or "/settings", of the app's frontend (Page::loadURL). */
        public ?string $html = null,
        public ?string $url = null,
        /** The window's page: its preload script, trusted origins, developer tools, zoom and user agent; the developer tools serve native UI too. */
        public PageOptions $page = new PageOptions(),
        /**
         * Sizes the page area to its page's content, and follows it, within
         * $minWidth, $minHeight, $maxWidth and $maxHeight and the work area
         * of its display, as FlyoutOptions::$fitContent sizes a flyout
         *: a panel whose results grow and shrink, as a
         * launcher's. It follows the content only when the content's size
         * changes, and only in the dimension that changed, so a size the
         * user gives the window holds until then, and not while the window
         * is maximized or in full screen. Native UI ($content) does not fit.
         */
        public bool $fitContent = false,
        /** Remembers the window's position and size under this key across runs (WindowState). */
        public string $stateKey = '',
        /** 'default', or 'hidden' / 'hiddenInset': the title bar hides but the traffic lights stay, over the view, which draws its own title bar under them (Context::titleBar, Node::dragWindow); hiddenInset lowers the lights as a toolbar would. */
        public string $titleBarStyle = 'default',
        /** Moves the window controls of a window with a hidden title bar: [x, y] points from the window's top-left corner to the close button's; the bar leaves as much room below them as above. */
        public ?array $trafficLightPosition = null,
        /** Keeps a hidden title bar ($titleBarStyle) but hides its window controls, for an app that draws its own: Context::titleBar is then zero. */
        public bool $hideWindowButtons = false,
        /** Android native UI only: after a successful swap, monotonic time (ns), GL draw and EGL swap wall times (ms), not GPU timestamps. @var ?\Closure(int, float, float): void */
        public ?\Closure $onAndroidFrame = null,
    ) {}
}
