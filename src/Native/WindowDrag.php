<?php

declare(strict_types=1);

namespace MyPHP\Native;

/**
 * Drag regions move the window with a press, as Nook's
 * WindowFrameInteractionView does: the press of a page's
 * `--app-region: drag`, which the page tells a few milliseconds after the
 * web view got it, or of native UI's Node::dragWindow, which asks while the
 * frame handles the press.
 *
 * A press on a region is a click until the pointer has gone 3 points from
 * it; then it is a drag, and the window server moves the window with the
 * press (performWindowDragWithEvent:), which takes it to other Spaces and
 * tiles it. myphp never moves the window itself: moving it alongside the
 * window server shook it. A full screen window does not move. A double
 * click that did not drag does on its release what macOS is set to
 * (AppleActionOnDoubleClick: Zoom, Fill, Minimize or None); a press counted
 * as a second click that then drags only moves the window.
 *
 * The press is watched (a local event monitor) from its going down, so the
 * drags and the release that come before the region asks still count; the
 * press's drags, once it is a region's, are the window's, not the content's.
 * Points are in the display space of Core Graphics (the primary display's
 * top-left, y down). Main thread only.
 *
 * @internal Window
 */
final class WindowDrag
{
    public const IDLE = 0, PRESSED = 1, ARMED = 2, DRAGGED = 3;
    /** What a region's press asks for now: nothing yet, the window server's move, or the double click's action. */
    public const NONE = 0, DRAG = 1, DOUBLE = 2;
    /** How far the pointer goes from the press before it is a drag, not a click (Nook's 3 points). */
    private const THRESHOLD = 3.0;

    public int $phase = self::IDLE;
    /** The window pressed, by address; the press's click count, as the region tells it. */
    public int $win = 0, $clicks = 1;
    /** Where the press was, and where the pointer was last with the button down. @var array{0: float, 1: float} */
    public array $press = [0.0, 0.0], $at = [0.0, 0.0];
    /** Whether the button came up before the region asked. */
    public bool $released = false;

    private static ?self $the = null;
    /** The window of the press, the press (retained), and the monitor of drags and releases, made with the first press. */
    private static mixed $window = null, $down = null, $monitor = null;
    /** The frames of windows before a double click filled their screen, to go back to. @var array<int, array{0: float, 1: float, 2: float, 3: float}> */
    private static array $beforeFill = [];

    /** The press that may move a window. */
    public static function the(): self
    {
        return self::$the ??= new self();
    }

    /** A press of the left button in window $win at $at. */
    public function down(int $win, array $at): void
    {
        [$this->phase, $this->win, $this->press, $this->at, $this->clicks, $this->released] = [
            self::PRESSED,
            $win,
            $at,
            $at,
            1,
            false,
        ];
    }

    /** The press in window $win is a drag region's, its $clicks counted: NONE to wait, DRAG when it has already gone past the threshold with the button down, DOUBLE when a double click was already released. */
    public function arm(int $win, int $clicks): int
    {
        if ($this->phase !== self::PRESSED || $this->win !== $win) {
            return self::NONE;
        }
        $this->clicks = $clicks;
        if ($this->released) {
            $this->phase = self::IDLE;
            return $clicks >= 2 ? self::DOUBLE : self::NONE;
        }
        $this->phase = self::ARMED;
        if (self::distance($this->at, $this->press) >= self::THRESHOLD) {
            $this->phase = self::DRAGGED;
            return self::DRAG;
        }
        return self::NONE;
    }

    /** The pointer at $at with the button down: whether the event is the window's rather than the content's, and whether the window server is to move it now. @return array{0: bool, 1: bool} */
    public function dragged(array $at): array
    {
        switch ($this->phase) {
            case self::PRESSED:
                $this->at = $at;
                return [false, false];
            case self::ARMED:
                $this->at = $at;
                if (self::distance($at, $this->press) < self::THRESHOLD) {
                    return [true, false];
                } // still a click
                $this->phase = self::DRAGGED;
                return [true, true];
            case self::DRAGGED:
                $this->at = $at;
                return [true, false];
        }
        return [false, false];
    }

    /** The release of the button: whether it ends a region's double click that did not drag. */
    public function up(): bool
    {
        $double = $this->phase === self::ARMED && $this->clicks >= 2;
        if ($this->phase === self::PRESSED) {
            $this->released = true; // the region may yet ask, a frame later
            return false;
        }
        [$this->phase, $this->win] = [self::IDLE, 0];
        return $double;
    }

    /** Nook's doubleClickAction: AppleActionOnDoubleClick, else Minimize when AppleMiniaturizeOnDoubleClick is on, else Zoom. */
    public static function doubleClickAction(?string $action, bool $miniaturize): string
    {
        return $action ?? ($miniaturize ? 'Minimize' : 'Zoom');
    }

    private static function distance(array $a, array $b): float
    {
        return hypot($a[0] - $b[0], $a[1] - $b[1]);
    }

    // ---- AppKit -------------------------------------------------------------

    /** A press of the left button $event in window $window (an NSWindow), which a drag region may ask to move it with. */
    public static function pressed($window, $event): void
    {
        self::watch();
        self::$window = $window;
        if (self::$down !== null) {
            ObjC::msg('v:', self::$down, 'release');
        }
        self::$down = ObjC::msg('p:', $event, 'retain');
        self::the()->down(Mem::addr($window), self::point());
    }

