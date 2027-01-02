<?php

declare(strict_types=1);

namespace MyPHP\Platform\Android;

use FFI;
use MyPHP\{App, L10n, Logger, Rectangle, WindowOptions};
use MyPHP\Native\{Android, Gl, Jni};
use MyPHP\Platform;
use MyPHP\UI\{
    AccessElements,
    AccessTree,
    DisplayList,
    FrameTrace,
    Image,
    Input,
    Key,
    Node,
    TextInputRange,
    TextInputTraits,
    TextState
};

/**
 * Android Window backed by Activity SurfaceView, rendered via EGL & GLES 3.2.
 */
final class Window implements Platform\Window
{
    private static ?self $instance = null;
    private ?self $owner = null;
    private ?ViewSheet $sheet = null;
    private bool $openingSheet = false;

    private ?\Closure $frame = null;
    private ?Page $mainPage = null;
    private ?AlertDialog $alert = null;
    private bool $mainVisible = false;
    private ?\Closure $afterPresent = null;
    private ?\Closure $onAndroidFrame = null;
    private ?FramePerfetto $perfetto = null;
    private bool $asked = false;
    /** What TalkBack was last given of the frames, which it is given again only as it changes. */
    private ?AccessElements $access = null;
    private bool $accessEnabled = false;
    private bool $repaintOnly = false;
    private bool $awaitingFirstFrame = true;

    private int $surfaceWidth = 0;
    private int $surfaceHeight = 0;
    /** @internal How far the system rounds the corners of a sheet's window, in pixels (ViewSheet). */
    public float $corner = 0.0;
    /** What the system's views over the window were last told of the app's theme (Java's setAppearance). */
    private ?bool $dark = null;
    private float $density = 1.0;

    // EGL resources
    private mixed $eglDisplay = null;
    private mixed $eglConfig = null;
    private mixed $eglContext = null;
    private mixed $eglSurface = null;
    private ?Gl $gl = null;
    /** The last frame's quads, backdrop blurs, and the milliseconds its GL calls and its swap took (lastDraw). @var array{0: int, 1: int, 2: float, 3: float} */
    private array $drawn = [0, 0, 0.0, 0.0];

    public function __construct(
        private readonly Backend $b,
        public readonly \MyPHP\Window $w,
        WindowOptions $o,
        bool $panel,
    ) {
        $parent = $w->parent()?->native();
        if ($parent instanceof self && $parent->openingSheet && $w->isModal()) {
            $this->owner = $parent;
            $this->density = $parent->density;
            $this->surfaceWidth = $parent->surfaceWidth;
            $this->surfaceHeight = $parent->surfaceHeight;
            $this->eglDisplay = $parent->eglDisplay;
            $this->eglConfig = $parent->eglConfig;
            $this->eglContext = $parent->eglContext;
            $this->gl = $parent->gl;
            return;
        }
        if (self::$instance !== null) {
            throw new Platform\Unsupported(
                'Android platform only supports a single full-screen window in this version',
            );
        }
        self::$instance = $this;

        $f = Android::ffi();
        $this->density = max(1.0, $f->myphp_get_density());
        $this->surfaceWidth = $f->myphp_get_surface_width();
        $this->surfaceHeight = $f->myphp_get_surface_height();
        if ($this->b->lastInsetsPx !== [0, 0, 0, 0, 0]) {
            [$t, $bt, $l, $r, $kb] = $this->b->lastInsetsPx;
            $this->setInsets($t, $bt, $l, $r, $kb);
        }
    }

    public static function instance(): ?self
    {
        return self::$instance;
    }

    public function handle(): mixed
    {
        return $this;
    }

    public function setContent(Platform\Page $page, WindowOptions $o): void
    {
        if (!$page instanceof Page) {
            throw new \InvalidArgumentException('Expected Android Page');
        }
        $this->mainPage = $page;
        $page->showMain(false);
    }

    public function createSurface(WindowOptions $o, \Closure $frame, ?\Closure $afterPresent): void
    {
        $this->frame = $frame;
        $this->afterPresent = $afterPresent;
        $this->w->runtime->nativeDialogs = true;
        $this->w->runtime->nativeSheets = $this->owner === null;
        $this->onAndroidFrame = $o->onAndroidFrame;
        $this->perfetto = FramePerfetto::create(FrameTrace::fromEnv());
        // TalkBack reads the frames' elements, once a screen reader is on (onAccessOn): the activity's virtual views (MyphpAccess)
        $this->access = new AccessElements();
        $this->w->runtime->wholePixels = true; // as scrollToTouch() and the fling scroll
        $this->w->runtime->onAccess = function (AccessTree $t): void {
            if ($this->sheet || $this->owner && !$this->owner->sheet?->token) {
                return;
            }
            if (($json = $this->access?->encode($t, L10n::in(App::locale())->get('showMenu'))) !== null) {
                Android::ffi()->myphp_access_update($json);
            }
        };

        if (!$this->owner) {
            $this->initEgl();
        }
        $this->requestFrame();
    }

    public function initEgl(): bool
    {
        if ($this->frame === null) {
            return false;
        }
        if ($this->eglSurface !== null) {
            return true;
        }
        if ($this->owner) {
            return false; // A child never attaches to the Activity surface.
        }

        $f = Android::ffi();
        $nativeWin = $f->myphp_get_native_window();
        if ($nativeWin === null) {
            return false;
        }

        $egl = Android::egl();

        // Reuse existing context on resume
        if ($this->eglContext !== null && $this->eglDisplay !== null && $this->eglConfig !== null) {
            $surface = $egl->eglCreateWindowSurface($this->eglDisplay, $this->eglConfig, $nativeWin, null);
            if ($surface === null || \FFI::isNull($surface)) {
                Logger::error('Failed eglCreateWindowSurface on resume', 'android');
                return false;
            }
            if (!$egl->eglMakeCurrent($this->eglDisplay, $surface, $surface, $this->eglContext)) {
                Logger::error('Failed eglMakeCurrent on resume', 'android');
                return false;
            }
            $this->eglSurface = $surface;
            $this->gl?->forgetShown();
            $this->surfaceWidth = $f->myphp_get_surface_width();
            $this->surfaceHeight = $f->myphp_get_surface_height();
            Logger::verbose('EGLSurface seamlessly restored with existing Context', 'android');
            return true;
        }

        $dpy = $egl->eglGetDisplay(null);
        if ($dpy === null || \FFI::isNull($dpy)) {
            Logger::error('Failed eglGetDisplay', 'android');
            return false;
        }

        $major = $egl->new('int[1]');
        $minor = $egl->new('int[1]');
        if (!$egl->eglInitialize($dpy, $major, $minor)) {
            Logger::error('Failed eglInitialize', 'android');
            return false;
        }

        $attribs = $egl->new('int[13]');
        $attribs[0] = Android::EGL_RENDERABLE_TYPE;
        $attribs[1] = Android::EGL_OPENGL_ES3_BIT;
        $attribs[2] = Android::EGL_SURFACE_TYPE;
        $attribs[3] = Android::EGL_WINDOW_BIT;
        $attribs[4] = Android::EGL_RED_SIZE;
        $attribs[5] = 8;
        $attribs[6] = Android::EGL_GREEN_SIZE;
        $attribs[7] = 8;
        $attribs[8] = Android::EGL_BLUE_SIZE;
        $attribs[9] = 8;
        $attribs[10] = Android::EGL_ALPHA_SIZE;
        $attribs[11] = 8;
        $attribs[12] = Android::EGL_NONE;

        $configs = $egl->new('EGLConfig[1]');
        $numConfigs = $egl->new('int[1]');
        if (!$egl->eglChooseConfig($dpy, $attribs, $configs, 1, $numConfigs) || $numConfigs[0] < 1) {
            Logger::error('Failed eglChooseConfig', 'android');
            return false;
        }
        $config = $configs[0];

        $ctxAttribs = $egl->new('int[3]');
        $ctxAttribs[0] = Android::EGL_CONTEXT_CLIENT_VERSION;
        $ctxAttribs[1] = 3;
        $ctxAttribs[2] = Android::EGL_NONE;

        $ctx = $egl->eglCreateContext($dpy, $config, null, $ctxAttribs);
        if ($ctx === null || \FFI::isNull($ctx)) {
            Logger::error('Failed eglCreateContext', 'android');
            return false;
        }

        $surface = $egl->eglCreateWindowSurface($dpy, $config, $nativeWin, null);
        if ($surface === null || \FFI::isNull($surface)) {
            Logger::error('Failed eglCreateWindowSurface', 'android');
            return false;
        }

        if (!$egl->eglMakeCurrent($dpy, $surface, $surface, $ctx)) {
            Logger::error('Failed eglMakeCurrent', 'android');
            return false;
        }

        $this->eglDisplay = $dpy;
        $this->eglConfig = $config;
        $this->eglContext = $ctx;
        $this->eglSurface = $surface;
        $this->surfaceWidth = $f->myphp_get_surface_width();
        $this->surfaceHeight = $f->myphp_get_surface_height();
        $this->gl = new Gl();

        $text = App::text();
        $this->gl->attachAtlas($text->atlas, $text->scale());
        $this->gl->attachImages($text->images);

        Logger::verbose('EGL initialized successfully on Android Surface', 'android');
        return true;
    }

