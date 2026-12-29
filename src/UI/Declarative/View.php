<?php

declare(strict_types=1);

namespace MyPHP\UI\Declarative;

use Closure;
use MyPHP\UI\{Context, Node, Track};

/**
 * A view, as SwiftUI's: a value the view's body returns, rendered every
 * frame into the engine's builder (Context), with its modifiers in the
 * order they were applied. A modifier returns the same view, changed: the
 * body builds a fresh tree every frame, so nothing is shared.
 *
 * Modifiers that box the content (padding, frame, background, border,
 * cornerRadius, shadow, opacity) apply in order, as SwiftUI's do: a padding
 * after a background pads outside it, which a box around the view gives;
 * the inherited ones (font, foregroundStyle, tint, disabled, buttonStyle…)
 * flow down to the views inside through the environment (Env).
 */
abstract class View
{
    /** @var list<array{0: string, 1: array<mixed>}> the boxing modifiers, in order */
    protected array $mods = [];
    /** @var array<string, mixed> what this view sets in the environment of the views inside it */
    protected array $sets = [];
    /** @var list<array{0: string, 1: mixed}> what happens to it: onTapGesture, help, accessibilityLabel… */
    protected array $events = [];
    public string|int|null $identity = null;
    public mixed $tagValue = null;
    public bool $hasTag = false;
    /** What badge() shows at the end of the view's row. @internal */
    public int|string|null $badgeValue = null;
    /** @internal The tagged sidebar's optional trailing controls. */
    public ?Closure $sidebarTrailingContent = null;
    /** @internal Optional scroll-wheel handler: fn(float $dx, float $dy, bool $precise, bool $momentum): bool */
    public ?Closure $scrollWheelAction = null;
    /** @internal GridRow cell span */
    public int $colSpan = 1;
    /** @internal interactiveDismissDisabled on a sheet's content */
    public bool $dismissDisabled = false;

    /** Builds the view's own node(s) into $c, its content inside; returns the outer node, or null for none. */
    abstract protected function build(Context $c, Env $env): ?Node;

    /** Whether what it builds takes a tap over what is under it, as SwiftUI's views that draw do (Text, Image, a Color, a filled shape); a stack's empty room does not. */
    protected function hitTestable(): bool
    {
        return false;
    }

    // ---- the inherited modifiers -------------------------------------------

    /** The font of the text inside: a text style (Font::title…) or Font::system(size, weight). */
    public function font(\Font|FontSpec $font): static
    {
        $this->sets['font'] = $font instanceof \Font ? $font->spec() : $font;
        return $this;
    }

    public function fontWeight(\Weight $weight): static
    {
        $this->sets['weight'] = $weight;
        return $this;
    }

    public function bold(bool $on = true): static
    {
        $this->sets['weight'] = $on ? \Weight::bold : \Weight::regular;
        return $this;
    }

    public function italic(bool $on = true): static
    {
        $this->sets['italic'] = $on;
        return $this;
    }

    /** A line under the text, as SwiftUI's underline(). */
    public function underline(bool $on = true): static
    {
        $this->sets['underline'] = $on;
        return $this;
    }

    /** A line through the text, as SwiftUI's strikethrough(). */
    public function strikethrough(bool $on = true): static
    {
        $this->sets['strikethrough'] = $on;
        return $this;
    }

    public function monospaced(bool $on = true): static
    {
        $this->sets['mono'] = $on;
        return $this;
    }

    /** A foreground color or a gradient across the text or filled shape. */
    public function foregroundStyle(\Color|ColorValue|LinearGradientView|RadialGradientView|AngularGradientView $color): static
    {
        $solid = $color instanceof \Color || $color instanceof ColorValue;
        $this->sets['foregroundGradient'] = $solid ? null : $color;
        $this->sets['color'] = $solid ? ColorValue::of($color) : null;
        return $this;
    }

    public function lineSpacing(float $lineSpacing): static
    {
        $this->sets['lineSpacing'] = max(0.0, $lineSpacing);
        return $this;
    }

    public function kerning(float $kerning): static
    {
        $this->sets['kerning'] = $kerning;
        return $this;
    }

    public function minimumScaleFactor(float $factor): static
    {
        $this->sets['minimumScaleFactor'] = max(0.0, min(1.0, $factor));
        return $this;
    }

    /** The accent of the controls inside. */
    public function tint(\Color|ColorValue $color): static
    {
        $this->sets['tint'] = ColorValue::of($color);
        return $this;
    }

    public function disabled(bool $disabled = true): static
    {
        if ($disabled) {
            $this->sets['disabled'] = true;
        }
        return $this;
    }

    /**
     * How the Buttons inside draw: a style of SwiftUI's, or a closure making a view of a ButtonStyleConfiguration, as
     * SwiftUI's custom ButtonStyle's makeBody(configuration:): fn(ButtonStyleConfiguration $c) => $c->label->opacity($c->isPressed ? 0.8 : 1).
     * @param \ButtonStyle|Closure(\ButtonStyleConfiguration): View $style
     */
    public function buttonStyle(\ButtonStyle|Closure $style): static
    {
        $this->sets['buttonStyle'] = $style;
        return $this;
    }

    /** The size of supported controls inside, without changing the size of ordinary text, as SwiftUI's controlSize. */
    public function controlSize(\ControlSize $size): static
    {
        $this->sets['controlSize'] = $size;
        return $this;
    }

    /** How the Labels inside show, as SwiftUI's .labelStyle: their icon alone (a toolbar's), their title alone, or both. */
    public function labelStyle(\LabelStyle $style): static
    {
        $this->sets['labelStyle'] = $style;
        return $this;
    }

    public function multilineTextAlignment(\TextAlignment $a): static
    {
        $this->sets['textAlign'] = $a;
        return $this;
    }

    public function lineLimit(?int $n, bool $reservesSpace = false): static
    {
        $this->sets['lineLimit'] = $n;
        $this->sets['linesReserved'] = $reservesSpace;
        return $this;
    }

    /** Which part of a single-line Text is elided, as SwiftUI's truncationMode. */
    public function truncationMode(\TruncationMode $mode): static
    {
        $this->sets['truncationMode'] = $mode;
        return $this;
    }

    // ---- the boxing modifiers ----------------------------------------------

    /**
     * Room around the content: padding() is the platform's 16 points all
     * round, padding(8) 8 all round, padding(\Edge::horizontal, 20) on
     * those edges.
     */
    public function padding(\Edge|float|null $edges = null, ?float $length = null): static
    {
        if (!$edges instanceof \Edge) {
            [$length, $edges] = [$edges, \Edge::all];
        }
        $this->mods[] = ['padding', [$edges, $length ?? 16.0]];
        return $this;
    }

    /** A size, or bounds (maxWidth: INF fills the room), the content placed in it by $alignment. */
    public function frame(
        ?float $width = null,
        ?float $height = null,
        ?float $minWidth = null,
        ?float $maxWidth = null,
        ?float $minHeight = null,
        ?float $maxHeight = null,
        \Alignment $alignment = \Alignment::center,
        ?float $idealWidth = null,
        ?float $idealHeight = null,
    ): static {
        $this->mods[] = [
            'frame',
            [$width, $height, $minWidth, $maxWidth, $minHeight, $maxHeight, $alignment, $idealWidth, $idealHeight],
        ];
        return $this;
    }

    /** The width a frame() asks for it, ideal or fixed, which an HSplitView gives its pane at first. @internal */
    public function idealWidth(): ?float
    {
        $m = array_find($this->mods, static fn(array $m): bool => $m[0] === 'frame' && ($m[1][7] ?? $m[1][0]) !== null);
        return $m === null ? null : $m[1][7] ?? $m[1][0];
    }

    /** The height a frame() asks for it, ideal or fixed, which a VSplitView gives its pane at first. @internal */
    public function idealHeight(): ?float
    {
        $m = array_find($this->mods, static fn(array $m): bool => $m[0] === 'frame' && ($m[1][8] ?? $m[1][1]) !== null);
        return $m === null ? null : $m[1][8] ?? $m[1][1];
    }

    /** Fixes the view to its ideal size along the given axes, preventing truncation/compression, as SwiftUI's fixedSize. */
    public function fixedSize(bool $horizontal = true, bool $vertical = true): static
    {
        $this->mods[] = ['fixedSize', [$horizontal, $vertical]];
        return $this;
    }

    /** Places the view's layout priority in a stack, as SwiftUI's layoutPriority. */
    public function layoutPriority(float $value): static
    {
        $this->mods[] = ['priority', [$value]];
        return $this;
    }

    /** Marks the views inside as redacted (e.g. skeleton loading placeholders), as SwiftUI's redacted(reason:). */
    public function redacted(?\RedactionReasons $reason): static
    {
        $this->sets['redacted'] = $reason;
        return $this;
    }

    /** Unredacts the views inside a redacted hierarchy, as SwiftUI's unredacted(). */
    public function unredacted(): static
    {
        $this->sets['redacted'] = null;
        return $this;
    }

    /** Sets the subtitle in the navigation bar while this page shows, as SwiftUI's navigationSubtitle. */
    public function navigationSubtitle(string $subtitle): static
    {
        $this->sets['subtitle'] = $subtitle;
        return $this;
    }

    /** Hides or shows the navigation bar's back button on this page, as SwiftUI's navigationBarBackButtonHidden. */
    public function navigationBarBackButtonHidden(bool $hidesBackButton = true): static
    {
        $this->wraps[] = ['backHidden', $hidesBackButton];
        return $this;
    }

    /** Takes over user Back requests on this page. Call $path->removeLast() to leave after confirmation. */
    public function onBack(?Closure $action): static
    {
        $this->wraps[] = ['onBack', $action];
        return $this;
    }

    /** Runs $action when a long press is recognized on the view, as SwiftUI's onLongPressGesture. */
    public function onLongPressGesture(Closure $perform, float $minimumDuration = 0.5): static
    {
        $this->events[] = ['longPress', [$perform, $minimumDuration]];
        return $this;
    }

    /** The least width a frame() gives it. @internal */
    public function minWidth(): ?float
    {
        $m = array_find($this->mods, static fn(array $m): bool => $m[0] === 'frame' && $m[1][2] !== null);
        return $m === null ? null : $m[1][2];
    }

    /**
     * A color or gradient behind the view, which reaches on into the safe area on the sides of $ignoresSafeAreaEdges
     * where the view touches it (null: on none), as SwiftUI's background(_:ignoresSafeAreaEdges:); or $content, a
     * view as large as it, under it, as SwiftUI's background(alignment:content:).
     */
    public function background(
        \Color|ColorValue|LinearGradientView|RadialGradientView|AngularGradientView|\MyPHP\UI\LinearGradient|\MyPHP\UI\RadialGradient|\MyPHP\UI\ConicGradient|View $color,
        \Alignment $alignment = \Alignment::center,
        ?\Edge $ignoresSafeAreaEdges = \Edge::all,
    ): static {
        // A modified gradient is a view, not just its underlying style.
        $gradient = $color instanceof LinearGradientView
            || $color instanceof RadialGradientView
            || $color instanceof AngularGradientView;
        if (
            ($gradient && $color->modifiersless() && $color->identity === null && $color->animated === null && $color->moves === null)
            || $color instanceof \MyPHP\UI\LinearGradient
            || $color instanceof \MyPHP\UI\RadialGradient
            || $color instanceof \MyPHP\UI\ConicGradient
        ) {
            $this->mods[] = ['gradient', [$color, $ignoresSafeAreaEdges]];
            return $this;
        }
        $this->mods[] = $color instanceof View
            ? ['overlay', [$color, $alignment, true]]
            : ['background', [ColorValue::of($color), $ignoresSafeAreaEdges]];
        return $this;
    }

    /** Blurs the view by $radius points, as SwiftUI's blur(radius:). */
    public function blur(float $radius): static
    {
        $this->mods[] = ['blur', [$radius]];
        return $this;
    }

    /** $content over the view, as large as it, placed by $alignment, as SwiftUI's overlay: a shape stroked around it, a badge in a corner. */
    public function overlay(View $content, \Alignment $alignment = \Alignment::center): static
    {
        $this->mods[] = ['overlay', [$content, $alignment]];
        return $this;
    }

    public function cornerRadius(float $radius): static
    {
        $this->mods[] = ['radius', [$radius]];
        return $this;
    }

    /** Clips to a shape: RoundedRectangle(cornerRadius: 8), Capsule(), Circle(). */
    public function clipShape(Shape $shape): static
    {
        $this->mods[] = ['clip', [$shape]];
        return $this;
    }

    public function border(\Color|ColorValue $color, float $width = 1): static
    {
        $this->mods[] = ['border', [ColorValue::of($color), $width]];
        return $this;
    }

    public function shadow(\Color|ColorValue|null $color = null, float $radius = 4, float $x = 0, float $y = 2): static
    {
        $this->mods[] = ['shadow', [$color === null ? null : ColorValue::of($color), $radius, $x, $y]];
        return $this;
    }

    public function opacity(float $opacity): static
    {
        $this->mods[] = ['opacity', [$opacity]];
        return $this;
    }

