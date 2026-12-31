# charts

Generated for MyPHP 2.3.15. Do not edit generated declarations. `D\` = `MyPHP\UI\Declarative\`; global functions/enums need no import. `&` requires a variable/property. Class method types use their source namespace/imports. Read [verified usage notes](../usage.md) for behavior and test the real app.

Global aliases: `AxisMarks` = `MyPHP\UI\Declarative\AxisMarks`, `MarkDimension` = `MyPHP\UI\Declarative\MarkDimension`, `PlottableValue` = `MyPHP\UI\Declarative\PlottableValue`, `StrokeStyle` = `MyPHP\UI\Declarative\StrokeStyle`.

## Global functions (`src/UI/Declarative/declarations.php`)
- `function Chart(?iterable $data = null): D\Chart;`
- `function BarMark( mixed $x = null, mixed $y = null, mixed $yStart = null, mixed $yEnd = null, ?float $width = null, ): D\ChartMark;` — A bar from 0 (or $yStart) to $y at $x, stacked on the bars of its category before it.
- `function LineMark(mixed $x, mixed $y, mixed $series = null): D\ChartMark;` — A point of a line through the marks of its series ($series, or its foregroundStyle(by:)), in the order of x.
- `function AreaMark( mixed $x, mixed $y = null, mixed $yStart = null, mixed $yEnd = null, MarkStackingMethod $stacking = MarkStackingMethod::standard, ): D\ChartMark;` — A point of an area under the marks of its series, stacked on the series before it as $stacking says (standard by default).
- `function PointMark(mixed $x, mixed $y): D\ChartMark;` — A dot at $x, $y: of a scatter plot, or the point a selection is on.
- `function RuleMark(mixed $x = null, mixed $y = null): D\ChartMark;` — A line across the plot: at $x, from top to bottom; or at $y, from side to side.
- `function SectorMark( mixed $angle, ?D\MarkDimension $innerRadius = null, ?D\MarkDimension $outerRadius = null, float $angularInset = 0, ): D\ChartMark;` — A sector of a pie, as large as its $angle's share of all; a donut's with an $innerRadius; $angularInset points between sectors.

## View modifiers (`src/UI/Declarative/View.php`)
- `public function foregroundStyle(\Color|ColorValue|LinearGradientView|RadialGradientView|AngularGradientView $color): static;` — A foreground color or a gradient across the text or filled shape.

## `MyPHP\UI\Declarative\Chart` (`src/UI/Declarative/Chart.php:27`)
- `public function __invoke(Closure|ChartMark|array|null ...$content): static;` — The marks: of each item, fn($item) => mark (or a list of them); or the marks themselves, and lists of them.
- `public function chartAngleSelection(mixed &$value): static;` — The value along a pie's sectors the pointer is over (their sum's share at its angle), null once it leaves, as Swift Charts' chartAngleSelection(value:).
- `public function chartForegroundStyleScale(array $styles): static;` — The color of each series, by its name, as Swift Charts' chartForegroundStyleScale. @param array<string, \Color|ColorValue> $styles
- `public function chartLegend(\Visibility $visibility): static;` — Whether the legend of the series shows, below the plot.
- `public function chartXAxis(AxisMarks $marks): static;`
- `public function chartXScale(array $domain): static;`
- `public function chartXSelection(mixed &$value): static;` — The x of the marks the pointer is over, null once it leaves, as Swift Charts' chartXSelection(value:); the arrows move it while the chart has the focus.
- `public function chartYAxis(AxisMarks $marks): static;`
- `public function chartYScale(array $domain): static;`

## `MyPHP\UI\Declarative\PlottableValue` (`src/UI/Declarative/PlottableValue.php:13`)
- `public static function value(string $label, string|int|float|\DateTimeInterface $value): self;`

## `MyPHP\UI\Declarative\AxisMarks` (`src/UI/Declarative/AxisMarks.php:14`)
- `public function __construct( public readonly ?\AxisMarkPosition $position = null, public readonly ?int $desiredCount = null, public readonly ?array $values = null, public readonly ?Closure $format = null, );`

## `MyPHP\UI\Declarative\MarkDimension` (`src/UI/Declarative/MarkDimension.php:8`)
A radius of a SectorMark, as Swift Charts' MarkDimension: a ratio of the pie's radius, the radius less an inset, or fixed points.
- `public static function fixed(float $points): self;`
- `public static function inset(float $points): self;`
- `public static function ratio(float $ratio): self;`

## `MyPHP\UI\Declarative\StrokeStyle` (`src/UI/Declarative/StrokeStyle.php:8`)
How a line is stroked, as SwiftUI's StrokeStyle: its width, and the dashes and gaps along it in points ([7, 10]: 7 on, 10 off; an odd count repeats, as SwiftUI's).
- `public function __construct( public readonly float $lineWidth = 1, \CGLineCap|array $lineCap = \CGLineCap::butt, public readonly \CGLineJoin $lineJoin = \CGLineJoin::miter, public readonly float $miterLimit = 10, array $dash = [], public readonly float $dashPhase = 0, );`

## Referenced enum cases
- `AxisMarkPosition`: automatic, leading, trailing
- `CGLineCap`: butt, round, square
- `CGLineJoin`: miter, round, bevel
- `Color`: primary, secondary, accentColor, background, separator, systemBackground, secondarySystemBackground, systemGroupedBackground, secondarySystemGroupedBackground, tertiarySystemBackground, tertiarySystemGroupedBackground, label, secondaryLabel, link, systemGray, systemGray2, systemGray3, systemGray4, systemGray5, systemGray6, red, orange, yellow, green, mint, teal, cyan, blue, indigo, purple, pink, brown, gray, white, black, clear, labelColor, secondaryLabelColor, tertiaryLabelColor, quaternaryLabelColor, quinaryLabelColor, textColor, placeholderTextColor, selectedTextColor, textBackgroundColor, selectedTextBackgroundColor, keyboardFocusIndicatorColor, unemphasizedSelectedTextColor, unemphasizedSelectedTextBackgroundColor, linkColor, separatorColor, selectedContentBackgroundColor, unemphasizedSelectedContentBackgroundColor, selectedMenuItemTextColor, gridColor, headerTextColor, controlAccentColor, controlColor, controlBackgroundColor, controlTextColor, disabledControlTextColor, selectedControlColor, selectedControlTextColor, alternateSelectedControlTextColor, windowBackgroundColor, windowFrameTextColor, underPageBackgroundColor, findHighlightColor, highlightColor, shadowColor, systemFillColor, secondarySystemFillColor, tertiarySystemFillColor, quaternarySystemFillColor, quinarySystemFillColor
- `MarkStackingMethod`: standard, normalized, center, unstacked
- `Visibility`: automatic, visible, hidden