    public function onSurfaceChanged(): void
    {
        if ($this->frame === null) {
            return;
        }
        if ($this->eglDisplay === null || $this->eglContext === null) {
            $this->initEgl();
            $this->requestFrame();
            return;
        }

        $f = Android::ffi();
        $nativeWin = $f->myphp_get_native_window();
        if ($nativeWin === null) {
            return;
        }

        $wPx = $f->myphp_get_surface_width();
        $hPx = $f->myphp_get_surface_height();
        if ($wPx === $this->surfaceWidth && $hPx === $this->surfaceHeight && $this->eglSurface !== null) {
            $this->requestFrame();
            return;
        }

        $egl = Android::egl();
        if ($this->eglSurface !== null) {
            $egl->eglMakeCurrent($this->eglDisplay, null, null, null);
            $this->perfetto?->resetSurface();
            $egl->eglDestroySurface($this->eglDisplay, $this->eglSurface);
            $this->eglSurface = null;
        }

        $surface = $egl->eglCreateWindowSurface($this->eglDisplay, $this->eglConfig, $nativeWin, null);
        if ($surface === null || \FFI::isNull($surface)) {
            Logger::error('Failed to recreate eglCreateWindowSurface in onSurfaceChanged', 'android');
            return;
        }

        if (!$egl->eglMakeCurrent($this->eglDisplay, $surface, $surface, $this->eglContext)) {
            Logger::error('Failed eglMakeCurrent in onSurfaceChanged', 'android');
            return;
        }

        $this->eglSurface = $surface;
        $this->gl?->forgetShown();
        $this->surfaceWidth = $wPx;
        $this->surfaceHeight = $hPx;
        Logger::verbose("Surface recreated on size change: {$wPx}x{$hPx}", 'android');
        $this->requestFrame();
    }

    public function destroySurface(): void
    {
        $this->awaitingFirstFrame = true; // a new Activity can reuse this PHP window
        if ($this->eglDisplay !== null && $this->eglSurface !== null) {
            $egl = Android::egl();
            if (!$this->owner) {
                $egl->eglMakeCurrent($this->eglDisplay, null, null, null);
            }
            $this->perfetto?->resetSurface();
            $egl->eglDestroySurface($this->eglDisplay, $this->eglSurface);
            $this->eglSurface = null;
        }
        Logger::verbose('EGL surface destroyed (Context preserved)', 'android');
    }

    public function requestFrame(int $every = 1, bool $repaint = false): void
    {
        if ($this->frame === null) {
            return;
        }
        $this->repaintOnly = $this->asked ? $this->repaintOnly && $repaint : $repaint;
        $this->asked = true;
        Android::ffi()->myphp_frame_pending(1);
    }

    public function isFrameRequested(): bool
    {
        return $this->asked;
    }

    // Touch gesture state
    private const SCROLL_SLOP = 6.0;
    private const AXIS_SLOP = 8.0;
    private bool $touchActive = false;
    private float $touchStartX = 0.0;
    private float $touchStartY = 0.0;
    private float $touchLastX = 0.0;
    private float $touchLastY = 0.0;
    private bool $touchIsScrolling = false;
    private bool $touchStopsFling = false;
    private bool $sheetTouch = false, $sheetVertical = false, $sheetTookMove = false;
    private bool $touchInField = false;
    private int $touchDragAxes = 0; // what the press began on is dragged along (Runtime::dragAxesAt), known before the frame that takes its down
    /** A finger on a node dragged along one axis moved along it: the drag's, not the scroll's, until it lifts. */
    private bool $touchAxisTaken = false;
    private ?int $longPressTimer = null;

    private function cancelLongPress(): void
    {
        if ($this->longPressTimer !== null) {
            \MyPHP\RunLoop::cancel($this->longPressTimer);
            $this->longPressTimer = null;
        }
    }
    /** The touch opened a context menu: its moves and lift are the menu's (Runtime::$touchMenuFinger). */
    private bool $touchMenuHeld = false;
    /** @var list<array{0: int, 1: float, 2: float}> [timeNs, x, y] */
    private array $touchHistory = [];
    /**
     * Each point the screen sent in the last 100 ms, those between two frames too: the speed a finger leaves with, as Android's
     * own VelocityTracker takes it.
     * @var list<array{int, float, float}> [ns, x, y]
     */
    private array $touchPath = [];
    /** Whether the batch being read held more than its newest point, and whether that of the last one did. */
    private bool $touchBatched = false, $touchPlaced = false;

    private ?Fling $fling = null;
    /** VSYNC that consumed the last finger scroll; zero if the delta is still pending. */
    private int $dragFrameNs = 0;

    // Keyboard state
    private bool $keyboardVisible = false;
    /** True after the user dismissed the software keyboard while a field kept focus, cleared on the next tap. */
    private bool $keyboardDismissed = false;
    /** What the keyboard was last told of the field it types into (TextInputTraits::key): told again when it changes. */
    private string $traitsKey = '';

    // App lifecycle & insets state
    private bool $paused = false;
    private bool $retryingText = false;
    /** @var array{0: float, 1: float, 2: float, 3: float} top, bottom, left, right in points */
    private array $insets = [0.0, 0.0, 0.0, 0.0];
    /** How high the keyboard stands over the window's bottom, in points; 0 while hidden. */
    private float $keyboard = 0.0;
    /** Whether the keyboard is up: it covers nothing of a sheet that moved clear of it. */
    private bool $keyboardUp = false;

    public function onPause(): void
    {
        $this->paused = true;
        $this->fling = null;
        if (isset($this->w->runtime)) {
            $this->w->runtime->heldTouchScroll = null;
        }
        if ($this->owner && $this->touchActive) {
            $this->onTouch(Android::ACTION_CANCEL, 0, 0, 0);
        }
        $this->modalWindow()?->onPause();
        $this->sheet?->suspend();
        // The Activity dismissed its controller. Preserve the binding, never reuse the old answer ID.
        $this->alert = null;
        Logger::verbose('Window paused', 'android');
    }

    public function onResume(): void
    {
        $this->paused = false;
        $this->keyboardVisible = false;
        $this->traitsKey = '';
        $this->modalWindow()?->onResume();
        Logger::verbose('Window resumed', 'android');
        $this->requestFrame();
    }

    /** $up: whether the keyboard is, where what it covers does not tell (a sheet's window); null where it does. */
    public function setInsets(
        int $topPx,
        int $bottomPx,
        int $leftPx,
        int $rightPx,
        int $keyboardPx,
        ?bool $up = null,
    ): void {
        $density = max(1.0, $this->density);
        $this->insets = [
            $topPx / $density,
            $bottomPx / $density,
            $leftPx / $density,
            $rightPx / $density,
        ];
        $this->keyboard = $keyboardPx / $density;
        $wasUp = $this->keyboardUp;
        $this->keyboardUp = $up ?? $keyboardPx > 0;
        if ($this->keyboardUp) {
            $this->keyboardVisible = true;
            $this->keyboardDismissed = false;
        } elseif ($wasUp) {
            $this->keyboardVisible = false;
            $this->keyboardDismissed = true;
        }
        Logger::verbose(
            "Window insets updated (pt): top={$this->insets[0]}, bottom={$this->insets[1]}, left={$this->insets[2]}, right={$this->insets[3]}, keyboard={$this->keyboard}",
            'android',
        );
        $this->requestFrame();
    }

