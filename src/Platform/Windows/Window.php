<?php

declare(strict_types=1);

namespace MyPHP\Platform\Windows;

use FFI;
use FFI\CData;
use MyPHP\{App, Rectangle, WindowOptions};
use MyPHP\Native\{D3d, Mem};
use MyPHP\Platform;
use MyPHP\Platform\Linux\Keys as LinuxKeys;
use MyPHP\Platform\Unsupported;
use MyPHP\UI\{Cursor, Image, Key, TextInputRange, TextInputTraits, TextState};

/**
 * A top-level window of Win32: its frame in
 * points, a pixel of its display's DPI over 96 a point (per monitor v2,
 * WM_DPICHANGED moving it to the size Windows suggests); its title bar
 * dark with the app's appearance (DWM); its events to the core: closing
 * asked (WM_CLOSE), closed, focus and blur (WM_ACTIVATE), moved, resized,
 * minimized and restored (WM_SIZE); the mouse and the wheel into the
 * core window's Input as Linux's window gives them: Ctrl
 * as the shortcut modifier (Command), the Windows key as Control, a press's
 * clicks counted by the double-click time and rectangle, a touchpad's pinch
 * (the wheel with Ctrl, not by notches) a magnification, the side buttons
 * keys back and forward; its menu bar the application menu's (Menus), its
 * items' shortcuts run before the keys go on (an editing role's after the
 * content leaves them), WM_COMMAND running an item; the keys as Linux's window gives them too (Keys:
 * macOS's codes by their place, what the layout types), then the text
 * WM_CHAR types (TranslateMessage's of the key), a key taken first typing
 * nothing; an input method's composition shown by the content (its own
 * window hidden), its candidates by the caret, its text typed, the input
 * context the window's only while a node takes text. Native UI's frames
 * are built when
 * asked for, from the queue (requestFrame), drawn by Direct3D 11 into the
 * window's swap chain (Native\D3d) and presented at the display's
 * refresh; WM_PAINT shows the last one again. Web pages come with
 * WebView2's stage.
 */
final class Window implements Platform\Window
{
    use Platform\DesktopPresentations;

    private ?OwnedSheet $ownedSheet = null;
    private const WS_OVERLAPPEDWINDOW = 0x00CF0000, WS_POPUP = 0x80000000, WS_CLIPCHILDREN = 0x02000000;
    private const
        WS_THICKFRAME = 0x00040000,
        WS_MINIMIZEBOX = 0x00020000,
        WS_MAXIMIZEBOX = 0x00010000,
        WS_CAPTION = 0x00C00000,
        WS_SYSMENU = 0x00080000
    ;
    private const
        WS_EX_TOPMOST = 0x8,
        WS_EX_TRANSPARENT = 0x20,
        WS_EX_TOOLWINDOW = 0x80,
        WS_EX_LAYERED = 0x80000,
        WS_EX_NOREDIRECTIONBITMAP = 0x00200000
    ;
    /** DWMWA_SYSTEMBACKDROP_TYPE, and the backdrops: none, Mica, Acrylic, Mica Alt (DWM_SYSTEMBACKDROP_TYPE). */
    private const
        DWMWA_SYSTEMBACKDROP_TYPE = 38,
        BACKDROP_NONE = 1,
        BACKDROP_MICA = 2,
        BACKDROP_ACRYLIC = 3,
        BACKDROP_MICA_ALT = 4
    ;
    private const GWL_STYLE = -16, GWL_EXSTYLE = -20;
    private const
        SWP_NOSIZE = 0x1,
        SWP_NOMOVE = 0x2,
        SWP_NOZORDER = 0x4,
        SWP_NOACTIVATE = 0x10,
        SWP_FRAMECHANGED = 0x20
    ;
    private const SW_HIDE = 0, SW_MAXIMIZE = 3, SW_SHOW = 5, SW_MINIMIZE = 6, SW_SHOWNA = 8, SW_RESTORE = 9;
    private const CURSORS = [
        'default' => 32512,
        'text' => 32513,
        'crosshair' => 32515,
        'pointer' => 32649,
        'move' => 32646,
        'grab' => 32646,
        'grabbing' => 32646,
        'ew-resize' => 32644,
        'e-resize' => 32644,
        'w-resize' => 32644,
        'col-resize' => 32644,
        'ns-resize' => 32645,
        'n-resize' => 32645,
        's-resize' => 32645,
        'row-resize' => 32645,
        'nwse-resize' => 32642,
        'nesw-resize' => 32643,
        'not-allowed' => 32648,
        'vertical-text' => 32513,
        'copy' => 32512,
        'alias' => 32512,
        'context-menu' => 32512,
    ]; // IDC_ of each

    /** @var array<int, self> the windows open, by their handles */
    private static array $open = [];

    public CData $hwnd;
    private bool $dead = false;
    /** Whether the window is being made: Windows sends its sizes and moves at once, while the core has no native of it yet, to hear them. */
    private bool $making = true;
    private bool $minimized = false;
    private ?\Closure $frame = null;
    private ?\Closure $afterPresent = null;
    private ?AlertPresenter $alerts = null;
    private bool $transparent = false;
    /** The material behind the content (WindowOptions::$vibrancy), '' for none; whether the window has no redirection bitmap, which a material behind the content needs, made so as it was made with one on a Windows that draws backdrops. */
    private string $vibrancy = '';
    private bool $noRedirect = false;
    /** Native UI's renderer, made with its surface. */
    private ?D3d $d3d = null;
    /** Whether a frame was asked for and not drawn yet; whether every ask since the last frame only paints again; whether the frame drawing now was such; whether one is drawing; whether the frame drawing asked for another. */
    private bool $asked = false, $repaintOnly = true, $repaintNow = false, $rendering = false, $again = false;
    /** @var array{0: int, 1: int, 2: float, 3: array{0: float, 1: float, 2: float, 3: float}} the last frame's pixels, pixels a point and clear color */
    private array $drawn = [0, 0, 1.0, [0.0, 0.0, 0.0, 0.0]];
    /** @var ?array{0: float, 1: float, 2: float, 3: float} the background set, 0 to 1 */
    private ?array $background = null;
    /** @var array{0: int, 1: int} */
    private array $minSize = [0, 0], $maxSize = [0, 0];
    private float $aspect = 0.0;
    private bool $movable = true;
    private bool $topmost = false;
    private bool $shadow = true;
    private ?Cursor $cursorShown = null;
    /** Whether the pointer's leaving is asked for (TrackMouseEvent); the buttons held, a bit each (0 left, 1 right, 2 middle), the window capturing the mouse while any is. */
    private bool $tracking = false;
    private int $buttons = 0;
    /** @var array{button: int, x: int, y: int, ms: int, clicks: int} the last press, in pixels and GetMessageTime's milliseconds: the next counts on from it */
    private array $lastPress = ['button' => -1, 'x' => 0, 'y' => 0, 'ms' => 0, 'clicks' => 0];
    /** Whether the last key pressed was taken (a command, the node taking its input, a key hook), so that its WM_CHAR types nothing; a high surrogate of WM_CHAR waiting for its pair. */
    private bool $keyTaken = false;
    private int $high = 0;
    /** Whether the window has its input context (a node takes text with input methods). */
    private bool $ime = true;
    /** What the text services were last told of the field with the keyboard (TextInputTraits::key): told again when it changes. */
    private string $traitsKey = '';
    /** The system's lines a wheel's notch scrolls (SPI_GETWHEELSCROLLLINES), asked once. */
    private static ?int $wheelLines = null;
    /** @var ?array{0: int, 1: int, 2: CData} the style, the extended one and the placement before full screen */
    private ?array $beforeFullScreen = null;

    /** The menu bar's menu, the owner of its items, and their shortcuts by "virtual key:modifiers" (the reference implementation's hmenu, owner, accels). @var array<string, int> */
    private ?CData $hmenu = null;
    /** The page the window shows, WebView2's. */
    private ?WebView $page = null;
    private int $menuOwner = 0;
    private array $accels = [];
    /** The taskbar button's progress, its state and value, put again when Explorer makes the button. @var array{0: string, 1: float} */
    private array $progress = ['', 0.0];

    public function __construct(
        private readonly Backend $b,
        public readonly \MyPHP\Window $w,
        WindowOptions $o,
        private readonly bool $panel,
    ) {
        $u = Win32::user32();
        Win32::registerClass('MyPHPWindow');
        $flyout = $w->flyoutState() !== null;
        $style = $o->frameless || $flyout ? self::WS_POPUP : self::WS_OVERLAPPEDWINDOW;
        if ($o->disableResize) {
            $style &= ~(self::WS_THICKFRAME | self::WS_MAXIMIZEBOX);
        }
        $ex = ($panel || $flyout ? self::WS_EX_TOOLWINDOW : 0) | ($o->alwaysOnTop ? self::WS_EX_TOPMOST : 0);
        $this->noRedirect = $o->vibrancy !== '' && MenuDraw::build() >= 22621; // Windows 11 22H2's system backdrops
        if ($this->noRedirect) {
            $ex |= self::WS_EX_NOREDIRECTIONBITMAP;
        }
        $parent = $w->parent()?->native();
        $this->hwnd = Win32::createWindow(
            'MyPHPWindow',
            $o->title,
            $style | self::WS_CLIPCHILDREN,
            $ex,
            fn(int $m, int $wp, int $lp): ?int => $this->message($m, $wp, $lp),
            -0x80000000,
            -0x80000000,
            100,
            100,
            $parent instanceof self ? $parent->hwnd : null,
        ); // CW_USEDEFAULT: where Windows puts a new window
        self::$open[Mem::addr($this->hwnd)] = $this;
        if (Taskbar::hasAppIcon()) {
            Taskbar::applyIcon($this->hwnd);
        }
        DragDrop::register($this); // drops on the content; OLE enumerates what a drag offers, so setDropFormats has nothing to set
        if ($o->vibrancy !== '') {
            $this->setVibrancy($o->vibrancy);
        }
        $this->topmost = $o->alwaysOnTop;
        if ($this->hasAppMenu() && $b->menus()->appMenu !== null) {
            $this->installMenu($b->menus()->appMenu);
        } // before its size, which counts the bar
        $this->sizeContent(max(1, $o->width), max(1, $o->height));
        if ($o->disableClose) {
            $this->setClosable(false);
        }
        if ($o->minWidth > 0 || $o->minHeight > 0) {
            $this->setMinimumSize($o->minWidth, $o->minHeight);
        }
        if ($o->maxWidth > 0 || $o->maxHeight > 0) {
            $this->setMaximumSize($o->maxWidth, $o->maxHeight);
        }
        if ($o->opacity > 0 && $o->opacity < 1) {
            $this->setOpacity($o->opacity);
        }
        $this->themeChanged();
        $this->making = false;
    }