    /**
     * Turns the view by $degrees about $axis, in 3D, as SwiftUI's rotation3DEffect: about the x axis it tips away,
     * seen foreshortened; an axis in the plane turned from x tips it that way. Not animated.
     * @param array{0: float, 1: float, 2: float} $axis
     */
    public function rotation3DEffect(float $degrees, array $axis = [1, 0, 0]): static
    {
        $this->mods[] = ['rotate3d', [$degrees, $axis]];
        return $this;
    }

    /** Turns the view by $degrees about its middle, clockwise, the room it takes staying, as SwiftUI's rotationEffect(.degrees()). */
    public function rotationEffect(float $degrees): static
    {
        $this->mods[] = ['rotate', [$degrees]];
        return $this;
    }

    /** Draws the view in grays, as SwiftUI's grayscale: any $amount above 0 takes all its color away. */
    public function grayscale(float $amount): static
    {
        if ($amount > 0) {
            $this->mods[] = ['gray', []];
        }
        return $this;
    }

    /** Moves the view by $x and $y points from where it is laid out, the room it takes staying, as SwiftUI's offset. */
    public function offset(float $x = 0, float $y = 0): static
    {
        $this->mods[] = ['offset', [$x, $y]];
        return $this;
    }

    /** Colors each pixel of the view with $shader's ColorEffect, its uniforms set by name, as SwiftUI's colorEffect. @param array<string, mixed> $uniforms */
    public function colorEffect(\MyPHP\UI\Shader\Shader $shader, array $uniforms = []): static
    {
        $this->events[] = ['effect', [$shader, $uniforms, null]];
        return $this;
    }

    /** Moves each pixel of the view where $shader's DistortionEffect samples it, up to $maxSampleOffset away, as SwiftUI's distortionEffect. @param array<string, mixed> $uniforms */
    public function distortionEffect(
        \MyPHP\UI\Shader\Shader $shader,
        CGSize $maxSampleOffset,
        array $uniforms = [],
    ): static {
        $this->events[] = ['effect', [$shader, $uniforms, $maxSampleOffset]];
        return $this;
    }

    /** Draws the view through $shader's LayerEffect, which samples its layer up to $maxSampleOffset away, as SwiftUI's layerEffect. @param array<string, mixed> $uniforms */
    public function layerEffect(\MyPHP\UI\Shader\Shader $shader, CGSize $maxSampleOffset, array $uniforms = []): static
    {
        $this->events[] = ['effect', [$shader, $uniforms, $maxSampleOffset]];
        return $this;
    }

    /** Scales the view by $scale about its middle, the room it takes staying, as SwiftUI's scaleEffect. */
    public function scaleEffect(float $scale): static
    {
        $this->mods[] = ['scale', [$scale]];
        return $this;
    }

    /** @var array{0: ?\MyPHP\UI\Animation, 1: mixed}|null */
    private ?array $animated = null;

    /**
     * Animates the changes of the view and of those inside it with $animation while $value changes, as SwiftUI's
     * animation(_:value:): its offset, scale, rotation and opacity, a frame's fixed width and height, the colors of a
     * gradient, of a solid background, of a shape's fill and of a Color, and the place and size of views coming, going
     * (transition) and matched (matchedGeometryEffect). A null animation makes them change at once.
     */
    public function animation(?\MyPHP\UI\Animation $animation, mixed $value): static
    {
        $this->animated = [$animation, $value];
        return $this;
    }

    /** @var array{0: ?AnyTransition, 1: string|int|null}|null how the view comes and goes, and the identity it shares */
    private ?array $moves = null;

    /** How the view comes as it appears, and goes as it is no longer built, as SwiftUI's transition(.opacity), .scale, .slide, .move(edge:)… */
    public function transition(AnyTransition $t): static
    {
        $this->moves = [$t, $this->moves[1] ?? null];
        return $this;
    }

    /**
     * The view as the one of $id in $in (a name of the views' group) the frame before showed elsewhere, even in
     * another stack: it comes from its place and size there, as SwiftUI's matchedGeometryEffect(id:in:).
     */
    public function matchedGeometryEffect(string|int $id, string|object $in = ''): static
    {
        $this->moves = [$this->moves[0] ?? null, (is_object($in) ? spl_object_id($in) : $in) . ':' . $id];
        return $this;
    }

    /**
     * A material behind the view, as SwiftUI's glassEffect: the Glass plugin's Glass (Liquid Glass), Blur or
     * ScrollEdge, with $tint, a color of the theme, over a Glass.
     */
    public function glassEffect(\MyPHP\UI\Material $material, \Color|ColorValue|null $tint = null): static
    {
        $this->mods[] = ['glass', [$material, $tint]];
        return $this;
    }

    /** Opt the enclosed TabView and NavigationStack bars into live GPU glass on Android. Off by default. */
    public function androidBarGlass(bool $enabled = true): static
    {
        $this->sets['androidBarGlass'] = $enabled;
        return $this;
    }

    public function hidden(bool $hidden = true): static
    {
        if ($hidden) {
            $this->mods[] = ['hidden', []];
        }
        return $this;
    }

    // ---- identity, events, accessibility -----------------------------------

    /** The view's identity across frames, as SwiftUI's .id(): it keeps its state, focus and animations by it. */
    public function id(string|int $id): static
    {
        $this->identity = $id;
        return $this;
    }

    /** The value a Picker's option, a TabView's tab… stands for. */
    /** The width of the sidebar this view is, in a NavigationSplitView, as SwiftUI's navigationSplitViewColumnWidth. */
    public function navigationSplitViewColumnWidth(float $width): static
    {
        $this->columnWidth = $width;
        return $this;
    }

    /** @internal what navigationSplitViewColumnWidth() set */
    public ?float $columnWidth = null;

    public function tag(mixed $value): static
    {
        $this->tagValue = $value;
        $this->hasTag = true;
        return $this;
    }

    /** A count or a word at the end of the view's row in a sidebar or a list, as SwiftUI's badge; 0 or null shows none. */
    public function badge(int|string|null $count): static
    {
        $this->badgeValue = $count === 0 || $count === '' ? null : $count;
        return $this;
    }

    /** Trailing controls of a tagged NavigationSplitView sidebar row. The
     * closure receives whether the row is hovered; its buttons act without
     * selecting the row. */
    public function sidebarTrailing(Closure $content): static
    {
        $this->sidebarTrailingContent = $content;
        return $this;
    }

    /** Handles scroll-wheel / trackpad swipe deltas over the view. Return true to consume the scroll event; false lets scroll containers scroll normally. */
    public function onScrollWheel(Closure $action): static
    {
        $this->scrollWheelAction = $action;
        $this->events[] = ['scrollWheel', $action];
        return $this;
    }

    /** The rows of the ListView inside on backgrounds that alternate, as SwiftUI's alternatingRowBackgrounds() on macOS. */
    public function alternatingRowBackgrounds(bool $enabled = true): static
    {
        $this->sets['alternatingRows'] = $enabled;
        return $this;
    }

    /** Runs $action as the view is clicked ($count times), as SwiftUI's onTapGesture: given a CGPoint, where, in the view's points, or the window's in $coordinateSpace global. */
    public function onTapGesture(
        Closure $action,
        int $count = 1,
        \CoordinateSpace $coordinateSpace = \CoordinateSpace::local,
    ): static {
        $this->events[] = ['tap', [$action, $count, $coordinateSpace]];
        return $this;
    }

    /** Runs $action the first frame the view shows, and again after it was gone. */
    public function onAppear(Closure $action): static
    {
        $this->events[] = ['appear', $action];
        return $this;
    }

    /** SwiftUI onReceive(_:perform:) for a NotificationCenter publisher, scoped to the mounted view. */
    public function onReceive(\MyPHP\Foundation\NotificationPublisher $publisher, Closure $perform): static
    {
        $this->events[] = ['receive', [$publisher, $perform]];
        return $this;
    }

    public function onDisappear(Closure $action): static
    {
        $this->events[] = ['disappear', $action];
        return $this;
    }

    /** Runs $action in a fiber (App::go) as the view appears, and again when $id changes, as SwiftUI's task(id:): what waits in it (URLSession, an image) lets the app run. */
    public function task(Closure $action, mixed $id = null): static
    {
        $this->events[] = ['task', [$id, $action]];
        return $this;
    }

    /** Extends the view into the safe area, of $regions, on the sides of $edges where it touches it, as SwiftUI's ignoresSafeArea(_:edges:). */
    public function ignoresSafeArea(
        \SafeAreaRegions $regions = \SafeAreaRegions::all,
        \Edge $edges = \Edge::all,
    ): static {
        $this->mods[] = ['ignoresSafeArea', [$regions, $edges]];
        return $this;
    }

    /**
     * The window's safe area $n reaches into on the sides of $edges, in $regions: [the insets where it
     * starts, how far into it on each side], top, right, bottom and left (Node::$bleed, $ignoresSafeArea); null
     * where there is none to reach into (a desktop window). @internal
     * @return ?array{0: array{0: float, 1: float, 2: float, 3: float}, 1: array{0: float, 1: float, 2: float, 3: float}}
     */
    private static function safeAreaReach(Node $n, \SafeAreaRegions $regions, ?\Edge $edges): ?array
    {
        $c = $n->context;
        if ($edges === null || $c === null || $c->windowSafeArea === [0.0, 0.0, 0.0, 0.0] && $c->keyboard == 0.0) {
            return null;
        }
        [$t, $r, $b, $l] = $c->windowSafeArea;
        $kb = max($c->keyboard - $b, 0.0); // what the keyboard takes over the home indicator's
        $by = match ($regions) {
            \SafeAreaRegions::all => [$t, $r, $b + $kb, $l],
            \SafeAreaRegions::container => [$t, $r, $kb > 0 ? 0.0 : $b, $l], // under a keyboard, its bottom is the keyboard's
            \SafeAreaRegions::keyboard => [0.0, 0.0, $kb, 0.0],
        };
        $start = $n->startSide();
        if (!$edges->top()) {
            $by[0] = 0.0;
        }
        if (!$edges->bottom()) {
            $by[2] = 0.0;
        }
        if (!$edges->leading()) {
            $by[$start] = 0.0;
        }
        if (!$edges->trailing()) {
            $by[4 - $start] = 0.0;
        }
        return $by === [0.0, 0.0, 0.0, 0.0] ? null : [[$t, $r, $b + $kb, $l], $by];
    }

    /**
     * $content's view along the top or the bottom edge of the view, which gives it the room, as SwiftUI's
     * safeAreaInset(edge:content:): the view ends where it begins, and the safe area on that side is its from then
     * on, so a TabView's bar floats over it, not over the home indicator, and a background of its bleeds to the
     * window's edge. a bar of an app's own (a TabView's floating capsule over its tab bar is bottomAccessory()).
     */
    public function safeAreaInset(\Edge $edge = \Edge::bottom, ?Closure $content = null): static
    {
        $v = $content !== null ? $content() : null;
        if ($v instanceof View) {
            $this->wraps[] = ['safeAreaInset', [$edge === \Edge::top ? 0 : 2, $v]];
        }
        return $this;
    }

    /** Clips the view to its bounding rectangle, as SwiftUI's clipped(). */
    public function clipped(): static
    {
        $this->mods[] = ['clipped', []];
        return $this;
    }

    /**
     * Composites the view's subtree into an offscreen GPU bitmap texture and reuses it across frames
     * unless its contents change, as SwiftUI's drawingGroup() and Flutter's RepaintBoundary.
     */
    public function drawingGroup(bool $opaque = false, int $colorMode = 0): static
    {
        $this->mods[] = ['drawingGroup', []];
        return $this;
    }

    private ?float $zIndex = null;

    /** Where the view goes among the views beside it as they paint and take taps, as SwiftUI's zIndex: over those of a lower one (0 by default), in their order where it is equal; the layout keeps their order. */
    public function zIndex(float $value): static
    {
        $this->zIndex = $value;
        return $this;
    }

    /** Shows or hides the bars of the ScrollView, ListView or Form inside on $axes, as SwiftUI's scrollIndicators: hidden and never show none, visible and automatic the system's. */
    public function scrollIndicators(\ScrollIndicatorVisibility $visibility, \Axis $axes = \Axis::vertical): static
    {
        $this->sets['scrollIndicators'] = [$visibility, $axes];
        return $this;
    }

    /** How a finger scrolling the ScrollView, ListView or Form inside closes the keyboard, as SwiftUI's scrollDismissesKeyboard: immediately as it scrolls, interactively as it reaches the keyboard, never (automatic, the system's here). */
    public function scrollDismissesKeyboard(
        \ScrollDismissesKeyboardMode $mode = \ScrollDismissesKeyboardMode::automatic,
    ): static {
        $this->sets['scrollDismissesKeyboard'] = $mode;
        return $this;
    }

    /** Disables or re-enables clipping of the ScrollView, ListView or Form inside to its frame, so content, shadows or overlays hanging over its edges stay visible and clickable as they scroll, as SwiftUI's scrollClipDisabled(). */
    public function scrollClipDisabled(bool $disabled = true): static
    {
        $this->sets['scrollClipDisabled'] = $disabled;
        return $this;
    }