    public function safeAreaInsets(): array
    {
        return [$this->insets[0], $this->insets[3], $this->insets[1], $this->insets[2]];
    }

    public function keyboardHeight(): float
    {
        return $this->keyboard;
    }

    /** @internal A queued event must still belong to the live presentation. */
    public function modalWindow(int $token = 0): ?self
    {
        if ($token && $token !== $this->sheet?->token) {
            return null;
        }
        return $this->sheet?->window();
    }

    private const int MODAL_RESIZE = 5; // MYPHP_MODAL_RESIZE in the launcher

    /** @internal Surface replacement, local insets, or user dismissal. */
    public function modalEvent(\FFI\CData $event): void
    {
        if (!($child = $this->modalWindow($event->modal))) {
            return;
        }
        if ($event->action === 3) {
            $this->sheet->dismiss();
        } elseif ($event->action === 2) {
            $child->setInsets(
                $event->insets[0],
                $event->insets[1],
                $event->insets[2],
                $event->insets[3],
                $event->keyboard,
                $event->width > 0,
            );
        } else {
            if ($event->action !== self::MODAL_RESIZE) { // A resize on the same ANativeWindow keeps its EGL surface.
                $child->destroySurface();
            }
            $child->surfaceWidth = $event->width;
            $child->surfaceHeight = $event->height;
            if ($event->width > 0 && $event->height > 0) {
                $child->requestFrame();
            }
        }
    }

    public function onFrame(int $frameTimeNs = 0): void
    {
        // A batched MOVE may reserve a tick before either window needs it.
        if (!$this->asked && !$this->modalWindow()?->asked) {
            return;
        }
        Android::ffi()->myphp_frame_pending(0);
        if ($this->asked) {
            $this->drawFrame($frameTimeNs);
        }
        $child = $this->modalWindow();
        if (!$child?->asked || $this->paused || !$this->eglSurface) {
            return;
        }
        if (!$this->sheet->token) {
            // First normal layout on the owner context, without submitting a frame to its surface.
            $child->asked = false;
            ($child->frame)($this->gl->nextList(), $this->surfaceWidth / $this->density, $this->surfaceHeight / $this->density);
            $this->sheet?->apply();
            if ($this->accessEnabled && $this->sheet?->token) {
                $child->access = new AccessElements();
                $child->onAccessOn();
            }
            return;
        }
        if ($child->surfaceWidth <= 0 || $child->surfaceHeight <= 0) {
            return;
        }
        $egl = Android::egl();
        if ($child->eglSurface === null) {
            $window = Android::ffi()->myphp_modal_window($this->sheet->token);
            if ($window === null) {
                return; // The decor has not delivered its surface yet.
            }
            $child->eglSurface = $egl->eglCreateWindowSurface($this->eglDisplay, $this->eglConfig, $window, null);
        }
        if (!$child->eglSurface || !$egl->eglMakeCurrent($this->eglDisplay, $child->eglSurface, $child->eglSurface, $this->eglContext)) {
            Logger::error('Cannot attach modal EGL surface: ' . $egl->eglGetError(), 'android');
            $this->sheet->dismiss();
            return;
        }
        try {
            $child->drawFrame($frameTimeNs);
        } finally {
            if ($this->eglSurface && !$egl->eglMakeCurrent($this->eglDisplay, $this->eglSurface, $this->eglSurface, $this->eglContext)) {
                $this->destroySurface();
                $this->requestFrame();
            }
        }
    }

    public function drawFrame(int $frameTimeNs = 0): void
    {
        if ($this->paused || $this->frame === null) {
            return;
        }
        $this->asked = false;
        $repaint = $this->repaintOnly;
        $this->repaintOnly = false;

        if (!$this->initEgl()) {
            return;
        }

        $f = Android::ffi();
        $wPx = $this->owner ? $this->surfaceWidth : $f->myphp_get_surface_width();
        $hPx = $this->owner ? $this->surfaceHeight : $f->myphp_get_surface_height();
        if ($wPx <= 0 || $hPx <= 0) {
            return;
        }

        $density = max(1.0, $f->myphp_get_density());
        $widthPts = (int) round($wPx / $density);
        $heightPts = (int) round($hPx / $density);

        if ($this->touchIsScrolling) {
            $this->dragFrameNs = $frameTimeNs;
        }
        if ($this->fling !== null && ($inp = $this->w->input) !== null) {
            [$dx, $dy] = $this->wholePixels(...$this->fling->step($frameTimeNs ?: hrtime(true)));
            if ($dx != 0 || $dy != 0) {
                $inp->push(['scroll', $this->touchStartX, $this->touchStartY, $dx, $dy, true, true]);
            }
            if ($this->fling->done) {
                $this->fling = null;
            } else {
                $this->requestFrame();
                // Reserve the next animation tick before building this frame. Waiting until
                // after swap can miss its VSYNC when this draw uses the entire period.
                Jni::callStatic('com/owner888/myphp/MyphpActivity', 'postFrame', '()V');
            }
        }

        $list = $this->gl->nextList();
        $dark = App::theme()->dark;
        $this->gl->setDark($dark);
        if (!$this->owner && $this->dark !== $dark) { // dialogs, sheets and the bars' icons follow the app, as iOS's overrideUserInterfaceStyle has UIKit's
            $this->dark = $dark;
            Jni::callStatic('com/owner888/myphp/MyphpActivity', 'setAppearance', '(Z)V', $dark);
        }

        $perfetto = $this->perfetto;
        if ($perfetto !== null && !$perfetto->start($this->eglDisplay, $this->eglSurface, intdiv($frameTimeNs, 1_000_000))) {
            $perfetto = null;
        }
        try {
            $eglId = $perfetto?->nextFrame($this->eglDisplay, $this->eglSurface);
            $perfetto?->phase('displayList');
            ($this->frame)($list, (float) $widthPts, (float) $heightPts);
            if ($this->corner > 0.0) { // the surface is square, the system's frame around it is not
                $scale = $density * $list->zoom;
                $list->corners($wPx / $scale, $hPx / $scale, $this->corner / $scale);
            }
            $perfetto?->phase('platformViews');
            $fullscreen = \MyPHP\Native\PhoneMedia::$active && $this->w->runtime !== null
                && \MyPHP\Native\PhonePlayback::place($this->w->runtime);
            if ($fullscreen) {
                $list->reset(); // native controls and the decoder now occupy the entire window
            }
            $views = $this->w->webViewList();
            if ($views !== []) {
                $rt = $this->w->runtime;
                $places = [];
                foreach ($rt->webPlaces as $p) {
                    $places[spl_object_id($p['view'])] = $p;
                }
                foreach ($views as $v) {
                    $p = $places[spl_object_id($v)] ?? null;
                    $v->place(
                        $p === null ? null : $rt->windowRect($p['frame']),
                        $p === null ? null : $rt->windowRect($p['clip']),
                        0.0,
                    );
                }
            }

            // A width of 1440 pixels at 3.5 a point is laid out as 411 points: a pixel is left at the edge, of what is cleared to.
            $rgb = App::theme()->background;
            $clear = $fullscreen ? [0.0, 0.0, 0.0, 0.0] : [($rgb >> 16 & 0xff) / 255, ($rgb >> 8 & 0xff) / 255, ($rgb & 0xff) / 255, 1.0];
            $perfetto?->phase('glesSubmit');
            // A frame that shows nothing new is not submitted: it would hold up the next one, and the display's way to a
            // higher rate, for a picture that is there (GlShown). A decoder or a web view under the surface goes on as before.
            // A sheet's window draws each frame: it shares the renderer, and its surface can be replaced under it.
            $shows = $this->gl->shows($list, max(1, $wPx), max(1, $hPx), $density * $list->zoom, $clear, spl_object_id($this))
                && !$this->owner && !$this->awaitingFirstFrame && $views === [] && !\MyPHP\Native\PhoneMedia::$active;
            $ret = $shows; // the picture is there: a dialog or a sheet may open over it
            if (!$shows) {
                $t0 = hrtime(true);
                $this->gl->draw($list, max(1, $wPx), max(1, $hPx), $density * $list->zoom, $clear);
                $t1 = hrtime(true);

                $egl = Android::egl();
                $perfetto?->phase('eglSwap');
                $ret = $egl->eglSwapBuffers($this->eglDisplay, $this->eglSurface);
                $t2 = hrtime(true);
                $perfetto?->phase('afterSwap');
                if ($ret && $eglId !== null) {
                    $perfetto->submitted($eglId);
                }
                $this->drawn = [$list->n, $this->gl->backdropBlurs, ($t1 - $t0) / 1e6, ($t2 - $t1) / 1e6];
                if (!$ret) {
                    $this->gl->forgetShown();
                    Logger::error('eglSwapBuffers failed: ' . $egl->eglGetError(), 'android');
                } else {
                    if ($this->awaitingFirstFrame && !$this->owner) {
                        Jni::callStatic('com/owner888/myphp/MyphpActivity', 'onFirstFrame', '()V');
                        $this->awaitingFirstFrame = false;
                        Android::started();
                    }
                    $this->onAndroidFrame?->__invoke($t2, $this->drawn[2], $this->drawn[3]);
                }
            }

            $this->afterPresent?->__invoke();
            $this->w->runtime?->framePresented();
            $this->retryingText = false;
        } catch (TextFailure $e) {
            Logger::error($e->getMessage(), 'android');
            if (!$this->retryingText) {
                $this->retryingText = true;
                $this->requestFrame(); // one fresh stack on the next VSync; no spin for a persistent failure
            }
            return;
        } catch (\Throwable $e) {
            $this->gl?->forgetShown(); // it may not have been drawn
            Logger::error('drawFrame exception: ' . $e->getMessage() . "\n" . $e->getTraceAsString(), 'android');
            throw $e;
        } finally {
            $perfetto?->finish();
        }

        if ($this->owner) {
            $this->owner->sheet?->apply();
            if ($this->frame === null) {
                return;
            }
        }
        $task = $this->w->runtime?->sheet;
        if ($task?->kind === 'popover' && !$this->w->runtime->presentationAnchor($task)) {
            $task->shown = false;
        }
        if ($this->sheet) {
            if ($this->sheet->update($task)) {
                return;
            }
            $this->sheet->dismiss();
            $this->sheet = null;
            $this->traitsKey = '';
            $this->keyboardVisible = false;
        }
        $request = $this->w->runtime?->dialog;
        if ($this->alert !== null && !$this->alert->matches($request)) {
            $this->alert->dismiss($request);
            $this->alert = null;
        }
        if ($request?->shown && $this->frame !== null) {
            if ($this->alert === null && $ret) {
                $this->alert = new AlertDialog($request);
                $this->alert->present();
            }
            return; // The dialog owns keyboard focus, not the field behind it.
        }

        if ($task?->shown && $this->frame !== null && $ret) {
            $this->openingSheet = true;
            try {
                $this->sheet = new ViewSheet($this->w, $task);
            } finally {
                $this->openingSheet = false;
            }
            return;
        }

        // Check if soft keyboard should be shown or hidden based on text focus, told what the field asks of it first
        $focus = $this->w->input?->focus;
        if (($key = TextInputTraits::key($focus)) !== $this->traitsKey) {
            $this->traitsKey = $key;
            [$inputType, $imeOptions] = self::editorInfo($focus);
            Android::ffi()->myphp_set_text_input_traits($inputType, $imeOptions);
        }
        $hasInputFocus = $this->w->input?->focus !== null || $this->w->input?->client !== null;
        if ($hasInputFocus && !$this->keyboardVisible && !$this->keyboardDismissed) {
            $this->keyboardVisible = true;
            Android::ffi()->myphp_show_keyboard();
        } elseif (!$hasInputFocus) {
            $this->keyboardDismissed = false;
            if ($this->keyboardVisible) {
                $this->keyboardVisible = false;
                Android::ffi()->myphp_hide_keyboard();
            }
        }
    }