    /** The open windows' natives. @return list<self> */
    public static function all(): array
    {
        return array_values(self::$open);
    }

    /** The window of the foreground one, if it is the app's. */
    public static function active(): ?self
    {
        return self::$open[Mem::addr(Win32::user32()->GetForegroundWindow())] ?? null;
    }

    /** The window's messages: what the core hears of, and the sizes it may take. */
    private function message(int $m, int $wp, int $lp): ?int
    {
        $u = Win32::user32();
        if ($this->making && in_array($m, [Win32::WM_MOVE, Win32::WM_SIZE, Win32::WM_ACTIVATE], true)) {
            return null; // the core has no native of the window yet
        }
        // The menus in the appearance and Windows 11's style: the bar the window draws, the popups' items drawn here.
        if (
            $this->hmenu !== null && ($r = MenuDraw::barMessage($this->hwnd, $m, $wp, $lp)) !== null
            || ($r = MenuDraw::message($this->hwnd, $m, $wp, $lp)) !== null
        ) {
            return $r;
        }
        if ($m === Taskbar::created()) {
            Taskbar::progress($this->hwnd, ...$this->progress);
            return 0;
        }
        switch ($m) {
            case Win32::WM_CLOSE:
                if ($this->w->shouldClose()) {
                    $this->close();
                }
                return 0;
            case Win32::WM_DESTROY:
                DragDrop::revoke($this);
                $this->dead = true;
                $this->closePresentations();
                $this->ownedSheet?->end();
                $this->alerts = null;
                $this->b->menus()->dropOwner($this->menuOwner); // the bar itself goes with the window
                $this->d3d?->release();
                $this->d3d = null;
                unset(self::$open[Mem::addr($this->hwnd)]);
                $this->w->closed();
                return 0;
            case Win32::WM_ACTIVATE:
                $this->w->nativeEvent(($wp & 0xFFFF) === 0 ? 'blur' : 'focus');
                if (($wp & 0xFFFF) !== 0) {
                    $this->page?->focus();
                } // the page has the keyboard of its window
                return null;
            case Win32::WM_MOVE:
                $this->w->nativeEvent('move');
                $this->page?->moved();
                return null;
            case Win32::WM_SIZE:
                if ($wp === 1) { // SIZE_MINIMIZED
                    if (!$this->minimized) {
                        $this->minimized = true;
                        $this->w->nativeEvent('minimize');
                    }
                    return null;
                }
                if ($this->minimized) {
                    $this->minimized = false;
                    $this->w->nativeEvent('restore');
                }
                $this->w->nativeEvent('resize');
                $this->page?->fit();
                $this->requestFrame();
                return null;
            case Win32::WM_DPICHANGED: // to its new display: the size Windows suggests, in the new DPI
                $r = $u->cast('RECT *', $lp);
                $u->SetWindowPos(
                    $this->hwnd,
                    0,
                    $r->left,
                    $r->top,
                    $r->right - $r->left,
                    $r->bottom - $r->top,
                    self::SWP_NOZORDER | self::SWP_NOACTIVATE,
                );
                $this->w->nativeEvent('resize');
                return 0;
            case Win32::WM_GETMINMAXINFO:
                $this->limits($u->cast('MINMAXINFO *', $lp));
                return 0;
            case Win32::WM_ERASEBKGND:
                return 1; // WM_PAINT paints it all
            case Win32::WM_PAINT:
                $this->paint();
                return 0;
            case Win32::WM_MOUSEMOVE:
            case Win32::WM_MOUSELEAVE:
            case Win32::WM_CAPTURECHANGED:
            case Win32::WM_LBUTTONDOWN:
            case Win32::WM_LBUTTONDBLCLK:
            case Win32::WM_RBUTTONDOWN:
            case Win32::WM_RBUTTONDBLCLK:
            case Win32::WM_MBUTTONDOWN:
            case Win32::WM_MBUTTONDBLCLK:
            case Win32::WM_LBUTTONUP:
            case Win32::WM_RBUTTONUP:
            case Win32::WM_MBUTTONUP:
            case Win32::WM_XBUTTONDOWN:
            case Win32::WM_XBUTTONDBLCLK:
            case Win32::WM_XBUTTONUP:
            case Win32::WM_APPCOMMAND:
            case Win32::WM_MOUSEWHEEL:
            case Win32::WM_MOUSEHWHEEL:
                return $this->pointer($m, $wp, $lp);
            case Win32::WM_KEYDOWN:
            case Win32::WM_SYSKEYDOWN:
            case Win32::WM_KEYUP:
            case Win32::WM_SYSKEYUP:
            case Win32::WM_CHAR:
            case Win32::WM_SYSCHAR:
                return $this->key($m, $wp, $lp);
            case Win32::WM_COMMAND:
                if (($wp >> 16) === 0 && $lp === 0) { // a menu item's, not an accelerator's or a control's
                    $this->b->menus()->command($wp & 0xFFFF, $this);
                    return 0;
                }
                return null;
            case Win32::WM_INITMENUPOPUP:
                if ((($lp >> 16) & 0xFFFF) === 0) { // not the window menu
                    $this->b->menus()->opening($wp);
                }
                return null;
            case Win32::WM_IME_SETCONTEXT: // the composition the content shows, not the input method's own window (ISC_SHOWUICOMPOSITIONWINDOW)
                return $u->DefWindowProcW($this->hwnd, $m, $wp, $lp & ~0x80000000);
            case Win32::WM_IME_STARTCOMPOSITION:
                $this->placeCaret();
                return 0;
            case Win32::WM_IME_COMPOSITION:
                $this->composition($lp);
                return 0;
            case Win32::WM_IME_ENDCOMPOSITION:
                $this->composed('', 0);
                return 0;
            case Win32::WM_IME_CHAR:
                return 0; // WM_IME_COMPOSITION's result typed it
            case Win32::WM_SETCURSOR:
                if (($lp & 0xFFFF) === 1 && $this->cursorShown !== null) { // HTCLIENT: the content's cursor
                    $u->SetCursor(
                        $this->cursorShown === Cursor::None
                            ? null
                            : $u->LoadCursorW(null, self::CURSORS[$this->cursorShown->value] ?? 32512),
                    );
                    return 1;
                }
                return null;
        }
        return null;
    }

