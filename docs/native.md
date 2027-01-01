# Desktop APIs

MyPHP wraps the parts of the operating system desktop apps use most, for
apps whose windows show web pages, native UI or both. They are static
classes of `MyPHP`, called on the main thread, from `App::whenReady()` on.

## Dialogs

`Dialog` shows the system's file and message dialogs. Its methods wait
until the user answers, the app drawing and taking events meanwhile:
call them from a menu item, a bound method or `App::later()`. `parent`
attaches a dialog to a window, as a sheet on macOS.

```php
// Pick files.
$paths = Dialog::open(new OpenDialogOptions(
    parent: $win,
    title: 'Import',
    filters: [new FileFilter('Images', ['png', 'jpg'])],
    multiple: true,
)); // [] when canceled

// Choose where to save.
$path = Dialog::save(new SaveDialogOptions(
    parent: $win,
    defaultPath: 'notes.json',
)); // '' when canceled

// Ask a question.
$res = Dialog::message(new MessageOptions(
    parent: $win,
    type: 'warning',
    message: 'Delete 3 notes?',
    detail: 'You cannot undo this.',
    buttons: ['Cancel', 'Delete'],
    destructiveButtons: [1],
    checkboxLabel: "Don't ask again",
));
if ($res->button === 1) { /* Delete */ }

// Report an error.
Dialog::error('Import failed', $e->getMessage());
```

`OpenDialogOptions` also pick directories (`directory`), or on macOS a file or a
directory in one panel (`files: true, directories: true`), show hidden files
and, on macOS, a message and a New Folder button. In message dialogs Enter
activates `defaultButton` and Escape `cancelButton` (by default the first
button labeled Cancel or No); on macOS Cmd+. cancels too.
`destructiveButtons` sets apart buttons that delete or can't be undone.
On iOS and iPadOS `Dialog::message()` passes `cancelButton` and `destructiveButtons` to UIKit. Choose a safe `defaultButton` such as Cancel. The host never marks a destructive action as preferred. Check the original button index, not its visual position. Repackage the app to update the native bridge.
`Dialog::prompt()` asks for a line of text. `Dialog::login($window, $prompt, $detail, $userPlaceholder, $passwordPlaceholder)` presents a native sign-in prompt with a secure password field and returns `[username, password]` or `null` when canceled. Never log credentials or save them without explicit consent.

## Notifications

```php
$n = new Notification(new NotificationOptions(
    title: 'Export finished',
    body: 'notes.json was saved to Documents.',
));
$n->onClick(fn() => $win->focus());
$n->show();
```

`id` replaces a notification of the same id still showing, `group` groups
them in the notification center, `silent` plays no sound and `subtitle`
shows under the title; `Notification::supported()` tells whether the
system shows them, `close()` takes one away and `Notification::clear()`
all of the app's. `App::onNotificationClick()` hears clicks on
notifications the app showed before it was started again.

## Clipboard

```php
Clipboard::writeText('hello');
$text = Clipboard::readText();

Clipboard::writeHTML('<b>hello</b>');
Clipboard::writeImage($png); // a PNG
$img = Clipboard::readImage();

$formats = Clipboard::availableFormats();
Clipboard::clear();
```

Pages can use the web's `navigator.clipboard` too.

`Clipboard::write($data)` and `Clipboard::read(...$formats)` share the
drag and drop model of `MyPHP\Transfer\Data`: ordered items, alternative
representations, file lists, custom MIME formats, and lazy providers.
`formats()` discovers portable names without requesting bytes;
`readFormat()`, `readFiles()`, `writeFiles()`, and `flush()` provide
explicit negotiation, file transfer, and persistence. See [Clipboard and
drag data](data-transfer.md). The [clipboard example](../examples/clipboard)
demonstrates these operations.

## The shell

```php
Shell::openExternal('https://example.com'); // the default browser
Shell::openPath('/Users/ada/report.pdf');   // the default app for the file
Shell::showItemInFolder($path);             // Finder, the file manager
Shell::trashItem($path);                    // to the trash
Shell::beep();
```

`trashItem()` never deletes for good: when the item cannot go to the
trash it throws and leaves the item where it is.

`Haptics` plays haptic feedback as UIKit's feedback generators do, on a
phone's Taptic Engine or vibrator and on the Mac's trackpad while a
finger rests on it (nothing on Linux): `Haptics::impact('light')`
(`'medium'`, `'heavy'`, `'soft'`, `'rigid'`) for a press or a collision,
`Haptics::selection()` as a picker ticks, `Haptics::success()`,
`warning()` and `error()` for an outcome. Call it from the action, once:
as a switch flips, a long press opens a menu, a save succeeds — not on
every button, which the system's own controls do not do either.

```php
Toggle('Wi-Fi', isOn: $app->wifi)->onChange(of: $app->wifi, action: fn() => Haptics::impact('light'));
```

