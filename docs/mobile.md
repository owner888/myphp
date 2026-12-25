# Android and iOS

## Before launch and when packaging

On Android `MyPHP\Device::isDesktop()` is safe before `App::whenReady`. `Device::type()` reports the mobile family until a display is available. Check tablet layout inside `whenReady`. Phone launchers still share a source root; a project file with a bundled framework path such as `src/App.php` stops packaging or live sync with a collision diagnostic. Use a unique path such as `src/Lessons/App.php`; changing only the namespace does not change the bundle path.

Touch `Toggle` places the switch after its label and honors `tint()`. A sheet clips full-size backgrounds to its own corners. Plain vertical `TextField` padding surrounds the editable lines. For buttons or watermarks on native video use [VideoPlayer overlays](ui/video.md).

## Camera and media

For the phone photo library, `PhotosPicker('Choose', selection: $app->photo, maxDimension: 1280, quality: 0.8)` returns a temporary JPEG, or an array of paths for an array binding. Cancelling leaves the binding unchanged. Omit both options to keep the provider's files. Setting either opts into JPEG conversion with defaults of 2048 pixels on the longest edge and quality 0.85 (0–1). Orientation is normalized and small images are not enlarged. JPEG does not preserve transparency or animation. This option requires image-only filters on iOS or Android. Rebuild the app for the new launcher.

```php
// In a button action. Cancel returns []; errors throw.
$choosePhotos = fn() => \MyPHP\Dialog::open(new \MyPHP\OpenDialogOptions(
    filters: [new \MyPHP\FileFilter('Photos', ['jpg', 'png', 'heic'])],
    multiple: true,
    maxDimension: 1280,
    quality: 0.8,
));
```

Call `\MyPHP\Camera::capture(maxDimension: 2048, quality: 0.85)` in a `Button` action or `App::go()` on a phone. It opens the system camera, returning a temporary JPEG path, `null` on user cancellation, or throwing on failure. Copy or upload the result promptly and delete it when done. The longest edge is limited without upscaling, orientation is normalized and quality is 0–1. Set `ios.infoPlist.NSCameraUsageDescription`. Android grants the external camera a single temporary output URI; no broad storage access or camera permission is needed for this flow. Do not add `CAMERA` just to launch it.

See [microphone and network audio](audio.md), [system video](ui/video.md), [navigation backgrounds](ui/navigation.md), [tab actions](ui/tabs.md) and [iOS native sources](ios.md). Rebuild with the matching launcher.

MyPHP runs on a phone as it does on the desktop: the same immediate-mode
UI drawn on the GPU (GLES 3 on Android, Metal on iOS), the same PHP, the
app's `main.php` unchanged. What a phone has that the desktop lacks —
touch, the safe area, the software keyboard, the system's Back, the
pickers — is handled by the mobile platform backends.

## One UI loop

Start HTTP work from `App::whenReady()` or a later task. On Android and iOS
the PHP transport uses the system's socket notifications and one-shot
timeouts, including for connections kept open between requests. Starting
network work before `App::run()` can select the compatibility loop first;
the framework warns rather than moving live connections.

On phones, keep `App::run()` last: it registers callbacks and returns to the system. Put cleanup in `App::onQuit()` and save state on resign-active. As on desktop, a `Button` action, `App::after()` or `App::whenReady()` may wait for a native picker, HTTP or `App::sleep()` in its Fiber. From `App::later()` or a raw event callback, start such work with `App::go()`. A pending wait on the UI stack throws instead of recursively drawing another frame. Fibers are cooperative, not background threads. See [App lifecycle](app.md).

## Building and running

As with Flutter, the CLI is the one way to a device, on every platform:

```sh
myphp doctor                               # the NDK, Xcode, adb, the phone runtimes
myphp devices                              # phones over adb, simulators
myphp emulators --launch pixel_11_pro      # an Android emulator, booted (--create makes one)
myphp run -d android examples/counter-native   # the APK, signed, installed, started; adb logcat MyPHP
myphp run -d ios examples/counter-native       # the .app in the simulator
myphp run -d macos examples/counter-native
myphp build -platform android/arm64            # the APK alone; ios/arm64 the .ipa
```