    /**
     * The mouse's messages into the core window's Input (the reference implementation's surface's):
     * where in points, the modifiers held, a press's clicks; the mouse
     * captured while a button is held, so its release comes outside the
     * window too; its leaving asked for as it moves in. A right button's
     * release goes on to DefWindowProc, which sends WM_CONTEXTMENU.
     */
    private function pointer(int $m, int $wp, int $lp): ?int
    {
        $input = $this->w->input;
        if ($input === null) {
            return null;
        }
        $u = Win32::user32();
        $s = $this->scale();
        $result = 0;
        switch ($m) {
            case Win32::WM_MOUSELEAVE:
                $this->tracking = false;
                $input->mouseInside = false;
                break;
            case Win32::WM_CAPTURECHANGED:
                $this->buttons = 0;
                return 0;
            case Win32::WM_MOUSEMOVE:
                if (!$this->tracking) {
                    $t = $u->new('TRACKMOUSEEVENT');
                    $t->cbSize = FFI::sizeof($t);
                    $t->dwFlags = 0x2; // TME_LEAVE
                    $t->hwndTrack = $this->hwnd;
                    $u->TrackMouseEvent(FFI::addr($t));
                    $this->tracking = true;
                }
                [$x, $y] = [self::low($lp) / $s, self::high($lp) / $s];
                $input->mouse($x, $y);
                $input->mods = self::mods();
                $input->push(($wp & 0x1) !== 0 ? ['drag', $x, $y, hrtime(true)] : ['move', $x, $y]); // MK_LBUTTON
                break;
            case Win32::WM_LBUTTONDOWN:
            case Win32::WM_LBUTTONDBLCLK:
            case Win32::WM_RBUTTONDOWN:
            case Win32::WM_RBUTTONDBLCLK:
            case Win32::WM_MBUTTONDOWN:
            case Win32::WM_MBUTTONDBLCLK:
                $button = match ($m) {
                    Win32::WM_RBUTTONDOWN, Win32::WM_RBUTTONDBLCLK => 1,
                    Win32::WM_MBUTTONDOWN, Win32::WM_MBUTTONDBLCLK => 2,
                    default => 0,
                };
                $u->SetFocus($this->hwnd);
                if ($this->buttons === 0) {
                    $u->SetCapture($this->hwnd);
                }
                $this->buttons |= 1 << $button;
                [$px, $py] = [self::low($lp), self::high($lp)];
                $mods = self::mods();
                $input->mouse($px / $s, $py / $s);
                $input->mods = $mods;
                $input->push([
                    'down',
                    $px / $s,
                    $py / $s,
                    $button,
                    $this->clicks($button, $px, $py),
                    $mods,
                    hrtime(true),
                ]);
                break;
            case Win32::WM_LBUTTONUP:
            case Win32::WM_RBUTTONUP:
            case Win32::WM_MBUTTONUP:
                $button = match ($m) {
                    Win32::WM_RBUTTONUP => 1,
                    Win32::WM_MBUTTONUP => 2,
                    default => 0,
                };
                $this->buttons &= ~(1 << $button);
                if ($this->buttons === 0) {
                    $u->ReleaseCapture();
                }
                [$x, $y] = [self::low($lp) / $s, self::high($lp) / $s];
                $mods = self::mods();
                $input->mouse($x, $y);
                $input->mods = $mods;
                $input->push(['up', $x, $y, $button, $this->lastPress['clicks'], $mods, hrtime(true)]);
                $result = $m === Win32::WM_RBUTTONUP ? null : 0;
                break;
            case Win32::WM_XBUTTONDOWN:
            case Win32::WM_XBUTTONDBLCLK:
            case Win32::WM_XBUTTONUP:
                // The side buttons go back and forward as they are let go, as Windows's apps do (DefWindowProc's WM_APPCOMMAND, which taking them leaves out).
                if ($m === Win32::WM_XBUTTONUP) {
                    $input->push(['key', '', (($wp >> 16) & 0xFFFF) === 2 ? Key::FORWARD : Key::BACK, self::mods()]); // XBUTTON2
                }
                $result = 1;
                break;
            case Win32::WM_APPCOMMAND: // devices that send commands for back and forward rather than buttons
                $key = match (($lp >> 16) & 0x0FFF) {
                    1 => Key::BACK,
                    2 => Key::FORWARD,
                    default => null,
                }; // APPCOMMAND_BROWSER_BACKWARD, _FORWARD
                if ($key === null) {
                    return null;
                }
                $input->push(['key', '', $key, self::mods()]);
                $result = 1;
                break;
            case Win32::WM_MOUSEWHEEL:
            case Win32::WM_MOUSEHWHEEL:
                $pt = $u->new('POINT');
                $pt->x = self::low($lp);
                $pt->y = self::high($lp);
                $u->ScreenToClient($this->hwnd, FFI::addr($pt));
                [$x, $y] = [$pt->x / $s, $pt->y / $s];
                $delta = self::high($wp);
                $precise = ($delta % 120) !== 0;
                $mods = self::mods();
                $input->mouse($x, $y);
                $input->mods = $mods;
                if ($m === Win32::WM_MOUSEWHEEL && $precise && ($wp & 0x8) !== 0) { // MK_CONTROL: a touchpad's pinch, which Windows sends as scrolling with Ctrl; three notches' worth zoom twice as large
                    $input->push(['magnify', $x, $y, exp((($delta / 120) * M_LN2) / 3) - 1, 0]);
                    break;
                }
                // A line of the system's lines a notch is 33 points, as browsers scroll about 100 a notch at the default 3; up and left positive, as the content moves.
                $dist = ($delta / 120) * self::wheelLines() * 33;
                $input->push(
                    $m === Win32::WM_MOUSEWHEEL
                        ? ['scroll', $x, $y, 0.0, $dist, $precise, false]
                        : ['scroll', $x, $y, -$dist, 0.0, $precise, false],
                );
                break;
        }
        $this->requestFrame();
        return $result;
    }

    /**
     * The keys' messages (the reference implementation's surface's): a key pressed to press(),
     * one let go to the Input; WM_CHAR's text typed unless its key was
     * taken, control characters coming as their keys. With Alt (the
     * WM_SYS ones) they go on to DefWindowProc after, so that Alt+F4,
     * Alt+Space and F10 keep working, unless the content took the key.
     * Keys an input method takes (VK_PROCESSKEY) and text sent as keys
     * (VK_PACKET) come as their text.
     */
    private function key(int $m, int $wp, int $lp): ?int
    {
        $input = $this->w->input;
        if ($input === null) {
            return null;
        }
        $sys = $m === Win32::WM_SYSKEYDOWN || $m === Win32::WM_SYSKEYUP || $m === Win32::WM_SYSCHAR;
        switch ($m) {
            case Win32::WM_KEYDOWN:
            case Win32::WM_SYSKEYDOWN:
                $this->keyTaken = false;
                $input->mods = self::mods();
                if (Keys::isModifier($wp) || $wp === 0xE5 || $wp === 0xE7) { // VK_PROCESSKEY, VK_PACKET
                    break;
                }
                if ($this->b->menus()->shortcut($this->accels, $wp, false, $this, ($lp & (1 << 30)) !== 0)) {
                    $this->keyTaken = true; // the app's item's, before the content
                    break;
                }
                [$code, $chars] = Keys::of($wp, $lp);
                $this->keyTaken =
                    $this->press(
                        $code,
                        $chars,
                        Keys::plain($wp, $lp, $code, $chars),
                        self::mods(),
                        ($lp & (1 << 30)) !== 0,
                    ) || $this->b->menus()->shortcut($this->accels, $wp, true, $this, ($lp & (1 << 30)) !== 0); // an editing role's, which the content left
                break;
            case Win32::WM_KEYUP:
            case Win32::WM_SYSKEYUP:
                $mods = self::mods();
                $input->mods = $mods;
                if (Keys::isModifier($wp) || $wp === 0xE5 || $wp === 0xE7) {
                    break;
                }
                [$code, $chars] = Keys::of($wp, $lp);
                $input->push(['keyup', $chars, $code, $mods, Keys::plain($wp, $lp, $code, $chars)]);
                break;
            case Win32::WM_SYSCHAR:
                return $this->keyTaken ? 0 : null; // Alt and a letter: the window's menu, unless the content took the key
            case Win32::WM_CHAR:
                if ($this->keyTaken) {
                    return 0;
                }
                if ($wp >= 0xD800 && $wp < 0xDC00) {
                    $this->high = $wp;
                    return 0;
                }
                if ($wp >= 0xDC00 && $wp < 0xE000) {
                    $text = (string) iconv('UTF-16LE', 'UTF-8', pack('v2', $this->high, $wp));
                    $this->high = 0;
                } elseif ($wp < 0x20 || $wp === 0x7F) {
                    return 0; // control characters come as keys
                } else {
                    $text = mb_chr($wp, 'UTF-8');
                }
                $this->typed($text);
                return 0;
        }
        $this->requestFrame();
        return $sys && !$this->keyTaken ? null : 0;
    }

    /**
     * A key past the modifiers, as Linux's press(): to the field's key hook,
     * then the Edit menu's commands (Ctrl and X, C, V, A, Z, Y: the menu
     * bar leaves them to the content), then the node taking its input as
     * it comes, then the text system's command of a key that types nothing.
     * Reports whether one took it, so that its WM_CHAR types nothing.
     */
    private function press(int $code, string $chars, string $plain, int $mods, bool $repeat): bool
    {
        $input = $this->w->input;
        if ($input->textKey($code, $chars, $mods)) {
            return true;
        }
        $input->mods = $mods & Key::MODIFIERS;
        if (($mods & Key::COMMAND) !== 0 && ($edit = LinuxKeys::editCommand($code, $mods)) !== null) {
            $input->push(['edit', $edit]);
            return true;
        }
        if ($input->push(['key', $chars, $code, $mods, $repeat, $plain])) {
            return true; // a node taking its input as it comes took it
        }
        if ($input->client !== null && !$input->inputMethod) {
            return false; // WM_CHAR types the layout's characters
        }
        $selector = LinuxKeys::selector($code, $mods);
        if ($selector === null) {
            return false;
        }
        if ($input->client === null && ($input->focus === null || !$input->focus->command($selector))) {
            $input->push(['command', $selector]);
        }
        return true;
    }

    /** Text typed (WM_CHAR's), or the automation plugin's, as Linux's commit: to the client of the node taking text, the field focused, or the node taking it. */
    private function typed(string $s): void
    {
        $input = $this->w->input;
        if ($input === null || $s === '') {
            return;
        }
        if ($input->client !== null) {
            $input->client->replaceText(null, $s);
        } elseif ($input->focus === null) {
            $input->composing = '';
            $input->push(['insert', $s]);
        } else {
            $input->focus->insert($s);
        }
        $this->requestFrame();
    }

    /**
     * WM_IME_COMPOSITION (the reference implementation's surface's): the text it settled on typed
     * (GCS_RESULTSTR), then the composition, its caret, shown
     * (GCS_COMPSTR, GCS_CURSORPOS); the candidates moved to the caret.
     */
    private function composition(int $lp): void
    {
        $imm = Win32::imm32();
        $himc = $imm->ImmGetContext($this->hwnd);
        if ($himc === null) {
            return;
        }
        try {
            if (($lp & 0x800) !== 0 && ($text = self::imeString($himc, 0x800)) !== '') {
                $this->typed($text);
            }
            if (($lp & 0x8) !== 0) {
                $text = self::imeString($himc, 0x8);
                $units = max(0, $imm->ImmGetCompositionStringW($himc, 0x80, null, 0)); // its caret, in UTF-16 units
                $u16 = (string) iconv('UTF-8', 'UTF-16LE', $text);
                $this->composed($text, mb_strlen(
                    (string) iconv('UTF-16LE', 'UTF-8', substr($u16, 0, min($units, strlen($u16) >> 1) * 2)),
                    'UTF-8',
                ));
            }
        } finally {
            $imm->ImmReleaseContext($this->hwnd, $himc);
        }
        $this->placeCaret();
    }