    /**
     * The scroll modifiers of $env on the scroll container $n of the view
     * built: its bars hidden (scrollIndicators), its clip disabled
     * (scrollClipDisabled), the height a finger scrolling it closes the
     * keyboard from (scrollDismissesKeyboard). @internal
     */
    public static function scrollTraits(Context $c, Env $env, Node $n): Node
    {
        $state = $n->scroll;
        if ($state !== null && $n->scrollY) {
            if ($env->refresh !== null) {
                $was = $state->refreshing;
                $c->refreshIndicator($n, $state, $state->refreshing);
                if (!$was && $state->refreshing) {
                    $action = $env->refresh;
                    $rt = $c->runtime;
                    \MyPHP\App::go(static function () use ($action, $state, $rt): void {
                        try {
                            $action();
                        } finally {
                            $state->refreshing = false;
                            $rt?->changed();
                        }
                    });
                }
            } elseif ($state->overscrolls) {
                $state->overscrolls = $state->released = false;
                $state->pull = $state->refreshOffset = 0.0;
            }
        }
        if ($env->scrollIndicators !== null) {
            [$visibility, $axis] = $env->scrollIndicators;
            if (
                (
                    $visibility === \ScrollIndicatorVisibility::hidden
                    || $visibility === \ScrollIndicatorVisibility::never
                )
                && ($axis === \Axis::vertical ? $n->scrollY : $n->scrollX)
            ) {
                $n->scrollbars(false);
            }
        }
        if ($env->scrollClipDisabled) {
            $n->scrollClipDisabled(true);
        }
        $n->dismissesKeyboard = match ($env->scrollDismissesKeyboard) {
            \ScrollDismissesKeyboardMode::immediately => -INF,
            \ScrollDismissesKeyboardMode::interactively => $c->height - $c->keyboard, // the keyboard's top, in the window
            null, \ScrollDismissesKeyboardMode::automatic, \ScrollDismissesKeyboardMode::never => INF,
        };
        return $n;
    }

    /** Sets the accessibility hint read after the label, as SwiftUI's accessibilityHint. */
    public function accessibilityHint(string $hint): static
    {
        $this->events[] = ['hint', $hint];
        return $this;
    }

    /** Sets the accessibility value of the view, as SwiftUI's accessibilityValue. */
    public function accessibilityValue(string $value): static
    {
        $this->events[] = ['accValue', $value];
        return $this;
    }

    /** Hides the view and what is inside it from assistive technology, as SwiftUI's accessibilityHidden: it shows, but VoiceOver and TalkBack do not read it, nor does a container's label take its text. */
    public function accessibilityHidden(bool $hidden = true): static
    {
        $this->events[] = ['accessHidden', $hidden];
        return $this;
    }

    /** The row's background in a ListView or Form, as SwiftUI's listRowBackground: a Color (Color(Color::clear) for none), or any view, under the row's content, as large as the row. @internal public for ListView::row */
    public ?View $rowBackground = null;
    /** The row's insets in a ListView or Form in place of the cell's padding, as SwiftUI's listRowInsets. @internal */
    public ?\EdgeInsets $rowInsets = null;
    /** Which of the row's separators do not show (Node::SEPARATOR_ABOVE, SEPARATOR_BELOW). @internal */
    public int $rowSeparatorsHidden = 0;

    /** Whether the view has no modifiers of its own: a color only, which a cell takes as its background. @internal */
    public function modifiersless(): bool
    {
        return $this->mods === [] && $this->events === [] && $this->sets === [];
    }

    /** The row's background in a ListView or Form, under its content, as large as the row, as SwiftUI's listRowBackground; null for the cell's. */
    public function listRowBackground(?View $view): static
    {
        $this->rowBackground = $view;
        return $this;
    }

    /** The row's insets in a ListView or Form in place of the cell's padding (11 by 16), as SwiftUI's listRowInsets; null for the cell's. */
    public function listRowInsets(?\EdgeInsets $insets = null): static
    {
        $this->rowInsets = $insets;
        return $this;
    }

    /** Hides the row's separators in a ListView or Form on $edges (top: the one above it, bottom: the one under it), or shows them, as SwiftUI's listRowSeparator. */
    public function listRowSeparator(\Visibility $visibility, \Edge $edges = \Edge::all): static
    {
        $bits = ($edges->top() ? Node::SEPARATOR_ABOVE : 0) | ($edges->bottom() ? Node::SEPARATOR_BELOW : 0);
        $this->rowSeparatorsHidden = $visibility === \Visibility::hidden
            ? $this->rowSeparatorsHidden | $bits
            : $this->rowSeparatorsHidden & ~$bits;
        return $this;
    }

    /** Hides a ListView's or Form's own background behind its sections, so that a background() of the view's shows there, as SwiftUI's scrollContentBackground. */
    public function scrollContentBackground(\Visibility $visibility): static
    {
        $this->sets['scrollContentBackground'] = $visibility;
        return $this;
    }

    /** The sheet's corners' radius, of the view a sheet presents, as SwiftUI's presentationCornerRadius; null for the system's. @internal public for Presentation */
    public ?float $sheetCornerRadius = null;
    /** Whether the sheet shows its grabber, null for the system's way. @internal */
    public ?bool $sheetGrabber = null;

    /** Rounds the corners of the sheet presenting the view by $cornerRadius, as SwiftUI's presentationCornerRadius; null for the system's. */
    public function presentationCornerRadius(?float $cornerRadius): static
    {
        $this->sheetCornerRadius = $cornerRadius;
        return $this;
    }

    /** Shows or hides the grabber at the top of the sheet presenting the view, as SwiftUI's presentationDragIndicator: automatic as the system does (a phone's sheet has one, an iPad's page sheet not). */
    public function presentationDragIndicator(\Visibility $visibility): static
    {
        $this->sheetGrabber = match ($visibility) {
            \Visibility::visible => true,
            \Visibility::hidden => false,
            \Visibility::automatic => null,
        };
        return $this;
    }

    /** Opens the system save/export dialog when $isPresented is true, as SwiftUI's fileExporter. */
    public function fileExporter(
        bool &$isPresented,
        string $document = '',
        string $defaultFilename = 'untitled.txt',
        ?Closure $onCompletion = null,
    ): static {
        if ($isPresented) {
            $isPresented = false;
            \MyPHP\App::go(static function () use ($document, $defaultFilename, $onCompletion): void {
                try {
                    $path = \MyPHP\Dialog::save(new \MyPHP\SaveDialogOptions(defaultName: $defaultFilename));
                    if ($path !== null) {
                        file_put_contents($path, $document);
                    }
                    if ($onCompletion !== null) {
                        $onCompletion($path);
                    }
                } catch (\Throwable) {
                    if ($onCompletion !== null) {
                        $onCompletion(null);
                    }
                }
            });
        }
        return $this;
    }

    /** A tooltip on the desktop; what screen readers say after the label. A Text for one that is no key: help(Text(verbatim: $tab->title)). */
    public function help(string|Text $text): static
    {
        $this->events[] = ['help', $text];
        return $this;
    }

    /** Runs $action(old, new) when $value differs from the frame before, as SwiftUI's onChange(of:). */
    public function onChange(mixed $of, Closure $action): static
    {
        $this->events[] = ['change', [$of, $action]];
        return $this;
    }

    /** Runs $action(true) as the pointer comes over the view and $action(false) as it leaves, as SwiftUI's onHover. */
    public function onHover(Closure $action): static
    {
        $this->events[] = ['hover', $action];
        return $this;
    }

    /** Runs $action(HoverPhase) each time the pointer moves over the view, active with where it is, in the view's points or the window's in $coordinateSpace global, and once ended as it leaves, as SwiftUI's onContinuousHover. */
    public function onContinuousHover(
        Closure $action,
        \CoordinateSpace $coordinateSpace = \CoordinateSpace::local,
    ): static {
        $this->events[] = ['continuousHover', [$action, $coordinateSpace]];
        return $this;
    }

    /** The system pointer over this interactive view, e.g. a split resize handle. */
    public function pointerStyle(\MyPHP\UI\Cursor $cursor): static
    {
        $this->events[] = ['pointerStyle', $cursor];
        return $this;
    }

    /** The menu a secondary click on the view opens: Buttons, Toggles, Dividers, Sections and Menus, as SwiftUI's contextMenu. */
    public function contextMenu(View|array|Closure|null ...$items): static
    {
        if (isset($items['menu']) || isset($items['primaryAction'])) { // contextMenu(forSelectionType:menu:primaryAction:), a ListView's
            throw new \LogicException(
                'contextMenu(menu:, primaryAction:) is a ListView(selection:)\'s: ListView($items, selection: $this->chosen)(…)->contextMenu(menu: fn(array $ids) => [Button(…)], primaryAction: fn(array $ids) => …)',
            );
        }
        $this->events[] = ['menu', $items];
        return $this;
    }

    /**
     * A popover pointing at the view while $isPresented, of the view $content returns, at its ideal size; a click outside or Escape
     * closes it. As SwiftUI's on a Mac, it shows outside the window, in a flyout (an NSPopover on macOS), on the side of the view
     * $arrowEdge names, below by default; in a view of no window (a test's), inside it.
     */
    public function popover(bool &$isPresented, Closure $content, ?\Edge $arrowEdge = null): static
    {
        $this->events[] = ['popover', [&$isPresented, $content, $arrowEdge]];
        return $this;
    }

    /** Shows $message in a toast, which fades by itself, as it is set; $message is null again then. $alignment is where in the window: Alignment::bottom by default (above the keyboard and the home indicator), top (below the status bar), center, with leading or trailing; $duration the seconds it shows, 4 when 0. myphp's own: SwiftUI has no toast. */
    public function toast(?string &$message, \Alignment $alignment = \Alignment::bottom, float $duration = 0.0): static
    {
        $this->events[] = ['toast', [&$message, $alignment, $duration]];
        return $this;
    }

    /** Whether the text inside can be selected and copied, as SwiftUI's textSelection(.enabled). */
    public function textSelection(\TextSelectability $s): static
    {
        $this->events[] = ['select', $s];
        return $this;
    }

    /** The appearance the app takes while the view shows: light, dark, or null to follow the system, as SwiftUI's preferredColorScheme. */
    public function preferredColorScheme(?\ColorScheme $scheme): static
    {
        $this->events[] = ['scheme', $scheme];
        return $this;
    }

    /** The app's text size, whatever the system's, as SwiftUI's dynamicTypeSize: DynamicTypeSize::xxLarge, say; null follows the system's again. */
    public function dynamicTypeSize(?\DynamicTypeSize $size): static
    {
        $this->events[] = ['typeSize', $size];
        return $this;
    }

    /** How the Pickers inside draw: menu, segmented, radioGroup, inline. */
    /** How the rows of the ListView inside draw: ListStyle::plain, rows of their content's height without separators, as SwiftUI's listStyle(.plain) on macOS. */
    public function listStyle(\ListStyle $style): static
    {
        $this->sets['listStyle'] = $style;
        return $this;
    }

    /** How the TextFields inside draw: TextFieldStyle::plain, without a face or border, as SwiftUI's textFieldStyle(.plain). */
    public function textFieldStyle(\TextFieldStyle $style): static
    {
        $this->sets['textFieldStyle'] = $style;
        return $this;
    }

    public function pickerStyle(\PickerStyle $style): static
    {
        $this->sets['pickerStyle'] = $style;
        return $this;
    }

    /**
     * The language the views inside say their text in, a BCP 47 tag
     * ('zh-Hans'), as SwiftUI's environment(\.locale, …): their keys looked
     * up in the app's catalogs in it, its numbers and dates.
     */
    /** What the views inside take from the environment: the language they say their text in; the way they lay out, right to left as Arabic's (layoutDirection), as SwiftUI's environment(\\.layoutDirection). */
    public function environment(?string $locale = null, ?\LayoutDirection $layoutDirection = null): static
    {
        if ($locale !== null || $layoutDirection === null) {
            $this->sets['locale'] = $locale;
        }
        if ($layoutDirection !== null) {
            $this->mods[] = ['direction', [$layoutDirection]];
        }
        return $this;
    }

    /**
     * Drags the view out to other windows and apps as $data — or the Data
     * $data() makes as the drag starts — and to this process's typed
     * targets as $value, as SwiftUI's draggable; $options the operations
     * it permits and done(Result), which hears how it ended.
     * MyPHP extension: omit $data for a window-local value only.
     */
    public function draggable(
        \MyPHP\Transfer\Data|Closure|string|null $data = null,
        ?\MyPHP\Transfer\DragOptions $options = null,
        mixed $value = null,
    ): static {
        if ($data === null && ($value === null || $options !== null)) {
            throw new \InvalidArgumentException('Local drags require a value and no transfer options');
        }
        if (is_string($data)) {
            [$data, $value] = [\MyPHP\Transfer\Data::text($data), $value ?? $data];
        } // a string, as SwiftUI's draggable("…"): text to other apps, the string to a dropDestination(for: 'string') here
        $this->events[] = [
            'drag',
            [$data, $data === null ? null : $options ?? new \MyPHP\Transfer\DragOptions(), $value],
        ];
        return $this;
    }