    /**
     * The EditorInfo the keyboard is given for the field $f (null: none,
     * the defaults): its inputType and imeOptions, Android's, from what the
     * field asks (TextField's keyboardType(), textContentType(),
     * submitLabel(), textInputAutocapitalization(),
     * autocorrectionDisabled()) and whether it hides its text or takes
     * lines. The keyboard type picks the class, else what the field
     * holds; a password is the class's own; Return is Done, a field of
     * lines' Return breaks the line.
     * @return array{0: int, 1: int}
     */
    public static function editorInfo(?TextState $f): array
    {
        $t = $f?->traits;
        [$class, $variation] = match ($t?->keyboard) {
            \KeyboardType::numbersAndPunctuation => [self::TYPE_NUMBER, self::NUMBER_SIGNED | self::NUMBER_DECIMAL],
            \KeyboardType::URL => [self::TYPE_TEXT, self::TEXT_URI],
            \KeyboardType::numberPad => [self::TYPE_NUMBER, 0],
            \KeyboardType::phonePad => [self::TYPE_PHONE, 0],
            \KeyboardType::namePhonePad => [self::TYPE_TEXT, self::TEXT_PERSON_NAME],
            \KeyboardType::emailAddress => [self::TYPE_TEXT, self::TEXT_EMAIL],
            \KeyboardType::decimalPad => [self::TYPE_NUMBER, self::NUMBER_DECIMAL],
            null,
            \KeyboardType::default,
            \KeyboardType::asciiCapable,
            \KeyboardType::twitter,
            \KeyboardType::webSearch,
                => match ($t?->contentType) {
                \TextContentType::emailAddress => [self::TYPE_TEXT, self::TEXT_EMAIL],
                \TextContentType::URL => [self::TYPE_TEXT, self::TEXT_URI],
                \TextContentType::telephoneNumber => [self::TYPE_PHONE, 0],
                \TextContentType::oneTimeCode => [self::TYPE_NUMBER, 0],
                \TextContentType::name, \TextContentType::givenName, \TextContentType::familyName => [
                    self::TYPE_TEXT,
                    self::TEXT_PERSON_NAME,
                ],
                \TextContentType::streetAddressLine1,
                \TextContentType::streetAddressLine2,
                \TextContentType::addressCity,
                \TextContentType::addressState,
                \TextContentType::postalCode,
                    => [self::TYPE_TEXT, self::TEXT_POSTAL_ADDRESS],
                \TextContentType::password, \TextContentType::newPassword => [
                    self::TYPE_TEXT,
                    self::TEXT_VISIBLE_PASSWORD,
                ], // shown, as a TextField's is: no suggestions learned from it
                null, \TextContentType::username => [self::TYPE_TEXT, 0],
            },
        };
        $secure = $f?->password ?? false;
        if ($secure) { // a SecureField's: a PIN on a number pad, else a password
            [$class, $variation] = $class === self::TYPE_NUMBER
                ? [self::TYPE_NUMBER, self::NUMBER_PASSWORD]
                : [self::TYPE_TEXT, self::TEXT_PASSWORD];
        }
        $flags = 0;
        if ($class === self::TYPE_TEXT && !$secure) {
            $flags |= match ($t?->autocapitalization) {
                null, \TextInputAutocapitalization::never => 0, // an EditText's own: none
                \TextInputAutocapitalization::words => self::TEXT_CAP_WORDS,
                \TextInputAutocapitalization::sentences => self::TEXT_CAP_SENTENCES,
                \TextInputAutocapitalization::characters => self::TEXT_CAP_CHARACTERS,
            };
            if ($t?->autocorrectionDisabled ?? false) {
                $flags |= self::TEXT_NO_SUGGESTIONS;
            }
            if ($f?->multiline ?? false) {
                $flags |= self::TEXT_MULTI_LINE;
            }
        }
        $action = match ($t?->submitLabel) {
            null => $f?->multiline ?? false ? self::IME_FLAG_NO_ENTER_ACTION : self::IME_ACTION_DONE,
            \SubmitLabel::return => 0, // IME_ACTION_UNSPECIFIED: the keyboard's Enter
            \SubmitLabel::go, \SubmitLabel::join, \SubmitLabel::route => 2,
            \SubmitLabel::search => 3,
            \SubmitLabel::send => 4,
            \SubmitLabel::next, \SubmitLabel::continue => 5,
            \SubmitLabel::done => self::IME_ACTION_DONE,
        };
        return [
            $class | $variation | $flags,
            $action | self::IME_FLAG_NO_FULLSCREEN | ($secure ? self::IME_FLAG_NO_PERSONALIZED_LEARNING : 0),
        ];
    }