    /** A string of the input context's composition, of GCS_ $which. */
    private static function imeString(CData $himc, int $which): string
    {
        $imm = Win32::imm32();
        $n = $imm->ImmGetCompositionStringW($himc, $which, null, 0);
        if ($n <= 0) {
            return '';
        }
        $buf = $imm->new("uint8_t[$n]");
        $imm->ImmGetCompositionStringW($himc, $which, $buf, $n);
        return (string) iconv('UTF-16LE', 'UTF-8', FFI::string($buf, $n));
    }

    /** The input method's composition, $caret characters into it, shown, as Linux's preedit: by the client of the node taking text, the field focused, or the node taking it; '' ends it. */
    private function composed(string $s, int $caret): void
    {
        $input = $this->w->input;
        if ($input === null) {
            return;
        }
        $caret = min($caret, mb_strlen($s, 'UTF-8'));
        $byte = strlen(mb_substr($s, 0, $caret, 'UTF-8'));
        if ($input->client !== null) {
            $u = TextState::utf16Index($s, $byte);
            $input->client->setMarkedText(null, $s, new TextInputRange($u, $u));
        } elseif ($input->focus === null) {
            if ($input->textCaret !== null) {
                $input->composing = $s;
                $input->push(['compose', $s, $caret]);
            }
        } elseif ($s === '') {
            if ($input->focus->marked !== null) {
                $input->focus->setMarked('', 0);
            }
        } else {
            $input->focus->setMarked($s, $byte);
        }
        $this->requestFrame();
    }

    /**
     * The input context the window's while a node takes text with input
     * methods, none otherwise, so keys type the layout's characters
     * (the reference implementation's SetTextInput; one taken away completes what it composed),
     * nor while it is a password's, as Windows' own password fields; the
     * input scope the field asks of the touch keyboard (inputScope());
     * its composition and candidates by the caret of the node taking text,
     * in pixels, as Linux's placeCaret.
     */
    private function placeCaret(): void
    {
        $input = $this->w->input;
        if ($input === null || $this->dead) {
            return;
        }
        if (($key = TextInputTraits::key($input->focus)) !== $this->traitsKey) {
            $this->traitsKey = $key;
            Win32::msctf()->SetInputScope($this->hwnd, self::inputScope($input->focus));
        }
        $imm = Win32::imm32();
        $active =
            ($input->focus !== null || $input->client !== null || $input->textCaret !== null)
            && ($input->client === null || $input->inputMethod)
            && !($input->focus?->password ?? false);
        if ($active !== $this->ime) {
            $this->ime = $active;
            if (!$active && ($himc = $imm->ImmGetContext($this->hwnd)) !== null) {
                $imm->ImmNotifyIME($himc, 0x15, 0x1, 0); // NI_COMPOSITIONSTR, CPS_COMPLETE
                $imm->ImmReleaseContext($this->hwnd, $himc);
            }
            $imm->ImmAssociateContextEx($this->hwnd, null, $active ? 0x10 : 0); // IACE_DEFAULT, or none
        }
        if (!$active || ($himc = $imm->ImmGetContext($this->hwnd)) === null) {
            return;
        }
        if ($input->client !== null) {
            $r = $input->client->selection()->range->normalized();
            [[$x, $y, $w, $h]] = $input->clientRect(new TextInputRange($r->start, $r->start));
        } else {
            $f = $input->focus;
            [$x, $y, $w, $h] = $input->caretRect($f === null ? 0 : TextState::utf16Index($f->text, $f->cursor));
        }
        $s = $this->scale();
        [$px, $py, $ph] = [(int) round($x * $s), (int) round($y * $s), max(1, (int) round($h * $s))];
        $cf = $imm->new('COMPOSITIONFORM');
        $cf->dwStyle = 0x2; // CFS_POINT
        $cf->ptCurrentPos->x = $px;
        $cf->ptCurrentPos->y = $py;
        $imm->ImmSetCompositionWindow($himc, FFI::addr($cf));
        $cand = $imm->new('CANDIDATEFORM');
        $cand->dwStyle = 0x80; // CFS_EXCLUDE: below the caret, never over it
        $cand->ptCurrentPos->x = $px;
        $cand->ptCurrentPos->y = $py + $ph;
        $cand->rcArea->left = $px;
        $cand->rcArea->top = $py;
        $cand->rcArea->right = $px + 1;
        $cand->rcArea->bottom = $py + $ph;
        $imm->ImmSetCandidateWindow($himc, FFI::addr($cand));
        $imm->ImmReleaseContext($this->hwnd, $himc);
    }

    /**
     * The InputScope the field $f asks of the touch keyboard and the input
     * methods (null: none, IS_DEFAULT): its keyboardType()'s, else what it
     * holds (textContentType()). A password's is the default, Windows
     * wanting its text services off rather than IS_PASSWORD, unless it is a
     * PIN on a number pad.
     */
    public static function inputScope(?TextState $f): int
    {
        $t = $f?->traits;
        $scope = match ($t?->keyboard) {
            \KeyboardType::asciiCapable => 40, // IS_ALPHANUMERIC_HALFWIDTH
            \KeyboardType::numbersAndPunctuation, \KeyboardType::decimalPad => 29, // IS_NUMBER
            \KeyboardType::URL => 1, // IS_URL
            \KeyboardType::numberPad => 28, // IS_DIGITS
            \KeyboardType::phonePad => 32, // IS_TELEPHONE_FULLTELEPHONENUMBER
            \KeyboardType::emailAddress => 5, // IS_EMAIL_SMTPEMAILADDRESS
            \KeyboardType::webSearch => 50, // IS_SEARCH
            null, \KeyboardType::default, \KeyboardType::namePhonePad, \KeyboardType::twitter => match (
                $t?->contentType
            ) {
                \TextContentType::username => 6, // IS_LOGINNAME
                \TextContentType::emailAddress => 5,
                \TextContentType::URL => 1,
                \TextContentType::telephoneNumber => 32,
                \TextContentType::oneTimeCode => 28,
                \TextContentType::name => 7, // IS_PERSONALNAME_FULLNAME
                \TextContentType::givenName => 9, // IS_PERSONALNAME_GIVENNAME
                \TextContentType::familyName => 11, // IS_PERSONALNAME_SURNAME
                \TextContentType::streetAddressLine1, \TextContentType::streetAddressLine2 => 15, // IS_ADDRESS_STREET
                \TextContentType::addressCity => 17, // IS_ADDRESS_CITY
                \TextContentType::addressState => 16, // IS_ADDRESS_STATEORPROVINCE
                \TextContentType::postalCode => 14, // IS_ADDRESS_POSTALCODE
                null, \TextContentType::password, \TextContentType::newPassword => 0, // IS_DEFAULT
            },
        };
        return ($f?->password ?? false) && $scope !== 28 && $scope !== 29 ? 0 : $scope;
    }

    /** A press's clicks: one more than the last's of the same button within the double-click time and rectangle, centered on it, at the window's DPI; one otherwise. */
    private function clicks(int $button, int $x, int $y): int
    {
        $u = Win32::user32();
        $dpi = $u->GetDpiForWindow($this->hwnd);
        $ms = $u->GetMessageTime();
        $p = $this->lastPress;
        $near =
            abs($x - $p['x']) <= ($u->GetSystemMetricsForDpi(36, $dpi) / 2)
            && abs($y - $p['y']) <= ($u->GetSystemMetricsForDpi(37, $dpi) / 2); // SM_CXDOUBLECLK, SM_CYDOUBLECLK
        $clicks = $p['clicks'] > 0
        && $p['button'] === $button
        && (($ms - $p['ms']) & 0xFFFFFFFF) <= $u->GetDoubleClickTime()
        && $near
            ? $p['clicks'] + 1
            : 1;
        $this->lastPress = ['button' => $button, 'x' => $x, 'y' => $y, 'ms' => $ms, 'clicks' => $clicks];
        return $clicks;
    }

    /** The modifiers held, as Linux's window gives them: Ctrl the shortcut modifier (Command), Alt Option, the Windows key Control. */
    private static function mods(): int
    {
        $u = Win32::user32();
        $down = fn(int $vk): bool => ($u->GetKeyState($vk) & 0x8000) !== 0;
        return (
            ($down(0x10) ? Key::SHIFT : 0)
            | ($down(0x11) ? Key::COMMAND : 0)
            | ($down(0x12) ? Key::OPTION : 0)
            | ($down(0x5B) || $down(0x5C) ? Key::CONTROL : 0)
        ); // VK_SHIFT, VK_CONTROL, VK_MENU, VK_LWIN, VK_RWIN
    }

    /** A message's low and high words, signed (a point's x and y, a wheel's delta). */
    private static function low(int $v): int
    {
        $v &= 0xFFFF;
        return $v >= 0x8000 ? $v - 0x10000 : $v;
    }

    private static function high(int $v): int
    {
        return self::low($v >> 16);
    }

    private static function wheelLines(): int
    {
        if (self::$wheelLines === null) {
            $n = Win32::user32()->new('uint32_t');
            $ok = Win32::user32()->SystemParametersInfoW(0x68 /* SPI_GETWHEELSCROLLLINES */, 0, FFI::addr($n), 0) !== 0;
            self::$wheelLines = $ok && $n->cdata > 0 && $n->cdata < 100 ? $n->cdata : 3;
        }
        return self::$wheelLines;
    }

