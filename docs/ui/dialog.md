# Sheet

`->sheet(isPresented: $app->editing, content: ...)` presents a short task
while its Boolean binding is true. Edit a draft so Cancel and dismissal
leave the original value intact. Set the binding to `false` to close.

```php
$app = new class {
    public bool $editing = false;
    public string $title = 'Groceries', $draft = '';
};
$view = fn() => Button('Rename…', action: function () use ($app) {
    $app->draft = $app->title;
    $app->editing = true;
})->padding()->sheet(isPresented: $app->editing, content: fn() => VStack(spacing: 12)(
    Text('Rename')->font(Font::headline),
    TextField('Title', text: $app->draft)->defaultFocus(),
    HStack()(
        Spacer(),
        Button('Cancel', role: ButtonRole::cancel, action: fn() => $app->editing = false),
        Button('Done', action: function () use ($app) {
            $app->title = $app->draft;
            $app->editing = false;
        }),
    ),
)->padding(20)->frame(width: 320));
```

## macOS

In a regular macOS window, AppKit presents a document-modal sheet. It
blocks its parent, not other windows. Clicking the parent is not Cancel.
The content is a separate MyPHP view tree with its own Metal surface,
input and focus. AppKit supplies the sheet, not the controls you put in it.

- Let a small stack fit its contents. Include padding in your view. Give
  scrolling content such as `Form` a finite width and height. Phone
  detents, grabbers and corner overrides don't style this sheet.
- An unhandled Escape closes the sheet unless the content's root has
  `->interactiveDismissDisabled()`. An explicit button shortcut still
  runs. Use `->defaultFocus()` on the field to receive the keyboard.
- Present one sheet at a time. An alert for a task in a sheet belongs
  on the sheet's content. Removing the modifier or hiding or closing
  its owner clears the binding without invoking a button.
- Capture the sheet window separately when testing. A capture of
  the parent's Metal view doesn't include an AppKit child window.

## iPhone and iPad

The first `->sheet()` presented from a scene uses a UIKit controller
in that scene. UIKit controls the background, position, drag interaction
and adaptation to the available space. MyPHP renders the content in a
separate Metal view with its own input and focus. Repackage existing apps
to include the launcher support.

Apply presentation modifiers to the root of the **returned content**:

```php
$app = new class { public bool $open = false; };
$view = fn() => Button('Details', action: fn() => $app->open = true)
    ->sheet(isPresented: $app->open, content: fn() => VStack(spacing: 12)(
        Text('Details'),
        Button('Close', action: fn() => $app->open = false),
    )->padding()->presentationDetents([
        PresentationDetent::medium(), PresentationDetent::large(),
    ]));
```

- Without detents, let the system size the sheet. In a regular iPad
  window this can be a centered form. With detents it can sit near the
  bottom instead. Don't assume an iPad width or reuse the parent's insets.
- `medium()` is a system detent, inactive in compact height. It is
  not the same as `fraction(0.5)`. A custom `height(260)` is in points
  inside the safe area; UIKit resolves `fraction(0.8)` against the
  available maximum. Leave room for content to reflow during rotation.
- With several stops, MyPHP requests the system grabber. Use
  `->presentationDragIndicator(Visibility::hidden)` or `Visibility::visible`
  to override it. Leave corner radius unset for the system default.
- A completed interactive dismissal clears the binding. Use
  `->interactiveDismissDisabled()` to prevent it; a button can still
  set the binding to `false`. Attach an alert for this task inside the
  sheet so the correct controller presents it.
- Present one task at a time. A second `sheet` inside the sheet content
  still uses an in-view overlay. `fullScreenCover` and `popover` are
  separate modifiers. MyPHP scroll views aren't UIKit scroll views:
  don't rely on automatic coordination of scrolling and detent changes.

## Windows and Linux

In regular desktop windows, `->sheet()` opens an owned Win32 window or a
GTK modal transient. Only the presenting window is blocked. You can work
in another document without closing this task. The system draws the window
frame; MyPHP renders the content on a separate Direct3D or OpenGL surface.

- Give the content padding and a finite size for lists or scrolling views.
  The window follows the measured content. Its exact position and decorations
  depend on the desktop and window manager. Phone detents don't apply.
- Put task alerts on the sheet content. The sheet has its own keyboard focus.
  Use `->onSubmit()` on a focused text field to handle Return.
- An unhandled Escape or a window close request dismisses the task without
  pressing a button. `->interactiveDismissDisabled()` on the content root
  blocks those requests, not a button that sets the binding to `false`.
  Hiding or closing the owner or removing the modifier also ends the task.

## Android

From the Activity's primary window, `->sheet()` opens a system `Dialog`.
The app still has one Activity. MyPHP draws the content into a separate
surface with its own focus and input. Repackage existing apps to include
the Android launcher and the matching framework PHP.

- Compact windows use a bottom dialog. In a regular tablet window, a
  sheet without detents is centered. Explicit detents use bottom placement.
  Fixed heights, fractions, medium and large are resolved against the
  current window; medium is inactive in compact height.
- Drag a bottom sheet from its top edge. It follows the finger and settles
  at a stop based on position and release velocity. Touch it again to
  interrupt the animation. With system animations off, it snaps immediately.
  Pulling below the lowest stop can dismiss it unless dismissal is locked.
- In a vertical `ScrollView` or `ListView` at the top, swipe up to expand,
  then keep moving to scroll. Swipe down to scroll back to the top; the
  remaining movement lowers the sheet. Pull-to-refresh views, text areas
  and open menus keep their gestures. Centered pages don't drag.
  This is MyPHP behavior on an Android `Dialog`, not a dependency on
  Material Components or a way to customize the system window corners.
- The system rounds the corners and draws the shadow, light or dark as the
  app's theme is. Fill the sheet to its edges; do not round it again.
- The keyboard opens once a field has the focus: as it is tapped, or from
  the start with `->defaultFocus()`. The sheet moves above it.
- Outside cancellation, Back and Escape respect `->interactiveDismissDisabled()`.
  Provide a visible way to finish. The keyboard and nested alerts handle
  their own input first. Place the alert on the task's content.
- Use ordinary declarative controls. Activity-owned video and WebView
  surfaces don't move into the dialog. Installed-device behavior, including
  keyboard, predictive Back and TalkBack, still needs device verification.

## Full-screen tasks

`->fullScreenCover(isPresented: $app->open, content: ...)` uses a
full-screen UIKit presentation on iPhone and iPad and a non-floating
Android dialog. The cover fills its host, not a second display. Include
a Done or Close action that clears the binding; a phone sheet's downward
dismissal gesture, detents and grabber don't apply.

Apple doesn't offer `fullScreenCover` on macOS. MyPHP's desktop extension
covers the current window without switching the desktop to full-screen mode.
Desktop panels and flyouts, and further presentations inside a phone
presentation, keep their in-view `sheet` implementation.

## Accessibility

Give controls clear labels and provide a visible way to cancel. Check focus
and screen reader navigation in the presented content and after dismissal.