    /**
     * Takes what is dropped on the view, as SwiftUI's dropDestination(for:):
     * of DropOptions, data in one of its formats from this app or another,
     * $action(Drop); of a type ('string', 'array', a class), a value of it
     * dragged within the window (draggable(value:)), $action($value).
     * $isTargeted(true) as a drag of them comes over it, (false) as it leaves.
     */
    public function dropDestination(
        \MyPHP\Transfer\DropOptions|string $for,
        Closure $action,
        ?Closure $isTargeted = null,
    ): static {
        $this->events[] = ['drop', [$for, $action, $isTargeted]];
        return $this;
    }

    /** Runs $action(old, new) as $for(ScrollGeometry) changes, the view a ScrollView or a TextEditor scrolled, as SwiftUI's onScrollGeometryChange(for:of:action:). */
    public function onScrollGeometryChange(Closure $for, Closure $action): static
    {
        $this->events[] = ['scrollGeo', [$for, $action]];
        return $this;
    }

    /** The ScrollView scrolls where $position is told to (scrollTo(y:), scrollTo(edge:)), as SwiftUI's scrollPosition($position). */
    public function scrollPosition(ScrollPosition $position): static
    {
        $this->events[] = ['scrollPos', $position];
        return $this;
    }

    /** A search field over the view, bound to $text, as SwiftUI's searchable(text:prompt:) in a sidebar: the app filters what it shows by it. */
    public function searchable(string &$text, string $prompt = 'Search'): static
    {
        $this->mods[] = ['search', [&$text, $prompt]]; // a layer around what is before it, as a frame is
        return $this;
    }

    /**
     * Scopes under the field of searchable() (after it in the chain), bound
     * to $scope: Texts or Labels tagged with the values they choose, as
     * SwiftUI's searchScopes(_:scopes:), a segmented control across the
     * view under the field (a Picker's, pickerStyle(.segmented)).
     */
    public function searchScopes(mixed &$scope, View ...$scopes): static
    {
        for ($i = count($this->mods) - 1; $i >= 0; $i--) {
            if ($this->mods[$i][0] === 'search') {
                $this->mods[$i][1][2] = &$scope;
                $this->mods[$i][1][3] = $scopes;
                return $this;
            }
        }
        throw new \LogicException(
            "searchScopes() goes after searchable(), whose field it is under: ->searchable(\$this->query)->searchScopes(\$this->scope, Text('All')->tag('all'), …)",
        );
    }

    /**
     * A find bar over the view while $isPresented, as SwiftUI's
     * findNavigator(isPresented:) of a TextEditor, for any view: Cmd+F opens
     * it; its field is bound to $text, it shows $matches, the app's count of
     * them, and its arrows, Return and Cmd+G step $current through them,
     * which the app shows (onChange(of: $current)); Escape and Done close it.
     */
    public function findNavigator(bool &$isPresented, string &$text, int $matches = 0, int &$current = 0): static
    {
        $this->mods[] = ['find', [&$isPresented, &$text, $matches, &$current]]; // a layer around what is before it, as a frame is
        return $this;
    }

    /** Whether the view takes the pointer: false lets a press through to what is under it, as SwiftUI's allowsHitTesting; assistive technology still presses it. */
    public function allowsHitTesting(bool $enabled): static
    {
        $this->events[] = ['hit', $enabled];
        return $this;
    }

    /** A gesture of the view's: DragGesture(), MagnifyGesture(), RotateGesture(), or WindowDragGesture(). */
    public function gesture(\WindowDragGesture|DragGesture|MagnifyGesture|RotateGesture $gesture): static
    {
        if ($gesture instanceof DragGesture) {
            $this->events[] = ['dragGesture', $gesture];
        } elseif ($gesture instanceof MagnifyGesture) {
            $this->events[] = ['magnifyGesture', $gesture];
        } elseif ($gesture instanceof RotateGesture) {
            $this->events[] = ['rotateGesture', $gesture];
        } else {
            $this->events[] = ['windowDrag', null];
        }
        return $this;
    }

    /** Attaches a gesture that runs alongside child views' gestures, as SwiftUI's simultaneousGesture. */
    public function simultaneousGesture(\WindowDragGesture|DragGesture|MagnifyGesture|RotateGesture $gesture): static
    {
        return $this->gesture($gesture);
    }

    /** Attaches a gesture that takes priority over child views' gestures, as SwiftUI's highPriorityGesture. */
    public function highPriorityGesture(\WindowDragGesture|DragGesture|MagnifyGesture|RotateGesture $gesture): static
    {
        return $this->gesture($gesture);
    }

    /** The keyboard focus as the view first shows, as SwiftUI's defaultFocus: a terminal, an editor, ready to type in. */
    public function defaultFocus(): static
    {
        $this->events[] = ['defaultFocus', null];
        return $this;
    }

    /** The keyboard focus, bound to $isFocused, as SwiftUI's focused($isFocused) of a FocusState: true focuses the view, and a click elsewhere makes it false. */
    public function focused(bool &$isFocused): static
    {
        $this->events[] = ['focused', [&$isFocused]];
        return $this;
    }

    /** The controls inside show no title, which stays their accessibility label, as SwiftUI's labelsHidden. */
    public function labelsHidden(): static
    {
        $this->sets['labelsHidden'] = true;
        return $this;
    }

    /** Radio buttons in a row rather than a column, as SwiftUI's horizontalRadioGroupLayout. */
    public function horizontalRadioGroupLayout(): static
    {
        $this->sets['radioRow'] = true;
        return $this;
    }

    /** How the DatePickers inside draw: a field (compact, field) or the calendar (graphical). */
    public function datePickerStyle(\DatePickerStyle $style): static
    {
        $this->sets['datePickerStyle'] = $style;
        return $this;
    }

    /** What assistive technology calls the view, as SwiftUI's accessibilityLabel. A Text for a name that is no key: accessibilityLabel(Text(verbatim: $space->name)). */
    public function accessibilityLabel(string|Text $label): static
    {
        $this->events[] = ['label', $label];
        return $this;
    }

    /**
     * A shortcut that does what a click does, as SwiftUI's: a character
     * ('s') or a KeyEquivalent (KeyEquivalent::upArrow), with $modifiers,
     * ⌘ by default ([] for none).
     * @param list<\EventModifiers> $modifiers
     */
    public function keyboardShortcut(\KeyEquivalent|string $key, array $modifiers = [\EventModifiers::command]): static
    {
        $this->events[] = [
            'shortcut',
            [$key instanceof \KeyEquivalent ? $key->key() : $key, \EventModifiers::mask($modifiers)],
        ];
        return $this;
    }

    /**
     * Runs $action(KeyPress) for $key pressed while the view shows and no
     * field takes it — an arrow, Escape, Space, or a character with its
     * modifiers in the KeyPress — as SwiftUI's onKeyPress of a focused view.
     * The action answering KeyPressResult::ignored leaves the key to the
     * next view that asks for it, in the order they are built, and to what
     * a key no view took does; any other answer takes it.
     */
    public function onKeyPress(\KeyEquivalent|string $key, Closure $action): static
    {
        $this->events[] = ['key', [$key instanceof \KeyEquivalent ? $key->key() : mb_strtolower($key), $action]];
        return $this;
    }

    // ---- rendering -------------------------------------------------------------

    // ---- navigation and presentations ----------------------------------------

    /** The title of the page of a NavigationStack this view is (its navigationBar shows it), as SwiftUI's. A Text for a title that is no key: navigationTitle(Text(verbatim: $document->name)). */
    public function navigationTitle(string|Text $title): static
    {
        $this->sets['title'] = $title;
        $this->wraps[] = ['title', $title];
        return $this;
    }

    /** NavigationBarItem::TitleDisplayMode::large: the title large at the top of the page's ScrollView or ListView, under the bar once scrolled, as iOS's. */
    public function navigationBarTitleDisplayMode(\TitleDisplayMode $mode): static
    {
        $this->sets['titleMode'] = $mode;
        return $this;
    }

    /** The buttons at the trailing end of the navigation bar while this page shows, as SwiftUI's .toolbar { … }. */
    public function toolbar(View|array|null ...$items): static
    {
        $this->sets['toolbar'] = $items;
        $this->wraps[] = ['toolbar', $items];
        return $this;
    }

    /** Shows or hides a bar while this page shows, as SwiftUI's .toolbar(Visibility, for: ToolbarPlacement::tabBar) / .toolbarVisibility. */
    public function toolbarVisibility(
        \Visibility $visibility,
        \ToolbarPlacement $for = \ToolbarPlacement::automatic,
    ): static {
        $this->wraps[] = ['toolbarVisibility', [$visibility, $for]];
        return $this;
    }

    /** @internal the heights the sheet this view is the content of comes to rest at (presentationDetents) @var list<\PresentationDetent> */
    public array $sheetDetents = [];

    /**
     * The heights the sheet this view is the content of comes to rest at,
     * as SwiftUI's presentationDetents: [PresentationDetent::medium(),
     * PresentationDetent::large()] opens it at half the window, a drag
     * taking it to the whole and back, down past the smallest closing it.
     * @param list<\PresentationDetent> $detents
     */
    public function presentationDetents(array $detents): static
    {
        $this->sheetDetents = $detents;
        return $this;
    }

    /** Prevents a sheet from being dismissed by tapping outside, dragging down or pressing Escape, as SwiftUI's interactiveDismissDisabled. */
    public function interactiveDismissDisabled(bool $isDisabled = true): static
    {
        $this->dismissDisabled = $isDisabled;
        return $this;
    }

    /** Spans $count columns in a 2D GridRow, as SwiftUI's gridCellColumns. */
    public function gridCellColumns(int $count): static
    {
        $this->colSpan = max(1, $count);
        return $this;
    }

    /** A full-screen modal cover while $isPresented, as SwiftUI's fullScreenCover. */
    public function fullScreenCover(bool &$isPresented, Closure $content): static
    {
        $p = new Presentation('fullScreen', $isPresented);
        $p->content = $content;
        $this->presentations[] = $p;
        return $this;
    }

    /** Opens the system file picker while $isPresented and calls $onCompletion(array $paths), as SwiftUI's fileImporter. @param list<\MyPHP\FileFilter> $allowedContentTypes */
    public function fileImporter(
        bool &$isPresented,
        array $allowedContentTypes = [],
        bool $allowsMultipleSelection = false,
        ?Closure $onCompletion = null,
    ): static {
        if ($isPresented) {
            $isPresented = false;
            \MyPHP\App::go(static function () use (
                $allowedContentTypes,
                $allowsMultipleSelection,
                $onCompletion,
            ): void {
                $files = \MyPHP\Dialog::open(new \MyPHP\OpenDialogOptions(
                    filters: $allowedContentTypes,
                    multiple: $allowsMultipleSelection,
                ));
                if ($onCompletion !== null) {
                    $onCompletion($files);
                }
            });
        }
        return $this;
    }

    /** A sheet rising from the bottom while $isPresented, of the view $content returns; a tap outside, Escape or Back closes it. */
    public function sheet(bool &$isPresented, Closure $content): static
    {
        $p = new Presentation('sheet', $isPresented);
        $p->content = $content;
        $this->presentations[] = $p;
        return $this;
    }

    /**
     * An alert while $isPresented, as SwiftUI's .alert(_:isPresented:actions:message:).
     * TextField and SecureField entries appear above the buttons.
     * @param list<Button|TextField> $actions
     */
    public function alert(string $title, bool &$isPresented, array $actions = [], string $message = ''): static
    {
        $p = new Presentation('alert', $isPresented);
        $p->title = $title;
        $p->message = $message;
        foreach ($actions as $action) {
            if ($action instanceof Button) {
                $p->actions[] = $action;
            } elseif ($action instanceof TextField && !$action->editor && !$action->search) {
                $p->fields[] = $action;
            } else {
                throw new \InvalidArgumentException('Alert actions must be Button, TextField or SecureField views.');
            }
        }
        $this->presentations[] = $p;
        return $this;
    }

    /** Choices from the bottom while $isPresented, as SwiftUI's .confirmationDialog: an action sheet on a phone. @param list<Button> $actions */
    public function confirmationDialog(string $title, bool &$isPresented, array $actions): static
    {
        $p = new Presentation('confirm', $isPresented);
        [$p->title, $p->actions] = [$title, $actions];
        $this->presentations[] = $p;
        return $this;
    }

    /** Buttons a swipe toward the start shows at the end of a row, the first nearest it, as SwiftUI's .swipeActions; a full swipe runs the first. */
    public function swipeActions(Button ...$buttons): static
    {
        $this->swipe = $buttons;
        return $this;
    }

    /** Pull to refresh the ScrollView or ListView inside: $action runs in a fiber, the spinner showing until it ends, as SwiftUI's .refreshable. */
    public function refreshable(Closure $action): static
    {
        $this->sets['refresh'] = $action;
        return $this;
    }

    /** @var list<array{0: string, 1: mixed}> */
    protected array $wraps = [];
    /** @var list<Presentation> */
    protected array $presentations = [];
    /** @var list<Button>|null */
    protected ?array $swipe = null;