The first run for a phone builds its PHP runtime (libffi, OpenSSL,
libcurl, libxml2, libphp: the NDK for Android, `arm64`, minSdk 31; Xcode
for iOS 16; 10-20 minutes), kept under `build/android`, `build/ios` (an
iPhone) and `build/ios-simulator` (the simulator, another slice of the
same libraries) and built again when its script changes. A Composer install
(`composer global require owner888/myphp`) keeps them in `~/.myphp/phone` instead (its package folder is
replaced whole by every update, which would take them along, and the Android debug key that signs the
apps), as `android`, `ios` and `ios-simulator`; `MYPHP_PHONE_BUILD` names another place. The scripts under `scripts/` are the CLI's
internals, not to be run by hand.

An iPhone runs an app signed with an Apple Development certificate and a
provisioning profile, as Xcode's automatic signing signs it (the simulator
runs one signed ad hoc). `myphp run -d <iPhone>` and `myphp build -platform
ios/arm64` find them themselves: the profile for the app's `identifier`
among the ones Xcode keeps (the app's own over a wildcard, one that lists
the iPhone), the certificate in the keychain the profile names. Sign in to
your team in Xcode → Settings → Accounts, and let Xcode make the profile
once: a project of the same identifier run on the iPhone with
"Automatically manage signing". With more than one team, `ios.teamId` in
`myphp.json` chooses; `ios.provisioningProfile` and `ios.signingIdentity`
name them outright (`configuration.md`).

