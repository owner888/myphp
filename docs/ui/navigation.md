# Pages and navigation

For one continuous background use `NavigationStack()($page)->toolbarBackground(LinearGradient(colors: [Color::blue, Color::purple]))`. It accepts a background view behind the whole stack, including the toolbar and status area. Keep the page transparent; hide an opaque list background with `scrollContentBackground(Visibility::hidden)`. The normal solid scroll-edge fade is omitted for this stack.

A `NavigationStack` shows a history of pages, as SwiftUI's: its root view,
and the pages pushed over it, each with its title in the bar and a way
back. Its path is a `Router`, part of the state, which keeps the history as
a browser does for a tab: a page is a path, as `/notes/42`, which the
stack's `navigationDestination(for:)` patterns match, `{name}` taking one
part of the path and `{name...}` the rest. A page is a file of its own,
which returns its view and runs bound to the state, as `view.php` does,
and hot reloads:

<!-- no-test -->
```php
<?php // view.php — $this is the NotesApp app.php passes to Content::file
return fn() => NavigationStack(path: $this->path)(
    ListView($this->notes, id: 'id')(fn(array $n) => NavigationLink($n['title'], value: "/notes/{$n['id']}"))->navigationTitle('Notes'),
)
    ->navigationDestination(for: '/notes/{id}', destination: __DIR__ . '/pages/note.php')
    ->navigationDestination(for: '/files/{path...}', destination: __DIR__ . '/pages/files.php');
```

<!-- no-test -->
```php
<?php // pages/note.php — {id} of /notes/{id}, by name and type
return fn(int $id) => Text($this->notes[$id]['body'])->padding()->navigationTitle($this->notes[$id]['title']);
```

A destination is a file, or a closure taking the path's parts by name and
type:

```php
$app = new class {
    public Router $path; public array $notes = [1 => 'Groceries', 2 => 'Ideas'];
    public function __construct() { $this->path = new Router('/'); }
};
$view = fn() => NavigationStack(path: $app->path)(
    ListView()(Each($app->notes)(fn(string $title, int $id) => NavigationLink($title, value: "/notes/$id")))->navigationTitle('Notes'),
)->navigationDestination(for: '/notes/{id}', destination: fn(int $id) => Text($app->notes[$id] ?? 'No such note')->padding()->navigationTitle('Note'));
```

## Going to pages

`NavigationLink($title, value: $path)` pushes a page; from an action,
`$this->path->push('/notes/42')`, `replace()` shows one in place of the
page shown, and `back()`, `forward()` and `go($n)` move through the
history. Paths relative to the page shown resolve as links in a web page
do: `push('?tab=info')` changes the query, `push('edit')` goes to a
sibling. `path()`, `query($name)` and `location()` read the page shown;
`canGoBack()` and `canGoForward()` tell whether there is one to go to. A
deep link (`App::onOpenURL()`) pushes its page.

## Back and forward

`navigationBarBackButtonHidden()` hides only the standard chevron, leaving room for a leading `ToolbarItem`. Pass `false` to show it again. Hiding it does not block system Back or the edge gesture.

Use `->onBack($action)` on a destination or the stack to take over the button, a committed edge swipe, keyboard/mouse Back and Android system Back. The page overrides the stack; `onBack(null)` restores normal navigation. The action runs in a UI task. Returning (even `true` or `false`) does not pop. Call `$path->removeLast()` or `$path->back()` explicitly to leave; programmatic navigation does not call the handler again. Repeated requests are consumed while the task waits. A cancelled swipe does nothing. An unhandled Android root Back still backgrounds the app.

```php
$app = (object) [
    'path' => new \MyPHP\UI\Router(),
    'draft' => '',
    'dirty' => false,
    'showDiscardConfirmation' => false,
];
$view = fn() => NavigationStack($app->path)(
    NavigationLink('Edit', value: '/edit')
)->navigationDestination('/edit', fn() => TextEditor($app->draft)
    ->navigationTitle('Edit')
    ->onBack(function () use ($app) {
        if ($app->dirty) {
            $app->showDiscardConfirmation = true;
            return;
        }
        $app->path->removeLast();
    }));
```

In the confirmation's discard action call `$app->path->removeLast()`; cancel only dismisses the confirmation.

On a phone the bar's back button and a swipe from the screen's start edge
go back; on the desktop ⌘[ and ⌘] on macOS, Alt+Left and Alt+Right on
Linux, the back and forward buttons of a mouse; on Android the Back button
too, after the keyboard and what is open over the page. The keys go to the
stack holding the keyboard focus, else to the first of the window.

## Titles and bars

Set `->toolbarVisibility(Visibility::hidden, for: ToolbarPlacement::navigationBar)` on the page that needs it, including a page returned by a closure. Each route keeps its own top inset and bar during push, pop and a swipe preview. Do not add a compensating 44-point offset.

`->navigationTitle()` on a page is its title in the bar;
`->navigationBarTitleDisplayMode(TitleDisplayMode::large)` makes it a large
title in the page's scroll, going under the bar as it scrolls, as iOS's;
`->toolbar()` puts buttons in the bar. On the desktop the bar is the
window's toolbar.

## Pages keep their state

Attach `onAppear` and `onDisappear` to the **page**, not the surrounding `NavigationStack`, which stays on screen. Leaving a page ends its appearance and cancels its view tasks; going back starts them again. A cancelled edge swipe only previews the previous page and does not trigger its appearance.

A page keeps the state of its views while it is in the history, ten pages
either way (`Router::KEPT_PAGES`): going back to one finds it scrolled
where it was, with its text and the keyboard focus where they were. A path
with another query is the same page, in another entry of the history.

## The focus and screen readers

Going to a page moves the keyboard focus into it, to the view that had it
there, else to the page itself; screen readers read the page's title.

## Transitions

Pages slide in from the trailing edge and the one behind dims, as UIKit's;
going back they slide out. With Reduce Motion they settle at once. An app's
top-level pages are not a stack but a `TabView` ([tabs](tabs.md)); a
sidebar of the app's data, a `NavigationSplitView` ([sidebar](sidebar.md)).