    /**
     * WM_PAINT: the last frame shown again, at the size now (as Linux's
     * render signal); before native UI's first, or for a window of no
     * native UI, the background painted.
     */
    private function paint(): void
    {
        $u = Win32::user32();
        $ps = $u->new('PAINTSTRUCT');
        $dc = $u->BeginPaint($this->hwnd, FFI::addr($ps));
        if ($this->d3d !== null && $this->drawn[0] > 0 && !$this->rendering) {
            $u->EndPaint($this->hwnd, FFI::addr($ps));
            [$pw, $ph] = $this->clientPixels();
            $this->d3d->draw($this->d3d->lastList(), $pw, $ph, $this->drawn[2], $this->clearColor());
            $this->d3d->present();
            return;
        }
        [$r, $g, $b] = $this->clearColor();
        $gdi = Win32::gdi32();
        $brush = $gdi->CreateSolidBrush(
            (int) round($r * 255) | ((int) round($g * 255) << 8) | ((int) round($b * 255) << 16),
        ); // COLORREF: 0x00BBGGRR
        $u->FillRect($dc, FFI::addr($ps->rcPaint), $brush);
        $gdi->DeleteObject($brush);
        $u->EndPaint($this->hwnd, FFI::addr($ps));
    }

    /** The client area's size in pixels, one at least each way. @return array{0: int, 1: int} */
    private function clientPixels(): array
    {
        $r = Win32::user32()->new('RECT');
        Win32::user32()->GetClientRect($this->hwnd, FFI::addr($r));
        return [max(1, $r->right - $r->left), max(1, $r->bottom - $r->top)];
    }

    /**
     * A frame built and drawn, from the queue: the list built at the client
     * area's size in points, drawn at its pixels, presented; another asked
     * for meanwhile (an animation's) follows at the queue's next turn,
     * Present having waited for the display's refresh.
     */
    private function frameNow(): void
    {
        $this->asked = false;
        $this->repaintNow = $this->repaintOnly;
        $this->repaintOnly = true;
        if ($this->d3d === null || $this->dead || $this->minimized) {
            return;
        }
        $this->rendering = true;
        try {
            [$pw, $ph] = $this->clientPixels();
            $scale = $this->scale();
            $text = App::text();
            $this->d3d->setAtlasScale($text->scale());
            $this->d3d->setDark(App::theme()->dark);
            $list = $this->d3d->nextList();
            ($this->frame)($list, $pw / $scale, $ph / $scale);
            if ($this->dead) {
                return;
            }
            $clear = $this->clearColor();
            $this->d3d->draw($list, $pw, $ph, $scale * $list->zoom, $clear);
            $this->d3d->present();
            $this->drawn = [$pw, $ph, $scale * $list->zoom, $clear];
            $this->afterPresent?->__invoke();
            $this->w->runtime?->framePresented();
            $this->placeCaret();
        } finally {
            $this->rendering = false;
        }
        $this->syncPresentations();
        if ($this->again) {
            $this->again = false;
            $this->requestFrame(1, $this->repaintOnly);
        }
    }

    /** What native UI clears to: transparent, the background set, or the theme's. @return array{0: float, 1: float, 2: float, 3: float} */
    private function clearColor(): array
    {
        if ($this->transparent || $this->hasVibrancy()) {
            return [0.0, 0.0, 0.0, 0.0];
        }
        if ($this->background !== null) {
            return $this->background;
        }
        $rgb = App::theme()->background;
        return [(($rgb >> 16) & 255) / 255, (($rgb >> 8) & 255) / 255, ($rgb & 255) / 255, 1.0];
    }

    /** The smallest and largest frames the window may take, of its content's limits in points (WM_GETMINMAXINFO). */
    private function limits(CData $mmi): void
    {
        [$fw, $fh] = $this->frameExtra();
        $s = $this->scale();
        if ($this->minSize[0] > 0) {
            $mmi->ptMinTrackSize->x = (int) round($this->minSize[0] * $s) + $fw;
        }
        if ($this->minSize[1] > 0) {
            $mmi->ptMinTrackSize->y = (int) round($this->minSize[1] * $s) + $fh;
        }
        if ($this->maxSize[0] > 0) {
            $mmi->ptMaxTrackSize->x = (int) round($this->maxSize[0] * $s) + $fw;
        }
        if ($this->maxSize[1] > 0) {
            $mmi->ptMaxTrackSize->y = (int) round($this->maxSize[1] * $s) + $fh;
        }
    }

    /** Pixels a point: the window's DPI over 96. */
    private function scale(): float
    {
        $dpi = Win32::user32()->GetDpiForWindow($this->hwnd);
        return $dpi > 0 ? $dpi / 96 : 1.0;
    }

    /** The frame's width and height beyond the content's, in pixels, as the window's style makes them at its DPI. @return array{0: int, 1: int} */
    private function frameExtra(): array
    {
        $u = Win32::user32();
        $r = $u->new('RECT');
        $u->AdjustWindowRectExForDpi(
            FFI::addr($r),
            $this->style(),
            $this->hmenu !== null ? 1 : 0,
            $this->exStyle(),
            $u->GetDpiForWindow($this->hwnd),
        );
        return [$r->right - $r->left, $r->bottom - $r->top];
    }

    private function style(): int
    {
        return Win32::user32()->GetWindowLongPtrW($this->hwnd, self::GWL_STYLE) & 0xFFFFFFFF;
    }

    private function exStyle(): int
    {
        return Win32::user32()->GetWindowLongPtrW($this->hwnd, self::GWL_EXSTYLE) & 0xFFFFFFFF;
    }

    private function setStyleBits(int $index, int $bits, bool $on): void
    {
        $u = Win32::user32();
        $now = $u->GetWindowLongPtrW($this->hwnd, $index);
        $u->SetWindowLongPtrW($this->hwnd, $index, $on ? $now | $bits : $now & ~$bits);
        $u->SetWindowPos(
            $this->hwnd,
            0,
            0,
            0,
            0,
            0,
            self::SWP_NOMOVE | self::SWP_NOSIZE | self::SWP_NOZORDER | self::SWP_NOACTIVATE | self::SWP_FRAMECHANGED,
        );
    }

    /** The window sized so that its content is $w by $h points. */
    private function sizeContent(int $w, int $h): void
    {
        [$fw, $fh] = $this->frameExtra();
        $s = $this->scale();
        [$pw, $ph] = [(int) round($w * $s), (int) round($h * $s)];
        $u = Win32::user32();
        $u->SetWindowPos(
            $this->hwnd,
            0,
            0,
            0,
            $pw + $fw,
            $ph + $fh,
            self::SWP_NOMOVE | self::SWP_NOZORDER | self::SWP_NOACTIVATE,
        );
        // grown by what the content still lacks: AdjustWindowRectEx counts a menu bar of one line as the system draws it, and MenuDraw draws Windows 11's taller, as a bar too wide for its window wraps
        [$cw, $ch] = $this->clientPixels();
        if ($this->hmenu !== null && ($cw !== $pw || $ch !== $ph)) {
            $u->SetWindowPos(
                $this->hwnd,
                0,
                0,
                0,
                $pw + $fw + $pw - $cw,
                $ph + $fh + $ph - $ch,
                self::SWP_NOMOVE | self::SWP_NOZORDER | self::SWP_NOACTIVATE,
            );
        }
    }

    /** $px pixels in points, of the window's scale. */
    private function pt(int $px): int
    {
        return (int) round($px / $this->scale());
    }

    private function px(int $pt): int
    {
        return (int) round($pt * $this->scale());
    }

    public function handle(): mixed
    {
        return $this->hwnd;
    }

    /** A page of WebView2 fills the client area, made as the environment is, fit as the window is resized. */
    public function setContent(Platform\Page $page, WindowOptions $o): void
    {
        if (!$page instanceof WebView) {
            throw new Unsupported('myphp: a page of another backend');
        }
        $this->page = $page;
        $page->attach($this);
        if ($this->hasVibrancy()) {
            $page->background([0, 0, 0, 0]);
        } // the material through the page
    }

    /** Native UI's surface: a renderer of Direct3D 11 drawing into the window, the text system's atlases its, the first frame asked for. */
    public function createSurface(WindowOptions $o, \Closure $frame, ?\Closure $afterPresent): void
    {
        $this->frame = $frame;
        $this->afterPresent = $afterPresent;
        if (!$this->panel && $this->w->flyoutState() === null) {
            $this->w->runtime->nativeDialogs = true;
            $this->w->runtime->nativeSheets = true;
            $this->alerts = new AlertPresenter($this->hwnd, $this->w->runtime);
        }
        $this->transparent = $o->transparent;
        $text = App::text();
        $this->d3d = new D3d();
        $this->d3d->attachAtlas($text->atlas, $text->scale());
        $this->d3d->attachImages($text->images);
        [$pw, $ph] = $this->clientPixels();
        $this->d3d->attach($this->hwnd, $pw, $ph, $this->noRedirect);
        $this->requestFrame();
    }

    public function restoreFrame(Rectangle $r, bool $onDisplay): void
    {
        if ($onDisplay) {
            $this->setBounds($r);
            return;
        }
        $this->sizeContent(max(1, $r->width), max(1, $r->height));
        $this->center();
    }

    public function startFullScreen(): void
    {
        $this->setFullScreen(true);
    }

    public function startMaximized(): void
    {
        $this->maximize();
    }

    public function isLegacyFullScreen(): bool
    {
        return false;
    }

    public function hasPopover(): bool
    {
        return false;
    }