    /** Builds the view into $c in the environment $env: an app's view never calls it, Content and the views inside do. @internal */
    public function render(Context $c, Env $env): ?Node
    {
        if ($this->wraps === []) {
            return $this->renderBody($c, $this->sets === [] ? $env : $env->with($this->sets));
        }
        $above = $below = [];
        foreach ($this->wraps as [$kind, $inset]) {
            if ($kind !== 'safeAreaInset') {
                continue;
            }
            if ($inset[0] === 0) {
                $above[] = $inset[1];
            } else {
                $below[] = $inset[1];
            }
        }
        if ($above === [] && $below === []) {
            return $this->renderInSafeArea($c, $env);
        }
        // safeAreaInset(): a column of the views along the top, the view, the views along the bottom, each of those inside the safe area on its side, which the view then has none of
        $safe = $c->safeArea;
        $bar = function (View $v, float $top, float $bottom) use ($c, $env): void { // $top, $bottom: the safe area the one at the window's edge is kept out of
            $c
                ->open(new Node(Node::CONTAINER, Node::COLUMN))
                ->alignSelf(Node::STRETCH)
                ->shrink(0)
                ->padding($top, $c->safeArea[1], $bottom, $c->safeArea[3]);
            $v->render($c, $env->along(Node::COLUMN));
            $c->end();
        };
        $above = array_reverse($above); // The first inset is nearest to the view.
        $col = $c
            ->open(new Node(Node::CONTAINER, Node::COLUMN, 0, 0, 0, 0, 1))
            ->alignSelf(Node::STRETCH)
            ->minHeight(0);
        foreach ($above as $i => $v) {
            $bar($v, $i === 0 ? $safe[0] : 0.0, 0.0);
        }
        if ($above !== []) {
            $c->safeArea[0] = 0.0;
        }
        if ($below !== []) {
            $c->safeArea[2] = 0.0;
        }
        $c
            ->open(new Node(Node::CONTAINER, Node::COLUMN, 0, 0, 0, 0, 1))
            ->alignSelf(Node::STRETCH)
            ->minHeight(0);
        $inner = $this->renderInSafeArea($c, $env->along(Node::COLUMN));
        $c->end();
        foreach ($below as $i => $v) {
            $bar($v, 0.0, $i === (count($below) - 1) ? $safe[2] : 0.0);
        }
        $c->end();
        $c->safeArea = $safe;
        return $inner === null ? null : $col;
    }

    /** render() inside what safeAreaInset() left of the safe area. */
    private function renderInSafeArea(Context $c, Env $env): ?Node
    {
        $env = $this->sets === [] ? $env : $env->with($this->sets);
        $bar = null; // a toolbar no stack's bar nor split view takes: a bar of its own over the view, as a Mac window's toolbar
        foreach ($this->wraps as [$kind, $a]) {
            if ($kind === 'title') {
                if ($env->stack !== null && $env->route !== null) {
                    // A declarative stack builds its bar after the page supplies its title.
                    $env->route->entry->title = Localized::string($a, $env);
                } else {
                    $env->route?->title(Localized::string($a, $env));
                }
            }
            if ($kind === 'toolbar') {
                if ($env->stack !== null) {
                    $env->stack->setToolbar($env, $a);
                } elseif (!$env->toolbarTaken) {
                    $bar = $a;
                }
            }
            if (($kind === 'backHidden' || $kind === 'onBack') && $env->route !== null && !$this instanceof NavigationStack) {
                $env->route->$kind = $a;
            }
            if ($kind === 'toolbarVisibility') {
                [$vis, $for] = $a;
                if (
                    ($for === \ToolbarPlacement::tabBar || $for === \ToolbarPlacement::automatic)
                    && $env->backdrop !== null
                ) {
                    $env->backdrop->tabBarHidden = $vis === \Visibility::hidden;
                }
                if ($for === \ToolbarPlacement::navigationBar && $env->backdrop !== null) {
                    $env->backdrop->navBarHidden = $vis === \Visibility::hidden;
                }
            }
        }
        if ($bar !== null) {
            $env = $env->with(['toolbarTaken' => true]); // the view inside is built once, under the bar
            $col = $c
                ->open(new Node(Node::CONTAINER, Node::COLUMN, 0, 0, 0, 0, 1))
                ->alignSelf(Node::STRETCH)
                ->minHeight(0);
            $c
                ->open(new Node(Node::CONTAINER, Node::ROW, 0, 8))
                ->alignSelf(Node::STRETCH)
                ->shrink(0)
                ->padding(6, 12)
                ->alignItems(Node::CENTER);
            $c
                ->toolbar(function () use ($c, $env, $bar): void {
                    self::renderAll(
                        $c,
                        $env->along(Node::ROW)->with([
                            'buttonStyle' => \ButtonStyle::borderless,
                            'labelStyle' => Label::inToolbar($env),
                        ]),
                        $bar,
                    );
                })
                ->grow(1)
                ->minWidth(0)
                ->justify(Node::END);
            $c->end();
            $c->attach(new Node(Node::BOX, 0, 0, 0, 0, 1, 0, null, $env->theme->border));
            $c
                ->open(new Node(Node::CONTAINER, Node::COLUMN, 0, 0, 0, 0, 1))
                ->alignSelf(Node::STRETCH)
                ->minHeight(0);
            $inner = $this->renderBody($c, $env);
            $c->end();
            $c->end();
            return $inner === null ? null : $col;
        }
        return $this->renderBody($c, $env);
    }

    // Only a retained lazy row may start as tap-only. Every view rendered
    // inside it can opt out, including button labels, backgrounds and overlays.
    private const PASSIVE = [
        Stack::class => true, ZStack::class => true, FlowLayout::class => true,
        Text::class => true, Spacer::class => true, Shape::class => true,
        Divider::class => true, ColorView::class => true, ImageView::class => true,
        Label::class => true,
    ];

    private function tapOnly(Env $env): bool
    {
        if ($this->wraps !== [] || $this->presentations !== [] || $this->swipe !== null
            || $this->animated !== null || $this->moves !== null) {
            return false;
        }
        foreach ($this->events as [$name]) {
            if ($name !== 'hit' && $name !== 'label') {
                return false;
            }
        }
        // A plain custom label uses clicked() on release but has no
        // pressed face. Title buttons, icon buttons and custom styles can.
        return isset(self::PASSIVE[$this::class])
            || $this instanceof Button && $this->label !== null
                && $env->buttonStyle === \ButtonStyle::plain && $env->labelStyle !== \LabelStyle::iconOnly;
    }

    /** render() past the title and the toolbar: the swipe actions, the view and its boxes, its presentations. */
    private function renderBody(Context $c, Env $env): ?Node
    {
        if (($scope = \MyPHP\UI\Reactive\Observer::current())?->tapOnly && !$this->tapOnly($env)) {
            $scope->tapOnly = false;
        }
        if ($this->swipe !== null) {
            $labels = array_map(
                fn(Button $b) => ($b->role === \ButtonRole::destructive ? '!' : '') . $b->title,
                $this->swipe,
            );
            $node = null;
            $row = $c->swipeActions(
                $chosen,
                function () use ($c, $env, &$node): void {
                    $node = $this->renderBox($c, $env);
                },
                ...$labels,
            );
            if ($chosen >= 0) {
                $this->swipe[$chosen]->run();
            }
            if ($c->swipedRow !== null) {
                self::takeRoom($c->swipedRow, $env->axis, self::FLEX_X);
            } // across the row it is in (a list's), where a finger swipes it, as UIKit's cell
            $node ??= $row;
        } else {
            $node = $this->renderBox($c, $env);
        }
        if ($this->zIndex !== null && ($top = $this->swipe !== null ? $row : $node) !== null) { // among the views beside it, in the container it was built in
            $top->zIndex = $this->zIndex;
            $c->currentParent()->zOrdered = true;
        }
        foreach ($this->presentations as $p) {
            $p->render($c, $env);
        }
        return $node;
    }

    /** The search field of a searchable() layer, at the top of its box $box: bound to $f[0], its prompt $f[1]; with searchScopes(), $f[2] the scope and $f[3] its choices, a segmented control under it. @param array{0: string, 1: string, 2?: mixed, 3?: list<View>} $f */
    private static function searchField(Context $c, Env $env, Node $box, array &$f): void
    {
        $initQ = $f[0];
        $make = static fn() => new FieldKept($initQ);
        $kept = $c->runtime?->local($box->id, $make, FieldKept::class) ?? $make();
        if ($f[0] !== $kept->app) {
            $kept->state->text = $f[0];
            $kept->state->setCursor(strlen($f[0]));
        } // set by the app
        $row = $c->open(new Node(Node::CONTAINER, Node::ROW, 8, 0))->alignSelf(Node::STRETCH);
        if ($c->runtime?->touch ?? false) {
            $row->padding(8, 16, 10, 16);
        } // a phone's: 16 in from the sides, as UISearchBar's
        elseif ($env->inSidebar) {
            $row->padding(0);
        } // a sidebar's as wide as its rows, as System Settings'
        $field = $c->searchField($kept->state, 0, null, Localized::string($f[1], $env))->label(Localized::string($f[1], $env))->grow(1); // the prompt shows in it, as SwiftUI's
        if ($env->inSidebar) { // a sidebar's, as System Settings': a capsule of a faint fill, no border
            $field->radius($field->fh / 2)->borderWidth(0);
            $field->color = null;
            $field->background($env->theme->dark ? 0xffffff : 0x000000, $env->theme->dark ? 0.1 : 0.05);
        }
        $c->end();
        $f[0] = $kept->app = $kept->state->text;
        if (isset($f[3]) && $f[3] !== []) { // the scopes: a Picker's segments across under the field, as UISearchBar's scope bar
            $scope = &$f[2];
            $chosen = new Binding(get: function () use (&$scope) {
                return $scope;
            }, set: function ($v) use (&$scope): void {
                $scope = $v;
            });
            $bar = $c->open(new Node(Node::CONTAINER, Node::ROW))->alignSelf(Node::STRETCH);
            if ($c->runtime?->touch ?? false) {
                $bar->padding(0, 16, 10, 16);
            }
            $seg = new Picker('', $chosen)(...$f[3])
                ->pickerStyle(\PickerStyle::segmented)
                ->render($c, $env->along(Node::ROW));
            if ($seg !== null) {
                $seg->grow = 1;
                $seg->shrink(1)->minWidth(0);
                foreach ($seg->kids as $k) {
                    $k->basis(0)->grow = 1;
                }
            } // across the view, the segments sharing it
            $c->end();
        }
    }

    /** The find bar of a findNavigator() layer, at the top of its box $box. @param array{0: bool, 1: string, 2: int, 3: int} $f */
    private static function findBar(Context $c, Node $box, array &$f): void
    {
        $initQ = $f[1];
        $make = static fn() => new FieldKept($initQ);
        $kept = $c->runtime?->local($box->id, $make, FieldKept::class) ?? $make();
        if ($f[1] !== $kept->app) {
            $kept->state->text = $f[1];
            $kept->state->setCursor(strlen($f[1]));
        } // set by the app
        if ($c->shortcut('f', \MyPHP\UI\Key::COMMAND)) {
            $f[0] = true;
        }
        $c->findBar($f[0], $kept->state, $f[2], $f[3])?->alignSelf(Node::STRETCH);
        $f[1] = $kept->app = $kept->state->text;
    }

