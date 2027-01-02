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

The system looks up the host of a new HTTP, WebSocket or MySQL connection on
a thread of its own, so a slow or silent network does not hold the UI. The
request throws when the host has no address, or when the lookup takes longer
than its `timeout:`. Rebuild existing apps to get this. A redirect to another
host is still looked up on the UI thread.

On phones, keep `App::run()` last: it registers callbacks and returns to the system. Put cleanup in `App::onQuit()` and save state on resign-active. As on desktop, a `Button` action, `App::after()` or `App::whenReady()` may wait for a native picker, HTTP or `App::sleep()` in its Fiber. From `App::later()` or a raw event callback, start such work with `App::go()`. A pending wait on the UI stack throws instead of recursively drawing another frame. Fibers are cooperative, not background threads. See [App lifecycle](app.md).

## Building and running

On iOS, put a native `AppIcon.appiconset` in `ios/Assets.xcassets`
beside the entry script. Include `Contents.json` and an opaque 1024 × 1024
PNG for the universal iOS slot. `myphp run` and `myphp build` use Xcode's
asset compiler for the selected SDK and `UIDeviceFamily`, including iPad-only
apps. The catalog takes precedence over `resources/icon.png`. Without it
the previous PNG and default icon paths are unchanged. Do not also ship
`Assets.car` or the generated icon files as resources. Repackage to see
icon changes on the Home Screen.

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

On iOS, PHP stream sockets need a dual-stack Embed runtime for IPv6 and
system host resolution. Use brackets around a literal IPv6 address, for
example `tcp://[::1]:8080`. Older builds could report IPv6 support but
still fail to bind `::1` with `gethostbyname failed`. The updated build
checks both cached and downloaded runtimes and builds from source when
necessary. Rebuild the app for each target; hot reload cannot replace the
embedded PHP library. This does not change WebKit's network policy.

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

### Internal TestFlight for iPhone and iPad

`myphp testflight -build 1` uses the local Xcode toolchain to make an **unsigned**
`iphoneos` Release `.xcarchive` under `dist/testflight` (or the project's
configured output). It does not use Apple account credentials, sign for
distribution or upload. Use `-o` to choose a **new** output directory per run.
An unsigned archive is for inspection, not installation. This does not change
`myphp build -platform ios/arm64` or the separate project updater.

Use a single iOS app target with a root PHP entry, explicit `name`, `identifier`,
numeric `version` like `1.0.0` and `ios/Assets.xcassets/AppIcon.appiconset`.
`-build` is a required positive integer (1–9999), independent of the marketing
version; it takes precedence over a `+` suffix. `ios.minimumVersion` (string,
default `"16.0"`) controls the launcher, icon catalog and Xcode target. Choose
a version supported by your app, runtime and SDK. Review data flows and supply
`ios/PrivacyInfo.xcprivacy` with your actual required-reason API uses before
export. The CLI checks its presence and basic structure, not compliance.