    /**
     * The web views where the content placed them this frame, hidden where
     * it placed none (Linux's placeWebViews): a node focused on one gives
     * it the keyboard, at its page's first or last element when tabbed into.
     */
    public function placeWebViews(): void
    {
        $views = $this->w->webViewList();
        if ($views === []) {
            return;
        }
        $rt = $this->w->runtime;
        $places = [];
        foreach ($rt->webPlaces as $p) {
            $places[spl_object_id($p['view'])] = $p; // a web view built twice shows where it was built last
        }
        foreach ($views as $v) {
            $p = $places[spl_object_id($v)] ?? null;
            $v->place(
                $p === null ? null : $rt->windowRect($p['frame']),
                $p === null ? null : $rt->windowRect($p['clip']),
                0.0,
            );
        }
        $node = null;
        foreach ($places as $p) {
            if ($p['id'] === $rt->focus) {
                $node = $p;
            }
        }
        if ($node !== null && $rt->focus !== $this->webFocus) {
            $rt->focusFromKeyboard()
                ? $node['view']->tabInto(($this->w->input->mods & Key::SHIFT) !== 0)
                : $node['view']->focus();
        }
        $this->webFocus = $node === null ? null : $rt->focus;
    }

    /** The node the web view with the keyboard was placed for, as it got it. */
    private ?int $webFocus = null;

    public function placeVideos(): void {}

    /** A web view in the window's native UI: its page in a child window (EmbeddedWebView). */
    public function newWebView(Platform\Page $page, bool $scrollToContainer, bool $transparent): Platform\WebView
    {
        if (!$page instanceof WebView) {
            throw new Unsupported('myphp: a page of another backend');
        }
        if ($transparent) {
            $page->background([0, 0, 0, 0]);
        }
        return new EmbeddedWebView($this, $page);
    }

    public function contentView(): mixed
    {
        return $this->hwnd;
    }

    public function release(): void
    {
        $this->d3d?->release();
        $this->d3d = null;
    }

    /** @internal */
    public function hostSheet(Platform\DesktopSheet $sheet): void
    {
        $this->hostedSheet = $sheet;
        $this->ownedSheet = new OwnedSheet($this->w->parent()->nativeHandle(), $this->hwnd);
        if ($this->hmenu !== null) {
            $this->installMenu(null);
        }
        $this->setMinimizable(false);
    }

    /** @internal */
    public function fitSheet(int $width, int $height, bool $locked): void
    {
        $this->setClosable(!$locked);
        $this->ownedSheet->fit($width, $height);
    }

    /** @internal */
    public function presentSheet(): bool
    {
        $shown = $this->ownedSheet->present();
        if ($shown) {
            $this->requestFrame();
        }
        return $shown;
    }

    public function show(): void
    {
        $u = Win32::user32();
        $u->ShowWindow($this->hwnd, $this->minimized ? self::SW_RESTORE : self::SW_SHOW);
        $u->SetForegroundWindow($this->hwnd);
        if ($this->w->runtime?->dialog?->shown || $this->w->runtime?->sheet?->shown) {
            $this->requestFrame();
        }
    }

    public function showInactive(): void
    {
        Win32::user32()->ShowWindow($this->hwnd, self::SW_SHOWNA);
        if ($this->w->runtime?->dialog?->shown || $this->w->runtime?->sheet?->shown) {
            $this->requestFrame();
        }
    }

    public function hide(): void
    {
        if ($this->dead) {
            return; // Hiding all windows may already have dismissed this owned sheet.
        }
        $this->closePresentations();
        Win32::user32()->ShowWindow($this->hwnd, self::SW_HIDE);
    }

    /** Closes the window: gone, as the core's close asks after it decided (its shouldClose is not asked again). */
    public function close(): void
    {
        if (!$this->dead) {
            $this->closePresentations();
            $this->ownedSheet?->end();
            Win32::user32()->DestroyWindow($this->hwnd);
        }
    }

    /** @internal whether the window is gone */
    public function isDead(): bool
    {
        return $this->dead;
    }

    public function setTitle(string $title): void
    {
        Win32::user32()->SetWindowTextW($this->hwnd, Win32::wide($title));
    }

    public function setRepresentedFile(string $path): void {}

    public function setDocumentEdited(bool $edited): void {}

    public function setBackgroundColor(array $rgba): void
    {
        [$r, $g, $b, $a] = $rgba;
        $this->background = [$r / 255, $g / 255, $b / 255, $a / 255];
        $this->requestFrame();
    }

    /** The title bar and the menus dark or light as the app's appearance (DWMWA_USE_IMMERSIVE_DARK_MODE, MenuDraw), the content painted again. */
    public function themeChanged(): void
    {
        MenuDraw::applyTheme();
        $this->menuChanged();
        $dark = Win32::user32()->new('int32_t');
        $dark->cdata = App::backend()->theme()->isDark() ? 1 : 0;
        Win32::dwmapi()->DwmSetWindowAttribute($this->hwnd, 20, FFI::addr($dark), 4);
        $this->requestFrame();
    }

    /** Whether the material shows behind the content: it has one, and no redirection bitmap covers it. */
    public function hasVibrancy(): bool
    {
        return $this->noRedirect && $this->vibrancy !== '';
    }

    public function hasSystemMaterials(): bool
    {
        return false;
    }

    public function safeAreaInsets(): array
    {
        return [0.0, 0.0, 0.0, 0.0];
    }

    public function keyboardHeight(): float
    {
        return 0.0;
    }

    /** Asks for a frame at the queue's next turn (a window of no native UI is painted again); $repaint: one that only paints the last frame's nodes again, while every ask says so. */
    public function requestFrame(int $every = 1, bool $repaint = false): void
    {
        if ($this->dead) {
            return;
        }
        if ($this->d3d === null) {
            Win32::user32()->InvalidateRect($this->hwnd, null, 0);
            return;
        }
        $this->repaintOnly = $this->repaintOnly && $repaint;
        if ($this->rendering) {
            $this->again = true;
            return;
        }
        if ($this->asked) {
            return;
        }
        $this->asked = true;
        \MyPHP\RunLoop::timer(0, fn() => $this->frameNow());
    }

    public function repaintAsked(): bool
    {
        return $this->repaintNow;
    }

    public function displayRate(): float
    {
        return $this->refreshRate();
    }

    public function setProgressBar(string $state, float $value): void
    {
        $this->progress = [$state, $value];
        Taskbar::progress($this->hwnd, $state, $value);
    }

    public function lastDraw(): string
    {
        return $this->d3d === null ? 'GDI, the background alone' : 'Direct3D 11' . (D3d::$warp ? ' (WARP)' : '');
    }

    public function backingScale(): float
    {
        return $this->scale();
    }

    public function isKey(): bool
    {
        return Mem::addr(Win32::user32()->GetForegroundWindow()) === Mem::addr($this->hwnd);
    }

    public function setAcceptsFirstMouse(bool $on): void {}

    public function setDropFormats(array $formats): void {}

    /** An editing role's command, to the content (Linux's). */
    public function command(string $cmd): void
    {
        $this->w->input?->push(['edit', $cmd]);
        $this->requestFrame();
    }

    /** Whether the window shows the application menu in its menu bar: flyouts and panels show none. */
    public function hasAppMenu(): bool
    {
        return $this->hostedSheet === null && $this->w->flyoutState() === null && !$this->panel;
    }

    /** Shows $m as the window's menu bar, none for null: the old one destroyed, its items forgotten. */
    public function installMenu(?\MyPHP\Platform\Menu $m): void
    {
        $u = Win32::user32();
        $menus = $this->b->menus();
        $old = $this->hmenu;
        $menus->dropOwner($this->menuOwner);
        [$this->hmenu, $this->menuOwner, $this->accels] = [null, 0, []];
        if ($m !== null && $m->items !== []) {
            $this->menuOwner = $menus->newOwner();
            $this->hmenu = $menus->build($m, true, $this->menuOwner, $this->accels, $this);
        }
        $u->SetMenu($this->hwnd, $this->hmenu);
        if ($old !== null) {
            $u->DestroyMenu($old);
        }
    }

    /** An item of the menu bar changed: the bar drawn again. */
    public function menuChanged(): void
    {
        if ($this->hmenu !== null && !$this->dead) {
            Win32::user32()->DrawMenuBar($this->hwnd);
        }
    }

    public function passThrough(\Closure $at): void {}

    /** The last frame drawn again off screen from its list: BGRA, premultiplied, rows top down, its width and height. */
    public function lastFrame(): array
    {
        if ($this->d3d === null || $this->drawn[0] === 0) {
            return ['', 0, 0];
        }
        [$pw, $ph, $scale, $clear] = $this->drawn;
        return [$this->d3d->readBack($this->d3d->lastList(), $pw, $ph, $scale, $clear), $pw, $ph];
    }

    /** A PNG of native UI as it is: the last frame read back, premultiplied BGRA, which WIC encodes (Native\Wic::png). */
    public function capture(): string
    {
        [$bgra, $w, $h] = $this->lastFrame();
        if ($w === 0) {
            throw new \RuntimeException('myphp: capturePage: nothing drawn yet');
        }
        return \MyPHP\Native\Wic::png($bgra, $w, $h);
    }

    public function underFrame(): ?array
    {
        return null;
    }

    public function pageDrag(): void {}

    public function hasHiddenTitleBar(): bool
    {
        return false;
    }

    public function sizeLimits(): array
    {
        return [$this->minSize, $this->maxSize];
    }