    /** Android's InputType and EditorInfo constants, editorInfo()'s. */
    private const TYPE_TEXT = 0x1, TYPE_NUMBER = 0x2, TYPE_PHONE = 0x3;
    private const
        TEXT_URI = 0x10,
        TEXT_EMAIL = 0x20,
        TEXT_PERSON_NAME = 0x60,
        TEXT_POSTAL_ADDRESS = 0x70,
        TEXT_PASSWORD = 0x80,
        TEXT_VISIBLE_PASSWORD = 0x90
    ;
    private const
        TEXT_CAP_CHARACTERS = 0x1000,
        TEXT_CAP_WORDS = 0x2000,
        TEXT_CAP_SENTENCES = 0x4000,
        TEXT_MULTI_LINE = 0x20000,
        TEXT_NO_SUGGESTIONS = 0x80000
    ;
    private const NUMBER_SIGNED = 0x1000, NUMBER_DECIMAL = 0x2000, NUMBER_PASSWORD = 0x10;
    private const
        IME_ACTION_DONE = 6,
        IME_FLAG_NO_PERSONALIZED_LEARNING = 0x1000000,
        IME_FLAG_NO_FULLSCREEN = 0x2000000,
        IME_FLAG_NO_ENTER_ACTION = 0x40000000
    ;

    /** UP can be the first sample beyond slop. Only a real MOVE contributes to velocity. */
    private function scrollToTouch(Input $input, float $x, float $y, int $timeMs, float $fraction = 1.0): void
    {
        if (!$this->touchIsScrolling) {
            $this->touchIsScrolling = true;
            $this->sheetVertical = $this->sheetTouch && abs($y - $this->touchStartY) > abs($x - $this->touchStartX);
            $this->cancelLongPress();
            $this->w->runtime?->cancelTouchPress();
        }
        [$dx, $dy] = $this->wholePixels(($x - $this->touchLastX) * $fraction, ($y - $this->touchLastY) * $fraction);
        $this->touchLastX = $x;
        $this->touchLastY = $y;
        if ($this->sheetVertical && ($rt = $this->w->runtime) && $dy != 0.0) {
            $offer = ViewSheet::offeredDrag($rt, $this->touchStartX, $this->touchStartY, $dy, $this->sheetTookMove);
            if ($offer != 0.0) {
                $used = $this->owner->sheet->drag(Android::ACTION_MOVE, $offer * $this->density);
                // Down: content first. Up: transfer any excess past the largest stop to the list.
                $dy -= $offer > 0 ? $offer : $used / $this->density;
                $this->sheetTookMove = $offer > 0 || ($used < 0 && round($dy * $this->density) == 0);
                if ($this->sheetTookMove || $used != 0.0) {
                    $dx = 0.0;
                }
            }
        }
        // Once scrolling owns the finger, it is not a hover pointer.
        $input->mouseInside = false;
        if ($dx != 0 || $dy != 0) {
            $this->dragFrameNs = 0;
            $input->push(['scroll', $this->touchStartX, $this->touchStartY, $dx, $dy, true, false]);
            $this->perfetto?->scrollQueued($timeMs);
        }
    }

    /** Less than a pixel that a scroll has still to go, in points. */
    private float $restX = 0.0, $restY = 0.0;

    /**
     * Scrolls by whole device pixels, what is left over kept for the next step, as UIScrollView's offset and Android's own
     * lists: every edge and glyph is drawn on a pixel, so that a fraction would move them at different frames, and a row that
     * moved whole pixels is drawn again as it was (RowTape).
     * @return array{float, float}
     */
    private function wholePixels(float $dx, float $dy): array
    {
        $scale = max(1.0, Android::ffi()->myphp_get_density());
        $x = $this->restX + $dx;
        $y = $this->restY + $dy;
        $dx = round($x * $scale) / $scale;
        $dy = round($y * $scale) / $scale;
        $this->restX = $x - $dx;
        $this->restY = $y - $dy;
        return [$dx, $dy];
    }

    /** The newest point of a batch is where the finger would be at the frame, beside the points themselves: it goes once another comes. */
    private function passed(int $time, float $x, float $y): void
    {
        if ($this->touchPlaced) {
            array_pop($this->touchPath);
            $this->touchPlaced = false;
        }
        $this->touchPath[] = [$time, $x, $y];
        while ($time - $this->touchPath[0][0] > Fling::HORIZON_NS) {
            array_shift($this->touchPath);
        }
    }

