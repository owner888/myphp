<?php

declare(strict_types=1);

namespace MyPHP\Platform;

use MyPHP\Rectangle;
use MyPHP\UI\DisplayList;
use MyPHP\UI\Image;

/**
 * A native window (the reference implementation's platform.Window and, for native UI, its
 * Surface): the core window (\MyPHP\Window) does what the app asks
 * through it, and hears what happens to it. myphp's carries what a
 * player's window needs besides (the legacy full screen, fitting a film,
 * the players' pictures and the system materials under the content).
 */
interface Window
{
    public function handle(): mixed;

    public function setContent(Page $page, \MyPHP\WindowOptions $o): void;

    public function createSurface(\MyPHP\WindowOptions $o, \Closure $frame, ?\Closure $afterPresent): void;

    public function restoreFrame(Rectangle $r, bool $onDisplay): void;

    public function startFullScreen(): void;

    public function startMaximized(): void;

    public function isLegacyFullScreen(): bool;

    public function hasPopover(): bool;

    public function placeWebViews(): void;

    public function placeVideos(): void;

    public function newWebView(Page $page, bool $scrollToContainer, bool $transparent): WebView;

    public function contentView(): mixed;

    public function release(): void;

    public function show(): void;

    public function showInactive(): void;

    public function hide(): void;

    public function close(): void;

    public function setTitle(string $title): void;

    public function setRepresentedFile(string $path): void;

    public function setDocumentEdited(bool $edited): void;

    public function setBackgroundColor(array $rgba): void;

    public function themeChanged(): void;

    public function hasVibrancy(): bool;

    /** Whether the system draws Node::systemMaterial's materials under the content's holes; else myphp's own draws them (Node::systemMaterial). */
    public function hasSystemMaterials(): bool;

    /** The safe area: how far the content keeps from the window's top, right, bottom and left edges clear of the system's bars, the cutout and the home indicator (the mobile platforms; zeros on the desktop, whose title bar titleBar() tells). @return array{0: float, 1: float, 2: float, 3: float} */
    public function safeAreaInsets(): array;

    /** How high the software keyboard stands over the window's bottom edge, in points; 0 while it is hidden, and on the desktop. */
    public function keyboardHeight(): float;

    public function requestFrame(int $every = 1, bool $repaint = false): void;

    public function wake(float $seconds, bool $repaint): void;

    public function repaintAsked(): bool;

    public function displayRate(): float;

    /** Shows progress on the Dock icon or taskbar button: a ProgressBar state, $value 0 to 1. */
    public function setProgressBar(string $state, float $value): void;

    /** How the last frame was drawn, for FrameStats. */
    public function lastDraw(): string;

    public function backingScale(): float;

    public function isKey(): bool;

    public function setAcceptsFirstMouse(bool $on): void;

    public function setDropFormats(array $formats): void;

    public function command(string $cmd): void;

    public function passThrough(\Closure $at): void;

    public function lastFrame(): array;

    public function capture(): string;

    public function underFrame(): ?array;

    public function pageDrag(): void;

    public function hasHiddenTitleBar(): bool;

    public function sizeLimits(): array;

    public function frameSize(): array;

    public function startDrag(array $o): void;

    public function cancelDrag(): void;

    public function titleBar(): array;

    public function dragWindow(int $clicks): void;

    public function refreshRate(): float;

    public function showCursor(\MyPHP\UI\Cursor $cursor): void;

    public function setVibrancy(string $material): void;

    public function showing(): bool;

    public function isVisible(): bool;

    public function focus(): void;

    public function blur(): void;

    public function isFocused(): bool;

    public function minimize(): void;

    public function isMinimized(): bool;

    public function maximize(): void;

    public function unmaximize(): void;

    public function isMaximized(): bool;

    public function restore(): void;

    public function setFullScreen(bool $on): void;

    public function isFullScreen(): bool;

    public function setLegacyFullScreen(bool $on): void;

    public function center(): void;

    public function setBounds(Rectangle $r): void;

    public function bounds(): Rectangle;

    public function setContentBounds(Rectangle $r): void;

    public function contentBounds(): Rectangle;

    public function magnify(float $by): void;

    public function fitVideo(array $o): void;

    public function setMinimumSize(int $width, int $height): void;

    public function setMaximumSize(int $width, int $height): void;

    public function setAspectRatio(float $ratio): void;

    public function setResizable(bool $on): void;

    public function isResizable(): bool;

    public function setMovable(bool $on): void;

    public function isMovable(): bool;

    public function setFullSizeContentView(bool $on): void;

    public function setTitleBarHidden(bool $on): void;

    /** Applies SwiftUI's default split-view window chrome (hiddenInset title bar + sidebar material) when the caller left window options at defaults. */
    public function enableSplitChrome(): void;

    public function setMinimizable(bool $on): void;

    public function isMinimizable(): bool;

    public function setMaximizable(bool $on): void;

    /** How opaque the window's own close, minimize and zoom buttons are, 0...1: AppKit's standardWindowButton alphaValue. Where the system draws no such buttons over the content, nothing. */
    public function setWindowButtonAlpha(float $alpha): void;

    public function isMaximizable(): bool;

    public function setClosable(bool $on): void;

    public function isClosable(): bool;

    public function setAlwaysOnTop(bool $on): void;

    public function isAlwaysOnTop(): bool;

    public function setOpacity(float $v): void;

    public function opacity(): float;

    public function setHasShadow(bool $on): void;

    public function hasShadow(): bool;

    public function setWindowButtonVisibility(bool $visible): void;

    public function setIgnoreMouseEvents(bool $on): void;

    public function setContentProtection(bool $on): void;

    public function flashFrame(bool $flash): void;

    public function setVisibleOnAllWorkspaces(bool $on): void;

    public function placePopover(): void;

    public function snapshot(float $x, float $y, int $w, int $h): Image;

    /** Whether native UI asked for a frame it has not drawn (the reference implementation's frameAsked, which plugins/automation's idle reads). */
    public function framePending(): bool;

    /**
     * A key of the automation plugin pressed ($down) or released, as the
     * keyboard's go to native UI but typing nothing: its text comes in
     * automatedText (the reference implementation's key events, whose text comes in text events).
     * $code is the macOS key code, $plain the characters without Shift,
     * $mods UI\Key's.
     */
    public function automatedKey(bool $down, int $code, string $chars, string $plain, int $mods): void;

    /** Text of the automation plugin, as an input method commits it. */
    public function automatedText(string $text): void;

    /**
     * Chooses the item of the application menu at the end of $path, the
     * titles along it, as the menu bar does (the reference implementation's TestPerformMenuItem,
     * TestActivateMenuItem); throws a RuntimeException when there is none.
     * @param list<string> $path
     */
    public function chooseMenuItem(array $path): void;
}