Register the explicit bundle ID first. Online modes require the matching team
and provisioning access. For validation and upload, also [add an iOS app record](https://developer.apple.com/help/app-store-connect/create-an-app-record/add-a-new-app/)
in App Store Connect. Registering a bundle ID does not create this record.
Configure `MYPHP_IOS_TEAM_ID` (or `ios.teamId`) and a team App Store Connect
key via `MYPHP_ASC_KEY_ID`, `MYPHP_ASC_ISSUER_ID` and `MYPHP_ASC_KEY_PATH`
(path to the private .p8 outside the project). Never commit credentials.
Use an Xcode whose `altool` supports `--p8-file-path`. Automatic signing can
create or change Apple signing assets. No manual signing overrides or custom
entitlements here. `MYPHP_NO_XCODE_PROVISION=1` blocks online modes.

Choose **one** flag per run, only with authorization:

- `-export`: archive unsigned, then use Xcode automatic signing at export to make an internal-only IPA.
- `-validate`: also send the IPA to Apple for validation, not distribution.
- `-upload`: validate and upload the same IPA once. Check processing, compliance
  and internal group availability in App Store Connect. If the result is
  unclear, check there before retrying. This is not an App Store submission.

With Xcode 27.3, the signed export was verified without unlocking a local
development key. The `.xcarchive` remains unsigned. Only the `.ipa` is signed.
The CLI checks Xcode's returned export options, the IPA signature, entitlements
and distribution profile. If Apple cannot find the app record, confirm the
team, platform, bundle ID and key access before retrying validation. A signed
export alone does not prove TestFlight availability.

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
on every platform alike. `Dialog::login` and directory picking are
unsupported on both platforms, as are saving by dialog on iOS and
`Dialog::prompt` on Android.

On iOS use `Dialog::prompt($window, $title, $initial, $detail, $check)`
from `App::go()` for one line of text. A native alert disables OK while
the validation closure returns a nonempty error. Cancel, scene deactivation
or an unavailable presenter returns `null`. This is an application dialog,
not a web page's JavaScript prompt.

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
[Sheets](ui/dialog.md#iphone-and-ipad) on iPhone and iPad use UIKit.
A default iPad sheet can be centered, whereas explicit detents can
place it near the bottom. Use the presented view's available space.
[Android sheets](ui/dialog.md#android) use an Activity-owned dialog.
A bottom sheet follows the finger, settles at a detent and shares vertical
drags with its scrolling content. No app gesture handler is needed.
[Popovers](ui/popover.md) can adapt to sheets in compact windows;
[full-screen covers](ui/dialog.md#full-screen-tasks) occupy the host window.
Repackage mobile apps for the new launchers.

Each tab keeps its pages' history as another shows.

Use [one adaptive split](ui/sidebar.md) when the sidebar selects a **data
item** (a note, conversation or browser tab), not a top-level destination.
`NavigationSplitView` with a selectable `ListView` can keep both columns in
portrait and landscape. In a compact touch window it pushes the selected
detail; Back clears the selection. Keep one nullable selection and one
visibility preference, not separate layouts or breakpoints. Use
`NavigationStack` for sequential drill-down.

On iPadOS 26 and later, the top inset also accounts for the system
window controls in a floating window. Keep the framework's safe area;
don't add fixed space for the controls or switch layouts by orientation.

On iOS, visible `keyboardShortcut` and `onKeyPress` bindings can
receive Command plus one unmodified ASCII letter through UIKit.
Leave Command-A/C/V/X/Z to system editing. This is not a menu bar
or global hotkey. A system shortcut or a focused native responder
may take precedence. Test with a real keyboard before shipping.

On iOS and iPadOS, rotation and window geometry changes lay out native views
and embedded WebViews again. Retain the page in state; do not open it again
on resize. Reserve `GeometryReader` for custom content such as form rows,
not for selecting a standard navigation layout.

On Android, a native [alert or confirmation](ui/alert-dialog.md#android)
handles Back in its own window. In the app window, Back goes one step at a time: a field with
the keyboard loses the focus; else a dialog, sheet, popover or menu
closes (what Escape closes); else the navigation stack shown goes back a page.
At the first page, Back moves the task to the background, like Home. Reopening
it resumes the same app state if Android has kept the process alive. An
explicit `App::quit()` still ends the app; the next launch is a cold start.

On iOS, `ShareLink($item)` in a view or menu presents UIKit activities, not a clipboard fallback. For a custom action, `MyPHP\Native\iOS::share($item)` reports presentation, not delivery. Share only intended public web links or plain text.

On iOS call `$page->downloadCurrentPDF($confirmedURL)` only on explicit Save for the current isolated HTTPS PDF. This is a new same-address GET with PDF MIME required, not a cached byte copy. Observe `downloadExported` for the Files outcome.

On iOS `$page->print()` requests the system print panel for a visible, trusted isolated HTTPS page. Call only from an explicit user action. An unavailable panel throws; presentation is not print completion.

On iOS `$page->articleParagraphs($confirmedURL)` returns a bounded list of untrusted plain strings for an explicit reading action on the active isolated HTTPS document. Expect `[]` on refusal or unsuitable content. Render verbatim, never as HTML or commands.

From an app task, `$page->viewportThumbnail($confirmedHTTPSURL)` returns a small JPEG of the upper visible viewport of a secure isolated iOS page, or null. Check page identity again before presenting. Never retain private snapshots. Rebuild the matching launcher.

On iOS, current-frame `keyboardShortcut` registrations can also use Command with digits, brackets or `-`, `=`, `+`, and Shift-Command with an ASCII letter. Editing A/C/V/X/Z remains with the responder. System shortcuts may win. Repackage the launcher and PHP together.

On iPadOS 13.4+ the Metal surface routes indirect pointer hover and continuous or discrete scroll gestures. Set `UIApplicationSupportsIndirectInputEvents` to `true` in `ios.infoPlist` for distinct pointer events. Existing scroll containers handle deltas. WebKit owns input in web regions. Rebuild with the matching launcher.

Use `dropDestination(for: new \MyPHP\Transfer\DropOptions([\MyPHP\Transfer\Format::URI_LIST, \MyPHP\Transfer\Format::TEXT]), action: ...)` on a visible native iOS control. One copy only: HTTP(S) URL or a UTF-8 plain text provider up to 16 KiB. No file paths, HTML, drag source, hover feedback or privileged meaning. Review before use. Rebuild the launcher and PHP together.

On iOS, a declarative dialog or menu on top temporarily excludes the underlying WKWebView from the accessibility traversal. Keep action labels and values meaningful; test dismissal and focus with VoiceOver. Rebuild the launcher.

On iPad, opt into UIKit scenes with `UIApplicationSceneManifest` in `ios.infoPlist` (enable `UIApplicationSupportsMultipleScenes`, retain the Default MyphpSceneDelegate application configuration). After startup preparation, call `MyPHP\Native\iOS::windows(connect:, resign:, openURL:)` once. Connect receives an integer connection ID and the UIKit session identifier; synchronously construct one declarative `Window` per connection. Resign receives the connection ID, and openURL receives that ID and an untrusted string. Release state on `closed`, not on resign. To allow later connections, install an `App::onWindowAllClosed()` listener. `iOS::openWindow()` requests activation from the active scene, not proof of creation. Use independent state, keep long-lived tasks bound to explicit windows and recheck ownership after suspension. Repackage with the matching launcher.

`MyPHP\Native\iOS::openWindow(bin2hex(random_bytes(16)))` can correlate a new scene. Check the third connect argument against a short-lived, single-use pending ticket (empty for ordinary connections); never trust it alone or place document data in the activity. `$view->moveTo($window)` can transfer a settled, isolated iPad WKWebView including history, not a new load. Require compatible page/session policies. Keep the original tab until success.

An isolated iPad address load now also captures the outgoing history entry’s geometry before WebKit starts loading. This helps an immediate Back that would otherwise land at the top. Restore only on a live matching entry with automatic restoration, not from the URL alone.

On iPad use `draggable(value: $object)` without public data and `dropDestination(for: YourClass::class, action: ...)` for a long-press transfer to another connected window. Keep the object stable until delivery. No URL or bytes are exported. The receiver must check ownership, eligibility and whether to move the underlying resource.

On isolated iOS 18+ WebKit, `Page::certificateChain()` returns display metadata for the committed HTTPS chain, leaf first (`subject`, `sha256` uppercase hex, `notBefore` / `notAfter` Unix seconds). Empty means unavailable, including a cached page without a trust object. Inspect after load, discard on navigation and never use it to grant a TLS exception.

## Embedded WKWebView on iOS and iPadOS

Keep the `WebView` in state. `goBack()`, `goForward()`, `reload()`,
`reloadIgnoringCache()` and `stop()` now use WebKit, not document scripts.
Use `loadingChanged` for the latest loading, back and forward flags. Calls
are queued on the main loop; don't assume a command has finished when it returns.
Closing a view cancels pending script evaluations. Their results cannot reach another view.

If `stop()` wins before a reload commits, the last committed page stays visible,
including its DOM state. Wait for `loadingChanged` to settle. A stopped load
need not emit `didFinishLoad` or `didFailLoad`. A later explicit reload of
bundled HTML starts a fresh document in the same view. Rebuild the app with
the matching iOS launcher: the native navigation reply now carries the HTML.

For a bundled preview use `PageOptions(untrusted: true, devTools: DevTools::Disabled)`
and `loadHTML()` without a base URL. Give the HTML a restrictive Content
Security Policy: navigation policy alone does **not** filter subresources.
By default each isolated view has a separate nonpersistent store, no `window.myphp`,
no script message handler or preload, and no shared session or session
restore. Use `didNavigate` for commits, `addressChanged` for reported
same-document changes, `pageTitleUpdated`, `didFinishLoad`, `didFailLoad`
and `renderProcessGone` for the rest of the lifecycle. No bridge means
no `domReady` from a script. A failed request does not replace `url()`.

On `didFailLoad`, inspect the `LoadError` **domain and code together**.
With the matching iOS launcher an isolated view supplies the native
`$error->domain` (for example `NSURLErrorDomain`). Older launchers and
backends without a domain supply `null`. Do not interpret an unknown
domain's code as a certificate or connectivity error. The failing URL
and diagnostic text may contain private information. A failure is not
a commit: keep the previous document if it is still usable.

For two isolated pages side by side, use `$page->on('mouseDown', $select)`
to select the pane that received a touch. The matching iOS launcher queues
this no-argument event when a touch begins, including the start of a
scroll or pinch. Repeated contacts are possible. Check the page still
belongs to the visible pair. This is not keyboard focus, a completed tap,
permission to perform an action, or a way to intercept WebKit input.

For base-less HTML, `history.replaceState` can change the address without
a new document. On iOS 26 use the matching launcher to keep the literal
`#` in `about:blank#part%23two` distinct from the escaped `%23` inside
the fragment. Do not decode the whole address. Fragment links remain blocked.

If an iOS host must not have location access, check
`MyPHP\Native\iOS::locationUndeclaredAndUngranted()` on the main loop
before creating a page. The matching launcher checks the app's metadata,
current localization and Core Location authorization without asking for
permission. An undecided status is not a grant, but it is not a denial
either. This snapshot does not revoke access, observe later changes,
or replace a per-origin decision. Check every localization in the built
app separately. Rebuild the launcher for this native call.

For a local-only baseline, run `scripts/check-ios-webkit.sh <booted-UDID> --ios26`
with Xcode 27 and an iOS/iPadOS 26.x simulator. An optional trusted offline
Embed fixture can follow the flag. On a 27.x simulator, explicitly prefix
the command with `MYPHP_TEST_WEBKIT_SDK=260000` to exercise reduced SDK
capabilities instead. This is not an OS 26 test. This lane omits the 27-only permission
probe. With the native SDK on 26 it includes TLS rejection and accepts
an explicit `--example-https` for a scriptless public HTTPS test. Set
`MYPHP_TEST_WEBKIT_SYSTEM_LOCATION=1` with the native SDK to link the
opt-in into the simulator Embed fixture only.

The iOS 26 test adapter also checks the launcher’s request lifecycle
on two loopback ports. It requires a pending command and the native
provisional start, and checks that a vetoed reload sends no request.
This adapter never grants scripted URLs to the app.

The 26 test adapter exercises native history, including a second item
check after an approved action during a process swap. It can finish that
specific traversal, never start a cross-origin Instant Back by itself.

Call `MyPHP\Native\iOS::isolatedURLMode()` on iOS before creating a
view. `null` means no isolated URLs. For `scriptless`, explicitly pass
`PageOptions(untrusted: true, allowsContentJavaScript: false)`. WebKit
disables site scripts in the entire view, including frames, so sites
cannot invoke JavaScript geolocation. Interactive sites can break. Never
evaluate page-supplied code: host evaluation remains privileged. For
`standard`, the default allows scripts with native permission denials.

On iOS 26 only, a browser can set the Boolean
`ios.infoPlist.MyPHPWebKitSystemLocationOnIOS26` to `true` and repackage.
With SDK 26+ and **no** app location declarations, background location or
current grant, `system-location` permits website JavaScript. Location
decisions belong to WebKit and the OS, not a site delegate. This is not
a grant or a guarantee of a denial callback. A location request remained
pending for 12 seconds on the 26.0 simulator, with a missing usage description
diagnostic and no grant. Sites that wait for a position may stall. If you
need to prevent such requests, use `scriptless` instead. Camera and
microphone prompts, related popups and form returns still require standard
mode. Never substitute a trusted view when a load is refused.

On isolated iOS pages `blockedLink` passes `(string $url, bool $newWindow)`
for a cancelled external HTTPS anchor or a new target. Scripts can trigger
it. Offer an editable draft for user review; never auto-load or trust it.

On isolated iOS WebKit, `securityChanged` passes `(string $url, bool $secure)`
after an HTTPS document finishes and when its observed security changes.
True requires WebKit server trust and secure content. Treat a pending
address as unknown. It does not prove the site is safe.

Subscribe to `faviconChanged` before an isolated iOS load to receive
the document URL and a normalized 32×32 PNG. WebKit tries the first
declared icon at finish: inline PNG or a same-origin PNG/ICO, up to
128 KiB, without credentials, referrer or redirects. There is no
implicit `/favicon.ico` request. Keep a fallback for unsupported icons.

For isolated tabs that should share website data, create one
`$session = MyPHP\Session::newEphemeralSession()` and pass that **same**
object as `PageOptions(untrusted: true, session: $session)` with the
same script policy. Cookies and localStorage follow WebKit origin rules;
sessionStorage stays tab-local. Destroying the last page retires that
store even if you reuse the PHP object. Default sessions,
direct cookie management and session restoration are unsupported here.

For an isolated secure main-frame file input on iOS, opt into the
MyPHP extension `PageOptions(untrusted: true, allowsFileUploads: true)`.
The system Files picker can return regular files to WebKit. The app
never provides paths or receives the selection in PHP. No folders,
camera capture, custom file handler or automatic submission. Website
navigation restrictions still apply. Keep the default off if imported
temporary copies are unsuitable for your privacy requirements.

On isolated iOS pages, `downloadLink` supplies a cancelled same-origin
HTTPS download anchor. Ask the user first. Only after confirmation call
`$page->downloadURL($url)` once with that exact URL. WebKit downloads
into temporary storage and UIKit asks where to export a copy.
`downloadExported` reports `saved`, `deferred`, `cancel` or `fail`. Only a 200
response with known size 1 byte to 256 MiB, no content encoding,
and PDF, PNG, JPEG, plain text, ZIP or octet-stream MIME is eligible.
By default redirects are refused. `PageOptions` can opt into
`allowsSameOriginDownloadRedirects: true` for up to three same-origin
HTTPS GET hops on a fresh export. Redirected downloads cannot pause or
resume. No arbitrary URL fetch or automatic opening.

To keep website data across launches on iOS 17+, pass an explicit
`MyPHP\Session::newSession('work')` to isolated `PageOptions`. The name
must stay stable. Scriptless and scripted pages get separate partitions;
switching policies can require a fresh sign-in. WebKit decides cookie
expiry. Close every page of this session, then call
`$session->clearData(MyPHP\SiteData::ALL)` inside `App::go()` to clear
both partitions. Wait for completion before creating new views. Partial
clears and direct cookie access are unsupported. This does not change
the OS and SDK requirements for untrusted HTTPS.

For an iOS `downloadExported` listener use
`function (string $result, ?string $name = null, int $bytes = 0)`.
On `saved`, current launchers append the generated staging name
(such as `Download.pdf`) and verified size. This is not the name
chosen in Files. There is no destination path or file access.
A cancellation, failure or older launcher can supply just the result.

For isolated iOS exports, subscribe to `downloadProgress` before
calling `downloadURL()`. The callback receives `MyPHP\DownloadProgress`
with an ID, status, received bytes and total (`-1` until known); URL
and path are empty. Cancel on the owning page with
`$page->cancelDownload($progress->id)`. A full byte count does not mean
Files saved the copy. Wait for `downloadExported`.

From an app task on a live isolated iOS page,
`$page->websiteDataRecords()` returns a sorted list of DNS groups with
`displayName` and `hasCookies`. These MyPHP extensions cover only the
current page’s store and script partition. Confirm the exact group with
the user before `$page->removeWebsiteDataRecord($displayName)`. It
returns false for an absent group. A group can include related hosts.
Other tabs can write new data. Neither method returns cookie values.

For an isolated standard-mode iOS page, `mediaCapturePrompts()` returns null unless
a secure scripted page is eligible and both `NSCameraUsageDescription`
and `NSMicrophoneUsageDescription` are present. Otherwise it returns
`context`, `camera` and `microphone`. Only after the user chooses Ask,
call `$page->setMediaCapturePrompts($context, camera: true, microphone: false)`.
This MyPHP extension permits a matching top frame to request WebKit’s
own prompt; it never grants capture. Re-read the context after navigation
or loss of visibility. Use `captureStateChanged` to show active or muted
capture and `setCaptureState` with `CaptureState::None` to stop it.
Display capture, mute and unmute are not implemented here.

Do not enable iOS 26 website scripts based on a compiled content
rule. In 26.0 and 27.2 simulator controls a CSS action applied, but
the proposed response headers did not suppress inline content. Only
the server-supplied CSP did. App-side evaluation is privileged and
is not a test of what a web document can run.

If `$progress->canPause` is true on iOS, call
`$page->pauseDownload($progress->id)` and wait for `DownloadStatus::Paused`.
Resume on that same page with `$page->resumeDownload($progress->id)`.
A byte-range server with a strong ETag is required. Changed files,
ignored ranges and mismatched suffixes fail rather than restart.
Ordinary pauses end when the page closes.

A WebKit export fails after 30 seconds without a response, accepted
redirect or measurable progress during active network work. This does
not limit the total download time, a paused checkpoint or the Files
sheet. No automatic retry or saved receipt follows a timeout.
If WebKit progress lags, the host can also count staged partial bytes.
This neither makes an ordinary transfer resumable nor confirms a save.

The isolated iOS export limit is **256 MiB of declared payload across
live transfers in this process**, including paused downloads and pending
Files sheets. A resume does not reserve twice. Temporary staging and
provider copies can need more space. Rejection or a failed checkpoint
does not produce a saved receipt.

An iOS export already receiving an approved response may finish during
a brief interruption if UIKit grants time. Files waits for the original
scene to become active and pass its checks again. Denial or expiry
cancels an unfinished transfer. Do not rely on a duration, continued
execution after suspension, or automatic recovery after termination.

After explicit confirmation, `$page->deferDownload($id)` can keep one
paused prefix per named iOS store, replacing the previous one. Wait for
`downloadExported` with `deferred`, not a saved-file receipt. To resume,
approve the same link again in that partition within 24 hours. A matching
checkpoint is consumed once. The protected cache can be evicted sooner;
expiry is checked on lookup. Clearing the named store deletes the slot.
There is no background session or automatic request at launch.

To opt into longer iOS 26+ execution for a user-confirmed WebKit export,
add `processing` to `ios.infoPlist.UIBackgroundModes` and
`<bundle-id>.myphp.download.*` to `BGTaskSchedulerPermittedIdentifiers`,
substituting the exact app identifier. A response larger than 32 MiB
(including a resumed suffix) requests immediate continued processing.
The system sees the app name and byte size, not the link or filename.
A grant is not guaranteed. Expiration cancels the active segment.
The system task finishing does not mean Files saved the copy.

The isolated WebKit simulator probe checks a local form POST, a
same-origin 303, HttpOnly session sharing, logout and a separate store.
It uses synthetic data and does not qualify third-party authentication,
password autofill or real sign-in services.

Isolated iOS pages refuse POST form resubmissions by default. Call
`$page->setFormResubmissionPrompt($message, $cancel, $send)` with
localized, distinct choices to allow a native confirmation on a
foreground secure page. An ordinary navigation approval never suffices.
This does not block initial submission or a same-origin 303 GET.

The iOS loopback test covers a standard same-origin multipart form,
single and multiple selection, binary bytes and a 303 response. UIKit
picker construction is real; scene eligibility and the returned files
are simulated. No permission for cross-origin form navigation is added.

On iOS, `WebViewOptions` keeps the WebKit document background by
default. Use `transparent: true` only when you want a clear canvas.
Do not rely on injected page styles to make default text legible.

On iOS, a control over an embedded WebView can receive taps over the
page. Keep interactive overlays hit-testable. The renderer supplies
the visible clip and covering control rectangles to UIKit; the page
still receives touches in the remaining area.

The iOS Files exporter keeps the temporary file while the remote
picker starts. A visible picker is not a successful export. Wait for
the `downloadExported` result. Local simulator Files was verified on
26.0 and 27.2; other providers may behave differently.

The Files input reply waits for asynchronous UIKit presentation.
On iPad simulators 26.0 and 27.2 the installed test checked cancel and
a local file reaching the HTML input. Multipart submission is tested
separately on loopback; the public test page is not submitted.

Both simulator lanes also run a standalone loopback check for identical
requests and redirects. The system may copy native request properties
onto reload. Do not use a request property as proof of a new app command.

**Standard isolated `loadURL()` requires iOS/iPadOS 27+ and SDK 27+.**
On iOS 26 with SDK 26+, use an explicitly scriptless view unless the
host opts into `system-location` as described above. Unsupported combinations report `didFailLoad` (`-1002`) before
issuing a request and keep the current document reloadable. For other
systems use only fixed, base-less `loadHTML()` with restrictive CSP and
native resource rules. Do not
fetch remote HTML yourself or switch to a trusted view. This check does
not filter subresources or change trusted app frontends.

On supported systems `willNavigate` can refuse a same-origin redirect but
cannot authorize another origin. On 26 only the labelled active command can redirect
before the first commit.

A main-frame attachment or unsupported MIME type is rejected **after** the
request. Expect one `didFailLoad` for the response URL, not a new page or a
download. Keep the committed URL and distinguish this from a pre-request veto.

When a host URL load replaces one still awaiting policy or a response, do
not use URL equality to identify the request. On iOS 27+ the native delegate
tracks the two navigations separately, even for identical URLs. A change to
`loadingChanged(false, …)` between requests is not proof of a commit. Use
`didNavigate` for that and keep the previous page if the new load fails.

Keep the same view for Back and Forward. WebKit may restore a live document
from its back/forward cache, including form edits and scroll position. Reload
can keep the scroll position while replacing the document and losing edits.
Don't rely on the cache for persistence or recreate the view to traverse history.

On iOS 26+ the launcher checks the target history item before WebKit
moves the cursor. An isolated page cannot use `history.back()` to
activate another origin. The item identifies a destination, not who
requested it. A cross-origin Instant Back cannot initiate a traversal.
Only the approved second check described above can continue one on 26.

For URL-capable isolated views, call `goBack()` or `goForward()` from the app
to revisit an adjacent HTTPS entry on another origin. WebKit must identify
both the host navigation and the exact history item. `willNavigate` can veto
that step. Scripted cross-origin history traversal remains blocked. Without
navigation identity, only same-origin traversal is available.

On an isolated iOS page, use `findInPageAsync($text, $completion)` after
the document commits. UIKit searches the page without a script bridge.
`FindResult` reports the number of ranges WebKit returned and the active
match (one-based, both zero for no match). Wait for completion before
passing `new FindOptions(findNext: true)` for the same query. Set
`backward: true` for the previous match and `matchCase: true` to respect
case. A new query replaces the old one. Call `stopFindInPage()` on close
to clear highlights. Document replacement also cancels pending results.
The synchronous API is unavailable on isolated pages. Counts can be
limited by WebKit; do not use find as a full-document index.

For whole-page zoom, start with `PageOptions(zoomFactor: 1.25)` or call
`$page->setZoomFactor(1.25)` for 125%. `zoomIn()`, `zoomOut()` and
`resetZoom()` use the same WebView. `zoomFactor()` includes the latest
queued step so repeated commands accumulate. Layout is asynchronous.
This uses `WKWebView.pageZoom`, not pinch magnification or injected CSS.
It does not store site preferences or synchronize zoom across web processes.
Rebuild with the matching iOS launcher.

For explicit Back and Forward, MyPHP remembers vertical geometry per
history item in memory. With automatic restoration, it can correct a return
to the top or a stale offset after resizing or page zoom. The target is the
relative center of the visible area, not a guaranteed text anchor. An isolated
read checks the page's restoration preference and height. UIKit scrolls the
view. Do not delay navigation or replay the scroll from PHP. This does not
persist offsets across launches or override manual restoration.

Use `ContentRules::compile()` in `App::whenReady()` or an `App::go()`
task to compile WebKit rules. For example, for fixed HTML that needs no
HTTP(S) or WebSocket resources, prepare the list **before** creating the
view and pass it in the page options:

```php
function offlineOptions(): \MyPHP\PageOptions
{
    $offline = \MyPHP\ContentRules::compile('preview.offline', <<<'JSON'
    [
        {"trigger":{"url-filter":"^https?://"},"action":{"type":"block"}},
        {"trigger":{"url-filter":"^wss?://"},"action":{"type":"block"}}
    ]
    JSON);
    return new \MyPHP\PageOptions(
        untrusted: true,
        devTools: \MyPHP\DevTools::Disabled,
        contentRules: [$offline],
    );
}
```

Reuse the compiled object across views. `$page->setContentRules($next)`
replaces one page's lists for subsequent loads; `$page->setContentRules()`
removes them. Reload to see the change on an existing page. Compile the
replacement first. If compilation throws, keep the previous rules or stop
before creating a view that needs them. Do not silently retry unfiltered.
WebKit caches compiled rules separately from website data. Use app-owned
rule IDs and do not put sensitive browsing data in the rules. Rebuild with
the matching iOS launcher. URL filtering is not a network sandbox.

If a test needs one HTTPS exception, put `ignore-previous-rules` **after**
the blocks in the same list. Match the whole URL, for example
`^https://example[.]com/$` for the root alone. To allow an origin, include
the scheme, exact host, any nondefault port and the slash after the
authority. An exception does not cancel blocks in a separate list. Test
both ends of a redirect and whether a previously cached script executes
after a rule change. A rejected Fetch alone does not prove that no request
was sent. The optional `--example-https` check also fetches the same root
with and without the exception.

**Local network privacy is not a WebKit filter.** Apple’s
[TN3179](https://developer.apple.com/documentation/technotes/tn3179-understanding-local-network-privacy)
says traffic originating from `WKWebView` does not require local network
access. The simulator does not implement local network privacy. Do not rely
on a permission prompt or a missing usage string to keep a document offline.
An exact URL exception for `localhost` does not also allow `127.0.0.1` or
`[::1]` on the same port. URL matching is not a check of the resolved IP.
Test native app networking separately on a real device.

**Navigation policy does not make a document offline.** For fixed HTML
that needs only inline styles, put this before any resource references:

```html
<meta http-equiv="Content-Security-Policy"
      content="default-src 'none'; style-src 'unsafe-inline'; base-uri 'none'; form-action 'none'">
```

In the 27.2 simulator, cross-origin images and classic scripts loaded
without this policy. Fetch and XMLHttpRequest could not read the other
origin's responses, but the server received both requests. WebSocket
upgrade requests also reached it. Check server receipts, not just
JavaScript errors. This policy protects the document you supply; it does
not apply to arbitrary sites or replace a network sandbox.

Isolated iOS pages do not support custom permission or popup decisions.
Non-null `setPermissionHandler()` and `setWindowOpenHandler()` callbacks
throw `Platform\Unsupported`. Passing `null` leaves native policy in place.
By default the WebKit delegate denies camera, microphone, motion and orientation
requests, cancels file selection by default from iOS 18.4 and denies geolocation
from iOS 27. Missing APIs on older systems are not proof of denial.
`Notification` was unavailable in the 27.2 simulator probe; this is not
a notification permission decision.

When an isolated page emits `renderProcessGone` (`terminated`), keep the
view but treat its document as lost. Pending finds are cancelled and
outstanding evaluations can fail. Offer a manual retry. After a committed
base-less `loadHTML()`, `reload()` or `reloadIgnoringCache()` can reissue
the original HTML even without a WebKit history item. Before the first
commit, explicitly supply your own initial document again. Wait for
`didNavigate` before using the new page. Unsaved DOM state is not restored.

Keep the same isolated `WebView` to retain a tab's browsing state.
Reloading it kept cookies, localStorage, sessionStorage and IndexedDB in
the iPadOS 27.2 simulator. Without an explicit session, a second view starts
with a different nonpersistent store. Destroy the view when closing the
tab. Do not expect persistence across launches. Cache
Storage entries could disappear on reload even when the cache name
remained. Handle a cache miss rather than relying on offline availability.

A valid HTTPS certificate does not grant the page access to the app.
Isolated iOS pages leave certificate checks to WebKit and reject non-null
`setCertificateErrorHandler()` callbacks with `Platform\Unsupported`.
For an optional online check, run `scripts/check-ios-webkit.sh <booted-UDID> --example-https`.
This explicitly loads `https://example.com/` in an isolated simulator test
view after the loopback rejection test. It does not change trust settings
or enable website access in your app.

This is a restricted preview, not a general browser. Only an explicit host
load can request a new HTTPS origin. Document navigations stay on the same
origin. Links in base-less isolated HTML, including fragment links, are
refused synchronously. History API changes are not new documents. For HTTPS,
`willNavigate` can further restrict document loads, but a deferred veto is
not a reliable way to prevent a same-document fragment change. Popups and
automatic downloads are refused. WebKit handles server trust. Permission denial depends on available
OS callbacks (file panels from iOS 18.4, geolocation from iOS 27). Do not
rely on this as a network sandbox or expose arbitrary sites before qualifying
redirects, TLS, permissions and storage on the target OS. Trusted app
frontends retain their existing bridge. Repackage with the matching launcher;
PHP-only hot reload cannot update its FFI exports.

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
over the blurred window with its menu. A nested `Menu` opens its
choices in the same panel. Back returns one level without running a
command; only choosing a leaf runs its action. The row still scrolls: a finger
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
| `.sheet` | [UIKit presentation](ui/dialog.md#iphone-and-ipad) with system and custom detents on iPhone and iPad; [Activity-owned dialog](ui/dialog.md#android) on Android |
| `.fullScreenCover` | [Full-screen task](ui/dialog.md#full-screen-tasks) in the presenting scene or Activity |
| `.popover` | [Adaptive presentation](ui/popover.md) from the visible source |
| `.confirmationDialog` | [UIKit action sheet](ui/alert-dialog.md#iphone-and-ipad) anchored to the modifier on iPhone and iPad; [system AlertDialog](ui/alert-dialog.md#android) with buttons or a list on Android |
| `.alert` | UIKit alert on iPhone and iPad; system `AlertDialog` on Android |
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
