# navigation

Generated for MyPHP 1.214.0. Do not edit generated declarations. `D\` = `MyPHP\UI\Declarative\`; global functions/enums need no import. `&` requires a variable/property. Class method types use their source namespace/imports. Read [verified usage notes](../usage.md) for behavior and test the real app.

Global aliases: `NavigationPath` = `MyPHP\UI\Router`.

## Global functions (`src/UI/Declarative/declarations.php`)
- `function NavigationStack(?MyPHP\UI\Router $path = null): D\NavigationStack;` — SwiftUI's NavigationStack(path:): NavigationStack(path: $this->path)( Root… )->navigationDestination(for: '/notes/{id}', destination: __DIR__ . '/pages/note.php').
- `function NavigationLink(string $title = '', string $value = '/', ?D\View $label = null): D\NavigationLink;` — Goes to the page of $value in the NavigationStack it is in: NavigationLink('Note', value: '/notes/42').
- `function NavigationSplitView(D\ListView $sidebar, D\View|array $detail, mixed &$columnVisibility = D\NavigationSplitView::UNBOUND): D\NavigationSplitView;`
- `function TabView(mixed &$selection): D\TabView;` — SwiftUI's TabView(selection:): TabView(selection: $this->tab)( Tab('Home', image: $icon, value: 0)( … ), … ).
- `function Tab(string $title = '', ?SVG $image = null, mixed $value = null, ?string $systemImage = null, ?TabRole $role = null): D\Tab;` — A tab of a TabView: Tab('Inbox', systemImage: 'tray', value: 'inbox')( …its views… ), or with an SVG, image: $svg.
- `function TabSection(string $title = ''): D\TabSection;`
- `function ToolbarItem(string $placement = 'automatic', ?Closure $content = null): D\Group;` — ToolbarItem, as SwiftUI's: wraps toolbar items inside ->toolbar(...); with placement 'leading' (or topBarLeading) they go at the bar's start, where the way back is.
- `function Breadcrumbs(array $path, int &$selection): D\Control;` — A path of $path, Finder's path bar: the items but the last are links, a click setting $selection to its index: Breadcrumbs(['Users', 'developer'], selection: $this->at).
- `function HistoryButtons(MyPHP\UI\Router $router): D\Control;` — Back and Forward buttons of a Router, with a right-click menu of history entries, as Finder's: HistoryButtons($this->router).

## View modifiers (`src/UI/Declarative/View.php`)
- `public function navigationTitle(string $title): static;` — The title of the page of a NavigationStack this view is (its navigationBar shows it), as SwiftUI's.
- `public function toolbar(View|array|null ...$items): static;` — The buttons at the trailing end of the navigation bar while this page shows, as SwiftUI's .toolbar { … }.
- `public function toolbarVisibility(\Visibility $visibility, \ToolbarPlacement $for = \ToolbarPlacement::automatic): static;` — Shows or hides a bar while this page shows, as SwiftUI's .toolbar(Visibility, for: ToolbarPlacement::tabBar) / .toolbarVisibility.
- `public function badge(int|string|null $count): static;` — A count or a word at the end of the view's row in a sidebar or a list, as SwiftUI's badge; 0 or null shows none.
- `public function searchable(string &$text, string $prompt = 'Search'): static;` — A search field over the view, bound to $text, as SwiftUI's searchable(text:prompt:) in a sidebar: the app filters what it shows by it.
- `public function tag(mixed $value): static;`
- `public function safeAreaInset(\Edge $edge = \Edge::bottom, ?Closure $content = null): static;`

## `MyPHP\UI\Declarative\NavigationStack` (`src/UI/Declarative/NavigationStack.php:20`)
- `public function __invoke(View|Closure|array|null ...$content): static;` — The root view.
- `public static function args(Closure $fn, Route $r, string $pattern): array;` — The arguments of page $fn: the parts of the path $pattern named, by name and type, and the Route by its type. @return list<mixed>
- `public function navigationDestination(string $for, string|Closure $destination): static;` — The page of the paths $for matches ('/notes/{id}'): $destination a view file, or a closure, given the parts the pattern names by name and type, and the Route by its type: fn(int $id) => NoteView(…).

## `MyPHP\UI\Declarative\NavigationSplitView` (`src/UI/Declarative/NavigationSplitView.php:20`)
- `public function bottomAccessory(?\Closure $content): static;`

## `MyPHP\UI\Declarative\TabView` (`src/UI/Declarative/TabView.php:20`)
- `public function __invoke(Tab|TabSection ...$items): static;`
- `public function bottomAccessory(?\Closure $content): static;`
- `public function tabBarMinimizeBehavior(\TabBarMinimizeBehavior $behavior): static;` — Whether a phone's tab bar shrinks to the chosen tab as the page scrolls down (onScrollDown) or up, as iOS 26's; a tap on it, or the page back at its top, brings it back.
- `public function tabViewStyle(\TabViewStyle $style): static;` — How the tabs show: automatic, across the top on a desktop; sidebarAdaptable, a sidebar there, as SwiftUI's.

## `MyPHP\UI\Declarative\Tab` (`src/UI/Declarative/Tab.php:16`)
- `public function __invoke(View|Closure|array|null ...$content): static;`

## `MyPHP\UI\Declarative\TabSection` (`src/UI/Declarative/TabSection.php:10`)
TabSection, as SwiftUI's: tabs grouped under a title in a TabView's sidebar (and in the list a phone's "More" tab shows of the tabs its bar has no room for). In the bar they are tabs like the others.
- `public function __invoke(Tab ...$tabs): static;`

## `MyPHP\UI\Declarative\Group` (`src/UI/Declarative/Group.php:10`)
Group, as SwiftUI's: views together for the modifiers that flow down (font, foregroundStyle…), laid out by the stack around them.
- `public function __invoke(View|Closure|array|null ...$content): static;`
- `public function isLeading(): bool;`

## `MyPHP\UI\Router` (`src/UI/Router.php:35`)
- `public function __construct(string $path = '/');` — A router showing the page at $path.
- `public function append(string $path): void;` — SwiftUI's NavigationPath.append: goes to $path, as push().
- `public function back(): void;` — Shows the page before, if any.
- `public function build(Context $c, Node $box, RouteView $v, ?Route $parent, \Closure $fn): void;` — Builds the pages of view $v in $box: the router's, or those inside the page of route $parent, a layout. Router's and Route's own.
- `public function canGoBack(): bool;`
- `public function canGoForward(): bool;`
- `public function count(): int;` — SwiftUI's NavigationPath.count: the pages over the first.
- `public function forward(): void;` — Shows the page after, which back() left, if any.
- `public function go(int $n): void;` — Moves $n pages through the history: back for a negative $n, forward for a positive one, as far as it goes.
- `public function isEmpty(): bool;` — SwiftUI's NavigationPath.isEmpty: whether the first page shows.
- `public static function isPath(string $target): bool;` — Whether a link's target is a path within the app, as "/notes/42", "edit" or "?tab=info", rather than a URL with a scheme.
- `public function location(): string;` — The path and the query of the page shown, as "/notes/42?tab=info", which push() and replace() take, to show the page again when the app starts.
- `public function pageAt(RouteEntry $e, int $level): int;` — The page showing entry $e at $level, made the first time: a number of the router.
- `public static function pages(Context $c, array $pages): \Closure;`
- `public function pagesToward(int $d): array;`
- `public function path(): string;` — The path of the page shown, as "/notes/42", without its query.
- `public static function pathOf(string $loc): string;` — The path of a location, unescaped.
- `public static function pathParts(string $p): array;` — The parts of a path between slashes. @return list<string>
- `public function previousTitle(): string;` — The title of the page before the one shown, which back() shows, as its Route set it while it showed; '' with no page before, or no title (a navigationBar's "Back"). Not mygo's.
- `public function push(string $target): void;`
- `public function query(string $name): string;` — The value of the query parameter $name of the page shown, '' if it has none.
- `public static function queryOf(string $loc, string $name): string;` — The value of the query parameter $name of a location, '' if it has none.
- `public function removeLast(int $k = 1): void;` — SwiftUI's NavigationPath.removeLast: back $k pages, at most to the first.
- `public function replace(string $target): void;`
- `public static function segmentsOf(string $loc): array;` — The parts of the path of a location, each unescaped, so that an escaped slash stays inside its part. @return list<string>
- `public function title(): string;` — The title of the page shown, as its Route set it in the last frame.
- `public function view(Context $c, \Closure|array $pages): Node;`

## Referenced enum cases
- `Edge`: all, horizontal, vertical, top, bottom, leading, trailing
- `TabBarMinimizeBehavior`: automatic, onScrollDown, onScrollUp, never
- `TabRole`: search, prominent
- `TabViewStyle`: automatic, sidebarAdaptable, page, pageAlways, pageNever
- `ToolbarPlacement`: automatic, tabBar, navigationBar
- `Visibility`: automatic, visible, hidden