    /** The view and its boxing modifiers. */
    private function renderBox(Context $c, Env $env): ?Node
    {
        // Fast path for plain views with no boxing modifiers, identity, or animations (e.g. Text, Spacer, Icon, Stack)
        if ($this->mods === [] && $this->identity === null && $this->animated === null && $this->moves === null) {
            $node = $this->build($c, $env);
            if ($node !== null && $this->hitTestable()) {
                $node->hitTestable = true;
            }
            if ($node !== null && $this->events !== []) {
                $this->events($c, $node, $node, $env);
            } elseif ($node !== null && isset($c->runtime->lifecycles[$node->id])) {
                $c->runtime->lifecycles[$node->id]->cancelReceivers();
            }
            return $node;
        }

        // The boxing modifiers in layers, as SwiftUI's wrap the view: a frame is a box around what is before it, the view
        // keeping its own size in it, placed by the frame's alignment (one that takes the room filling it); a padding
        // after one that paints the box goes on a box around it too.
        $layers = [[]];
        $painted = $this instanceof TextField;
        foreach ($this->mods as $m) {
            if (
                in_array($m[0], ['frame', 'overlay', 'search', 'find', 'direction'], true)
                || $painted && $m[0] === 'padding'
            ) {
                $layers[] = [];
                $painted = false;
            }
            $layers[count($layers) - 1][] = $m;
            if (in_array(
                $m[0],
                ['background', 'gradient', 'border', 'radius', 'clip', 'clipped', 'shadow', 'opacity', 'frame'],
                true,
            )) {
                $painted = true;
            } // a padding after these goes around them: a frame's size is its own, the padding outside it
        }
        $outer = [];
        if ($this->identity !== null) {
            $c->key($this->identity);
        }
        if ($this->animated !== null && Lifecycle::ofId($c, $c->upcomingId())?->animatedChanged($this->animated[1])) { // animation(_:value:): what changes as its value changes animates (kept with the node's lifecycle, not its local state, which the view's own is)
            $env = $env->with(['animation' => $this->animated[0] ?? self::instant()]);
        }
        $anim = $env->animation ?? Transaction::current($c);
        for ($i = count($layers) - 1; $i > 0; $i--) { // the outer layers, boxes the view goes in, outermost first
            $first = $layers[$i][0][0];
            $box = $first === 'overlay'
                ? $c->open(new Node(Node::CONTAINER, Node::ROW))->grid([Track::fr()])
                : $c->open(new Node(Node::CONTAINER, Node::COLUMN))->alignItems(
                    $first === 'search' || $first === 'find' ? Node::STRETCH : Node::CENTER,
                ); // an overlay's, a cell the view and it share
            if ($first === 'direction') {
                $box->direction(
                    $layers[$i][0][1][0] === \LayoutDirection::rightToLeft
                        ? \MyPHP\UI\Direction::RightToLeft
                        : \MyPHP\UI\Direction::LeftToRight,
                );
            } // before what is inside, which reads it
            if ($first === 'search') {
                self::searchField($c, $env, $box, $layers[$i][0][1]);
            } // over the view, in its box
            if ($first === 'find') {
                self::findBar($c, $box, $layers[$i][0][1]);
            }
            $outer[] = [$box, $layers[$i]];
        }
        $node = $this->build($c, $outer === [] ? $env : $env->inBox()); // in a box, a column: what takes the room takes the box's
        if ($node !== null && $this->hitTestable()) {
            $node->hitTestable = true;
        }
        $whole = $outer === [] ? $node : $outer[0][0];
        if ($node !== null) {
            if ($layers[0] !== []) {
                $this->apply($node, $layers[0], $env, $anim);
            }
            $this->events($c, $node, $whole ?? $node, $env);
        }
        [$fixedW, $fixedH] = [$node !== null && $node->sizedW, $node !== null && $node->sizedH]; // a size of its own inside, which the boxes around keep
        for ($k = count($outer) - 1; $k >= 0; $k--) {
            [$box, $mods] = $outer[$k];
            $at = $k === 0 ? $env : $env->inBox(); // the outermost box is in the stack; the others in the box around them, a column
            $view = $box->kids[0] ?? null; // the view, before an overlay's or a background's (which goes under it) is built
            if ($mods[0][0] === 'overlay') {
                self::overlaid($c, $box, $mods[0][1], $env);
            }
            $c->end();
            $flex = match ($mods[0][0]) { // an overlay takes the view's size, a search field or find bar over it the view's room
                'overlay' => $view === null ? 0 : self::flexOf($view, Node::COLUMN),
                'search', 'find' => $box->kids === [] ? 0 : self::flexOf(array_last($box->kids), Node::COLUMN),
                default => self::flexOfKids($box),
            };
            self::takeRoom($box, $at->axis, $flex); // a box around a view that takes the room takes it
            $this->apply($box, $mods, $at, $anim);
            if ($this instanceof TextField && $node?->edit !== null && ($mods[0][0] === 'padding' || $mods[0][0] === 'frame')) {
                $box->focusTo = $node;
                if ($c->runtime !== null) {
                    $c->runtime->fieldBoxes[$node->id] = $box->id;
                }
            }
            if (
                $this instanceof Button
                && count($box->kids) === 1
                && ($box->grow > 0 || $box->self === Node::STRETCH || $box->sizedW)
            ) {
                $box->kids[0]->alignSelf(Node::STRETCH);
                if ($box->sizedH) {
                    $box->kids[0]->grow = max($box->kids[0]->grow, 1);
                }
            }
            [$fixedW, $fixedH] = [$fixedW || $box->sizedW, $fixedH || $box->sizedH];
            if ($k === 0 && ($env->axis === Node::ROW ? $fixedW : $fixedH)) {
                $box->shrink(0);
            } // around a frame(width: 280), no smaller along the stack, as the frame
            if (
                count($box->kids) === 1
                && $box->kids[0]->aspect > 0
                && ($h = $box->fh > 0 ? $box->fh : $box->maxH) < INF
            ) { // a picture scaled to fit in a box of a height: no higher, drawn within it (Node::CONTAIN), as SwiftUI's fits both
                $box->kids[0]->maxHeight(min($box->kids[0]->maxH, $h));
            }
            if (count($box->kids) === 1 && $box->kids[0]->aspect > 0 && $box->fh <= 0 && $box->aspect <= 0) {
                $box->aspectRatio($box->kids[0]->aspect); // a picture scaled to fit: the box as high as its width makes it, as the picture
            }
        }
        if ($this->moves !== null && $whole !== null) { // transition, matchedGeometryEffect: how it comes, goes and flies from where its match was
            [$t, $match] = $this->moves;
            $c->transition(
                $whole,
                new \MyPHP\UI\ElementTransition(
                    animation: $anim ?? \MyPHP\UI\Animation::default(),
                    enter: $t?->insertion,
                    exit: $t?->removal,
                    match: $match,
                ),
            );
        }
        return $whole;
    }

    /** Builds $a's view over the one view in $box, an overlay's cell, as large as it. @param array{View, \Alignment} $a */
    private static function overlaid(Context $c, Node $box, array $a, Env $env): void
    {
        $box->overlayBase = $box->kids[0] ?? null;
        $box->overlayBase?->columnStart(1)->rowStart(1);
        $kid = $a[0]->render($c, $env->along(Node::COLUMN));
        if ($kid === null) {
            return;
        }
        $kid->columnStart(1)->rowStart(1);
        $f = self::flexOf($kid, Node::COLUMN);
        $a[1]->place($kid, true);
        if ($f & self::FLEX_X) {
            $kid->justifySelf(Node::STRETCH);
        }
        if ($f & self::FLEX_Y) {
            $kid->alignSelf(Node::STRETCH);
        }
        if (($a[2] ?? false) && count($box->kids) > 1) {
            array_unshift($box->kids, array_pop($box->kids));
        } // a background's: under the view
    }

    /** View $v filling a pane of a split: a column taking all of it. @internal */
    public static function fillPane(Context $c, Env $env, View $v): void
    {
        $c->open(new Node(Node::CONTAINER, Node::COLUMN, 0, 0, 0, 0, 1))->alignSelf(Node::STRETCH);
        $v->render($c, $env);
        $c->end();
    }

    /** Where scroll $n is, as the frame before laid it out: a ScrollView's or a TextEditor's. */
    private static function scrollGeometry(Context $c, Node $n): ?ScrollGeometry
    {
        if ($n->scroll instanceof \MyPHP\UI\ListState) {
            $list = $n->scroll;
            // The lazy stack owns its scroll. The scrollbar's estimate
            // excludes row spacing, but content coordinates include it.
            $stride = $list->estimate + $list->rowGap;
            $height = max(0.0, $list->count * $stride - $list->rowGap);
            [$x, $range, $width] = $list->extentX();
            return new ScrollGeometry(
                [$x, $list->row * $stride + $list->offset],
                [$width + $range, $height],
                [$width, $list->viewport],
            );
        }
        if ($n->scroll instanceof \MyPHP\UI\ScrollState) {
            $r = $c->runtime?->rectOf($n->id) ?? [0, 0, 0, 0];
            return new ScrollGeometry(
                [$n->scroll->x ?? 0.0, $n->scroll->y],
                [$r[2], $n->scroll->maxY + $r[3]],
                [$r[2], $r[3]],
            );
        }
        if ($n->edit instanceof \MyPHP\UI\TextState && $n->edit->multiline) {
            $e = $n->edit;
            return new ScrollGeometry(
                [0.0, $e->scrollY],
                [0.0, $e->scrollRange + $e->visibleHeight],
                [0.0, $e->visibleHeight],
            );
        }
        return null;
    }

    /** Applies the boxing modifiers $mods to $node. */
    private function apply(Node $n, array $mods, Env $env, ?\MyPHP\UI\Animation $anim = null): void
    {
        // Offset, scale, rotation and opacity: its pose, which an animation in effect takes it to (at once otherwise), as SwiftUI animates them.
        $pose = null;
        $glass = false;
        $backgrounds = 0; // each solid background of the node animates as its own
        foreach ($mods as [$name, $a]) {
            if ($name === 'glass') {
                $glass = true;
            }
            if (in_array($name, ['offset', 'scale', 'rotate', 'opacity'], true)) {
                $pose ??= ['x' => 0.0, 'y' => 0.0, 'scale' => 1.0, 'rotate' => 0.0, 'fade' => 0.0];
            }
        }
        foreach ($mods as [$name, $a]) {
            if ($pose !== null) {
                match ($name) {
                    'offset' => $glass ? null : ([$pose['x'], $pose['y']] = [$pose['x'] + $a[0], $pose['y'] + $a[1]]),
                    'scale' => $pose['scale'] *= $a[0],
                    'rotate' => $pose['rotate'] += $a[0],
                    'opacity' => $pose['fade'] = 1 - ((1 - $pose['fade']) * max(0.0, min(1.0, $a[0]))),
                    default => null,
                };
                if ($name === 'scale' || $name === 'rotate' || $name === 'opacity' || $name === 'offset' && !$glass) {
                    continue;
                }
            }
            switch ($name) {
                case 'padding':
                    [$edges, $l] = $a;
                    [$t, $r, $b, $s] = $n->sides();
                    $n->padding(
                        $edges->top() ? $t + $l : $t,
                        $edges->trailing() ? $r + $l : $r,
                        $edges->bottom() ? $b + $l : $b,
                        $edges->leading() ? $s + $l : $s,
                    );
                    break;
                case 'frame':
                    $n->alignOverflow = true;
                    [$w, $h, $minW, $maxW, $minH, $maxH, $align] = $a;
                    // A fixed size is the frame's, as SwiftUI's: neither grown nor shrunk along the stack it is in.
                    // Its size goes over to a new one under an animation in effect; a view with a transition or a match has that move it.
                    if ($n->context !== null && $this->moves === null) {
                        if ($w !== null) {
                            $w = self::movingLength($n->context, $n, 'frame:width', (float) $w, $anim);
                        }
                        if ($h !== null) {
                            $h = self::movingLength($n->context, $n, 'frame:height', (float) $h, $anim);
                        }
                    }
                    if ($w !== null) {
                        $n->width($w);
                        $env->axis === Node::ROW
                            ? ($n->shrink(0)->grow = 0)
                            : $n->self === Node::STRETCH && $n->alignSelf(Node::AUTO);
                    }
                    if ($h !== null) {
                        $n->height($h);
                        $env->axis === Node::COLUMN
                            ? ($n->shrink(0)->grow = 0)
                            : $n->self === Node::STRETCH && $n->alignSelf(Node::AUTO);
                    }
                    if ($minW !== null) {
                        $n->minWidth($minW);
                    }
                    if ($minH !== null) {
                        $n->minHeight($minH);
                    }
                    if ($maxW === INF) {
                        if ($env->axis === Node::ROW) {
                            $n->grow = max($n->grow, 1);
                            $n->basis ??= 0.0;
                        } else {
                            $n->alignSelf(Node::STRETCH);
                        }
                    } elseif ($maxW !== null) {
                        $n->maxWidth($maxW);
                    } // in a row, views that fill it share it evenly whatever their content (a zero basis), as SwiftUI's HStack offers each its part
                    if ($maxH === INF) {
                        if ($env->axis === Node::COLUMN) {
                            $n->grow = max($n->grow, 1);
                            $n->basis ??= 0.0;
                        } else {
                            $n->alignSelf(Node::STRETCH);
                        }
                    } elseif ($maxH !== null) {
                        $n->maxHeight($maxH);
                    }
                    // Stretched across no wider (higher) than its largest size, it is centered in the room, as SwiftUI places a frame(maxWidth: 400) in a VStack, not at its start.
                    if ($maxW !== null && $maxW < INF && $env->axis === Node::COLUMN && $n->self === Node::STRETCH) {
                        $n->widthPercent(100)->alignSelf(Node::CENTER);
                    }
                    if ($maxH !== null && $maxH < INF && $env->axis === Node::ROW && $n->self === Node::STRETCH) {
                        $n->heightPercent(100)->alignSelf(Node::CENTER);
                    }
                    // Content smaller than the frame is placed by its alignment, centered by default, as SwiftUI's: a frame(minHeight:) taller than a text holds it in its middle, not at its top.
                    if (
                        $align !== \Alignment::center
                        || $maxW === INF
                        || $maxH === INF
                        || $w !== null
                        || $h !== null
                        || $minW !== null
                        || $minH !== null
                    ) {
                        $align->place($n);
                    }
                    break;
                case 'background':
                    [$rgb, $alpha] = $n->context === null
                        ? [$a[0]->rgb($env), $a[0]->alphaIn($env)]
                        : self::movingColor(
                            $n->context,
                            $n,
                            'background:' . $backgrounds++,
                            $a[0]->rgb($env),
                            $a[0]->alphaIn($env),
                            $anim,
                        );
                    $n->background($rgb, $alpha);
                    $n->bleed = self::safeAreaReach($n, \SafeAreaRegions::all, $a[1]);
                    if ($a[0]->alphaIn($env) > 0) {
                        $n->hitTestable = true;
                    }
                    break; // a background takes taps, as SwiftUI's
                case 'gradient':
                    $g =
                        $a[0] instanceof LinearGradientView
                        || $a[0] instanceof RadialGradientView
                        || $a[0] instanceof AngularGradientView
                            ? $a[0]->toGradient($env)
                            : $a[0];
                    $n->gradient = $n->context === null ? $g : self::movingGradient($n->context, $n, $g, $anim);
                    $n->bleed = self::safeAreaReach($n, \SafeAreaRegions::all, $a[1]);
                    $n->hitTestable = true;
                    break;
                case 'ignoresSafeArea':
                    $n->ignoresSafeArea = self::safeAreaReach($n, $a[0], $a[1]);
                    break;
                case 'clipped':
                    $n->clip();
                    break;
                case 'radius':
                    $n->radius($a[0])->clip();
                    break; // rounds and cuts what it holds to its corners, as SwiftUI's cornerRadius (clipped(): to its rectangle)
                case 'clip':
                    $a[0]->clip($n);
                    break;
                case 'border':
                    if ($a[0]->alphaIn($env) > 0) {
                        $n->border($a[1], $a[0]->rgb($env), $a[0]->alphaIn($env));
                    }
                    break; // a clear one draws nothing
                case 'shadow':
                    if ($this instanceof Shape && $n->radius === 0.0 && $n->radii === null && $n->color === null
                        && $n->gradient === null && $n->sides() === [0.0, 0.0, 0.0, 0.0]) {
                        // A transparent frame has no ink of its own; follow the shape's outline.
                        $this->clip($n);
                    }
                    $n->shadow($a[2], $a[3], $a[1] * 2, 0, $a[0]?->rgb($env) ?? 0x000000, $a[0]?->alphaIn($env) ?? 0.2);
                    break;
                case 'opacity':
                    $n->opacity($a[0]);
                    break;
                case 'rotate':
                    $n->rotate($a[0]);
                    break;
                case 'gray':
                    $n->grayscale();
                    break;
                case 'blur':
                    $n->blur($a[0]);
                    break;
                case 'rotate3d':
                    [$deg, [$ax, $ay]] = $a;
                    $n->transform(\MyPHP\UI\Transform::rotationX(
                        $deg,
                    )->then(\MyPHP\UI\Transform::rotation(rad2deg(atan2($ay, $ax)))));
                    break;
                case 'overlay':
                case 'search':
                case 'find':
                case 'direction':
                    break; // their boxes, built with them
                case 'offset':
                    $n->left($a[0])->top($a[1]);
                    break; // moved in the layout (a relative inset), so that a system material behind it, placed by the layout, moves with it
                case 'glass':
                    [$m, $tint] = $a;
                    if ($tint !== null && $m instanceof \MyPHP\Plugins\Glass\Glass) {
                        $m = clone $m;
                        $m->tint = ColorValue::of($tint)->rgb($env);
                    }
                    $n->material($m);
                    break;
                case 'hidden':
                    $n->invisible();
                    break;
                case 'drawingGroup':
                    $n->cache();
                    break;
                case 'fixedSize':
                    if ($a[0] && $env->axis === Node::ROW) {
                        $n->shrink(0);
                    }
                    if ($a[1] && $env->axis === Node::COLUMN) {
                        $n->shrink(0);
                    }
                    break;
                case 'priority':
                    if ($a[0] > 0) {
                        $n->shrink(0);
                    }
                    break;
            }
        }
        if ($pose !== null) {
            $n->animatePose(
                new \MyPHP\UI\Pose(
                    $pose['x'],
                    $pose['y'],
                    $pose['scale'] == 0 ? 1e-4 : $pose['scale'],
                    $pose['rotate'],
                    $pose['fade'],
                ),
                $anim ?? self::instant(),
            );
        }
    }