    public function onTouch(int $action, float $x, float $y, int $timeMs): void
    {
        $input = $this->w->input;
        if ($input === null) {
            return;
        }

        $density = max(1.0, Android::ffi()->myphp_get_density());
        $ptX = $x / $density;
        $ptY = $y / $density;
        $time = hrtime(true);
        $sampleTime = $timeMs > 0 ? $timeMs * 1_000_000 : $time;
        if ($action === Android::ACTION_HISTORY) {
            $this->passed($sampleTime, $ptX, $ptY);
            $this->touchBatched = true;
            return;
        }

        $input->mouse($ptX, $ptY);
        $input->mods = 0;
        if ($this->w->runtime !== null) {
            $this->w->runtime->touchMode = true;
            if ($action !== Android::ACTION_MOVE) {
                $this->w->runtime->heldTouchScroll = null;
            }
        }

        switch ($action) {
            case Android::ACTION_DOWN:
                $interrupted = $this->fling !== null;
                $this->fling = null;
                $this->touchActive = true;
                $this->sheetTouch = $this->owner?->sheet?->drag(Android::ACTION_DOWN) > 0;
                $this->sheetVertical = $this->sheetTookMove = false;
                $this->touchStartX = $ptX;
                $this->touchStartY = $ptY;
                $this->touchLastX = $ptX;
                $this->touchLastY = $ptY;
                $this->touchIsScrolling = false;
                $this->restX = $this->restY = 0.0;
                $this->touchAxisTaken = false;
                $this->touchMenuHeld = false;
                $this->touchHistory = $this->touchPath = [[$sampleTime, $ptX, $ptY]];
                $this->touchBatched = $this->touchPlaced = false;

                $this->touchInField = false;
                $rt = $this->w->runtime;
                $hitId = $rt?->pressTarget($ptX, $ptY);
                $this->touchStopsFling = $interrupted && $rt?->catchesScroll($ptX, $ptY, $hitId);
                if ($this->touchStopsFling) {
                    // A new pan may still start at this point, but no button owns the press.
                    $rt->heldTouchScroll = $rt->movedTouchScroll;
                    $this->touchDragAxes = 0;
                    $input->mouseInside = false;
                    $this->cancelLongPress();
                    $this->requestFrame();
                    break;
                }
                if ($input->focus !== null && $rt !== null && $rt->focus !== null) {
                    $r = $rt->rectOf($rt->focus);
                    if (
                        $r !== null
                        && $ptX >= $r[0]
                        && $ptX < ($r[0] + $r[2])
                        && $ptY >= $r[1]
                        && $ptY < ($r[1] + $r[3])
                    ) {
                        $this->touchInField = true;
                    }
                }

                // Push pointer down immediately so all controls (buttons, checkboxes, switches, sliders, steppers) enter their native pressed/dragging state
                $input->push(['down', $ptX, $ptY, 0, 1, 0, $time]);
                $this->touchDragAxes = $this->touchInField ? 0 : $rt?->dragAxesAt($ptX, $ptY) ?? 0;
                if ($hitId !== null) {
                    $rt->flashTouch($hitId, 2.0);
                }
                $this->requestFrame();

                $this->cancelLongPress();
                $this->longPressTimer = \MyPHP\RunLoop::timer(0.5, function () use ($ptX, $ptY, $time): void {
                    $this->longPressTimer = null;
                    if (
                        $this->touchActive
                        && !$this->touchIsScrolling
                        && !$this->touchAxisTaken
                    ) {
                        $input = $this->w->input;
                        if ($input !== null && $this->w->runtime?->hasContextMenuAt($ptX, $ptY)) { // a node with a menu: it opens on the long press, which is no tap
                            $this->w->runtime->cancelTouchPress();
                            $this->w->runtime->haptic('medium');
                            $input->mouse($ptX, $ptY);
                            $input->push(['down', $ptX, $ptY, 1, 1, 0, $time]);
                            $input->push(['up', $ptX, $ptY, 1, 1, 0, $time]);
                            $this->touchMenuHeld = true; // the touch is the menu's now: its moves slide over the items, its lift chooses one, and they scroll, swipe and tap nothing else, as UIKit's context menu cancelling the other gestures
                            $this->w->runtime->touchMenuFinger = [$ptX, $ptY, false];
                            $this->requestFrame();
                        } elseif ($input !== null) {
                            $input->mouse($ptX, $ptY);
                            // Word select on long press
                            $input->push(['down', $ptX, $ptY, 0, 2, 0, $time]);
                            $this->requestFrame();
                        }
                    }
                });
                break;

            case Android::ACTION_MOVE:
                $this->passed($sampleTime, $ptX, $ptY);
                $this->touchPlaced = $this->touchBatched;
                $this->touchBatched = false;
                if (!$this->touchActive) {
                    break;
                }
                if ($this->touchMenuHeld) { // the finger that opened a context menu: the menu's (Context::touchMenu)
                    if ($this->w->runtime !== null) {
                        $this->w->runtime->touchMenuFinger = [$ptX, $ptY, false];
                    }
                    $this->requestFrame();
                    break;
                }
                $rt = $this->w->runtime;
                if (!$this->touchIsScrolling) {
                    $dx = $ptX - $this->touchLastX;
                    $dy = $ptY - $this->touchLastY;
                    // Until scrolling wins, the last point is still the original down.
                    $distance = hypot($dx, $dy);
                    $slop = self::SCROLL_SLOP;
                }
                if (
                    !$this->touchIsScrolling
                    && ($this->touchInField || $rt !== null && ($rt->isDraggingControl() || $this->touchDragAxes !== 0))
                ) {
                    if ($distance > 10.0) { // moved off: no long press
                        $this->cancelLongPress();
                    }
                    // A node dragged along one axis alone (a row swiped sideways, a sheet pulled down) takes the finger
                    // once it moved 8 points along that axis; moved across it first, the container scrolls instead, as
                    // UIScrollView's directional lock; until either, nothing moves (the slop).
                    $axes = $this->touchInField ? 0 : ($rt->pressDragAxes() ?: $this->touchDragAxes);
                    $undecided = ($axes === Node::HORIZONTAL || $axes === Node::VERTICAL) && !$this->touchAxisTaken;
                    if ($undecided) {
                        $along = abs($axes === Node::HORIZONTAL ? $dx : $dy);
                        $across = abs($axes === Node::HORIZONTAL ? $dy : $dx);
                        if ($along > self::AXIS_SLOP) {
                            $this->touchAxisTaken = true;
                            $undecided = false;
                            $this->cancelLongPress(); // the swipe took the touch: no long press
                        } elseif ($across > self::AXIS_SLOP) {
                            $slop = self::AXIS_SLOP;
                            $distance = $across;
                        } else {
                            break;
                        }
                    }
                    if (!$undecided) {
                        // Dragging across a text field, slider, rangeSlider, splitter or scrollbar thumb
                        $input->mouse($ptX, $ptY);
                        $input->push(['drag', $ptX, $ptY, $time]);
                        $this->requestFrame();
                        break;
                    }
                }

                $this->touchHistory[] = [$sampleTime, $ptX, $ptY];
                if (count($this->touchHistory) > Fling::HISTORY) {
                    array_shift($this->touchHistory);
                }

                if ($this->touchIsScrolling) {
                    $this->scrollToTouch($input, $ptX, $ptY, $timeMs);
                } elseif ($distance > $slop) {
                    $this->scrollToTouch($input, $ptX, $ptY, $timeMs, ($distance - $slop) / $distance);
                } else {
                    break;
                }
                $this->requestFrame();
                break;

            case Android::ACTION_UP:
                $this->cancelLongPress();
                if (!$this->touchActive) {
                    break;
                }
                if ($this->sheetVertical && $ptY !== $this->touchLastY) {
                    // Android can deliver the last bit of travel only in ACTION_UP.
                    $this->scrollToTouch($input, $ptX, $ptY, $timeMs);
                }
                if ($this->sheetTouch && ($this->touchMenuHeld || $this->touchInField)) {
                    $this->finishSheetTouch(Android::ACTION_UP);
                }
                if ($this->touchMenuHeld) { // the finger that opened a context menu: the menu's (Context::touchMenu)
                    if ($this->w->runtime !== null) {
                        $this->w->runtime->touchMenuFinger = [$ptX, $ptY, true];
                    }
                    $this->touchMenuHeld = false;
                    $this->touchActive = false;
                    $this->requestFrame();
                    break;
                }
                $this->touchActive = false;
                $rt = $this->w->runtime;
                if ($rt !== null) {
                    $rt->touchFlash = [];
                }

                if ($this->touchInField) {
                    $this->keyboardDismissed = false;
                    $input->mouse($ptX, $ptY);
                    $input->push(['up', $ptX, $ptY, 0, 1, 0, $time]);
                    $this->touchInField = false;
                    $this->requestFrame();
                    break;
                }

                if (!$this->touchIsScrolling && !$this->touchAxisTaken) {
                    $dx = abs($ptX - $this->touchStartX);
                    $dy = abs($ptY - $this->touchStartY);
                    $axes = $rt?->pressDragAxes() ?: $this->touchDragAxes;
                    if ($axes === Node::HORIZONTAL || $axes === Node::VERTICAL) {
                        // Respect the same axis lock as MOVE, even if the pager has seen no drag yet.
                        $along = $axes === Node::HORIZONTAL ? $dx : $dy;
                        $across = $axes === Node::HORIZONTAL ? $dy : $dx;
                        if ($along > self::AXIS_SLOP) {
                            $input->push(['drag', $ptX, $ptY, $time]);
                        } elseif ($across > self::AXIS_SLOP) {
                            $this->scrollToTouch($input, $ptX, $ptY, $timeMs, 1 - self::AXIS_SLOP / $across);
                        }
                    } elseif (!$axes && !$rt?->isDraggingControl() && ($distance = hypot($dx, $dy)) > self::SCROLL_SLOP) {
                        $this->scrollToTouch($input, $ptX, $ptY, $timeMs, 1 - self::SCROLL_SLOP / $distance);
                    }
                }
                if ($this->sheetTouch && !$this->touchIsScrolling) {
                    $this->finishSheetTouch(Android::ACTION_UP);
                }
                if ($this->touchIsScrolling) {
                    $this->touchIsScrolling = false;
                    $rt?->cancelTouchPress();
                    $input->push(['scrollEnd', $ptX, $ptY]); // what the finger pulled past a top is let go (Context::refreshable)
                    if ($this->sheetTookMove) {
                        $first = ViewSheet::velocityStart($this->touchHistory);
                        $last = array_last($this->touchHistory);
                        $dt = ($last[0] - $first[0]) / 1e9;
                        $vy = $dt > 0.004 && $dt < 0.25 && $sampleTime - $last[0] < 80_000_000
                            ? ($last[2] - $first[2]) / $dt : 0.0;
                        $this->finishSheetTouch(Android::ACTION_UP, $vy * $density);
                    } else {
                        if ($this->sheetTouch) {
                            $this->finishSheetTouch(Android::ACTION_UP);
                        }
                        $this->fling = Fling::release($this->touchPath, $sampleTime, $this->dragFrameNs);
                    }
                    $this->requestFrame();
                } elseif ($this->touchStopsFling) {
                    $input->mouseInside = false;
                } else {
                    $this->keyboardDismissed = false;
                    // Release the press at the touch point and clear hover so all controls bounce back to their un-hovered base state
                    $input->push(['up', $this->touchStartX, $this->touchStartY, 0, 1, 0, $time]);
                    $input->mouseInside = false;
                    $input->mouseX = -1;
                    $input->mouseY = -1;
                    $this->requestFrame();
                }
                break;

            case Android::ACTION_CANCEL:
                if ($this->sheetTouch) {
                    $this->finishSheetTouch(Android::ACTION_CANCEL);
                }
                $this->cancelLongPress();
                if ($this->touchIsScrolling) {
                    $input->push(['scrollCancel']);
                }
                $this->touchInField = $this->touchAxisTaken = false;
                $this->touchMenuHeld = false;
                $this->touchActive = false;
                $this->touchIsScrolling = false;
                $this->w->runtime?->cancelTouchPress();
                $this->requestFrame();
                break;
        }
    }