`fileIcon()` returns the icon the file manager shows for a file, a folder
or an application, as a PNG of the size asked for in pixels: pass the size
in points times the display's scale factor.

```php
$png = Shell::fileIcon('/Applications/Safari.app', 64);
```

On macOS it is Finder's icon (`NSWorkspace`); on Linux the icon of the
file's content type from the icon theme, and for a desktop entry, the icon
of its application.

`installedApps()` lists the applications installed on the computer,
sorted by name, as a launcher shows them, and `launchApp()` starts one, or
brings it to the front:

```php
$apps = Shell::installedApps();
foreach ($apps as $app) {
    echo $app->name, ' ', $app->id, "\n";
}
$icon = Shell::fileIcon($apps[0]->path, 64);
Shell::launchApp($apps[0]);
```

Each app has the `name` the system shows, in the user's language, an `id`
and the `path` whose icon `fileIcon()` draws: the `.app` bundles of
`/Applications` and the system's on macOS, with the bundle identifier as
their id; the desktop entries menus show on Linux, with the desktop file
ID. `Shell::appIcon($size)` is the app's own icon.

On macOS, `Shell::defaultApp($path)` is the application that opens a file
(an `InstalledApp`, or `null` when the system knows none),
`Shell::openPathWith($path, $app)` opens the file with another, and
`Shell::fileThumbnail($path, $size)` is Quick Look's picture of the file, a
PDF's first page or a film's frame, as a PNG no larger than `$size` pixels
a side, or `null` when the system makes none within a few seconds. The
system makes the thumbnail elsewhere and the call waits for it: call it in
a fiber (`App::go`), where the app runs on meanwhile. The three throw
`Platform\Unsupported` on other systems.

## Displays

`Screen` describes the connected displays, in points with the origin at
the top-left corner of the primary display:

```php
$primary = Screen::primaryDisplay();
[$bounds, $workArea, $scale] = [$primary->bounds, $primary->workArea, $primary->scaleFactor];

foreach (Screen::displays() as $d) {
    echo $d->label, ' ', $d->bounds->width, '×', $d->bounds->height, "\n";
}

$p = Screen::cursorScreenPoint();
$under = Screen::displayNearestPoint($p);
```

A `Display` has its `bounds`, its `workArea` (without the menu bar and the
Dock), its `scaleFactor`, `rotation`, and whether it is `internal` or the
`primary` one. `displayMatching($rect)` returns the display a rectangle
is mostly on, and `onDisplaysChanged()` hears displays come, go and
change.

## Dark mode

```php
$dark = Theme::isDark();
Theme::onUpdated(fn() => applyTheme(Theme::isDark()));
Theme::setSource(ThemeSource::Dark); // or Light; System follows the system
```