    /** The press in $window (an NSWindow) is on a drag region, $clicks its click count: it moves the window once it drags, or on its release does a double click's action. */
    public static function region($window, int $clicks): void
    {
        match (self::the()->arm(Mem::addr($window), $clicks)) {
            self::DRAG => self::perform($window),
            self::DOUBLE => self::doubleClick($window),
            default => null,
        };
    }

    /** Forgets the press of window $window, which closes. */
    public static function forget($window): void
    {
        if (self::$the !== null && self::$the->win === Mem::addr($window)) {
            [self::$the->phase, self::$the->win] = [self::IDLE, 0];
            self::$window = null;
        }
        unset(self::$beforeFill[Mem::addr($window)]);
    }

    /** The window server moves $window with the press, unless it is full screen: a full screen window dragged leaves its Space blank. */
    private static function perform($window): void
    {
        if (
            self::$down === null
            || !ObjC::msg('b:', $window, 'isMovable')
            || ObjC::msg('L:', $window, 'styleMask') & self::FULL_SCREEN
        ) {
            return;
        }
        ObjC::msg('v:p', $window, 'performWindowDragWithEvent:', self::$down);
    }

    /** Nook's performDoubleClick: what macOS is set to do on a double click of a title bar, none for a full screen window. */
    private static function doubleClick($window): void
    {
        if (ObjC::msg('L:', $window, 'styleMask') & self::FULL_SCREEN) {
            return;
        }
        $defaults = ObjC::msg('p:', ObjC::cls('NSUserDefaults'), 'standardUserDefaults');
        $set = ObjC::msg('p:p', $defaults, 'stringForKey:', ObjC::str('AppleActionOnDoubleClick'));
        $action = self::doubleClickAction(
            $set === null ? null : ObjC::phpStr($set),
            ObjC::msg('b:p', $defaults, 'boolForKey:', ObjC::str('AppleMiniaturizeOnDoubleClick')),
        );
        switch (strtolower($action)) {
            case 'minimize':
            case 'miniaturize':
                ObjC::msg('v:p', $window, 'performMiniaturize:', null);
                return;
            case 'fill':
                $screen = ObjC::msg('p:', $window, 'screen');
                if ($screen === null || !(ObjC::msg('L:', $window, 'styleMask') & self::RESIZABLE)) {
                    return;
                }
                $f = ObjC::msg('r:', $window, 'frame');
                $v = ObjC::msg('r:', $screen, 'visibleFrame');
                $key = Mem::addr($window);
                if (isset(self::$beforeFill[$key]) && [$f->x, $f->y, $f->w, $f->h] == [$v->x, $v->y, $v->w, $v->h]) {
                    [$x, $y, $w, $h] = self::$beforeFill[$key];
                    unset(self::$beforeFill[$key]);
                } else {
                    self::$beforeFill[$key] = [$f->x, $f->y, $f->w, $f->h];
                    [$x, $y, $w, $h] = [$v->x, $v->y, $v->w, $v->h];
                }
                ObjC::msg('v:rbb', $window, 'setFrame:display:animate:', ObjC::rect($x, $y, $w, $h), true, true);
                return;
            case 'zoom':
            case 'maximize':
                ObjC::msg('v:p', $window, 'performZoom:', null);
                return;
        }
    }

    private const FULL_SCREEN = 1 << 14, RESIZABLE = 8;

    /** Where the pointer is, in the display space of Core Graphics. @return array{0: float, 1: float} */
    private static function point(): array
    {
        $p = ObjC::msg('q:', ObjC::cls('NSEvent'), 'mouseLocation');
        return [$p->x, Screens::primaryHeight() - $p->y];
    }

    /** Sees the drags and the release of a press before the window does: made once. */
    private static function watch(): void
    {
        if (self::$monitor !== null) {
            return;
        }
        $mask = (1 << 1) | (1 << 2) | (1 << 6); // left mouse down, up and dragged
        self::$monitor = ObjC::msg(
            'p:Lp',
            ObjC::cls('NSEvent'),
            'addLocalMonitorForEventsMatchingMask:handler:',
            $mask,
            ObjC::block(
                'p',
                function ($ev) {
                    $d = self::the();
                    if ($d->phase === self::IDLE) {
                        return $ev;
                    }
                    $type = ObjC::msg('L:', $ev, 'type');
                    if ($type === 6) { // NSEventTypeLeftMouseDragged
                        $w = ObjC::msg('p:', $ev, 'window');
                        if ($w === null || Mem::addr($w) !== $d->win) {
                            return $ev;
                        }
                        [$eat, $start] = $d->dragged(self::point());
                        if ($start) {
                            self::perform($w);
                        }
                        return $eat ? null : $ev;
                    }
                    if ($type === 1) {
                        [$d->phase, $d->win] = [self::IDLE, 0];
                        return $ev;
                    } // a press the window has yet to see, which notes itself if it may drag
                    if ($type === 2 && $d->up() && self::$window !== null) { // NSEventTypeLeftMouseUp of a region's double click that did not drag
                        self::doubleClick(self::$window);
                    }
                    return $ev;
                },
                false,
                'p',
            ),
        );
    }
}