    /** The content's size in points. @return array{0: float, 1: float} */
    public function frameSize(): array
    {
        $u = Win32::user32();
        $r = $u->new('RECT');
        $u->GetClientRect($this->hwnd, FFI::addr($r));
        $s = $this->scale();
        return [($r->right - $r->left) / $s, ($r->bottom - $r->top) / $s];
    }

    /** Drags $o's data out of the content, OLE's DoDragDrop (DragDrop::start), modal till it ends. */
    public function startDrag(array $o): void
    {
        DragDrop::start($this, $o);
    }

    public function cancelDrag(): void
    {
        DragDrop::cancel($this);
    }

    /** A point of the screen, in pixels, as the content's, in points. @return array{0: float, 1: float} */
    public function screenToPoints(int $x, int $y): array
    {
        $u = Win32::user32();
        $p = $u->new('POINT');
        [$p->x, $p->y] = [$x, $y];
        $u->ScreenToClient($this->hwnd, FFI::addr($p));
        $s = $this->scale();
        return [$p->x / $s, $p->y / $s];
    }

    public function titleBar(): array
    {
        return ['height' => 0.0, 'left' => 0.0, 'right' => 0.0];
    }

    /** Moves the window with the pointer, as its title bar does; a double click maximizes or restores it. */
    public function dragWindow(int $clicks): void
    {
        $u = Win32::user32();
        if ($clicks === 2) {
            $this->isMaximized() ? $this->unmaximize() : $this->maximize();
            return;
        }
        if (!$this->movable) {
            return;
        }
        $u->ReleaseCapture();
        $u->SendMessageW($this->hwnd, 0x00A1, 2, 0); // WM_NCLBUTTONDOWN on HTCAPTION
    }

    /** The refresh rate of the window's display (EnumDisplaySettings of its device). */
    public function refreshRate(): float
    {
        $u = Win32::user32();
        $info = $u->new('MONITORINFOEXW');
        $info->cbSize = FFI::sizeof($info);
        if (!$u->GetMonitorInfoW($u->MonitorFromWindow($this->hwnd, 2), FFI::addr($info))) {
            return 60.0;
        }
        $mode = $u->new('uint8_t[220]'); // DEVMODEW: dmSize at 68, dmDisplayFrequency at 184
        $mode[68] = 220;
        if (!$u->EnumDisplaySettingsW(FFI::addr($info->szDevice[0]), 0xFFFFFFFF /* ENUM_CURRENT_SETTINGS */, $mode)) {
            return 60.0;
        }
        $hz = $mode[184] | ($mode[185] << 8);
        return $hz > 1 ? (float) $hz : 60.0;
    }

    public function showCursor(Cursor $cursor): void
    {
        if ($cursor === $this->cursorShown) {
            return;
        }
        $this->cursorShown = $cursor;
        $u = Win32::user32();
        $u->SetCursor($cursor === Cursor::None ? null : $u->LoadCursorW(null, self::CURSORS[$cursor->value] ?? 32512));
    }

    /**
     * Windows 11's backdrop of $material behind the window (the reference implementation's
     * SetVibrancy, backdropFor): Mica for a window's, Mica Alt for "tabbed",
     * Acrylic for a popover's, a menu's and the rest; the frame extended
     * over the whole client area, where it shows. It shows behind the
     * content only in a window made with a material (no redirection bitmap,
     * its frames composed: D3d::attach), elsewhere in the title bar alone; a
     * page shows it through a transparent background.
     */
    public function setVibrancy(string $material): void
    {
        $this->vibrancy = $material;
        $backdrop = match ($material) {
            '' => self::BACKDROP_NONE,
            'tabbed' => self::BACKDROP_MICA_ALT,
            'acrylic',
            'menu',
            'popover',
            'hud',
            'sheet',
            'tooltip',
            'selection',
            'fullscreen-ui',
            'glass',
            'glass-clear',
                => self::BACKDROP_ACRYLIC,
            default => self::BACKDROP_MICA,
        };
        $d = Win32::dwmapi();
        $m = FFI::cdef(
            'typedef struct { int32_t left, right, top, bottom; } MARGINS; int32_t DwmExtendFrameIntoClientArea(void *hwnd, const MARGINS *m);',
            'dwmapi.dll',
        );
        $margins = $m->new('MARGINS');
        if ($material !== '') {
            [$margins->left, $margins->right, $margins->top, $margins->bottom] = [-1, -1, -1, -1];
        } // a sheet of glass over the whole window
        $m->DwmExtendFrameIntoClientArea($this->hwnd, FFI::addr($margins));
        $type = Win32::user32()->new('int32_t');
        $type->cdata = $backdrop;
        $d->DwmSetWindowAttribute($this->hwnd, self::DWMWA_SYSTEMBACKDROP_TYPE, FFI::addr($type), 4);
        $this->page?->background(array_map(fn(float $c): int => (int) round($c * 255), $this->clearColor())); // transparent over a material
        $this->requestFrame();
    }

    public function showing(): bool
    {
        return $this->isVisible() && !$this->isMinimized();
    }

    public function isVisible(): bool
    {
        return !$this->dead && Win32::user32()->IsWindowVisible($this->hwnd) !== 0;
    }

    public function focus(): void
    {
        $u = Win32::user32();
        if ($this->minimized) {
            $u->ShowWindow($this->hwnd, self::SW_RESTORE);
        }
        $u->SetForegroundWindow($this->hwnd);
    }

    /** Gives the foreground to the window below this one, as the reference implementation's Blur. */
    public function blur(): void
    {
        $next = FFI::cdef('void *GetWindow(void *hwnd, uint32_t cmd);', 'user32.dll')->GetWindow($this->hwnd, 2); // GW_HWNDNEXT
        if ($next !== null) {
            Win32::user32()->SetForegroundWindow($next);
        }
    }

    public function isFocused(): bool
    {
        return $this->isKey();
    }

    public function minimize(): void
    {
        Win32::user32()->ShowWindow($this->hwnd, self::SW_MINIMIZE);
    }

    public function isMinimized(): bool
    {
        return Win32::user32()->IsIconic($this->hwnd) !== 0;
    }

    public function maximize(): void
    {
        Win32::user32()->ShowWindow($this->hwnd, self::SW_MAXIMIZE);
    }

    public function unmaximize(): void
    {
        if ($this->isMaximized()) {
            Win32::user32()->ShowWindow($this->hwnd, self::SW_RESTORE);
        }
    }

    public function isMaximized(): bool
    {
        return Win32::user32()->IsZoomed($this->hwnd) !== 0;
    }

    public function restore(): void
    {
        Win32::user32()->ShowWindow($this->hwnd, self::SW_RESTORE);
    }

    /** Full screen as Windows's apps take it: a frameless window over its display's whole area, its frame and placement kept for after. */
    public function setFullScreen(bool $on): void
    {
        if ($on === ($this->beforeFullScreen !== null)) {
            return;
        }
        $u = Win32::user32();
        if ($on) {
            $place = $u->new('WINDOWPLACEMENT');
            $place->length = FFI::sizeof($place);
            $u->GetWindowPlacement($this->hwnd, FFI::addr($place));
            $this->beforeFullScreen = [$this->style(), $this->exStyle(), $place];
            $info = $u->new('MONITORINFOEXW');
            $info->cbSize = FFI::sizeof($info);
            $u->GetMonitorInfoW($u->MonitorFromWindow($this->hwnd, 2), FFI::addr($info));
            $u->SetWindowLongPtrW(
                $this->hwnd,
                self::GWL_STYLE,
                ($this->style() & ~self::WS_OVERLAPPEDWINDOW) | self::WS_POPUP,
            );
            $m = $info->rcMonitor;
            $u->SetWindowPos(
                $this->hwnd,
                0,
                $m->left,
                $m->top,
                $m->right - $m->left,
                $m->bottom - $m->top,
                self::SWP_NOZORDER | self::SWP_FRAMECHANGED,
            );
            $this->w->nativeEvent('enterFullScreen');
            return;
        }
        [$style, $ex, $place] = $this->beforeFullScreen;
        $this->beforeFullScreen = null;
        $u->SetWindowLongPtrW($this->hwnd, self::GWL_STYLE, $style);
        $u->SetWindowLongPtrW($this->hwnd, self::GWL_EXSTYLE, $ex);
        $u->SetWindowPlacement($this->hwnd, FFI::addr($place));
        $u->SetWindowPos(
            $this->hwnd,
            0,
            0,
            0,
            0,
            0,
            self::SWP_NOMOVE | self::SWP_NOSIZE | self::SWP_NOZORDER | self::SWP_FRAMECHANGED,
        );
        $this->w->nativeEvent('leaveFullScreen');
    }

    public function isFullScreen(): bool
    {
        return $this->beforeFullScreen !== null;
    }

    public function setLegacyFullScreen(bool $on): void
    {
        $this->setFullScreen($on);
    }

    /** In the middle of its display's work area. */
    public function center(): void
    {
        $u = Win32::user32();
        $info = $u->new('MONITORINFOEXW');
        $info->cbSize = FFI::sizeof($info);
        $u->GetMonitorInfoW($u->MonitorFromWindow($this->hwnd, 2), FFI::addr($info));
        $r = $u->new('RECT');
        $u->GetWindowRect($this->hwnd, FFI::addr($r));
        $wa = $info->rcWork;
        $w = $r->right - $r->left;
        $h = $r->bottom - $r->top;
        $u->SetWindowPos(
            $this->hwnd,
            0,
            $wa->left + intdiv($wa->right - $wa->left - $w, 2),
            $wa->top + intdiv($wa->bottom - $wa->top - $h, 2),
            0,
            0,
            self::SWP_NOSIZE | self::SWP_NOZORDER | self::SWP_NOACTIVATE,
        );
    }