`MyPHP\Theme` is the appearance of the app's windows and pages; native UI
draws with `MyPHP\UI\Theme`, which follows it (see
[themes](ui/styling.md#themes)). Pages follow it with
`prefers-color-scheme`.

## Accent color and accessibility

`Theme::preferences()` returns the settings of the desktop that the app's
look follows: the `accent` color the user chose, and whether they asked
for `reduceMotion`, `reduceTransparency` or `highContrast`, and the
`textScale`. `Theme::onUpdated()` hears them change too. Pages get them as
`window.myphp` preferences, and native UI from `App::preferences()`.

## Power

Prevent automatic display sleep for the app, using the name of UIKit's
`isIdleTimerDisabled`:

```php
use MyPHP\App;

App::whenReady(static function (): void {
    App::setIdleTimerDisabled(true);
    // Later, when the display may sleep again:
    // App::setIdleTimerDisabled(false);
});
```

`App::isIdleTimerDisabled()` reports this app's request (false by default),
not the actual screen state or other power requests. The setter is idempotent
and releases only its own request, including on normal app termination.
It uses the existing `Power::keepAwake(..., display: true)` backend on all five
platforms; desktop backends may also prevent idle system sleep, and Linux
depends on desktop portal or screen saver support. On Android the window flag
only applies while visible; iOS uses UIKit's idle timer. Neither changes the
system timeout nor prevents manual locking. Use it only while needed.
```php
Power::onSuspend(fn() => pauseSync());
Power::onResume(fn() => resumeSync());
$release = Power::keepAwake('Exporting video', display: false); // keeps the system awake
// … when done:
$release();
$onBattery = Power::isOnBattery();
$level = Power::batteryLevel(); // null without a battery
$idle = Power::idleTime();      // seconds since the user's last input
```

`onLockScreen()` and `onUnlockScreen()` hear the screen lock.
`keepAwake()` with `display: true` keeps the display on too, as a video
player does.

## Now Playing and media keys

`NowPlaying` tells the system what the app plays, which shows in Control
Center and on the lock screen, and takes the media keys and the AirPods'
controls:

```php
NowPlaying::set(new NowPlayingInfo(
    title: 'Song',
    artist: 'Artist',
    duration: 215,
    position: 12,
    rate: 1,
    commands: MediaCommand::PLAY | MediaCommand::PAUSE | MediaCommand::TOGGLE | MediaCommand::NEXT | MediaCommand::SEEK,
));
NowPlaying::onCommand(function (int $cmd, float $position) use ($player) {
    match ($cmd) {
        MediaCommand::PLAY => $player->play(),
        MediaCommand::PAUSE => $player->pause(),
        default => null,
    };
});
NowPlaying::setPlayback(PlaybackState::Paused, 30.5);
NowPlaying::clear();
```

## Network

```php
$status = Network::status();     // online, metered
Network::onChanged(function (NetworkStatus $s) {
    if (!$s->online) {
        showOffline();
    }
});
```

`online` tells whether the computer has a route to the internet, and
`metered` whether the connection costs, as a phone's hotspot.

### Proxies

MyPHP's own requests (`MyPHP\Http`'s, the updater's, those of the fetch
and WebSocket plugins) go through the proxy the user set in the system's settings, as
the app's pages do, with its exceptions and setup scripts. Loopback hosts
are reached directly. When any of `HTTP_PROXY`, `HTTPS_PROXY`,
`ALL_PROXY` or `NO_PROXY` (or its lowercase name) is set, the environment
decides instead, as curl reads it. The system's answer is kept for 5
seconds, so a change of the settings applies without restarting the app.

## Processes

`MyPHP\Process` runs a program without blocking the app: its output is
read as it comes, polled on the run loop, and a function gets all of
stdout, stderr and the exit code once it ends.

<!-- no-test -->
```php
use MyPHP\Process;

$p = Process::run(['git', 'log', '--oneline', '-20'], '', function (string $out, string $err, int $code) use ($app) {
    $app->log = $code === 0 ? explode("\n", trim($out)) : ["git failed: $err"];
});
// later, to stop it: $done is then not called
$p->kill();
```

- `Process::run($argv, $stdin, $done)`: `$argv` is the program and its
  arguments, not a shell line (no quoting, no globbing); `$stdin` is
  written to its standard input, then closed (`''` for none); `$done(string
  $stdout, string $stderr, int $exitCode)` runs on the main thread once it
  ended. A program that cannot be started throws a `RuntimeException`.
- `$p->ended()` tells whether it ended and `$done` ran; `$p->kill()` ends
  it now (SIGTERM) without calling `$done`.
- The output is handed over whole at the end: for progress as it runs,
  have the program write to a file and read that, or use the APIs made for
  the job, as `MyPHP\Http` for HTTP requests
  ([from PHP or native UI](plugins/fetch.md)).

## Secrets

Use `Secrets` for small credentials received at runtime, such as a user's login
token (up to 2,560 bytes per value). A service name is a namespace, not an
access control boundary. Never ship a shared server secret in the app.

- macOS and iOS use Keychain. Windows uses generic credentials in Credential
  Manager, which can roam with a domain profile. On Linux, libsecret needs a
  session bus and Secret Service; missing support raises `MyPHP\Platform\Unsupported`.
- Android uses a non-exportable Android Keystore AES-256 key. The launcher
  requests StrongBox where supported, otherwise uses standard Android Keystore.
  Hardware backing depends on the device. Only AES-GCM ciphertext is persisted
  in the app's no-backup directory; plan for a new login after a device change.
- Rebuild the Android app with the matching launcher; PHP hot reload is not
  enough. First access migrates the previous file-key store, verifying the new
  store before removing the old files. There is no downgrade path. Existing
  backups are not erased. A lost key, authentication failure or unavailable
  provider is an error, not a missing entry; don't fall back to a file.

```php
Secrets::set('github-token', $token);
try {
    $token = Secrets::get('github-token');
} catch (SecretNotFound) {
    $token = null;
}
Secrets::delete('github-token');

$work = Secrets::service('com.example.work'); // under another service
```

## Watching files

`App::watchFiles()` watches a file or a directory for changes, which a
fiber reads as they come, debounced:

```php
App::go(function () {
    $w = App::watchFiles('/Users/ada/notes', new FileWatchOptions(recursive: true, debounce: 0.1));
    while (($events = $w->next()) !== null) {
        foreach ($events as $e) { // FileEvent: op, path, oldPath, isDir
            reindex($e->path);
        }
    }
});
```

`ignore` leaves out paths, `maxEntries` bounds what a recursive watch
holds, and `hintsOnly` reports that something changed without listing
what. The [watch plugin](plugins/watch.md) gives pages the same.

## Global shortcuts

A global shortcut works while the app is in the background, as a
launcher's:

```php
App::whenReady(function () {
    GlobalShortcut::register('CmdOrCtrl+Shift+Space', fn() => toggleLauncher());
});
GlobalShortcut::unregister('CmdOrCtrl+Shift+Space');
```

They take [accelerators](menus.md#accelerators); `isRegistered()` and
`unregisterAll()` go with them. On Linux under Wayland, global shortcuts
need the desktop's portal.
