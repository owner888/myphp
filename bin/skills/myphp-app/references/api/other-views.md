# other-views

Generated for MyPHP 1.220.0. Do not edit generated declarations. `D\` = `MyPHP\UI\Declarative\`; global functions/enums need no import. `&` requires a variable/property. Class method types use their source namespace/imports. Read [verified usage notes](../usage.md) for behavior and test the real app.

## Global functions (`src/UI/Declarative/declarations.php`)
- `function Accordion(mixed &$selection = D\Accordion::UNBOUND, bool $exclusive = true): D\Accordion;` — An accordion of DisclosureGroups in a bordered box, optionally keeping only one open at a time ($exclusive).
- `function AngularGradient( array $colors = [], UnitPoint $center = UnitPoint::center, float $angle = 90, array $stops = [], ): D\AngularGradientView;` — A conic (angular) gradient view: AngularGradient(colors: [Color::red, Color::blue, Color::red], center: UnitPoint::center).
- `function AsyncImage( ?string $url, float $scale = 1.0, ?Closure $content = null, ?Closure $placeholder = null, ): D\AsyncImage;` — A picture loaded from $url over HTTP(S) in a fiber and cached in memory: AsyncImage('https://…').
- `function Avatar(string $name, ?UIImage $image = null): D\Control;` — A circle of a person's $image, or their initials on a color of their name: Avatar('Ada Lovelace').
- `function Canvas(Closure $renderer): D\Canvas;` — What $renderer draws in a GraphicsContext of the size it is given, as SwiftUI's Canvas; it takes the room.
- `function CanvasBoard( array $strokes = [], array $shapes = [], array $liveStroke = [], ?array $liveShape = null, int $liveColor = 0x2563eb, float $liveWidth = 3.0, bool $showGrid = true, ): D\CanvasBoard;` — GPU-drawn vector canvas board (dot grid, freehand strokes, arrows, and rounded boxes).
- `function Capsule(): D\Shape;`
- `function Circle(): D\Shape;`
- `function CodeEditor(MyPHP\UI\Editor\State $state): D\Representable;` — MyPHP's code editor of $state (MyPHP\UI\Editor\State): its buffer edited, highlighted, completed and diagnosed as $state says; it takes the room.
- `function Color(Color|D\ColorValue $color): D\ColorView;` — A color as a view, filling its room: Color(Color::blue), Color(Color::rgb(0x336699)).
- `function ControlGroup(string $title = ''): D\ControlGroup;` — ControlGroup, as SwiftUI's: groups related controls in a compact bar.
- `function CubicKeyframe(float $to, float $duration): D\Keyframe;` — To $to over $duration seconds along a smooth curve through the keyframes on either side.
- `function DiffView(MyPHP\UI\Editor\DiffState $diff): D\Representable;` — The diff of $diff (MyPHP\UI\Editor\DiffState): split or unified, as it says, editing its buffer; it takes the room.
- `function DragGesture(float $minimumDistance = 10): D\DragGesture;` — A drag of the pointer on the view, of $minimumDistance points at least, as SwiftUI's DragGesture.
- `function EditableText(string &$text): D\Control;` — $text shown as text the user edits in place, as a file's name in Finder: a double click or Enter edits it, Enter keeps it, Escape goes back: EditableText(text: $this->name).
- `function Ellipse(): D\Shape;`
- `function EmptyView(): D\Group;` — An invisible view taking no room, as SwiftUI's EmptyView.
- `function FlowLayout( float $spacing = 8, ?float $lineSpacing = null, HorizontalAlignment $alignment = HorizontalAlignment::leading, ): D\FlowLayout;` — FlowLayout: lays out views horizontally and wraps onto new lines when full.
- `function GlassEffectContainer(?float $spacing = null): D\Stack;` — GlassEffectContainer, as SwiftUI's on iOS 26: groups liquid glass views.
- `function KeyframeAnimator( array|object|float|int $initialValue, Closure $content, array|Closure $keyframes, mixed $trigger = D\KeyframeAnimator::UNSET, bool $repeating = false, ): D\KeyframeAnimator;`
- `function KeyframeTrack(string $property = ''): D\KeyframeTrack;` — The keyframes of the value at $property of a KeyframeAnimator's value: KeyframeTrack('scale')( LinearKeyframe(1.2, duration: 0.2), … ).
- `function LazyHStack(VerticalAlignment $alignment = VerticalAlignment::center, float $spacing = 8): D\LazyHStack;` — Views laid out horizontally in a ScrollView(Axis::horizontal): LazyHStack(spacing: 12)( … ).
- `function LazyVStack(HorizontalAlignment $alignment = HorizontalAlignment::center, float $spacing = 8): D\LazyVStack;` — Its views one under another, only those in view built, in a ScrollView: ScrollView()( LazyVStack(spacing: 16)( Each(…) ) ).
- `function LinePlot(array $x, array $y): D\ChartMark;`
- `function LinearGradient( array $colors = [], UnitPoint $startPoint = UnitPoint::top, UnitPoint $endPoint = UnitPoint::bottom, ?float $angle = null, array $stops = [], ): D\LinearGradientView;` — A linear gradient view: LinearGradient(colors: [Color::blue, Color::purple], startPoint: UnitPoint::topLeading, endPoint: UnitPoint::bottomTrailing).
- `function LinearKeyframe(float $to, float $duration, UnitCurve $timingCurve = UnitCurve::linear): D\Keyframe;` — To $to over $duration seconds at an even pace, or along $timingCurve.
- `function MagnifyGesture(float $minimumScaleDelta = 0.01): D\MagnifyGesture;` — A pinch-to-zoom magnification gesture, as SwiftUI's MagnifyGesture.
- `function Markdown(string $text, ?MyPHP\UI\Markdown\Options $options = null, bool $streaming = false): D\Representable;`
- `function MoveKeyframe(float $to): D\Keyframe;` — To $to at once.
- `function NoiseTexture(string $kind = 'grain', float $opacity = 1.0): D\View;` — Tiled periodic noise texture surface (grain, sand, denim, tweed), FFI-accelerated when available.
- `function OutlineGroup( iterable $data, string|Closure $children = 'children', string|Closure|null $id = null, ): D\OutlineGroup;` — OutlineGroup, as SwiftUI's: recursively renders tree data with DisclosureGroups. @param iterable<mixed> $data
- `function PhotosPicker( string $title, mixed &$selection, ?int $maxSelectionCount = null, array $matching = ['jpg', 'jpeg', 'png', 'heic', 'webp'], ?string $systemImage = 'photo.on.rectangle', ?D\View $label = null, ?int $maxDimension = null, ?float $quality = null, ): D\PhotosPicker;` — A button that opens the system photo picker and stores the chosen path(s) in $selection: PhotosPicker('Select Photo', selection: $this->photo).
- `function QuickLookView(string $path): D\Representable;`
- `function RadialGradient( array $colors = [], UnitPoint $center = UnitPoint::center, float $startRadius = 0, float $endRadius = 0, array $stops = [], ): D\RadialGradientView;` — A radial gradient view: RadialGradient(colors: [Color::blue, Color::black], center: UnitPoint::center, startRadius: 0, endRadius: 200).
- `function Rectangle(): D\Shape;`
- `function Representable(Closure $make, bool $fills = false): D\Representable;` — SwiftUI's NSViewRepresentable: the node $make builds into the context, a plugin's view, among the declarative views.
- `function RotateGesture(float $minimumAngleDelta = 1.0): D\RotateGesture;` — A two-finger rotation gesture, as SwiftUI's RotateGesture.
- `function RoundedRectangle(float $cornerRadius): D\Shape;`
- `function SceneView( MyPHP\Plugins\Scene\Scene $scene, bool $orbitControls = true, ?Closure $onUpdate = null, ?Closure $onPick = null, ?Closure $overlay = null, int $canvasWidth = 800, int $canvasHeight = 600, ): D\Representable;` — A 3D scene of the Scene plugin, taking the room it is given, as SwiftUI's SceneView(scene:).
- `function ScrollViewReader(Closure $content): D\ScrollViewReader;` — ScrollViewReader, as SwiftUI's: the view $content makes, whose ScrollViewProxy scrolls the ListView inside: $proxy->scrollTo($id).
- `function ShareLink( string $item, string $title = 'Share', ?string $systemImage = 'square.and.arrow.up', ?D\View $label = null, ): D\ShareLink;` — A button that shares an item/URL: ShareLink('https://myphp.ai', title: 'Share').
- `function SpringKeyframe(float $to, float $duration = 0.5, ?MyPHP\UI\Animation $spring = null): D\Keyframe;` — To $to on a spring, for $duration seconds.
- `function SpriteView(MyPHP\Plugins\Game\Game $scene, ?Closure $overlay = null): D\Representable;` — A game of the Game plugin, its scene, taking the room it is given, as SwiftUI's SpriteView(scene:).
- `function String(string $localized, ?string $locale = null, mixed ...$placeholders): string;`
- `function TabAction( string $title, Closure $action, SVG|UIImage|null $image = null, ?string $systemImage = null, ?TabRole $role = TabRole::prominentInline, float $imageSize = 24, bool $showsBackground = false, ): D\Tab;`
- `function TerminalView(MyPHP\Plugins\Terminal\Terminal $terminal): D\Representable;` — A terminal of the Terminal plugin, taking the room it is given.
- `function TimelineView(bool $paused = false, array|Closure|null $explicit = null): D\TimelineView;`
- `function Toast(string $title, ?string $systemImage = null, ?string $subtitle = null): D\Toast;` — Floating Toast notification pill (SF symbol badge + title + optional subtitle).
- `function UpdateCapsule( string $version, string $status = 'available', float $progress = 0.0, ?Closure $onAction = null, mixed $tint = null, ?string $actionTitle = null, int $size = 0, ?string $store = null, mixed &$automaticUpdates = D\UpdateCapsule::UNBOUND, ): D\View;`
- `function VideoPlayer(MyPHP\UI\MediaPlayerState|MyPHP\Media\MobilePlayer $player, ?MyPHP\UI\MediaPlayerOptions $options = null): D\Representable;` — A film and its controls, taking the room it is given, as SwiftUI's VideoPlayer(player:).
- `function ViewThatFits(?Axis $in = null): D\ViewThatFits;` — ViewThatFits, as SwiftUI's: renders the first candidate view that fits the available space.
- `function WindowDragGesture(): WindowDragGesture;`
- `function ZoomableView(float $minScale = 1.0, float $maxScale = 4.0): D\ZoomableView;` — A zoomable, pannable container (double-tap to zoom in/out, drag to pan), as Flutter's InteractiveViewer.
- `function withAnimation(Closure|MyPHP\UI\Animation|null $animation, ?Closure $body = null): mixed;` — Runs $body, the views animating what it changes with $animation (Animation::default() when not given; null: at once), as SwiftUI's withAnimation.

## `MyPHP\UI\Declarative\Accordion` (`src/UI/Declarative/Accordion.php:15`)
- `public function __invoke(View|array|null ...$content): static;`

## `MyPHP\UI\Declarative\AngularGradientView` (`src/UI/Declarative/AngularGradientView.php:10`)
AngularGradient, as SwiftUI's: fills its room with a conic gradient around $center.
- `public function toGradient(Env $env): ConicGradient;`

## `MyPHP\UI\Declarative\AsyncImage` (`src/UI/Declarative/AsyncImage.php:16`)
- `public function aspectRatio(\ContentMode $contentMode = \ContentMode::fit): static;`
- `public static function clearCache(): void;` — Clears the in-memory image cache.
- `public function resizable(): static;`
- `public function scaledToFill(): static;`
- `public function scaledToFit(): static;`

## `MyPHP\UI\Declarative\CanvasBoard` (`src/UI/Declarative/CanvasBoard.php:15`)
GPU-drawn vector canvas board (dot grid, freehand strokes, arrows, and rounded boxes).
- `public function showGrid(bool $visible = true): static;`

## `MyPHP\UI\Declarative\ControlGroup` (`src/UI/Declarative/ControlGroup.php:14`)
ControlGroup, as SwiftUI's: groups related controls visually in a compact horizontal bar.
- `public function __invoke(View|Closure|array|null ...$content): static;`

## `MyPHP\UI\Declarative\DragGesture` (`src/UI/Declarative/DragGesture.php:17`)
- `public function onChanged(Closure $action): static;`
- `public function onEnded(Closure $action): static;`

## `MyPHP\UI\Declarative\FlowLayout` (`src/UI/Declarative/FlowLayout.php:15`)
FlowLayout, a wrapping horizontal container for tags, chips and filters: lays out its children left-to-right with $spacing and wraps onto new rows with $lineSpacing when a row is full.
- `public function __invoke(View|Closure|array|null ...$content): static;`

## `MyPHP\UI\Declarative\KeyframeTrack` (`src/UI/Declarative/KeyframeTrack.php:12`)
- `public function __invoke(Keyframe ...$keyframes): static;`
- `public function duration(): float;` — How long its keyframes take, in seconds.
- `public function value(float $from, float $time): float;` — Its value at $time seconds, from $from.

## `MyPHP\UI\Declarative\LazyHStack` (`src/UI/Declarative/LazyHStack.php:11`)
LazyHStack, as SwiftUI's: views laid out horizontally in a ScrollView(Axis::horizontal).
- `public function __invoke(View|Closure|array|null ...$content): static;`

## `MyPHP\UI\Declarative\LazyVStack` (`src/UI/Declarative/LazyVStack.php:19`)
- `public function __invoke(View|Closure|array|null ...$content): static;`

## `MyPHP\UI\Declarative\LinearGradientView` (`src/UI/Declarative/LinearGradientView.php:14`)
- `public function toGradient(Env $env): LinearGradient;`

## `MyPHP\UI\Declarative\MagnifyGesture` (`src/UI/Declarative/MagnifyGesture.php:13`)
MagnifyGesture, as SwiftUI's: tracks pinch-to-zoom / magnification changes; onChanged and onEnded receive a MagnifyGestureValue ($v->magnification).
- `public function onChanged(Closure $action): static;`
- `public function onEnded(Closure $action): static;`

## `MyPHP\UI\Declarative\OutlineGroup` (`src/UI/Declarative/OutlineGroup.php:15`)
OutlineGroup, as SwiftUI's: recursively renders tree-structured data whose child items live at key/property $children, using DisclosureGroup for branches and the row closure for leaves.
- `public function __invoke(Closure $content): static;`

## `MyPHP\UI\Declarative\RadialGradientView` (`src/UI/Declarative/RadialGradientView.php:10`)
RadialGradient, as SwiftUI's: fills its room with a radial gradient from $center out to $endRadius.
- `public function toGradient(Env $env): RadialGradient;`

## `MyPHP\UI\Declarative\RotateGesture` (`src/UI/Declarative/RotateGesture.php:13`)
RotateGesture, as SwiftUI's: tracks two-finger rotation changes; onChanged and onEnded receive a RotateGestureValue ($v->rotation in degrees).
- `public function onChanged(Closure $action): static;`
- `public function onEnded(Closure $action): static;`

## `MyPHP\UI\Declarative\Shape` (`src/UI/Declarative/Shape.php:13`)
A shape, as SwiftUI's: a view that fills the room it is given with its foreground color, or ->fill(), ->stroke(); and what clipShape() clips to.
- `public function fill(\Color|ColorValue|LinearGradientView|\MyPHP\UI\LinearGradient $color): static;`
- `public function stroke( \Color|ColorValue|LinearGradientView|\MyPHP\UI\LinearGradient|\MyPHP\UI\ConicGradient $color, float $lineWidth = 1, ?StrokeStyle $style = null, ): static;` — Outlines it $lineWidth wide, or as $style says: dashed, with dashes.

## `MyPHP\UI\Declarative\TimelineView` (`src/UI/Declarative/TimelineView.php:17`)
- `public function __invoke(Closure $content): static;`

## `MyPHP\UI\Declarative\ViewThatFits` (`src/UI/Declarative/ViewThatFits.php:15`)
ViewThatFits, as SwiftUI's: evaluates its candidate views in order and displays the first one whose ideal width/height fits within the container, or the last candidate if none fit.
- `public function __invoke(View|Closure|array|null ...$content): static;`

## `MyPHP\UI\Declarative\ZoomableView` (`src/UI/Declarative/ZoomableView.php:15`)
ZoomableView (Flutter's InteractiveViewer / SwiftUI zoomable image container): wraps content with double-tap to toggle zoom ($minScale..$maxScale) and pan dragging while zoomed in.
- `public function __invoke(View|Closure|array|null ...$content): static;`

## Referenced enum cases
- `Axis`: horizontal, vertical
- `Color`: primary, secondary, accentColor, background, separator, systemBackground, secondarySystemBackground, systemGroupedBackground, secondarySystemGroupedBackground, tertiarySystemBackground, tertiarySystemGroupedBackground, label, secondaryLabel, link, systemGray, systemGray2, systemGray3, systemGray4, systemGray5, systemGray6, red, orange, yellow, green, mint, teal, cyan, blue, indigo, purple, pink, brown, gray, white, black, clear, labelColor, secondaryLabelColor, tertiaryLabelColor, quaternaryLabelColor, quinaryLabelColor, textColor, placeholderTextColor, selectedTextColor, textBackgroundColor, selectedTextBackgroundColor, keyboardFocusIndicatorColor, unemphasizedSelectedTextColor, unemphasizedSelectedTextBackgroundColor, linkColor, separatorColor, selectedContentBackgroundColor, unemphasizedSelectedContentBackgroundColor, selectedMenuItemTextColor, gridColor, headerTextColor, controlAccentColor, controlColor, controlBackgroundColor, controlTextColor, disabledControlTextColor, selectedControlColor, selectedControlTextColor, alternateSelectedControlTextColor, windowBackgroundColor, windowFrameTextColor, underPageBackgroundColor, findHighlightColor, highlightColor, shadowColor, systemFillColor, secondarySystemFillColor, tertiarySystemFillColor, quaternarySystemFillColor, quinarySystemFillColor
- `ContentMode`: fit, fill
- `HorizontalAlignment`: leading, center, trailing
- `TabRole`: search, prominent, prominentInline
- `UnitCurve`: linear, easeIn, easeOut, easeInOut
- `UnitPoint`: top, center, bottom, leading, trailing, topLeading, topTrailing, bottomLeading, bottomTrailing
- `VerticalAlignment`: top, center, bottom, firstTextBaseline, lastTextBaseline