    /** The frame on the screen, in points. */
    public function setBounds(Rectangle $r): void
    {
        Win32::user32()->SetWindowPos(
            $this->hwnd,
            0,
            $this->px($r->x),
            $this->px($r->y),
            $this->px(max(1, $r->width)),
            $this->px(max(1, $r->height)),
            self::SWP_NOZORDER | self::SWP_NOACTIVATE,
        );
    }

    public function bounds(): Rectangle
    {
        $u = Win32::user32();
        $r = $u->new('RECT');
        $u->GetWindowRect($this->hwnd, FFI::addr($r));
        return new Rectangle(
            $this->pt($r->left),
            $this->pt($r->top),
            $this->pt($r->right - $r->left),
            $this->pt($r->bottom - $r->top),
        );
    }

    /** The content's frame on the screen, in points: the window's around it. */
    public function setContentBounds(Rectangle $r): void
    {
        $u = Win32::user32();
        $rect = $u->new('RECT');
        $rect->left = $this->px($r->x);
        $rect->top = $this->px($r->y);
        $rect->right = $rect->left + $this->px(max(1, $r->width));
        $rect->bottom = $rect->top + $this->px(max(1, $r->height));
        $u->AdjustWindowRectExForDpi(
            FFI::addr($rect),
            $this->style(),
            $this->hmenu !== null ? 1 : 0,
            $this->exStyle(),
            $u->GetDpiForWindow($this->hwnd),
        );
        $u->SetWindowPos(
            $this->hwnd,
            0,
            $rect->left,
            $rect->top,
            $rect->right - $rect->left,
            $rect->bottom - $rect->top,
            self::SWP_NOZORDER | self::SWP_NOACTIVATE,
        );
    }

    public function contentBounds(): Rectangle
    {
        $u = Win32::user32();
        $r = $u->new('RECT');
        $u->GetClientRect($this->hwnd, FFI::addr($r));
        $p = $u->new('POINT');
        $u->ClientToScreen($this->hwnd, FFI::addr($p));
        return new Rectangle(
            $this->pt($p->x),
            $this->pt($p->y),
            $this->pt($r->right - $r->left),
            $this->pt($r->bottom - $r->top),
        );
    }

    public function magnify(float $by): void {}

    public function fitVideo(array $o): void {}

    public function setMinimumSize(int $width, int $height): void
    {
        $this->minSize = [$width, $height];
    }

    public function setMaximumSize(int $width, int $height): void
    {
        $this->maxSize = [$width, $height];
    }

    public function setAspectRatio(float $ratio): void
    {
        $this->aspect = $ratio;
    }

    public function setResizable(bool $on): void
    {
        $this->setStyleBits(self::GWL_STYLE, self::WS_THICKFRAME | self::WS_MAXIMIZEBOX, $on);
    }

    public function isResizable(): bool
    {
        return ($this->style() & self::WS_THICKFRAME) !== 0;
    }

    public function setMovable(bool $on): void
    {
        $this->movable = $on;
    }

    public function isMovable(): bool
    {
        return $this->movable;
    }

    public function setFullSizeContentView(bool $on): void {}

    public function setTitleBarHidden(bool $on): void
    {
        $this->setStyleBits(self::GWL_STYLE, self::WS_CAPTION, !$on);
    }

    public function enableSplitChrome(): void
    {
        if (!$this->dead && $this->vibrancy === '' && MenuDraw::build() >= 22621) {
            $this->setVibrancy('sidebar');
        }
    }

    public function setMinimizable(bool $on): void
    {
        $this->setStyleBits(self::GWL_STYLE, self::WS_MINIMIZEBOX, $on);
    }

    public function isMinimizable(): bool
    {
        return ($this->style() & self::WS_MINIMIZEBOX) !== 0;
    }

    public function setWindowButtonAlpha(float $alpha): void {} // the system draws the caption buttons

    public function setMaximizable(bool $on): void
    {
        $this->setStyleBits(self::GWL_STYLE, self::WS_MAXIMIZEBOX, $on);
    }

    public function isMaximizable(): bool
    {
        return ($this->style() & self::WS_MAXIMIZEBOX) !== 0;
    }

    /** The close button and Alt+F4 on or off: the window menu's Close (SC_CLOSE), which they are. */
    public function setClosable(bool $on): void
    {
        $u = Win32::user32();
        $menu = $u->GetSystemMenu($this->hwnd, 0);
        if ($menu !== null) {
            $u->EnableMenuItem($menu, 0xF060, $on ? 0 : 1);
        } // MF_ENABLED, MF_GRAYED
        $this->closable = $on;
    }

    private bool $closable = true;

    public function isClosable(): bool
    {
        return $this->closable;
    }

    public function setAlwaysOnTop(bool $on): void
    {
        $this->topmost = $on;
        Win32::user32()->SetWindowPos(
            $this->hwnd,
            $on ? -1 : -2,
            0,
            0,
            0,
            0,
            self::SWP_NOMOVE | self::SWP_NOSIZE | self::SWP_NOACTIVATE,
        );
    }

    public function isAlwaysOnTop(): bool
    {
        return $this->topmost;
    }

    /** The whole window's opacity, a layered window's (LWA_ALPHA). */
    public function setOpacity(float $v): void
    {
        if (($this->exStyle() & self::WS_EX_LAYERED) === 0) {
            $this->setStyleBits(self::GWL_EXSTYLE, self::WS_EX_LAYERED, true);
        }
        Win32::user32()->SetLayeredWindowAttributes($this->hwnd, 0, (int) round(max(0.0, min(1.0, $v)) * 255), 0x2);
    }

    public function opacity(): float
    {
        if (($this->exStyle() & self::WS_EX_LAYERED) === 0) {
            return 1.0;
        }
        $u = Win32::user32();
        $alpha = $u->new('uint8_t');
        $flags = $u->new('uint32_t');
        return $u->GetLayeredWindowAttributes($this->hwnd, null, FFI::addr($alpha), FFI::addr($flags))
        && ($flags->cdata & 0x2) !== 0
            ? $alpha->cdata / 255
            : 1.0;
    }

    public function setHasShadow(bool $on): void
    {
        $this->shadow = $on;
    }

    public function hasShadow(): bool
    {
        return $this->shadow;
    }

    public function setWindowButtonVisibility(bool $visible): void
    {
        $this->setStyleBits(self::GWL_STYLE, self::WS_SYSMENU, $visible);
    }

    /** Clicks through the window to what is below it: a layered, transparent one. */
    public function setIgnoreMouseEvents(bool $on): void
    {
        if ($on && ($this->exStyle() & self::WS_EX_LAYERED) === 0) {
            $this->setOpacity(1.0);
        }
        $this->setStyleBits(self::GWL_EXSTYLE, self::WS_EX_TRANSPARENT, $on);
    }

    /** Kept out of screenshots and recordings (WDA_EXCLUDEFROMCAPTURE). */
    public function setContentProtection(bool $on): void
    {
        Win32::user32()->SetWindowDisplayAffinity($this->hwnd, $on ? 0x11 : 0);
    }

    /** Flashes the taskbar button and the title bar till the window comes to the front (FLASHW_ALL | FLASHW_TIMERNOFG), or stops. */
    public function flashFrame(bool $flash): void
    {
        Taskbar::flash($this->hwnd, $flash ? 0x3 | 0xC : 0);
    }

    public function setVisibleOnAllWorkspaces(bool $on): void {}

    public function placePopover(): void {}

    /** The part of the last frame at ($x, $y), $w × $h points, as an image (Linux's). */
    public function snapshot(float $x, float $y, int $w, int $h): Image
    {
        [$bgra, $pw, $ph] = $this->lastFrame();
        $s = $this->drawn[2];
        [$x0, $y0, $cw, $ch] = [
            (int) round($x * $s),
            (int) round($y * $s),
            max(1, (int) round($w * $s)),
            max(1, (int) round($h * $s)),
        ];
        $out = '';
        for ($r = 0; $r < $ch; $r++) {
            $row = $y0 + $r;
            $line =
                $row >= 0 && $row < $ph
                    ? substr($bgra, (($row * $pw) + max(0, $x0)) * 4, max(0, min($cw, $pw - max(0, $x0))) * 4)
                    : '';
            $out .= str_pad($line, $cw * 4, "\0");
        }
        $rgba = '';
        for ($i = 0, $n = strlen($out); $i < $n; $i += 4) {
            $rgba .= $out[$i + 2] . $out[$i + 1] . $out[$i] . $out[$i + 3];
        }
        return Image::fromPixels($cw, $ch, $rgba);
    }

    public function framePending(): bool
    {
        return $this->asked || $this->rendering;
    }

    /** A key of the automation plugin's, as Linux's: pressed as a key is, typing nothing (no WM_CHAR follows it), or let go. */
    public function automatedKey(bool $down, int $code, string $chars, string $plain, int $mods): void
    {
        $input = $this->w->input;
        if ($input === null) {
            return;
        }
        if ($down) {
            $this->press($code, $chars, $plain, $mods, false);
        } else {
            $input->mods = $mods & Key::MODIFIERS;
            $input->push(['keyup', $chars, $code, $mods, $plain]);
        }
        $this->requestFrame();
    }

    public function automatedText(string $text): void
    {
        $this->typed($text);
    }

    /** The menu bar's item at the end of $path, the labels along it, run as choosing it does. */
    public function chooseMenuItem(array $path): void
    {
        if ($this->hmenu === null) {
            throw new \RuntimeException('the window has no menu bar');
        }
        $this->b->menus()->activate($this->hmenu, $path, $this);
    }
}
