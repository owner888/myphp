# lists

Generated for MyPHP 1.214.0. Do not edit generated declarations. `D\` = `MyPHP\UI\Declarative\`; global functions/enums need no import. `&` requires a variable/property. Class method types use their source namespace/imports. Read [verified usage notes](../usage.md) for behavior and test the real app.

Global aliases: `GridItem` = `MyPHP\UI\Declarative\GridItem`, `ScrollPosition` = `MyPHP\UI\Declarative\ScrollPosition`, `ScrollViewProxy` = `MyPHP\UI\Declarative\ScrollViewProxy`, `SortOrder` = `MyPHP\UI\SortOrder`.

## Global functions (`src/UI/Declarative/declarations.php`)
- `function ListView(array|int|D\RandomAccessCollection|null $items = null, string|Closure|null $id = null, mixed &$selection = null): D\ListView;`
- `function Each(iterable $items, string|Closure|null $id = null): D\Each;`
- `function Table(array|int $rows, string|Closure|null $id = null, mixed &$selection = D\Table::UNBOUND, mixed &$sortOrder = D\Table::UNBOUND): D\Table;`
- `function TableColumn(string $title, ?Closure $content = null, string|Closure|null $value = null): D\TableColumn;` — A column of a Table: its title and the view of each row, ->width(min:ideal:max:), ->alignment(); value: a key or fn($row), what it sorts by (and shows, without $content).
- `function ScrollView(Axis $axes = Axis::vertical): D\ScrollView;` — SwiftUI's ScrollView: ScrollView()( … ), across with ScrollView(Axis::horizontal).
- `function LazyVGrid(array $columns, float $spacing = 8, mixed &$selection = D\LazyVGrid::UNBOUND): D\LazyVGrid;` — Cells in as many columns as fit, row by row: LazyVGrid(columns: [GridItem::adaptive(minimum: 132)], spacing: 12)( … ). @param list<D\GridItem> $columns
- `function LazyHGrid(array $rows, float $spacing = 8): D\LazyHGrid;` — Views arranged in rows across columns: LazyHGrid(rows: [GridItem::fixed(60)], spacing: 12)( … ). @param list<D\GridItem> $rows
- `function Grid(Alignment $alignment = Alignment::center, float $horizontalSpacing = 8, float $verticalSpacing = 8): D\Grid;` — A 2D grid of GridRows: Grid(alignment: Alignment::leading, horizontalSpacing: 12, verticalSpacing: 8)( GridRow()( … ), … ).
- `function GridRow(?VerticalAlignment $alignment = null): D\GridRow;` — A row of cells in a 2D Grid: GridRow()( Text('Label'), Text('Value') ).
- `function DisclosureGroup(string $title, ?bool &$isExpanded = null): D\DisclosureGroup;` — Its content shown while expanded, bound to $isExpanded or kept by itself: DisclosureGroup('Advanced')( … ).
- `function Menu(string $title, ?string $systemImage = null, ?D\View $label = null): D\Menu;` — A button opening a menu of its content: Menu('Sort')( Button('Name', action: …), Divider(), Toggle('Reverse', isOn: …) ).
- `function ContentUnavailableView(string $title, ?string $systemImage = null, string $description = ''): D\ContentUnavailableView;` — An empty-state placeholder view: ContentUnavailableView('No Mail', systemImage: 'tray', description: 'New messages you receive will appear here.').

## View modifiers (`src/UI/Declarative/View.php`)
- `public function listStyle(\ListStyle $style): static;` — How the rows of the ListView inside draw: ListStyle::plain, rows of their content's height without separators, as SwiftUI's listStyle(.plain) on macOS.
- `public function listRowInsets(?\EdgeInsets $insets = null): static;` — The row's insets in a ListView or Form in place of the cell's padding (11 by 16), as SwiftUI's listRowInsets; null for the cell's.
- `public function listRowBackground(?View $view): static;` — The row's background in a ListView or Form, under its content, as large as the row, as SwiftUI's listRowBackground; null for the cell's.
- `public function listRowSeparator(\Visibility $visibility, \Edge $edges = \Edge::all): static;` — Hides the row's separators in a ListView or Form on $edges (top: the one above it, bottom: the one under it), or shows them, as SwiftUI's listRowSeparator.
- `public function tag(mixed $value): static;`
- `public function searchable(string &$text, string $prompt = 'Search'): static;` — A search field over the view, bound to $text, as SwiftUI's searchable(text:prompt:) in a sidebar: the app filters what it shows by it.
- `public function refreshable(Closure $action): static;` — Pull to refresh the ScrollView or ListView inside: $action runs in a fiber, the spinner showing until it ends, as SwiftUI's .refreshable.
- `public function swipeActions(Button ...$buttons): static;` — Buttons a swipe toward the start shows at the end of a row, the first nearest it, as SwiftUI's .swipeActions; a full swipe runs the first.
- `public function contextMenu(View|array|null|Closure ...$items): static;` — The menu a secondary click on the view opens: Buttons, Toggles, Dividers, Sections and Menus, as SwiftUI's contextMenu.
- `public function badge(int|string|null $count): static;` — A count or a word at the end of the view's row in a sidebar or a list, as SwiftUI's badge; 0 or null shows none.

## `MyPHP\UI\Declarative\ListView` (`src/UI/Declarative/ListView.php:21`)
- `public function __invoke(View|array|Closure|null ...$content): static;` — The sections and rows; or, of data, the row of an item: fn($item) => ….
- `public function contextMenu(View|array|null|Closure ...$items): static;` — Of a ListView(selection:): $menu(array $ids) the menu of the rows a right click is on, those chosen when it is on one of them; and $primaryAction(array $ids) what a double click or Return does to those chosen, as SwiftUI's contextMenu(forSelectionType:menu:primaryAction:). Otherwise, the view's menu of $items.
- `public static function flat(array $content): array;`
- `public function onMove(Closure $perform): static;` — Lets the rows of a ListView($items) be dragged to another place (several chosen with Cmd, together), as SwiftUI's onMove of the ForEach of a List's rows: $perform(array $rows, int $to) moves the items at the offsets $rows before the one at $to, as the app keeps them. The choice follows its rows by their ids.

## `MyPHP\UI\Declarative\Each` (`src/UI/Declarative/Each.php:17`)
- `public function __invoke(Closure $content): static;` — The view of an item: fn(Item $item) => …, or fn(Item $item, int|string $key).
- `public function onDelete(Closure $action): static;` — Runs $action(array $offsets) when a row of this Each is deleted in a ListView, as SwiftUI's onDelete.
- `public function onMove(Closure $action): static;` — Runs $action(array $offsets, int $to) when rows of this Each are reordered in a ListView, as SwiftUI's onMove.

## `MyPHP\UI\Declarative\Table` (`src/UI/Declarative/Table.php:16`)
- `public function __invoke(TableColumn ...$columns): static;`
- `public function contextMenu(View|array|null|Closure ...$items): static;` — contextMenu(primaryAction: fn(array $ids) => …), what a double click or Return does to the rows chosen; otherwise the view's menu.
- `public function defaultScrollAnchor(\UnitPoint $anchor): static;` — Where it starts, and stays as rows come: UnitPoint::bottom, a log's, as SwiftUI's defaultScrollAnchor.

## `MyPHP\UI\Declarative\TableColumn` (`src/UI/Declarative/TableColumn.php:10`)
A column of a Table, as SwiftUI's TableColumn: its title in the header and the view $content makes of each row.
- `public function alignment(\HorizontalAlignment $a): static;` — Where its cells and title go across it, as SwiftUI's alignment(.trailing) of a column.
- `public function sortId(): string;` — The id its sort goes by: the key of its value, or its title.
- `public function valueOf(mixed $row): mixed;` — The value of $row the column shows and sorts by.
- `public function width(?float $fixed = null, ?float $min = null, ?float $ideal = null, ?float $max = null): static;` — Its width: $fixed, the user not resizing it; or from $min to $max, $ideal at first, as SwiftUI's width(min:ideal:max:).

## `MyPHP\UI\Declarative\ScrollView` (`src/UI/Declarative/ScrollView.php:17`)
- `public function __invoke(View|Closure|array|null ...$content): static;`
- `public function defaultScrollAnchor(\UnitPoint $anchor): static;` — Where it starts, and stays as its content grows: UnitPoint::bottom, a chat's, as SwiftUI's defaultScrollAnchor.

## `MyPHP\UI\Declarative\LazyVGrid` (`src/UI/Declarative/LazyVGrid.php:19`)
- `public function __invoke(View|Closure|array|null ...$content): static;`
- `public function contextMenu(View|array|null|Closure ...$items): static;` — contextMenu(primaryAction: fn(array $ids) => …), what a double click or Return does to the items chosen; otherwise the view's menu.

## `MyPHP\UI\Declarative\LazyHGrid` (`src/UI/Declarative/LazyHGrid.php:10`)
LazyHGrid, as SwiftUI's: views arranged in rows of $rows GridItems across columns.
- `public function __invoke(View|Closure|array|null ...$content): static;`

## `MyPHP\UI\Declarative\Grid` (`src/UI/Declarative/Grid.php:13`)
Grid and GridRow, as SwiftUI's 2D Grid: rows of cells aligned across columns, with gridCellColumns($span) spanning several columns.
- `public function __invoke(View|Closure|array|null ...$content): static;`

## `MyPHP\UI\Declarative\GridRow` (`src/UI/Declarative/GridRow.php:10`)
A row of a 2D Grid, as SwiftUI's GridRow.
- `public function __invoke(View|Closure|array|null ...$cells): static;`

## `MyPHP\UI\Declarative\DisclosureGroup` (`src/UI/Declarative/DisclosureGroup.php:10`)
DisclosureGroup, as SwiftUI's: $title, and its content shown while expanded: $isExpanded when bound, else kept by the group itself.
- `public function __invoke(View|Closure|array|null ...$content): static;` — The content.

## `MyPHP\UI\Declarative\Menu` (`src/UI/Declarative/Menu.php:13`)
- `public function __invoke(View|array|null ...$content): static;` — The items.

## `MyPHP\UI\Declarative\ContentUnavailableView` (`src/UI/Declarative/ContentUnavailableView.php:15`)
- `public function __invoke(View|Closure|array|null ...$actions): static;`
- `public static function search(string $text = ''): self;` — SwiftUI's ContentUnavailableView.search(text:).

## `MyPHP\UI\Declarative\GridItem` (`src/UI/Declarative/GridItem.php:14`)
- `public static function adaptive(float $minimum, ?float $maximum = null): self;`
- `public static function fixed(float $size): self;`
- `public static function flexible(float $minimum = 10, ?float $maximum = null): self;`

## `MyPHP\UI\SortOrder` (`src/UI/SortOrder.php:7`)
How a table's rows are sorted: by the column whose id is $column, ascending unless $descending (mygo's SortOrder).
- `public function __construct( public readonly string $column, public readonly bool $descending = false, );`

## `MyPHP\UI\Declarative\ScrollViewProxy` (`src/UI/Declarative/ScrollViewProxy.php:9`)
What a ScrollViewReader gives its content, as SwiftUI's ScrollViewProxy: scrollTo($id) brings the row of that id of the ListView inside into view.
- `public function scrollTo(int|string $id, ?\UnitPoint $anchor = null): void;` — Scrolls the ListView inside to the row of $id, gliding there: at $anchor (top, center, bottom) of it, or only into view when null.

## `MyPHP\UI\Declarative\ScrollPosition` (`src/UI/Declarative/ScrollPosition.php:11`)
Where to scroll a ScrollView, as SwiftUI's ScrollPosition: kept by the app, given to scrollPosition(), told scrollTo(y:) or scrollTo(edge:); the scroll goes there as it is built next.
- `public function scrollTo(?float $y = null, ?\Edge $edge = null): void;`

## Referenced enum cases
- `Alignment`: topLeading, top, topTrailing, leading, center, trailing, bottomLeading, bottom, bottomTrailing
- `Axis`: horizontal, vertical
- `Edge`: all, horizontal, vertical, top, bottom, leading, trailing
- `HorizontalAlignment`: leading, center, trailing
- `ListStyle`: automatic, plain
- `UnitPoint`: top, center, bottom, leading, trailing, topLeading, topTrailing, bottomLeading, bottomTrailing
- `VerticalAlignment`: top, center, bottom, firstTextBaseline, lastTextBaseline
- `Visibility`: automatic, visible, hidden