    /**
     * $g as node $n shows it in this frame: where its colors were others a frame before, on their way to $g's as $anim
     * says (animation(_:value:), withAnimation), as SwiftUI animates a gradient's colors; with no animation in effect,
     * $g at once. The places of its stops, its line and its kind are not animated: they show as they are.
     * @internal
     */
    protected static function movingGradient(
        Context $c,
        Node $n,
        \MyPHP\UI\LinearGradient|\MyPHP\UI\RadialGradient|\MyPHP\UI\ConicGradient $g,
        ?\MyPHP\UI\Animation $anim,
    ): \MyPHP\UI\LinearGradient|\MyPHP\UI\RadialGradient|\MyPHP\UI\ConicGradient {
        $anim ??= self::instant();
        $shown = null; // a copy, once a color of it is on its way
        foreach ($g->stops as $i => $stop) {
            [$rgb, $alpha] = $c->animateColor($n, "gradient:$i", $stop->color, $anim, $stop->alpha);
            if ($rgb !== $stop->color || $alpha !== $stop->alpha) {
                $shown ??= clone $g;
                $shown->stops[$i] = new \MyPHP\UI\GradientStop($rgb, $stop->at, $alpha);
            }
        }
        if ($g->stops === [] && !$g instanceof \MyPHP\UI\ConicGradient) { // of two colors
            [$from, $fromAlpha] = $c->animateColor($n, 'gradient:from', $g->from, $anim, $g->fromAlpha);
            [$to, $toAlpha] = $c->animateColor($n, 'gradient:to', $g->to, $anim, $g->toAlpha);
            if ($from !== $g->from || $fromAlpha !== $g->fromAlpha || $to !== $g->to || $toAlpha !== $g->toAlpha) {
                $shown = clone $g;
                [$shown->from, $shown->fromAlpha, $shown->to, $shown->toAlpha] = [$from, $fromAlpha, $to, $toAlpha];
            }
        }
        return $shown ?? $g;
    }

    /**
     * The length $value (a frame's width or height) as node $n takes it in this frame under $key: where the view gave
     * another the last time it was built, on its way to $value as $anim says (animation(_:value:), withAnimation), as
     * SwiftUI animates a frame's size, what is around it laid out at each size on the way; with no animation in
     * effect, $value at once. Never under 0, where a spring that bounces would take it.
     * @internal
     */
    protected static function movingLength(
        Context $c,
        Node $n,
        string $key,
        float $value,
        ?\MyPHP\UI\Animation $anim,
    ): float {
        $rt = $c->runtime;
        if ($rt === null || $value === INF) {
            return $value;
        }
        $was = $rt->given[$n->id][$key] ?? null;
        $rt->given[$n->id][$key] = $value;
        if (!isset($rt->motions[$n->id][$key])) { // not one that has moved: nothing to keep of it until an animation finds it changed
            if ($anim === null || $was === null || $was === $value) {
                return $value;
            }
            $c->animateTo($n, $key, $was, self::instant()); // from what the frame before showed
        }
        return max(0.0, $c->animateTo($n, $key, $value, $anim ?? self::instant()));
    }

    /**
     * The solid color $rgb with $alpha as node $n shows it in this frame under $key, as movingLength() a length: on
     * its way from the color the view gave before as $anim says, as SwiftUI animates a background's or a shape's
     * color; with no animation in effect, at once.
     * @return array{0: int, 1: float}
     * @internal
     */
    protected static function movingColor(
        Context $c,
        Node $n,
        string $key,
        int $rgb,
        float $alpha,
        ?\MyPHP\UI\Animation $anim,
    ): array {
        $rt = $c->runtime;
        if ($rt === null) {
            return [$rgb, $alpha];
        }
        $was = $rt->given[$n->id][$key] ?? null;
        $rt->given[$n->id][$key] = [$rgb, $alpha];
        if (!isset($rt->colorMotions[$n->id][$key])) {
            if ($anim === null || $was === null || $was === [$rgb, $alpha]) {
                return [$rgb, $alpha];
            }
            $c->animateColor($n, $key, $was[0], self::instant(), $was[1]);
        }
        return $c->animateColor($n, $key, $rgb, $anim ?? self::instant(), $alpha);
    }

    private static ?\MyPHP\UI\Animation $instant = null;

    /** An animation that is none: a pose changed outside withAnimation and animation(_:value:) goes there at once. */
    protected static function instant(): \MyPHP\UI\Animation
    {
        return self::$instant ??= new \MyPHP\UI\Animation(\MyPHP\UI\Animation::NONE);
    }

    /** Flexibility: the room across (1) and down (2) node $n takes in a stack along $axis, as SwiftUI's flexible views take what they are offered. */
    public const FLEX_X = 1, FLEX_Y = 2;

    /** How flexible $n, in a stack along $axis, is: FLEX_X and FLEX_Y. @internal */
    public static function flexOf(Node $n, int $axis): int
    {
        $along = $n->grow > 0 ? ($axis === Node::ROW ? self::FLEX_X : self::FLEX_Y) : 0;
        $across =
            $n->self === Node::STRETCH || ($axis === Node::ROW ? $n->hPct : $n->wPct) >= 1.0
                ? ($axis === Node::ROW ? self::FLEX_Y : self::FLEX_X)
                : 0; // stretched, or all the room's up to its largest size (a frame(maxWidth: 400))
        return $along | $across;
    }

    /** How flexible the kids of container $n are, together. @internal */
    public static function flexOfKids(Node $n): int
    {
        $f = 0;
        foreach ($n->kids as $k) {
            $f |= self::flexOf($k, $n->dir);
        }
        return $f;
    }

    /** Makes $n, in a stack along $axis, take the room in $flex (FLEX_X, FLEX_Y). @internal */
    public static function takeRoom(Node $n, int $axis, int $flex): void
    {
        $along = $axis === Node::ROW ? self::FLEX_X : self::FLEX_Y;
        if ($flex & $along) {
            $n->grow = max($n->grow, 1);
        }
        if ($flex & ~$along & (self::FLEX_X | self::FLEX_Y)) {
            $n->alignSelf(Node::STRETCH);
        }
    }

    /** Keep the recognition threshold across successive view values. */
    private static function magnifyGesture(Context $c, Node $node, MagnifyGesture $g): void
    {
        $rt = $c->runtime;
        if ($rt === null || ($samples = $rt->pinchSamples($node->id)) === []) {
            return;
        }
        $life = Lifecycle::of($c, $node);
        foreach ($samples as [$phase, $factor, $scale, $velocity, $x, $y]) {
            if ($phase & (1 | 16)) {
                $life->magnifying = false;
            }
            if ($phase & 16) {
                continue;
            }
            if (!$life->magnifying && ($factor === 1.0 || abs($scale - 1.0) < $g->minimumScaleDelta)) {
                continue;
            }
            $life->magnifying = true;
            $value = new MagnifyGestureValue($scale, $velocity, startLocation: new CGPoint($x, $y));
            if ($factor !== 1.0 && $g->changed !== null) {
                ($g->changed)($value);
                $rt->changed();
            }
            if ($phase & 8) {
                $life->magnifying = false;
                if ($g->ended !== null) {
                    ($g->ended)($value);
                    $rt->changed();
                }
            }
        }
    }

    /** Follows the press on $n of DragGesture $g: its onChanged as it moves, its onEnded as it lets go. @internal */
    protected static function dragGesture(Context $c, Node $n, DragGesture $g): void
    {
        $n->draggable = true; // a press on it is its own: the gesture's, not a click's
        $rt = $c->runtime;
        $life = Lifecycle::of($c, $n);
        if ($rt === null || $life === null) {
            return;
        }
        $p = $rt->pressOf($n->id);
        $mouse = [$rt->input->mouseX, $rt->input->mouseY];
        $value = static function (array $start, array $at, array $v) use ($rt, $n): DragGestureValue {
            $local = static fn(array $w) => $rt->toLocal($n->id, $w[0], $w[1]) ?? $w;
            [$l, $s] = [$local($at), $local($start)];
            [$tx, $ty] = [$at[0] - $start[0], $at[1] - $start[1]];
            [$px, $py] = [\MyPHP\UI\Motion::project($tx, $v[0]), \MyPHP\UI\Motion::project($ty, $v[1])];
            return new DragGestureValue(
                new CGPoint($l[0], $l[1]),
                new CGPoint($s[0], $s[1]),
                new CGSize($tx, $ty),
                new CGSize($v[0], $v[1]),
                new CGPoint($s[0] + $px, $s[1] + $py),
                new CGSize($px, $py),
            );
        };
        // A touch host clears the hover point at lift. Deliver the final
        // tracked move before onEnded, even if it shared a frame with up.
        $lifted = $rt->touch && ($p['released'] ?? false);
        if ($lifted) {
            $track = $p['track'];
            $mouse = [$track->ox + $track->wx, $track->oy + $track->wy];
        }
        if ($p !== null && ($p['down'] || $lifted)) {
            // Use the press origin from DragTrack so an ancestor DragGesture
            // promoted from a child Button keeps the full drag translation.
            $life->dragStart ??= [$p['track']->ox, $p['track']->oy];
            $life->dragVelocity = $c->dragVelocity($n);
            [$dx, $dy] = [$mouse[0] - $life->dragStart[0], $mouse[1] - $life->dragStart[1]];
            if (!$life->dragActive && sqrt(($dx * $dx) + ($dy * $dy)) >= $g->minimumDistance) {
                $life->dragActive = true;
            }
            if ($life->dragActive) {
                $v = $value($life->dragStart, $mouse, $life->dragVelocity);
                // A local drag source can scroll under a still finger. Its
                // translation is in the window, but its location is local.
                $scrolling = $rt->touch && ($rt->valueDrag['src'] ?? null) === $n->id;
                if (
                    $life->dragLast === null
                    || $v->translation != $life->dragLast->translation
                    || $scrolling && $v->location != $life->dragLast->location
                ) {
                    $life->dragLast = $v;
                    if ($g->changed !== null) {
                        ($g->changed)($v);
                        $rt->invalidate();
                    }
                }
            }
            if (!$lifted) {
                return;
            }
        }
        if ($life->dragStart !== null) { // let go
            if ($life->dragActive && $g->ended !== null && (!$rt->touch || $lifted)) {
                ($g->ended)($value($life->dragStart, $mouse, $p['v'] ?? $life->dragVelocity ?? [0.0, 0.0]));
                $rt->invalidate();
            }
            [$life->dragStart, $life->dragVelocity, $life->dragLast, $life->dragActive] = [null, null, null, false];
        }
    }