The app's `main.php` becomes the package's `app.php`, with the framework
under `src/` beside it; the launcher requires `src/autoload.php` before
it, so the app registers no autoloader of its own (its desktop one, if it
has one, is never reached for MyPHP's classes). An entry that loads the
framework itself on the desktop does it only where it is not loaded yet:
`class_exists(\MyPHP\App::class) || require …/src/autoload.php`, as the
examples and the template's `boot.php` do; the path it requires is not in
the phone's package.

Text is the system's: `TextRunShaper` and `Canvas.drawGlyphs` on Android,
CoreText on iOS, so Chinese, Japanese and emoji come with the system's
fonts and fallbacks; nothing is bundled.

## Native code, Java and manifest entries of your own

An Android app's `android/` folder (beside `myphp.json`) is packaged as it is, no Gradle:

- `android/jniLibs/<abi>/*.so` go into the APK's `lib/<abi>/`, only for an ABI the APK has the PHP runtime of (today `arm64-v8a`); others are skipped with a line in the build's output. A `lib*.so` that is really a program (a child process the app starts) is run from the app's native library directory, extracted on install.
- `android/java/**/*.java` are compiled with the template's Java (`javac` + `d8`, Java 17, against `android.jar`); PHP calls their `public static` methods with `Jni::callStatic('your.package.Class', 'method', '(…)…', …)`, `Jni::activity()` being the `Context`.
- `android/manifest-permissions.xml` is put before `<application>`, `android/manifest-application.xml` (services, receivers) inside it.

All four are optional. Alignment: a library must have 16 KB `LOAD` segments (`-Wl,-z,max-page-size=16384`) to load on 16 KB-page devices.

## What a phone does not have

One full-screen window: a second `new Window()`, the tray, global
shortcuts, the Dock and window placement throw `Platform\Unsupported` —
never ignored. The menu bar is no error: `App::setMenu` is set to no
effect, as SwiftUI's `.commands` on an iPhone, so an app sets its menus
on every platform alike. So do `Dialog::prompt` and
`Dialog::login` (ask in the window, with inputs), `Dialog::open` of a
directory, and on iOS `Dialog::save` (write the file, then share it).

An iPhone's sandbox has no `fork` or `exec`: `proc_open` and `exec` fail there
(on tvOS and visionOS too). What starts a program (`Process::run`, the
Terminal, `Media\YtDlp`, the player plugins' programs, `App::relaunch`) throws
`Platform\Unsupported` ("… starts a program, which an app of this platform may
not: its sandbox has no fork or exec"), as it does for the Dock or a second
window, so an app takes it for what it is, not for a program that is missing.

A plugin that loads a native library (the Terminal's, SQLite's) does not
download it on a phone, as a desktop program does: iOS's code signing refuses a
library that is not the app's own, and App Store (guideline 2.5.2) and Google
Play (the Developer Distribution Agreement, 4.9) bar running code that was
downloaded. It says so (`... does not download a native library: ship it with
the app, or name it with <ENV>`), and the app carries the library, or names it
in the plugin's environment variable.

## The safe area and the keyboard

The views keep out of the status bar, the notch or cutout and the home
indicator by themselves, as SwiftUI's: a window's root view is laid out
inside the safe area; a view's `background(...)` color or gradient goes on to the
screen's edges on the sides where the view touches the safe area
(`ignoresSafeAreaEdges:` names the sides, `null` none), and
`->ignoresSafeArea()` takes the view itself there, what is inside it too,
as a `Color(...)` or a gradient at the back of a `ZStack`. A `NavigationStack`'s bar reaches
into the status bar, a `TabView`'s bar floats over the home indicator, and
what scrolls under them goes on to the screen's edges.
`->safeAreaInset(Edge::bottom, content: fn() => …)` (or `Edge::top`) puts a bar of yours along that edge of a view,
as SwiftUI's: the view ends where the bar begins and the safe area on that side is the bar's, so a `TabView`'s bar
floats over yours and your bar's background goes on to the screen's edge. `UpdateCapsule(version:, status:, progress:,
onAction:, tint:, actionTitle:, size:, store:, automaticUpdates:)` is an app's in-app update indicator: on touch screens (iOS, Android, iPadOS, Android Pad) it is Telegram's capsule — 40 points high in the accent color, a white disc, a bold title ("Update <app>", "Downloading 45%...", "Update Now") and the download's `size:` (the version without one) — floated over a `TabView`'s page just above its tab bar with `->bottomAccessory(fn() => UpdateCapsule(…))` (iOS 26's tabViewBottomAccessory; over the page's bottom where there is no bar below); on the desktop (`macOS`, `Windows`, `Linux`) the same `->bottomAccessory(fn() => UpdateCapsule(…))` pins Arc's quiet 28-point pill ("New Version Available") at the bottom of the sidebar, smoothly morphing upward in place on hover into a card with an "Automatic Updates" checkbox (`automaticUpdates:`, or `updater.json` by default) and a "Restart and Update" button, nothing while `$version` is empty. The words are in the app's language (MyPHP's own strings, which an app's `myphp.updateApp`, `myphp.updateAvailable`, `myphp.updateAutomatic`, `myphp.updateRestart`, `myphp.updateDownloading`, `myphp.updateNow`, `myphp.updateFailed` change; `store: 'appstore'|'play'` says "Update on the App Store"/"…Google Play"). While a field has
the focus, the keyboard takes the bottom and what it would cover of the
field scrolls into view. On the desktop there is no software keyboard.

A field says which keyboard it wants as SwiftUI's does:
`->keyboardType(KeyboardType::numberPad)`, `->textContentType(TextContentType::oneTimeCode)`
(the system offers the code from a message), `->submitLabel(SubmitLabel::send)` (Return still
submits, `->onSubmit`), `->textInputAutocapitalization(TextInputAutocapitalization::never)`,
`->autocorrectionDisabled()`. A `SecureField` is the system's secure entry: no predictions,
a password's autofill. On iOS the keyboard reads the field's text, as a UITextField's: it
corrects, suggests words and capitalizes sentences by what is typed, unless
`->autocorrectionDisabled()`; on Android it sees only what is being composed.

## Pages, tabs and Back

An app's top-level pages are one `TabView(.sidebarAdaptable)`, each tab a
`NavigationStack` of its pages, its `navigationTitle()` in the bar:

```php
$app = new class {
    public string $tab = 'home'; public array $notes = [1 => 'Groceries', 2 => 'Ideas'];
};
$view = fn() => TabView(selection: $app->tab)(
    Tab('首页', systemImage: 'house', value: 'home')(
        NavigationStack()(
            ListView()(Each($app->notes)(fn(string $t, int $id) => NavigationLink($t, value: "/note/$id")))->navigationTitle('首页'),
        )->navigationDestination(for: '/note/{id}', destination: fn(int $id) => Text($app->notes[$id])->navigationTitle('Note')),
    ),
    Tab('我的', systemImage: 'person', value: 'me')(Form()(LabeledContent('Version', '1.0'))->navigationTitle('我的')),
)->tabViewStyle(TabViewStyle::sidebarAdaptable);
```

The same code is a tab bar on a phone, a capsule of the tabs' titles
centered at the top on an iPad held upright (iPadOS 26's), and a sidebar
on an iPad on its side or on the Mac, as SwiftUI's `TabView` adapts;
A sheet
is a phone's from the bottom (with its detents), and on an iPad a page
sheet centered over the dimmed window.

Each tab keeps its pages' history as another shows.

Use [one adaptive split](ui/sidebar.md) when the sidebar selects a **data
item** (a note, conversation or browser tab), not a top-level destination.
`NavigationSplitView` with a selectable `ListView` can keep both columns in
portrait and landscape. In a compact touch window it pushes the selected
detail; Back clears the selection. Keep one nullable selection and one
visibility preference, not separate layouts or breakpoints. Use
`NavigationStack` for sequential drill-down.

On iOS and iPadOS, rotation and window geometry changes lay out native views
and embedded WebViews again. Retain the page in state; do not open it again
on resize. Reserve `GeometryReader` for custom content such as form rows,
not for selecting a standard navigation layout.

Android's Back button and gesture go one step at a time: a field with
the keyboard loses the focus; else a dialog, sheet, popover or menu
closes (what Escape closes); else the navigation stack shown goes back a page.
At the first page, Back moves the task to the background, like Home. Reopening
it resumes the same app state if Android has kept the process alive. An
explicit `App::quit()` still ends the app; the next launch is a cold start.

## The phone's theme

On iOS and Android the window starts from `Theme::phone()`: UIKit's
system colors (systemBlue, label and secondaryLabel, systemBackground,
the separator, systemRed, the grouped backgrounds, pure black in the dark),
17-point text, corners rounded 12, and UIKit's control sizes — buttons,
fields and selects 44 points high (buttons as capsules), switches 63 × 28 (iOS 26's),
segmented controls 32 — the one design on both. Desktop layouts use
macOS-style theme and metrics. `Color::systemGroupedBackground` and
`secondarySystemGroupedBackground` are a `Form`'s page and sections.

The built-in tab and navigation bars use UIKit materials on iOS
(`UIGlassEffect` on iOS 26, system blur on iOS 16–18). Android keeps the
floating shape with a translucent fill, outline and shadow by default.
Use `->androidBarGlass(true)` on a `TabView` or `NavigationStack` for live
refraction on Android, or pass `false` to opt a nested stack out.
For a custom floating surface, `->glassEffect(new Glass())`
uses [MyPHP's GPU glass](plugins/glass.md) on both platforms. On Android,
a small pane normally copies and blurs only its part of the background
plus the margins needed for refraction and filtering.

## The system's settings

The theme follows the phone's as it follows the desktop's
(`Theme::follow`): dark mode; the text size (iOS's Settings > Display >
Text Size, Android's Font size), which scales the theme's text and every
`Font` style as Dynamic Type does; and Reduce Motion (iOS) or
Remove animations (Android), with which what animates settles at once.
Changing a setting while the app runs changes the window.

VoiceOver and TalkBack read the views and act on them
([accessibility](ui/accessibility.md)): rows of lists with their swipe
actions and Show Menu, tabs, switches, sliders, fields; a menu, a sheet
or an alert on top alone until it closes.

## Where an app's files are

On an iPhone `HOME` is the app's container, and `App::path` puts the app in
its place there: `PathName::UserData` in `Library/Application Support/<name>`,
`PathName::Cache` in `Library/Caches/<name>`, `PathName::Logs` in
`Library/Logs/<name>`, `PathName::Temp` in `tmp`, and `PathName::Documents` in
`Documents`, which is the user's: iCloud backs it up and, with file sharing on,
Files shows it. Keep an app's own data and caches out of Documents. Set the
app's name (`App::setName()`) before the first `App::path()`, as the folders are
named after it. On Android `HOME` is the app's files folder, and the same names
are folders under it.

## Files and photos

The `examples/photos` gallery uses image-only filters and `multiple: true` on phones and tablets, not the desktop folder chooser. It shows only returned copies and lets the user tap an image and return to the grid. `examples/files` uses a `NavigationStack` of app locations, folders and read-only file details on phones; the desktop grid and table stay available on wider devices. These examples do not require broad storage permissions.

`examples/form` adapts to the available width with `GeometryReader`: narrow windows put each label above its full-width field, stack settings, and offer a touch Send button. Wider windows keep the side-by-side field labels, desktop controls and keyboard shortcuts. The same text bindings and submit/send handlers serve both layouts.

A list's rows take swipe actions, as Mail's: `->swipeActions()` on a row,
its buttons uncovered at its end as the finger drags the row toward the
start, the first nearest the content, a destructive one red; let go past
half their width the row stays open; dragged past half the row, the row
slides out and the first action runs (UIKit's full swipe). A flick only
opens or closes. A long press on a row with a `contextMenu()` lifts it
over the blurred window with its menu. The row still scrolls: a finger
moving up or down scrolls the list, moving sideways swipes the row.

```php
$app = new class {
    public array $mails = ['Lunch?', 'Invoice', 'Weekend'];
    public bool $refreshed = false;
    public function reload(): void { $this->refreshed = true; }
};
$view = fn() => NavigationStack()(
    ListView($app->mails)(fn(string $m, int $i) => Text(verbatim: $m)
        ->swipeActions(Button('Delete', role: ButtonRole::destructive, action: fn() => array_splice($app->mails, $i, 1)))
        ->contextMenu(Button('Copy', action: fn() => null, systemImage: 'doc.on.doc')))
        ->listStyle(ListStyle::plain)
        ->refreshable(fn() => $app->reload())
        ->navigationTitle('Mail')->navigationBarTitleDisplayMode(TitleDisplayMode::large),
);
```

A page pulled down at its top refreshes, as UIRefreshControl: a spinner in
the room it leaves, the action run once it is let go past 60 points. A
large title, as Mail's, goes under the bar as the page scrolls, the bar's
own title showing then.

A settings page is a `Form` of `Section`s, an inset grouped list:

```php
$app = new class { public bool $haptics = true; public string $lang = 'en'; };
$view = fn() => NavigationStack()(
    Form()(
        Section('General', footer: 'The language of the app.')(
            Picker('Language', selection: $app->lang)(Text('English')->tag('en'), Text('中文')->tag('zh')),
            NavigationLink('About', value: '/about'),
        ),
        Section('Sounds')(Toggle('Haptics', isOn: $app->haptics)),
    )->navigationTitle('Settings'),
)->navigationDestination(for: '/about', destination: fn() => Text('myphp')->navigationTitle('About'));
```

Inside a button action or `App::go()`, `Dialog::open()` shows the system picker. Filters naming only pictures and
films open the photo picker (no permission needed on either platform),
anything else the document picker:

<!-- no-test -->
```php
$files = Dialog::open(new OpenDialogOptions(filters: [new FileFilter('课程表', ['jpg', 'png', 'pdf'])]));
foreach ($files as $path) { Http::post($url, ['file' => $path]); }   // a copy under its own name
```

What is chosen is copied into the app's cache under its name, so the
path works with every PHP file function and the upload keeps the name;
delete it once sent. `Dialog::save()` on Android opens the system's
"create document" and returns `/proc/self/fd/N`, written through.

## HTTPS

`Http`, the fetch plugin and WebSockets go through libcurl as on the
desktop: on Android the APK's own `libcurl.so` with OpenSSL inside
(trusting the system's certificates, which the activity writes out as
`cacerts.pem` at every start), on iOS the one linked into the app
(trusting `cacert.pem`, curl's copy of Mozilla's, which the package
script fetches). Nothing to configure in the app.

## The widgets of a phone

Every view takes touch — a tap is a click, a long press opens a context
menu, a drag scrolls with inertia — and shows as iOS 26 and 27 do, on
Android too (only the font differs, Roboto there):

| | |
|---|---|
| `TabView` | the tab bar floating over the bottom, a capsule of glass, icons over labels, the chosen one in the accent; `tabBarMinimizeBehavior(.onScrollDown)` shrinks it; `Tab(role: .search)`, `Tab(role: .prominent)`; over five tabs the first four and a More tab listing the rest, `TabSection` groups them |
| `NavigationStack` | the bar across the top, clear, the way back a chevron in a circle of glass, a swipe from the start edge; `toolbar()` a capsule of glass at its end; large titles |
| `.sheet` | a panel rising from the bottom, a grabber over it; `presentationDetents` for two stages; a stack or a list inside fills it to its edges on the elevated gray, moving as one piece as it is dragged |
| `.confirmationDialog` | choices rising from the bottom with one-device-pixel separators and a separate Cancel ([labels and localization](ui/alert-dialog.md#confirmation-dialog)) |
| `.alert` | UIKit's alert |
| `Form`, `ListView` of `Section`s | an inset grouped list, as Settings: rows 52 high in rounded groups |
| `Menu` in a toolbar | its icon alone, its menu opening at the toolbar's capsule, grown from its corner with a spring, the check before the items, groups with headers and lines |
| `.swipeActions`, `.refreshable`, `.contextMenu` | Mail's swipe, pull to refresh, the long-press menu over the blurred window |
| `.searchable`, `.searchScopes` | iOS 26's search field across the top, its scopes under it |

Their sizes are UIKit's, the one design on every platform
(`tests/mobile_test.php` and `tests/declarative_test.php` check them
headless). `Haptics::impact()`, `selection()`, `success()`, `warning()` and
`error()` play the phone's haptics from an action (docs/native.md, "The
shell"); the controls play their own.

## Coming from SwiftUI or Flutter

The views are SwiftUI's ([Coming from SwiftUI](swiftui.md)); Flutter's
widgets map to them so:

| Flutter | myphp |
|---|---|
| `Scaffold.bottomNavigationBar`, `NavigationRail` | `TabView(selection:)(Tab(…)(…))->tabViewStyle(TabViewStyle::sidebarAdaptable)` |
| `Navigator` + `AppBar` | `NavigationStack(path:)` + `navigationTitle()`, `toolbar()` |
| `SliverAppBar.large` | `navigationBarTitleDisplayMode(TitleDisplayMode::large)` |
| `RefreshIndicator` | `->refreshable(fn() => …)` |
| `Navigator.push`, `Navigator.pop` | `NavigationLink(title, value:)`, `$path->push()`, `$path->back()` |
| `SafeArea` | built in |
| `showModalBottomSheet` | `->sheet(isPresented:, content:)` |
| `ListView` of `Card`s, `ListTile` | `Form()(Section(…)(…))`, `LabeledContent`, `NavigationLink` |
| `Dismissible`, `flutter_slidable` | `->swipeActions(Button(…))` |
| `showDialog` + `AlertDialog` | `->alert(title, isPresented:, actions:)` |
| `SnackBar` | `->toast($message)` |
| `TextField` + `TextEditingController` | `TextField(title, text: $this->text)` |
| `ListView.builder` + `ScrollController` | `ListView($items, id:)(fn($item) => …)`, `ScrollViewReader` |
| `ElevatedButton(onPressed:)` | `Button(title, action:)` |
| `Padding`, `ClipRRect` | `->padding()`, `->cornerRadius()` |
| `Theme.of(context).textTheme.titleLarge` | `->font(Font::title2)` |
| `image_picker`, `file_picker` | `Dialog::open()` with filters |
| `http` | `Http::get()`, in `App::go()` or `->task()` |
| `HapticFeedback.lightImpact()` | `Haptics::impact('light')` |

## Checking on a device

`examples/counter-native` on the phone, then in turn: a field (the
keyboard, Chinese input), `Dialog::open` with image filters (the photo
picker) and without (documents), `Http::get` of an https URL, Back at a
pushed page then at the first (open it again from the launcher and check
that state was preserved), the bars at the notch and the home indicator,
dark mode. Then with VoiceOver (Settings > Accessibility) or
TalkBack on, in `examples/airpods`: swipe through a page, double-tap a
tab and a switch, a row's actions (VoiceOver: swipe up or down; TalkBack:
three-finger tap) and Show Menu, then dismiss the menu (two-finger scrub,
Back).