    public function onMagnify(int $phase, float $x, float $y, float $factor, int $timeMs): void
    {
        $this->fling = null;
        $this->w->input?->push([
            'magnify', $x / $this->density, $y / $this->density, $factor - 1.0, $phase, $timeMs / 1000,
        ]);
        $this->requestFrame();
    }

    private function finishSheetTouch(int $action, float $speed = 0.0): void
    {
        $this->sheetTouch = false;
        $this->owner?->sheet?->drag($action, $speed);
    }

    public function onImeCommit(string $text): void
    {
        $input = $this->w->input;
        if ($input === null || $text === '') {
            return;
        }
        self::commitText($input, $text);
        $this->requestFrame();
    }

    /** @internal The soft keyboard may commit a lone newline instead of sending KEYCODE_ENTER. */
    public static function commitText(Input $input, string $text): void
    {
        if ($input->client !== null) {
            $input->client->replaceText(null, $text);
        } elseif ($input->focus !== null) {
            if ($text === "\n") {
                self::keyDown($input, Key::RETURN, "\r");
            } else {
                $input->focus->insert($text);
            }
        } else {
            $input->push(['insert', $text]);
        }
    }

    public function onImeCompose(string $text): void
    {
        $input = $this->w->input;
        if ($input === null) {
            return;
        }
        if ($input->client !== null) {
            $u = TextState::utf16Index($text, strlen($text));
            $input->client->setMarkedText(null, $text, new TextInputRange($u, $u));
        } elseif ($input->focus !== null) {
            if ($text === '') {
                $input->focus->setMarked('', 0);
            } else {
                $input->focus->setMarked($text, strlen($text));
            }
        }
        $this->requestFrame();
    }

    public function onImeDelete(): void
    {
        $input = $this->w->input;
        if ($input === null) {
            return;
        }
        if ($input->focus !== null) {
            $input->focus->deleteBack();
        } elseif ($input->client !== null) {
            $input->push(['key', '', Key::BACKSPACE, 0, false]); // a key event: its text, its code, the modifiers, a repeat
        }
        $this->requestFrame();
    }

    public function onKeyEvent(int $keyCode, int $action, int $metaState): void
    {
        $input = $this->w->input;
        if ($input === null) {
            return;
        }
        // Map Android KeyEvent codes (DPAD / TV remote / hardware keyboard) to MyPHP\UI\Key codes
        $mapped = match ($keyCode) {
            19 => [Key::UP, ''], // KEYCODE_DPAD_UP
            20 => [Key::DOWN, ''], // KEYCODE_DPAD_DOWN
            21 => [Key::LEFT, ''], // KEYCODE_DPAD_LEFT
            22 => [Key::RIGHT, ''], // KEYCODE_DPAD_RIGHT
            23, 66, 160 => [Key::RETURN, "\r"], // KEYCODE_DPAD_CENTER, KEYCODE_ENTER, KEYCODE_NUMPAD_ENTER
            61 => [Key::TAB, "\t"], // KEYCODE_TAB
            62 => [Key::SPACE, ' '], // KEYCODE_SPACE
            67 => [Key::DELETE, ''], // KEYCODE_DEL
            111 => [Key::ESCAPE, ''], // KEYCODE_ESCAPE
            default => null,
        };
        if ($mapped !== null) {
            [$k, $ch] = $mapped;
            $mods = self::keyModifiers($metaState);
            $input->mods = $mods;
            if ($action === 0) { // KeyEvent.ACTION_DOWN
                self::keyDown($input, $k, $ch, $mods);
            } elseif ($action === 1) { // KeyEvent.ACTION_UP
                $input->push(['keyUp', $ch, $k, $mods]);
            }
            $this->requestFrame();
        }
    }

    /** @internal Android KeyEvent META_SHIFT_ON, META_ALT_ON, META_CTRL_ON and META_META_ON. */
    public static function keyModifiers(int $metaState): int
    {
        return (
            ($metaState & 1 ? Key::SHIFT : 0)
            | ($metaState & 2 ? Key::OPTION : 0)
            | ($metaState & 0x1000 ? Key::CONTROL : 0)
            | ($metaState & 0x10000 ? Key::COMMAND : 0)
        );
    }

    /** @internal Deliver a hardware key and its editing command, as the desktop text systems do. */
    public static function keyDown(Input $input, int $key, string $text, int $mods = 0): void
    {
        if ($input->textKey($key, $text, $mods)) {
            return;
        }
        if ($input->push(['key', $text, $key, $mods, false]) || $input->client !== null) {
            return;
        }
        if ($key === Key::RETURN && $input->focus !== null && $input->focus->multiline) {
            $input->focus->insert("\n");
            return;
        }
        $selector = match ($key) {
            Key::LEFT => 'moveLeft:',
            Key::RIGHT => 'moveRight:',
            Key::UP => 'moveUp:',
            Key::DOWN => 'moveDown:',
            Key::RETURN => 'insertNewline:',
            Key::TAB => $mods & Key::SHIFT ? 'insertBacktab:' : 'insertTab:',
            Key::ESCAPE => 'cancelOperation:',
            default => null,
        };
        if ($selector === null) {
            return;
        }
        if ($mods & Key::SHIFT && in_array($key, [Key::LEFT, Key::RIGHT, Key::UP, Key::DOWN], true)) {
            $selector = substr($selector, 0, -1) . 'AndModifySelection:';
        }
        if ($input->focus === null || !$input->focus->command($selector)) {
            $input->push(['command', $selector]);
        }
    }

    /** A screen reader is on: the frames describe themselves for it from now on. */
    public function onAccessOn(): void
    {
        $this->accessEnabled = true;
        $this->modalWindow()?->onAccessOn();
        $this->w->input?->push(['accessOn']);
        $this->requestFrame();
    }

    /** An action of TalkBack on the element of node $node: an AccessNode action, $index a custom action's. */
    public function onAccessAction(int $node, int $action, int $index): void
    {
        $this->w->input?->push(['access', $node, $action, '', $index, 0]);
        $this->requestFrame();
    }

    /** The existing launcher event queue delivers native responses on the next UI turn. */
    public function onViewDialogResult(int $id, int $index): void
    {
        $alert = $this->alert;
        if ($alert === null || $alert->id !== $id) {
            return;
        }
        $this->alert = null;
        $next = $this->w->runtime->dialog;
        if ($alert->matches($next)) {
            $alert->answer($index);
        } else {
            $alert->withdraw($next);
        }
        $this->requestFrame();
    }

    private function withdrawDialog(): void
    {
        if (($request = $this->w->runtime?->dialog) !== null) {
            $request->shown = false;
            $this->w->runtime->dialog = null;
        }
        $this->alert?->dismiss();
        $this->alert = null;
    }

    /** The system's Back (the button, the gesture): the window's chain, Window::back. */
    public function onBack(): void
    {
        if ($this->alert !== null) {
            return; // AlertDialog handles Back in its own window.
        }
        if ($this->mainPage !== null) { // Java already tried the main WebView's history.
            App::later($this->backgroundTask(...));
            return;
        }
        $this->w->back();
    }

