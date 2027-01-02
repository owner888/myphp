# layout

Generated for MyPHP 2.4.8. Do not edit generated declarations. `D\` = `MyPHP\UI\Declarative\`; global functions/enums need no import. `&` requires a variable/property. Class method types use their source namespace/imports. Read [verified usage notes](../usage.md) for behavior and test the real app.

Global aliases: `Animation` = `MyPHP\UI\Animation`, `AnyTransition` = `MyPHP\UI\Declarative\AnyTransition`, `AsyncImagePhase` = `MyPHP\UI\Declarative\AsyncImagePhase`, `GeometryProxy` = `MyPHP\UI\Declarative\GeometryProxy`, `GraphicsContext` = `MyPHP\UI\Declarative\GraphicsContext`, `GridItem` = `MyPHP\UI\Declarative\GridItem`.

## Global functions (`src/UI/Declarative/declarations.php`)
- `function VStack(HorizontalAlignment $alignment = HorizontalAlignment::center, ?float $spacing = null): D\Stack;` — The views down a column: VStack(spacing: 12)( Text('a'), Text('b') ).
- `function HStack(VerticalAlignment $alignment = VerticalAlignment::center, ?float $spacing = null): D\Stack;` — The views across a row: HStack(spacing: 8)( Text('a'), Spacer(), Button(…) ).
- `function ZStack(Alignment $alignment = Alignment::center): D\ZStack;` — The views one over the other: ZStack(alignment: Alignment::bottomTrailing)( Color(…), Text('badge') ).
- `function Spacer(?float $minLength = null): D\Spacer;`
- `function Divider(): D\Divider;`
- `function Group(): D\Group;`
- `function GroupBox(string $title = ''): D\GroupBox;` — SwiftUI's GroupBox: GroupBox('Files')( … ), its views in a rounded box, its title above.
- `function GeometryReader(Closure $content): D\GeometryReader;` — GeometryReader, as SwiftUI's: the view $content makes of the room it is given (GeometryProxy), which it takes.
- `function ScrollView(Axis $axes = Axis::vertical): D\ScrollView;` — SwiftUI's ScrollView: ScrollView()( … ), across with ScrollView(Axis::horizontal).
- `function LazyVGrid(array $columns, float $spacing = 8, mixed &$selection = D\LazyVGrid::UNBOUND): D\LazyVGrid;` — Cells in as many columns as fit, row by row: LazyVGrid(columns: [GridItem::adaptive(minimum: 132)], spacing: 12)( … ). @param list<D\GridItem> $columns
- `function LazyHGrid(array $rows, float $spacing = 8): D\LazyHGrid;` — Views arranged in rows across columns: LazyHGrid(rows: [GridItem::fixed(60)], spacing: 12)( … ). @param list<D\GridItem> $rows
- `function Grid( Alignment $alignment = Alignment::center, float $horizontalSpacing = 8, float $verticalSpacing = 8, ): D\Grid;` — A 2D grid of GridRows: Grid(alignment: Alignment::leading, horizontalSpacing: 12, verticalSpacing: 8)( GridRow()( … ), … ).
- `function GridRow(?VerticalAlignment $alignment = null): D\GridRow;` — A row of cells in a 2D Grid: GridRow()( Text('Label'), Text('Value') ).
- `function HSplitView(): D\HSplitView;` — HSplitView, as SwiftUI's on macOS: its views side by side, dividers the user drags between them; a pane starts frame(idealWidth:) wide.
- `function VSplitView(): D\VSplitView;` — VSplitView, as SwiftUI's on macOS: its views one above the other, dividers the user drags between them; a pane starts frame(idealHeight:) high.
- `function Text(string|array $text = '', array $args = [], ?string $verbatim = null, mixed ...$placeholders): D\Text;`
- `function Image(UIImage|SVG|null $image = null, ?string $file = null, ?string $systemName = null): D\ImageView;` — A picture: Image($image), Image(file: 'photo.jpg'), Image(systemName: 'star.fill').
- `function AsyncImage( ?string $url, float $scale = 1.0, ?Closure $content = null, ?Closure $placeholder = null, ?Closure $phase = null, ): D\AsyncImage;` — A picture loaded from $url over HTTP(S) in a fiber, cached in memory and on disk: AsyncImage('https://…').
- `function Label(string|D\Text $title, ?string $systemImage = null, SVG|UIImage|null $image = null): D\Label;` — SwiftUI's Label: Label('Inbox', systemImage: 'tray'); a Text for a title that is no key, Label(Text(verbatim: $file->name), systemImage: 'doc').
- `function Canvas(Closure $renderer): D\Canvas;` — What $renderer draws in a GraphicsContext of the size it is given, as SwiftUI's Canvas; it takes the room.
- `function UnevenRoundedRectangle( float $topLeadingRadius = 0, float $bottomLeadingRadius = 0, float $bottomTrailingRadius = 0, float $topTrailingRadius = 0, ): D\Shape;` — The corners run down the leading edge, then up the trailing edge.

## View modifiers (`src/UI/Declarative/View.php`)
- `public function frame( ?float $width = null, ?float $height = null, ?float $minWidth = null, ?float $maxWidth = null, ?float $minHeight = null, ?float $maxHeight = null, \Alignment $alignment = \Alignment::center, ?float $idealWidth = null, ?float $idealHeight = null, ): static;` — A size, or bounds (maxWidth: INF fills the room), the content placed in it by $alignment.
- `public function padding(\Edge|float|null $edges = null, ?float $length = null): static;` — Room around the content: padding() is the platform's 16 points all round, padding(8) 8 all round, padding(\Edge::horizontal, 20) on those edges.
- `public function background( \Color|ColorValue|LinearGradientView|RadialGradientView|AngularGradientView|\MyPHP\UI\LinearGradient|\MyPHP\UI\RadialGradient|\MyPHP\UI\ConicGradient|View $color, \Alignment $alignment = \Alignment::center, ?\Edge $ignoresSafeAreaEdges = \Edge::all, ): static;`
- `public function foregroundStyle(\Color|ColorValue|LinearGradientView|RadialGradientView|AngularGradientView $color): static;` — A foreground color or a gradient across the text or filled shape.
- `public function font(\Font|FontSpec $font): static;` — The font of the text inside: a text style (Font::title…) or Font::system(size, weight).
- `public function fontWeight(\Weight $weight): static;`
- `public function lineLimit(?int $n, bool $reservesSpace = false): static;`
- `public function lineSpacing(float $lineSpacing): static;`
- `public function kerning(float $kerning): static;`
- `public function minimumScaleFactor(float $factor): static;`
- `public function truncationMode(\TruncationMode $mode): static;` — Which part of a single-line Text is elided, as SwiftUI's truncationMode.
- `public function fixedSize(bool $horizontal = true, bool $vertical = true): static;` — Fixes the view to its ideal size along the given axes, preventing truncation/compression, as SwiftUI's fixedSize.
- `public function opacity(float $opacity): static;`

## `MyPHP\UI\Declarative\Stack` (`src/UI/Declarative/Stack.php:16`)
- `public function __invoke(View|Closure|array|null ...$content): static;` — The views of the stack.

## `MyPHP\UI\Declarative\ZStack` (`src/UI/Declarative/ZStack.php:11`)
ZStack, as SwiftUI's: the views given one over the other, the first at the back, placed in the stack by $alignment.
- `public function __invoke(View|Closure|array|null ...$content): static;`

## `MyPHP\UI\Declarative\Group` (`src/UI/Declarative/Group.php:11`)
Group, as SwiftUI's: views together for the modifiers that flow down (font, foregroundStyle…), laid out by the stack around them.
- `public function __invoke(View|Closure|array|null ...$content): static;`
- `public function isLeading(): bool;`

## `MyPHP\UI\Declarative\GroupBox` (`src/UI/Declarative/GroupBox.php:11`)
GroupBox, as SwiftUI's: its views in a rounded box on the surface color, leading, its title above it; as wide as it is given.
- `public function __invoke(View|Closure|array|null ...$content): static;`

## `MyPHP\UI\Declarative\ScrollView` (`src/UI/Declarative/ScrollView.php:17`)
- `public function __invoke(View|Closure|array|null ...$content): static;`
- `public function defaultScrollAnchor(\UnitPoint $anchor): static;` — Where it starts, and stays as its content grows: UnitPoint::bottom, a chat's, as SwiftUI's defaultScrollAnchor.

## `MyPHP\UI\Declarative\LazyVGrid` (`src/UI/Declarative/LazyVGrid.php:20`)
- `public function __invoke(View|Closure|array|null ...$content): static;`
- `public function contextMenu(View|array|Closure|null ...$items): static;` — contextMenu(primaryAction: fn(array $ids) => …), what a double click or Return does to the items chosen; otherwise the view's menu.

## `MyPHP\UI\Declarative\LazyHGrid` (`src/UI/Declarative/LazyHGrid.php:11`)
LazyHGrid, as SwiftUI's: views arranged in rows of $rows GridItems across columns.
- `public function __invoke(View|Closure|array|null ...$content): static;`

## `MyPHP\UI\Declarative\Grid` (`src/UI/Declarative/Grid.php:14`)
Grid and GridRow, as SwiftUI's 2D Grid: rows of cells aligned across columns, with gridCellColumns($span) spanning several columns.
- `public function __invoke(View|Closure|array|null ...$content): static;`

## `MyPHP\UI\Declarative\GridRow` (`src/UI/Declarative/GridRow.php:11`)
A row of a 2D Grid, as SwiftUI's GridRow.
- `public function __invoke(View|Closure|array|null ...$cells): static;`

## `MyPHP\UI\Declarative\HSplitView` (`src/UI/Declarative/HSplitView.php:16`)
- `public function __invoke(View|Closure|array|null ...$content): static;`

## `MyPHP\UI\Declarative\VSplitView` (`src/UI/Declarative/VSplitView.php:16`)
- `public function __invoke(View|Closure|array|null ...$content): static;`

## `MyPHP\UI\Declarative\Text` (`src/UI/Declarative/Text.php:10`)
Text, as SwiftUI's Text: in the environment's font and color, wrapping at the room it is given.
- `public static function markdown(string $text): ?array;` — The spans of $text's inline Markdown, as SwiftUI's Text reads it: **bold**, *italic*, `code`, ~~struck~~; null when it has none.

## `MyPHP\UI\Declarative\ImageView` (`src/UI/Declarative/ImageView.php:14`)
- `public function aspectRatio(\ContentMode $contentMode = \ContentMode::fit): static;` — Sets the aspect ratio and content mode (.fit or .fill), as SwiftUI's aspectRatio(contentMode:).
- `public function resizable(\ImageResizingMode $resizingMode = \ImageResizingMode::stretch): static;` — Stretch into the available frame, or repeat a bitmap at its natural backing-pixel size with tile mode (SwiftUI Image.ResizingMode).
- `public function scaledToFill(): static;` — A resizable picture fills its room while keeping its aspect ratio, cropped where needed, as SwiftUI's scaledToFill.
- `public function scaledToFit(): static;` — A resizable picture keeps its aspect ratio: as large as fits both proposed dimensions, as SwiftUI's scaledToFit.

## `MyPHP\UI\Declarative\AsyncImage` (`src/UI/Declarative/AsyncImage.php:18`)
- `public function aspectRatio(\ContentMode $contentMode = \ContentMode::fit): static;`
- `public static function clearCache(): void;` — Clears the in-memory image cache. What is kept on disk shows again, and the server is asked anew.
- `public function resizable(): static;`
- `public function scaledToFill(): static;`
- `public function scaledToFit(): static;`

## `MyPHP\UI\Declarative\Shape` (`src/UI/Declarative/Shape.php:13`)
A shape, as SwiftUI's: a view that fills the room it is given with its foreground color, or ->fill(), ->stroke(); and what clipShape() clips to.
- `public function fill(\Color|ColorValue|LinearGradientView|\MyPHP\UI\LinearGradient $color): static;`
- `public function stroke( \Color|ColorValue|LinearGradientView|\MyPHP\UI\LinearGradient|\MyPHP\UI\ConicGradient $color, float $lineWidth = 1, ?StrokeStyle $style = null, ): static;` — Outlines it $lineWidth wide, or as $style says: dashed, with dashes.

## `MyPHP\UI\Declarative\GridItem` (`src/UI/Declarative/GridItem.php:15`)
- `public static function adaptive(float $minimum, ?float $maximum = null): self;`
- `public static function fixed(float $size): self;`
- `public static function flexible(float $minimum = 10, ?float $maximum = null): self;`

## `MyPHP\UI\Declarative\GeometryProxy` (`src/UI/Declarative/GeometryProxy.php:8`)
What a GeometryReader gives its content: its size, and the title bar's controls' room (Context::titleBar).
- `public function __construct( public readonly array $size, public readonly array $titleBar, );`

## `MyPHP\UI\Animation` (`src/UI/Animation.php:18`)
- `public function __construct(  public readonly float $duration = 0.0, public readonly ?Closure $ease = null,  public readonly SpringOptions $spring = new SpringOptions(),  public readonly float $delay = 0.0,  public readonly float $initialVelocity = 0.0, );`
- `public static function bouncy(): self;` — A spring with a visible bounce, as SwiftUI's bouncy.
- `public static function default(): self;` — SwiftUI's default animation, a smooth spring (withAnimation without one).
- `public function delay(float $seconds): self;` — This animation, after $seconds, as SwiftUI's .delay().
- `public static function easeIn(float $duration = 0.35): self;` — Easing in over $duration seconds, along SwiftUI's curve (0.42, 0, 1, 1).
- `public static function easeInOut(float $duration = 0.35): self;` — Easing in and out over $duration seconds, along SwiftUI's curve (a cubic Bézier of 0.42, 0, 0.58, 1).
- `public static function easeOut(float $duration = 0.35): self;` — Easing out over $duration seconds, along SwiftUI's curve (0, 0, 0.58, 1).
- `public static function interpolatingSpring( float $duration = SpringOptions::DEFAULT_DURATION, float $bounce = 0.0, float $initialVelocity = 0.0, ): self;` — A spring whose initial velocity is a rate of the change, as SwiftUI's interpolatingSpring(duration:bounce:initialVelocity:).
- `public static function linear(float $duration = 0.35): self;` — At an even pace over $duration seconds.
- `public static function smooth(): self;` — A spring that settles without bouncing, as SwiftUI's smooth; new Animation()'s.
- `public static function snappy(): self;` — A spring with a little bounce, as SwiftUI's snappy.
- `public static function spring(float $duration = SpringOptions::DEFAULT_DURATION, float $bounce = 0.0): self;` — A spring of $duration seconds (SwiftUI's perceptual duration) and $bounce, from 0 (none) to 1, as SwiftUI's spring(duration:bounce:).

## `MyPHP\UI\Declarative\AnyTransition` (`src/UI/Declarative/AnyTransition.php:14`)
- `public static function asymmetric(self $insertion, self $removal): self;` — One way in, another out.
- `public function combined(self $other): self;` — This and $other at once: moved, scaled and faded as both.
- `public static function identity(): self;` — None: it shows and goes at once.
- `public static function move(\Edge $edge, float $distance = 60): self;` — Moves in from beyond the $edge of its place and out that way, as far as $distance points.
- `public static function offset(float $x = 0, float $y = 0): self;` — Comes from and goes to $x, $y points off its place.
- `public static function opacity(): self;` — Fades in and out.
- `public static function scale(float $scale = 0.001): self;` — Grows from $scale and shrinks back to it, fading.
- `public static function slide(float $distance = 60): self;` — Comes from the leading side and goes to the trailing one.

## `MyPHP\UI\Declarative\AsyncImagePhase` (`src/UI/Declarative/AsyncImagePhase.php:8`)
The image request's current result. Both image and error are null in the empty phase.
- `public function retry(): void;` — MyPHP extension. Only restarts the failed request that produced this phase.

## `MyPHP\UI\Declarative\GraphicsContext` (`src/UI/Declarative/GraphicsContext.php:17`)
- `public function fill( Path $path, \Color|ColorValue|LinearGradientView|RadialGradientView|AngularGradientView $with, ): void;`
- `public function stroke( Path $path, \Color|ColorValue|LinearGradientView|RadialGradientView|AngularGradientView $with, float $lineWidth = 1, ?StrokeStyle $style = null, ): void;` — A StrokeStyle affects only this stroke, not another use of the same path.
- `public function withPainter(Closure $draw): void;` — Draws what $draw(Painter $p, array $box) paints, $box the canvas's in the window, as the engine's draw functions get theirs.

## Referenced enum cases
- `Alignment`: topLeading, top, topTrailing, leading, center, trailing, bottomLeading, bottom, bottomTrailing
- `Axis`: horizontal, vertical
- `Color`: primary, secondary, accentColor, background, separator, systemBackground, secondarySystemBackground, systemGroupedBackground, secondarySystemGroupedBackground, tertiarySystemBackground, tertiarySystemGroupedBackground, label, secondaryLabel, link, systemGray, systemGray2, systemGray3, systemGray4, systemGray5, systemGray6, red, orange, yellow, green, mint, teal, cyan, blue, indigo, purple, pink, brown, gray, white, black, clear, labelColor, secondaryLabelColor, tertiaryLabelColor, quaternaryLabelColor, quinaryLabelColor, textColor, placeholderTextColor, selectedTextColor, textBackgroundColor, selectedTextBackgroundColor, keyboardFocusIndicatorColor, unemphasizedSelectedTextColor, unemphasizedSelectedTextBackgroundColor, linkColor, separatorColor, selectedContentBackgroundColor, unemphasizedSelectedContentBackgroundColor, selectedMenuItemTextColor, gridColor, headerTextColor, controlAccentColor, controlColor, controlBackgroundColor, controlTextColor, disabledControlTextColor, selectedControlColor, selectedControlTextColor, alternateSelectedControlTextColor, windowBackgroundColor, windowFrameTextColor, underPageBackgroundColor, findHighlightColor, highlightColor, shadowColor, systemFillColor, secondarySystemFillColor, tertiarySystemFillColor, quaternarySystemFillColor, quinarySystemFillColor
- `ContentMode`: fit, fill
- `Edge`: all, horizontal, vertical, top, bottom, leading, trailing
- `Font`: largeTitle, title, title2, title3, headline, subheadline, body, callout, footnote, caption, caption2
- `HorizontalAlignment`: leading, center, trailing
- `ImageResizingMode`: stretch, tile
- `TruncationMode`: head, middle, tail
- `UnitPoint`: top, center, bottom, leading, trailing, topLeading, topTrailing, bottomLeading, bottomTrailing
- `VerticalAlignment`: top, center, bottom, firstTextBaseline, lastTextBaseline
- `Weight`: ultraLight, thin, light, regular, medium, semibold, bold, heavy, black
