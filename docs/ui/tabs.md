# Tabs

You can put `->tint(Color::blue)` on the root `TabView`. An unchanged tint and base theme reuse the derived theme, so tint alone does not rebuild retained rows. A new tint or appearance still updates the content.

Use `TabAction('Create', $create, systemImage: 'plus', lift: 6)` to raise a prominent inline action by 6 points above its normal position (default 12, zero for no lift). The hit target moves with it. A `ScrollView` containing a `LazyVStack` scrolls behind the floating bar and adds clearance after its last item.

`Tab` and `TabAction` accept a `MyPHP\UI\Image` bitmap (original colors), SVG or `systemImage:`. Put `TabAction("Camera", $takePhoto, image: $picture)` between equal groups of tabs for a raised center button on phones. Its action runs in a task without changing selection. Use `role: TabRole::prominentInline` on a selectable tab to raise it in place; `prominent` remains trailing. Action items require a bar, not a paged TabView, and count toward the five-item limit.

On the phone bottom bar, `TabAction('Create', $create, image: $picture, imageSize: 56)` draws a 56-point icon. `imageSize` defaults to 24 and must be positive and finite. It also sizes SVGs and system symbols. The raised action has **no accent disk by default** so transparent artwork shows through to the bar. Pass `showsBackground: true` to restore the accent disk. The tap target stays at least 48 points high. Selectable tabs, tablet sidebars and the trailing glass button keep their usual styling.

A `TabView` shows one of its `Tab`s, the one whose value its selection
(bound by reference) holds, as SwiftUI's:

```php
$app = new class { public string $tab = 'general'; };
$view = fn() => TabView(selection: $app->tab)(
    Tab('General', systemImage: 'gearshape', value: 'general')(Text('General settings')),
    Tab('Accounts', systemImage: 'person.crop.circle', value: 'accounts')(Text('Accounts')),
);
```

Each screen shows it as its own: tabs across the top on the desktop; the
tab bar across the bottom of a phone, floating, as iOS 26's; a capsule of
the titles at the top of a tablet held upright. With
`->tabViewStyle(TabViewStyle::sidebarAdaptable)` the desktop and a tablet on
its side show a sidebar of the tabs instead, a `NavigationSplitView`, as
SwiftUI's on iOS 18 and macOS 15: write an app's top-level pages once, and
never branch on the platform for it. The automatic desktop tabs fill the available width and height; a `NavigationStack` with a virtualized `ListView` in a tab uses the remaining height below the tab strip.

A tab keeps its pages' history as another shows. `->badge()` on a `Tab`
shows a count by it. `Tab(value:, role: TabRole::search)` is the app's
search, `TabRole::prominent` a tab apart at a phone's bar's end;
`->tabBarMinimizeBehavior(TabBarMinimizeBehavior::onScrollDown)` shrinks a
phone's bar as its page scrolls down ([mobile](../mobile.md)).
`->bottomAccessory(fn() => UpdateCapsule(version: $app->updateVersion, onAction: …))`
floats an update capsule above a phone's tab bar (as Telegram's) and pins
an Arc-style update pill at the bottom of the desktop sidebar that morphs
upward on hover into an "Automatic Updates" + "Restart and Update" card.

To hide the phone tab bar on a stack destination, put `->toolbarVisibility(Visibility::hidden, for: ToolbarPlacement::tabBar)` on the destination. The bottom bar slides with the route transition, including interactive back and cancellation. Each page keeps its own bottom clearance.

## Swipe between pages

Use `TabViewStyle::page` without an extra drag gesture. A horizontal drag reveals the adjacent page. Lift to turn one page or spring back, depending on distance and release velocity. Selection changes on a committed release, not while previewing. The dots stay in place; use `TabViewStyle::page(indexDisplayMode: PageIndexDisplayMode::never)` to hide them.

```php
$state = (object) ['page' => 'lake'];
$view = fn() => TabView(selection: $state->page)(
    Tab('Lake', value: 'lake')(Text('Lake')),
    Tab('Forest', value: 'forest')(Text('Forest')),
)->tabViewStyle(TabViewStyle::page);
```

A vertical `ScrollView` inside the page can still scroll. A `ZoomableView` lets the pager handle swipes at minimum scale and pans its own content when zoomed in. Reduce Motion skips the glide, not the drag.

## Accessibility

Assistive technology sees a tab list of tabs named by their titles, the
chosen one selected.