    /** @internal When nothing consumed the system's Back, keep the app and its state running behind the launcher. */
    public function backgroundTask(): void
    {
        Android::ffi()->myphp_move_task_to_back();
    }

    /** @internal A sampler is exported only by the opt-in diagnostic launcher. */
    public function stackProbe(): ?\Closure
    {
        if (getenv('MYPHP_ANDROID_STACK_PROBE_ACTIVE') !== '1') {
            return null;
        }
        $ffi = FFI::cdef('void myphp_stack_probe_phase(const char *phase);', 'libmyphp.so');
        return static function (string $phase) use ($ffi): void {
            $ffi->myphp_stack_probe_phase($phase);
        };
    }

    public function restoreFrame(Rectangle $r, bool $onDisplay): void {}

    public function startFullScreen(): void {}

    public function startMaximized(): void {}

    public function isLegacyFullScreen(): bool
    {
        return false;
    }

    public function hasPopover(): bool
    {
        return false;
    }

    public function placeWebViews(): void {}

    public function placeVideos(): void {}

    public function newWebView(Platform\Page $page, bool $scrollToContainer, bool $transparent): Platform\WebView
    {
        if (!$page instanceof Page) {
            throw new \InvalidArgumentException('Expected Android Page');
        }
        return new WebView($this, $page, $scrollToContainer, $transparent);
    }

    public function contentView(): mixed
    {
        return null;
    }

    public function release(): void
    {
        $this->withdrawDialog();
    }

    public function show(): void
    {
        if ($this->mainPage !== null && !$this->mainVisible) {
            $this->mainVisible = true;
            $this->mainPage->showMain(true);
        }
    }

    public function showInactive(): void
    {
        $this->show();
    }

    public function hide(): void
    {
        if ($this->mainPage === null) {
            $this->sheet?->dismiss();
            $this->withdrawDialog();
        } elseif ($this->mainVisible) {
            $this->mainVisible = false;
            $this->mainPage->showMain(false);
        }
    }

    public function close(): void
    {
        $this->cancelLongPress();
        if ($this->owner === null) {
            $this->sheet?->dismiss();
            self::$instance = null;
        } else {
            $this->destroySurface();
        }
        $this->frame = null;
        $this->w->closed();
    }

    public function setTitle(string $title): void {}

    public function setRepresentedFile(string $path): void {}

    public function setDocumentEdited(bool $edited): void {}

    public function setBackgroundColor(array $rgba): void {}

    public function themeChanged(): void {}

    public function hasVibrancy(): bool
    {
        return false;
    }

    public function hasSystemMaterials(): bool
    {
        return false;
    }

    public function repaintAsked(): bool
    {
        return $this->repaintOnly;
    }

    public function displayRate(): float
    {
        return 120.0;
    }

    public function setProgressBar(string $state, float $value): void {}

    /** How the last frame was drawn, for FrameStats: its quads, the backdrops blurred for it, and how long the GL calls and the swap took. */
    public function lastDraw(): string
    {
        return sprintf('GLES, %d quads, %d backdrop blurs, draw %.1f, swap %.1f', ...$this->drawn);
    }

    public function backingScale(): float
    {
        return $this->density;
    }

    public function isKey(): bool
    {
        return $this->sheet === null;
    }

    public function setAcceptsFirstMouse(bool $on): void {}

    public function setDropFormats(array $formats): void {}

    public function command(string $cmd): void {}

    public function passThrough(\Closure $at): void {}

    public function lastFrame(): array
    {
        return [];
    }

    public function capture(): string
    {
        return '';
    }

    public function underFrame(): ?array
    {
        return null;
    }

    public function pageDrag(): void {}

    public function hasHiddenTitleBar(): bool
    {
        return true;
    }

    public function sizeLimits(): array
    {
        return [0, 0, 0, 0];
    }

    public function frameSize(): array
    {
        return [$this->surfaceWidth, $this->surfaceHeight];
    }

    public function startDrag(array $o): void {}

    public function cancelDrag(): void {}

    public function titleBar(): array
    {
        return ['height' => 0.0, 'left' => 0.0, 'right' => 0.0];
    }

    public function dragWindow(int $clicks): void {}

    public function refreshRate(): float
    {
        return 120.0;
    }

    public function showCursor(\MyPHP\UI\Cursor $cursor): void {}

    public function setVibrancy(string $material): void {}

    public function showing(): bool
    {
        return true;
    }

    public function isVisible(): bool
    {
        return $this->mainPage === null || $this->mainVisible;
    }

    public function focus(): void {}

    public function blur(): void {}

    public function isFocused(): bool
    {
        return true;
    }

    public function minimize(): void
    {
        throw new Platform\Unsupported('window placement is not supported on Android');
    }

    public function isMinimized(): bool
    {
        return false;
    }

    public function maximize(): void
    {
        throw new Platform\Unsupported('window placement is not supported on Android');
    }

    public function unmaximize(): void
    {
        throw new Platform\Unsupported('window placement is not supported on Android');
    }

    public function isMaximized(): bool
    {
        return true;
    }

    public function restore(): void
    {
        throw new Platform\Unsupported('window placement is not supported on Android');
    }

    public function setFullScreen(bool $on): void
    {
        throw new Platform\Unsupported('window placement is not supported on Android');
    }

    public function isFullScreen(): bool
    {
        return true;
    }

    public function setLegacyFullScreen(bool $on): void
    {
        throw new Platform\Unsupported('window placement is not supported on Android');
    }

    public function center(): void
    {
        throw new Platform\Unsupported('window placement is not supported on Android');
    }

    public function setBounds(Rectangle $r): void
    {
        throw new Platform\Unsupported('window placement is not supported on Android');
    }

    public function bounds(): Rectangle
    {
        $density = max(1.0, $this->density);
        return new Rectangle(
            0,
            0,
            (int) round($this->surfaceWidth / $density),
            (int) round($this->surfaceHeight / $density),
        );
    }

    public function setContentBounds(Rectangle $r): void
    {
        throw new Platform\Unsupported('window placement is not supported on Android');
    }

    public function contentBounds(): Rectangle
    {
        return $this->bounds();
    }

    public function magnify(float $by): void {}

    public function fitVideo(array $o): void {}

    public function setMinimumSize(int $width, int $height): void {}

    public function setMaximumSize(int $width, int $height): void {}

    public function setAspectRatio(float $ratio): void {}

    public function setResizable(bool $on): void {}

    public function isResizable(): bool
    {
        return false;
    }

    public function setMovable(bool $on): void {}

    public function isMovable(): bool
    {
        return false;
    }

    public function setFullSizeContentView(bool $on): void {}

    public function setTitleBarHidden(bool $on): void {}

    public function enableSplitChrome(): void {}

    public function setMinimizable(bool $on): void {}

    public function isMinimizable(): bool
    {
        return false;
    }

    public function setMaximizable(bool $on): void {}

    public function setWindowButtonAlpha(float $alpha): void {} // no window buttons on Android

    public function isMaximizable(): bool
    {
        return false;
    }

    public function setClosable(bool $on): void {}

    public function isClosable(): bool
    {
        return false;
    }

    public function setAlwaysOnTop(bool $on): void {}

    public function isAlwaysOnTop(): bool
    {
        return false;
    }

    public function setOpacity(float $v): void {}

    public function opacity(): float
    {
        return 1.0;
    }

    public function setHasShadow(bool $on): void {}

    public function hasShadow(): bool
    {
        return false;
    }

    public function setWindowButtonVisibility(bool $visible): void {}

    public function setIgnoreMouseEvents(bool $on): void {}

    public function setContentProtection(bool $on): void {}

    public function flashFrame(bool $flash): void {}

    public function setVisibleOnAllWorkspaces(bool $on): void {}

    public function placePopover(): void {}

    public function snapshot(float $x, float $y, int $w, int $h): Image
    {
        throw new Platform\Unsupported('snapshot not implemented on Android yet');
    }

    public function framePending(): bool
    {
        return $this->asked;
    }

    public function automatedKey(bool $down, int $code, string $chars, string $plain, int $mods): void {}

    public function automatedText(string $text): void {}

    public function chooseMenuItem(array $path): void {}
}