    /** @var ?\WeakMap<Closure, int> Cached parameter count for tap closures to avoid per-click ReflectionFunction */
    private static ?\WeakMap $arityCache = null;

    /** @var list<?\ColorScheme> the appearance preferredColorScheme() set last, none before */
    private static array $scheme = [];
    /** The DynamicTypeSize the app's views asked for last, in a list: [] before any. @var list<?\DynamicTypeSize> */
    private static array $typeSize = [];

    /** The events and accessibility of $node, the view's own; the gestures (a tap, the pointer over it, its menus, a tip) $whole's, the frame around it with what it holds, as SwiftUI's gestures after a frame. */
    private function events(Context $c, Node $node, Node $whole, Env $env): void
    {
        $changes = 0;
        $hovers = 0;
        foreach ($this->events as [$kind, $a]) {
            switch ($kind) {
                case 'scrollGeo':
                    $geo = self::scrollGeometry($c, $node);
                    if ($geo !== null && Lifecycle::of($c, $node)?->changed($changes++, $value = $a[0]($geo), $old)) {
                        $a[1]($old, $value);
                        $c->runtime?->invalidate();
                    }
                    break;
                case 'scrollPos':
                    if ($node->scroll instanceof \MyPHP\UI\ScrollState && ($target = $a->takeY()) !== null) {
                        $node->scroll->stop();
                        $node->scrollTargetY = $target;
                    }
                    break;
                case 'change':
                    if (Lifecycle::of($c, $node)?->changed($changes++, $a[0], $old)) {
                        Lifecycle::perform($c, $a[1], $old, $a[0]);
                    }
                    break;
                case 'pointerStyle':
                    $whole->cursor($a);
                    break;
                case 'scrollWheel':
                    $whole->handleInput(
                        static fn(\MyPHP\UI\InputEvent $e): bool => (
                            $e->kind === \MyPHP\UI\InputEvent::SCROLL
                            && (bool) $a($e->dx, $e->dy, $e->precise, $e->momentum, $e->phase)
                        ),
                    );
                    break;
                case 'hover':
                    $over = $env->pointerActive && $c->hovered($whole);
                    if (Lifecycle::of($c, $whole)?->hoverChanged($hovers++, $over)) {
                        $a($over);
                    }
                    break;
                case 'continuousHover':
                    $rt = $c->runtime;
                    $at = $rt === null || !$env->pointerActive || !$c->hovered($whole)
                        ? null
                        : (
                            $a[1] === \CoordinateSpace::global
                                ? [$rt->input->mouseX, $rt->input->mouseY] : $rt->toLocal(
                                    $whole->id,
                                    $rt->input->mouseX,
                                    $rt->input->mouseY,
                                )
                        );
                    if (($phase = Lifecycle::of($c, $whole)?->hoverMoved($hovers++, $at)) !== null) {
                        $a[0]($phase);
                    }
                    break;
                case 'select':
                    $a === \TextSelectability::enabled ? $node->selectable() : $node->unselectable();
                    break;
                case 'scheme':
                    if (self::$scheme !== [$a]) { // the app's appearance, set as it changes
                        self::$scheme = [$a];
                        \MyPHP\App::setColorScheme(match ($a) {
                            \ColorScheme::light => false,
                            \ColorScheme::dark => true,
                            null => null,
                        }); // the platform's theme in it: a phone's stays UIKit's
                    }
                    break;
                case 'typeSize':
                    if (self::$typeSize !== [$a]) { // the app's text size, set as it changes
                        self::$typeSize = [$a];
                        \MyPHP\App::setTextScale($a?->scale());
                    }
                    break;
                case 'drag':
                    [$data, $o, $value] = $a;
                    if ($value !== null) {
                        $c->drag($whole, $value);
                    }
                    if ($data !== null) {
                        $data instanceof Closure
                            ? $c->dragDataFrom($whole, $data, $o)
                            : $c->dragData($whole, $data, $o);
                    }
                    break;
                case 'drop':
                    [$o, $action, $targeted] = $a;
                    $over = is_string($o) ? $c->dragOver($whole, $o) : $c->dataDragOver($whole, $o);
                    if ($targeted !== null && Lifecycle::of($c, $whole)?->targetChanged($over)) {
                        $targeted($over);
                    }
                    if (is_string($o) ? $c->drop($whole, $o, $value) : $c->dropData($whole, $o, $value)) {
                        $action($value);
                    }
                    break;
                case 'hit':
                    $whole->ignoreInput(!$a);
                    break;
                case 'windowDrag':
                    $whole->dragWindow();
                    break;
                case 'effect':
                    [$shader, $uniforms, $offset] = $a;
                    $node->effect($shader->effect(new \MyPHP\UI\Shader\Options(
                        uniforms: $uniforms,
                        maxSampleOffset: $offset === null ? [0, 0] : [$offset->width, $offset->height],
                    )));
                    break;
                case 'magnifyGesture':
                    if (!$env->disabled) {
                        self::magnifyGesture($c, $whole, $a);
                    }
                    break;
                case 'dragGesture':
                    self::dragGesture($c, $whole, $a);
                    break;
                case 'defaultFocus':
                    $node->autoFocus();
                    break;
                case 'focused':
                    $rt = $c->runtime;
                    if (!$node->focusable) {
                        $node->focusedView = true;
                    } // a view, not a control: Enter goes on to the window's shortcuts
                    $node->focusable();
                    $kept = Lifecycle::of($c, $node);
                    if ($rt !== null && $kept !== null) {
                        $id = $node->id;
                        $native = $node->webView === null;
                        $a[0] = $kept->focus($a[0], $rt->focus === $id, static function (bool $take) use (
                            $rt,
                            $id,
                            $native,
                        ): void {
                            if ($take) {
                                $rt->focus = $id;
                                if ($native) {
                                    $rt->nativeFocusRequest = $id;
                                }
                            } elseif ($rt->focus === $id) {
                                $rt->focus = null;
                            }
                        }); // $a[0] the binding
                    }
                    break;
                case 'menu':
                    $items = $a;
                    $whole->contextMenu(static fn(\MyPHP\UI\Menu $m) => Menu::items($m, $items, $env));
                    break;
                case 'toast':
                    if ($a[0] !== null) {
                        $c->toast(Localized::string($a[0], $env), $a[1], $a[2]);
                        $a[0] = null;
                    } // $a[0] the binding
                    break;
                case 'popover':
                    $content = $a[1];
                    // Touch hosts have one window. Use the in-frame anchored panel below.
                    if ($c->runtime?->window?->get() instanceof \MyPHP\Window && !$c->runtime->touch) {
                        // The anchor may already own local state (e.g. an AsyncImage request).
                        $owner = Lifecycle::of($c, $whole);
                        ($owner->popover ??= new PopoverKept())->follow(
                            $c,
                            $whole,
                            $a[0],
                            $content,
                            $a[2],
                        );
                        break;
                    }
                    if ($a[0] && $c->runtime?->touch) {
                        // Consume an outside tap before a native page can act on it.
                        // Context::popover handles dismissal on the press.
                        $c->overlay(static function () use ($c, $whole): void {
                            $c
                                ->key('popover-back:' . $whole->id)
                                ->column()
                                ->at(0, 0)
                                ->size($c->width, $c->height)
                                ->onClick(static function () {});
                            $c->end();
                        });
                    }
                    // As in a desktop flyout, the content owns its insets and ideal size.
                    $panel = $c->popover($whole, $a[0], static function () use ($c, $env, $content): void {
                        View::renderAll($c, $env->along(Node::COLUMN), $content());
                    }); // $a[0] the binding: an array's reference stays one in its copies
                    $panel?->padding(0)->border(0)->minWidth(0);
                    break;
                case 'longPress':
                    [$perform] = $a;
                    $whole->contextMenu(static function (\MyPHP\UI\Menu $m) use ($perform): void {
                        $perform();
                    });
                    break;
                case 'tap':
                    $whole->focusable(false);
                    if ($a[1] === 2 ? $c->doubleClicked($whole) : $c->clicked($whole)) {
                        self::$arityCache ??= new \WeakMap();
                        $arity = self::$arityCache[$a[0]] ??= new \ReflectionFunction($a[0])->getNumberOfParameters();
                        if ($arity === 0) {
                            $a[0]();
                            break;
                        }
                        $rt = $c->runtime;
                        [$mx, $my] = [$rt?->input->mouseX ?? 0.0, $rt?->input->mouseY ?? 0.0];
                        $at = $a[2] === \CoordinateSpace::global
                            ? [$mx, $my]
                            : $rt?->toLocal($whole->id, $mx, $my) ?? [0.0, 0.0];
                        $a[0](new CGPoint($at[0], $at[1]));
                    }
                    break;
                case 'help':
                    $whole->tooltip(Localized::string($a, $env));
                    break;
                case 'label':
                    $node->label(Localized::string($a, $env));
                    break;
                case 'hint':
                    $node->description = Localized::string($a, $env);
                    break;
                case 'accessHidden':
                    $whole->accessHidden = $a;
                    break;
                case 'accValue':
                    $node->value(Localized::string($a, $env));
                    break;
                case 'key':
                    foreach ([
                        0,
                        \MyPHP\UI\Key::SHIFT,
                        \MyPHP\UI\Key::COMMAND,
                        \MyPHP\UI\Key::OPTION,
                        \MyPHP\UI\Key::CONTROL,
                    ] as $mods) {
                        if ($c->shortcut($a[0], $mods)) {
                            if ($a[1](\KeyPress::of($mods)) === \KeyPressResult::ignored) {
                                $c->leaveShortcut();
                            } // as SwiftUI's .ignored: the key goes on
                            break;
                        }
                    }
                    break;
                case 'shortcut':
                    if ($c->shortcut($a[0], $a[1])) {
                        $this->shortcut();
                    }
                    break;
                case 'appear':
                case 'disappear':
                case 'receive':
                case 'task':
                    $life[] = [$kind, $a];
                    break;
            }
        }
        if (isset($life)) {
            Lifecycle::note($c, $node, $life);
        } elseif (isset($c->runtime->lifecycles[$node->id])) {
            $c->runtime->lifecycles[$node->id]->cancelReceivers();
        }
    }

    /** What the view's keyboardShortcut does: a button's action. */
    protected function shortcut(): void {}

    /** Renders $content, views, reactive closures, arrays of them and nulls, into $c. @param iterable<View|Closure|array|null>|View|Closure|null $content */
    public static function renderAll(Context $c, Env $env, iterable|View|Closure|null $content): void
    {
        if ($content === null) {
            return;
        }
        if ($content instanceof Closure) {
            new Computed($content)->render($c, $env);
            return;
        }
        if ($content instanceof View) {
            self::renderKept($c, $env, $content);
            return;
        }
        foreach ($content as $v) {
            if ($v === null || $v === false) {
                continue;
            }
            if ($v instanceof Closure) {
                new Computed($v)->render($c, $env);
                continue;
            }
            if (is_array($v) || $v instanceof \Traversable) {
                self::renderAll($c, $env, $v);
                continue;
            }
            if (!$v instanceof View) {
                throw new \TypeError(
                    'a view\'s content holds views, closures, arrays of them and null, not ' . get_debug_type($v),
                );
            }
            self::renderKept($c, $env, $v);
        }
    }

    /** The fewest views a stack told by value holds for it to be kept: under it, telling and keeping cost about what building does. */
    private const KEPT_FROM = 8;

    /** What a stack kept by value is built with Observer::run() for: nothing it reads by name, its value being compared instead (ViewKey). */
    private static ?Closure $readsNothing = null;

    /**
     * Renders $v, a stack whose value is the frame before's kept as it was
     * built (SwiftUI's diff of view values): the closure that made it ran
     * again, but its subtree is not built, laid out or painted again while
     * its value (ViewKey), its environment and the states it reads stay.
     */
    private static function renderKept(Context $c, Env $env, View $v): void
    {
        $rt = $c->runtime;
        if (
            $rt !== null
            && $v->identity === null
            && ($v instanceof Stack || $v instanceof ZStack)
            && ($key = ViewKey::of($v, $rt->frameNumber)) !== null
            && $key[1] >= self::KEPT_FROM
        ) {
            $c->reactiveMemo(
                '__value_' . $c->upcomingId(),
                $env,
                static function () use ($c, $env, $v): void {
                    $v->render($c, $env);
                },
                self::$readsNothing ??= static fn() => null,
                $key[0],
            );
            return;
        }
        $v->render($c, $env);
    }
}
