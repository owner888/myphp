# Manual checks

What CI cannot check, to be gone through on a real machine once the
platform's work is done. CI's runners have no GPU, no sound device, no
one to press a key or look at a window: a test there proves a path runs,
not that a person sees or hears the right thing. Each check says how to
run it and what should happen; tick it once it does, or note what did
instead.

## Study pages and screenshots

- [ ] Capture long `ScrollView` / `LazyVStack` question pages with vertical plain inputs and `onBack`, with and without `--no-jit`; record PHP build, first blocked stack and page if the JIT stall returns. Compare `--delay 0.5` on continuous animation with a regular idle capture.
- [ ] Interrupt image loading, retry manually, reconnect and remount. Replace a failed URL while another window is loading it. Check bottom-bar clearance, all sheet corners, field padding, gradients and switch alignment on a phone and tablet.
- [ ] On Android confirm pre-ready desktop detection, tablet classification at ready, and a single warning for an unknown system symbol. Verify a conflicting project path stops packaging and live sync without replacing framework PHP.

## Background execution (P0-03)

- [ ] On a stock iPhone or iPad use the [scheduler setup](ios.md#system-scheduled-work) with distinct `fetch` and `processing` identifiers. Submit while active. Confirm acceptance and replacement, cancel one pending request, then submit again. Compare power/network constraints. Record device, OS, settings and actual delivery; no fixed interval or guaranteed wake. Simulator error 1 is not delivery evidence.
- [ ] Verify system delivery after OS reclamation (not a user force-quit), while the process remains alive, and while opening the app during a job. Confirm the handler reads its checkpoint without a window, exactly one completion per delivery, no late write on expiry, and a single UI initialization on scene connection. Separately test denied refresh and user force-quit; recover saved progress on the next manual launch.

- [ ] Begin two named tasks while active. End one before leaving the app, twice. From resign-active, save a checkpoint in a short Fiber and end its own request in `finally`. On iOS leave the other task outstanding until UIKit expires it. Check a single main-thread handler, no late completion of cancelled work, no leaked assertion or termination warning. Do not assume a fixed duration.
- [ ] Android: compare a transient pause, PiP, Home and a return to the app. Expire once on stop, not on pause, refuse new tasks while stopped, then start a fresh identifier on resume. Check that neither a foreground service nor a display wake lock appears.
- [ ] Desktop: compare application focus loss with system sleep and resume on macOS, Windows and Linux with logind. Check cancellation and fresh requests on wake. On each platform force termination and verify cold launch uses a durable checkpoint, never a saved identifier.

## Packaged C ABI probe (P0-02)

- Copy `tests/testdata/ffi-go/{myphp.json,main.php}` to an empty project. Run `bin/myphp ffigen -class Probe -lib probe -out "$project/Probe.php" tests/testdata/ffi-go/probe.h`. With cgo and the target compiler enabled, build the Go package and C callback shim from the repository root using `GO111MODULE=off go build -trimpath -buildmode=c-shared -o <library> ./tests/testdata/ffi-go` (iOS `c-archive`, `GOOS=ios`, target SDK and clang target in both `CGO_CFLAGS` and `CGO_LDFLAGS`). Copy only the binary to [the target input](interop.md#packaging-an-app-library).
- [ ] Run the packaged desktop launcher with `PROBE_RESULT` set to an absolute, fresh output file. Require `PASS calls=32` and the packaged library path. Inspect the signed app or extracted distribution for exactly one intended binary, and build a plain app to check isolation. Check Windows signing with the intended distribution certificate. When a replacement Linux ARM64 micro is published, verify the release digest, baseline marker and all nine `check-micro-opcache.php` modes on a non-SVE host. Repackage with an old cache and run the launcher and extracted DEB independently of the `exec` launcher.
- [ ] On iOS check `Documents/ffiprobe.txt` for `PASS calls=32 library=process` after a fresh launch and confirm the signed executable exports `_myphp_ext_probe` with no `.a` in the bundle. On Android check the dev log for `PASS calls=32 library=libprobe.so` on a stock device. Verify the release APK/AAB's native library, ELF alignment, signature and absence of duplicate assets. A simulator or ZIP inspection alone is not device evidence.

## Shared player (tests/fixtures/avplayer)

- [ ] Use **Decoders** for codec-level availability, **Check HDR** for the display report. Compare with system diagnostics, not just the presence of a frame. Test an unsupported MKV with the same timeline as an alternate MP4, then a mid-stream interruption while playing and while paused. Verify position, audio, captions, mute, rate and that clearing or opening another item cancels recovery.
- [ ] Use **Audio** and **Subtitles** to cycle options on a multi-track sample. Seek and change speed during a cue; verify overlapping captions, expiry and subtitle off. Retest after a fallback. **PiP** must enter and exit on an unlocked, supported device with the player inline. Confirm that removal or replacement during the transition restores the original window.

- [ ] Play across 1 s; seek forward past it, back, then play again. Check exactly two crossings, none from seeks, and one notification per natural end. Replace a source while buffering, cancel a token, unmount and remount, verify no duplicate deliveries. JVM-only clock check: compile the Android template's `BoundaryClock.java` with `tests/testdata/BoundaryClockTest.java` to a temporary class directory and run `java -ea -cp <dir> com.owner888.myphp.BoundaryClockTest`.
- [ ] Repeat with custom controls in landscape. Verify watermark, Play/Pause and Shrink, native Back and rotation, and a single inline output after exit. Also check standard system full screen. On an unlocked Mac confirm entry/exit of the full-screen Space and PiP restoration; check a window already in full screen stays there.
- [ ] Check queue order and repeat/disable on the second pass, multi-audio and subtitle choices, a stale option after replacement and a stream with no tracks of the requested type. Enable PiP explicitly on compatible iOS and Android hardware. Confirm no other app content enters PiP, audio focus and system close/restore work and inactive non-PiP players pause.

- [ ] Open a URL, change it during buffering, pause, seek, mute and reverse those actions. Check the centered overlay remains above the film and the slider stays at the bottom. Toggle custom controls, tap play/pause and clear the item. Check one overlay and one progress subscription after repeated mounts.
- [ ] Android: check ordinary app startup, native WebViews and the translucent EGL surface, clipped and fully visible SurfaceView, inline controls receiving touches, full-screen Back, background and rotation. On iOS check inline controls above the AVPlayerLayer and AVKit's own controls in full screen. On desktop compare the live window with the GPU-only screenshot.

### Android scoped playback (P0-01c.3)

- [ ] On a stock device with system HttpEngine, use two test accounts for the same HTTPS MP4. Check first frame, seeks, simultaneous player isolation and replacement. Check server-side **presence only** for scoped cookies on the original URL, a different host and a different path. No credential values in logs.
- [ ] Interrupt a delayed range request by removing the item. Check UI responsiveness, no stale ready event and no request under the next account. Confirm a direct file server ignoring Range and an older platform without HttpEngine fail without a shared-store retry.
- [ ] Without a loopback exception, confirm ordinary HLS uses no listener and a denied loopback policy fails explicitly for scoped HLS. Repeat with only `127.0.0.1` allowed. Check a master playlist with separate audio, fMP4 initialization, byte ranges, a protected key, live playlist refresh, seek and track switching. Verify every redirected request matches its own scope and the old routes stop responding on replacement. Do not capture the temporary playback URLs.

## Phone media (tests/fixtures/phone-media)

- [ ] Tap Check HDR display before opening a source and after changing displays. On a capable iPhone and Android device, compare known SDR, PQ, HLG and Dolby Vision MP4/HLS variants with the system player. Verify actual HDR output with display diagnostics, not the capability list or a screenshot. Try an unsupported profile and an SDR screen.
- [ ] On Android, scroll the inline video partly out of view and back, rotate, enter full screen while clipped, use the controls, return, background and reopen. Look for video outside the clip, a black surface, an obscured button or a lost playback position.

- [ ] With an unsaved draft, test a hidden chevron and a replacement leading action. Check Android Back after keyboard dismissal, cancel and complete an edge swipe, confirm once and check that explicit pop does not prompt again.
- [ ] On an iPhone with the silent switch on and media volume up, play video, network audio and a mixer sound. Start and stop recording during playback. Verify the speaker and headphones; release all outputs and check other apps can resume.
- [ ] Pick upright and rotated library photos, a small image and a large HEIC. Check the JPEG long edge, no upscaling, cancellation, multi-selection and provider failures. Omit both compression arguments to check original files.

- [ ] Stock iPhone, iPad and Android phone/tablet: verify no launch prompt. Check never asked, deny, settings grant and revoke. Start PCM, speak, check peak, stop, record M4A, stop and open the saved file. Verify mono AAC and 16 kHz with a media inspector. Test a too-short recording, interruption and audio-focus loss.
- [ ] Center camera action and equivalent sidebar action: cancel without a selection change, deny or remove the camera, then capture in both orientations. Check the JPEG orientation, limit, file lifetime and Android temporary grant revocation.
- [ ] Play actual MP4 and HLS lessons, MP3 and AAC with HTTPS. Check buffering on a slow link, starting offset, seek while paused, speed, end, failure, replacing a lesson without a layout change, full screen, Back and previous orientation. Check clipped inline views, activity recreation and background/foreground.
- [ ] Build release with a nested entry and `ios/native` C, Objective-C, Objective-C++ and Swift. Check FFI exports and signing on a stock device. Recheck simulator AVKit glass-control diagnostics during rotation.

## Android mixed fonts

- [ ] Repackage `tests/fixtures/android-stack-probe` with the current launcher. On stock Android 12 and a current device, compare regular and bold Chinese on the mixed-script row, the Latin exclamation mark and Thai letter, and the colored smiley. Repeat after changing the sample, screen density and theme. Verify emoji retain their colors and that changing the order of other script runs never changes previously shaped glyphs. Cover static and variable CJK fallback fonts where available.

## Android first-frame splash

- [ ] On stock Android 12 and a current release, record a cold start after process death. With a contrasting `android.splashBackground` and a custom foreground, check the system splash hands off directly to the native first frame. Repeat in dark mode and with the built-in icon. Verify no new wait after Back or Home and no stale gate after Activity recreation.
- [ ] Delay native window creation beyond five seconds with an asynchronous timer, not a blocking sleep. Check for the timeout log and matching background, then the late frame. Verify a visible HTML-only main WebView bypasses the wait, while an embedded WebView does not.

## Shared scheduler

- [ ] Use the PHP transport in a running desktop app; test delayed responses, a timed-out request followed by success, DNS through the resolver child and concurrent transfers. Verify the scheduler releases its watchers. On Windows check the `windows_backend` socket round-trip and hostname lookup. On Unix repeat with stream descriptors above 1024.
- [ ] Queue enough zero-delay timers to span multiple refreshes and schedule a deferred callback from the first; reverse the queues as well. Check the other queue gets a turn before the backlog empties, without skipped, duplicated or reordered jobs.

- [ ] Issue concurrent HTTP requests to a delayed local server after animations. Verify readiness, timeout and cancellation with no idle frame requests. Count PHP host entries separately from frames. Repeat with the compatibility loop selected before launch.
- [ ] Change a view task id and remove the view during a sleep and during a request. Verify cleanup, no pending sleep timer and the cancellation flag before applying late results. Try a raw JNI batch, permissions, Bluetooth, audio and a cancelled long press on stock Android.

- [ ] On each desktop check a deferred callback, two reversed deadlines and a new zero-delay timer inside another callback. A task waiting for an asynchronous reply must allow a second task to run without a nested event pump. Try a parented sheet, WebView JS including a promise, cancellation, shutdown with an outstanding wake and a window closed before a caret blink.
- [ ] On Windows run `windows_backend` and `windows_webview` in the desktop session, checking the timer order, wait duration, cookies and capture. On macOS run the optional CEF startup and teardown smoke with an authorized test bundle.

## Phone main-loop handoff

- [ ] On stock Android and iOS test a production build, no hot reload. After transitions, timers and network activity finish, check idle CPU and frame counts. Wake with one tap, IME edit and a late timer. A native modal or picker must resume its action exactly once, not spin the UI. Test concurrent HTTPS, image decode, lifecycle save and resume, cancel quit then allow quit, and cold launch again.
- [ ] Android: repeat Activity recreation and surface replacement, check EGL, WebView callbacks, and verify only one Embed startup. Compare text probes on the real failing page. iOS: check clipboard and SF Symbols plus repeated foreground and background transitions.

## Android

1. [ ] On a stock phone, build the affected app with `MYPHP_ANDROID_STACK_PROBE=1`,
   JIT on and off. Cold-launch each, open the same deep view and trigger
   newly displayed CJK text. Capture `Stack probe:` from startup through
   the action and any Java exception. Compare phase and remaining stack,
   or check for `outside_pthread_stack=1`. For a synthetic baseline, build
   `tests/fixtures/android-stack-probe`: start at depth 8, try each depth
   in order, and tap Show fresh text after each change. Stop increasing
   depth at the first failure. After a root fix, verify both debug and
   release with the affected app, not only the fixture.
2. [ ] Change in-memory state on the root screen, gesture Back, then open
   the icon once. The same process and state resume. Repeat with the Back
   button, with a keyboard/overlay/pushed page consuming Back in turn,
   and with a WebView-only window that has its own history. Home still
   resumes the app as before. An explicit `App::quit()` ends the process;
   the icon opens a fresh session on the first tap.

## Windows

0. [ ] **Running and building the app** (`bin\myphp.cmd` is the command
   on Windows): `myphp doctor` shows the Windows section (build, WebView2,
   FFmpeg, a C compiler) right; `myphp devices` lists the Windows desktop;
   `myphp run -d windows <dir>` runs an app with its log in the terminal;
   `myphp build <dir>` makes build\windows-amd64, whose <Name>.exe starts
   the app with no console window, shows the app's icon in Explorer, on
   its windows and on the taskbar (one button, not PHP's), and runs from
   another folder and another machine once the zip is unpacked there.

### The player

1. [ ] **Sound (WASAPI)**: a film plays with its sound on the default
   output, in time with the picture; pause, seek and a rate of 1.5 keep
   it in time. The Audio menu lists the outputs ("wasapi/…", by their
   names), and choosing another moves the sound there. Unplugging the
   headphones that play goes on (on the system's default output) rather
   than stopping.
2. [ ] **Hardware decoding (D3D11VA)**: on a machine with a GPU, an H.264
   or HEVC film with hardware decoding on logs "decodes with D3D11VA" at
   debug, and the Inspector names it ("FFmpeg h264 (D3D11VA)"); the
   picture is right (no green or torn frames), and turning hardware
   decoding off and on while it plays goes on from where it was.
3. [ ] **Media controls (SystemMediaTransportControls)**: while a film
   plays, the volume flyout (and the lock screen) show its name, its
   position moving, and Play/Pause. Their Play/Pause, the keyboard's
   media keys and dragging the flyout's position drive the player, and
   the app does not crash: the controls' events must come on the main
   thread (`Windows\NowPlaying`'s handlers are not agile). Closing the
   film takes it out of the flyout.
4. [ ] **Thumbnails (WIC's JPEGs)**: hovering the timeline shows the
   frames there, and they come back from the cache on the next run.

### Web pages (WebView2)

5. [ ] **A web view in native UI** (examples/embed-webview): it sits where
   the content puts it, follows a resize and a scroll, and is clipped by
   what scrolls it; native UI drawn over it does not show there (a known
   deviation: a child window, not composition).
6. [ ] **DevTools, downloads, new windows**: F12 (with devTools on) opens
   the inspector; a download asks where to save, lands there, and is told
   at its end; a link with target=_blank or window.open() is the app's to
   open.
7. [ ] **Permissions**: a page asking for the camera, the microphone or
   the location gets the app's answer (allowed or denied), and the
   system's indicator shows while the camera is in use.

### Files

8. [ ] **A document renamed elsewhere** (examples/documents): renamed or
   moved in Explorer, the window follows it; edited in another editor, an
   unedited document reloads, an edited one asks at its next save.

### What CI checked by its API, to look at

9. [ ] **Menus**: the menu bar and the context menus follow the system's
   dark mode and look as Windows 11's (rounded, spaced), their icons and
   shortcuts aligned; the tray icon shows, its menu opens by left and
   right click.
10. [ ] **Text input**: Chinese and Japanese through the system's IME:
    the candidate window by the caret, composing shown in the field,
    the committed text right.
11. [ ] **Notifications and global shortcuts**: a notification shows (its
    click told to the app); a global shortcut works while another app
    has the keyboard.
12. [ ] **The clipboard with other apps**: text, HTML and an image copied
    from the app paste into Word or Paint, and theirs into the app.
13. [ ] **A prompt and a login** (a page's prompt(), the player's open
    URL and its login): the dialog sits over its window, sized to its
    texts (a long Chinese prompt wraps, nothing clipped) at 100% and 150%
    scaling; Tab, Enter and Escape work, IME types into the field; a
    login's fields show their placeholders, the password hidden.
14. [ ] **The taskbar**: a window's progress shows on its button (normal,
    paused, error, indeterminate); Dock::setIcon changes the title bar's
    and the button's icon (and Alt+Tab's), '' brings the executable's
    back; a bounce flashes the button till the app comes forward; the
    about panel shows the name, versions and copyright.
15. [ ] **Icons and apps**: Shell::fileIcon of a file, a folder, an .exe
    and a shell:AppsFolder item look as Explorer shows them, edges
    smooth (straight alpha, not dark fringes); the Start menu's apps list
    with their names in the user's language.
16. [ ] **A page's capture, PDF and sound**: the PNG looks as the page
    shows; the PDF opens, laid out for print, at the size asked; muting a
    page playing sound silences it, isAudible true while it plays; picture
    in picture floats the page's video and is told as on.
17. [ ] **Dragging out** (the player's playlist, examples with draggable
    items): a file dragged to Explorer copies it (Shift moves it), text
    and a link dragged into Notepad, Word or Edge land there; the drag
    shows its preview under the pointer, sharp at 150%; Escape cancels it;
    dragging between two windows of the app moves the item as it is.
18. [ ] **Dropping in**: files from Explorer, text from Word and a link
    from Edge dropped on native UI are taken where the content takes
    them (the pointer's badge shows copy, or none where it does not);
    over a web page, the page takes them as Edge would.
19. [ ] **The system's symbols** (the player's toolbar and menus, the log
    viewer): each icon means what macOS's does, centered in its square
    and as heavy as the text beside it; on Windows 10 (Segoe MDL2 Assets)
    too. The ones drawn as Material Symbols do not clash.
20. [ ] **Materials** (a window with `vibrancy: 'mica'`, a popover's
    `'popover'`): on Windows 11 22H2 or later, Mica (or Acrylic) shows
    behind the content and the page, follows the desktop's wallpaper and
    dims when the window is inactive; the content's own backgrounds draw
    over it; resizing does not flash black. On Windows 10 the window is as
    without one. `blur()` hands the keyboard to the window below.
21. [ ] **The installer** (`myphp build`, then the setup .exe): it installs
    for the user without asking for administrator rights, in Chinese on a
    Chinese Windows; the Start menu shortcut and, when ticked, the desktop
    one open the app with its icon; Settings > Apps lists it with its
    version and publisher and uninstalls it cleanly; installing over a
    running app asks to close it first; a file of the app's type opens in
    it from Explorer, a link of its URL scheme from the browser.
22. [ ] **Signing** (windows.certificate with a real .pfx, or
    signCommand): the launcher, the installer and Uninstall.exe show a
    valid signature in their properties; SmartScreen names the publisher.
23. [ ] **Updates** (updates in myphp.json, two versions published):
    the older one finds the newer, downloads it (a delta when published),
    installs it once it quits, relaunches after App::relaunch(), the
    uninstaller still there; `irm <url>/install.ps1 | iex` installs the
    latest on another PC, and again over a running one.

## iOS

0. [ ] **Running, hot reload and building** (`myphp doctor`, `myphp devices`,
   `myphp run -d ios <dir>`, `myphp build -platform ios/arm64 <dir>`):
   `myphp doctor` shows the Apple & iOS Toolchain and both iOS runtimes
   (device and simulator) built; `myphp devices` lists booted/available
   iPhone and iPad simulators and any connected physical iPhone/iPad;
   `myphp run -d ios examples/mobile` boots the simulator if needed,
   installs and launches the app, streams its colored `os_log` lines, and
   hot reloads (`r` or saving `view.php`) with the state kept and hot
   restarts (`R`) in under a second; `myphp build -platform ios/arm64` produces
   `<out>/<name>.app` and `<out>/<name>.ipa`.
1. [ ] **The safe area, orientation and iPad adaptive layout**
   (`examples/mobile`, `examples/airpods`): on an iPhone the navigation bar
   reaches into the status bar / Dynamic Island, the tab bar floats over
   the home indicator, and what scrolls goes under both to the screen's
   edges; rotating the device or simulator updates the window bounds and
   safe-area insets on the next frame; on an iPad simulator held upright
   `TabView(.sidebarAdaptable)` shows the tabs as a top capsule, and on its
   side as a sidebar, while `.sheet` centers as a page sheet over the
   dimmed window.
2. [ ] **Liquid Glass and system materials** (`examples/mobile`,
   `examples/airpods`): on iOS 26+ the tab bar and navigation bar buttons
   use `UIGlassEffect` (and `UIBlurEffect` on iOS 16–18) over the Metal
   view, blurring the scrolling content beneath while their icons and
   labels paint crisp in the overlay Metal view (`g_over_view`) and all
   touches pass through to PHP's hit-testing.
3. [ ] **Touch, gestures and scrolling physics** (`examples/mobile`,
   `examples/airpods`): the 200 000-row list scrolls at 60–120 Hz with
   inertial fling; dragging a row sideways locks horizontally (8 pt
   directional lock) to reveal `swipeActions` (half swipe stays open, full
   swipe slides out and runs the first action, a tap on an open row closes
   it); pulling down at the top of the ”我的“ tab rubber-bands and triggers
   `refreshable`; long-pressing a packet row in `examples/airpods` plays a
   medium haptic, blurs the background, lifts the row, and tracks the held
   finger across the `contextMenu` items to choose on lift; swiping from
   the leading edge pops a pushed `NavigationStack` page interactively.
4. [ ] **Text input and Chinese/Japanese IME** (`examples/mobile`,
   `examples/text-input`): tapping a `TextField` raises the software
   keyboard and `safeArea` keeps the field above it; switching to the
   Chinese or Japanese keyboard inside iOS composes underlined marked text
   in the field, backspace edits the composition, and choosing a candidate
   commits it; with a hardware keyboard attached, the candidate bar sits
   by the field's caret (`placeCaret`); tapping outside dismisses the
   keyboard.
5. [ ] **Pickers, alerts and sheets** (`examples/mobile`): ”选图片“ opens
   `PHPickerViewController` (without asking for library permission),
   ”选文件“ opens `UIDocumentPickerViewController`, and the chosen photo
   or file is copied into `tmp/open/<id>/` under its own name and decoded
   off the main thread (`CoreImage`) to show in the form; `sheet`,
   `confirmationDialog` and `alert` open, animate and dismiss. In an
   open confirmation sheet, title and choices have one-pixel separators;
   the separate cancel row honors a custom cancel-role title and its
   default label follows the view locale when it differs from the app's.
6. [ ] **System settings, appearance and localization** (`examples/airpods`,
   `examples/mobile`): toggling Dark Mode, changing Settings > Display >
   Text Size (Dynamic Type) or toggling Reduce Motion updates the running
   app; choosing Light/Dark, a text size (up to the accessibility sizes,
   where the three battery cards stack vertically) or English / 简体中文 in
   `examples/airpods`'s Settings tab updates the window and UIKit's glass
   at once; `App::locale()` and `App::region()` follow iOS's language and
   regional formats.
7. [ ] **VoiceOver** (`examples/airpods`, Settings > Accessibility >
   VoiceOver): swiping moves VoiceOver's cursor through the elements in
   reading order and scrolls offscreen list rows into view; double-tapping
   activates buttons, tabs and switches (announcing "1" / "0"); swiping up
   or down on a slider adjusts it, and on a row with `swipeActions` or
   `contextMenu` offers the actions and "Show Menu"; a two-finger scrub
   dismisses an open sheet, menu or alert.
8. [ ] **HTTPS, Keychain, Clipboard, Haptics, Notifications and WebView**
   (`examples/mobile`, `examples/webview`): ”HTTPS GET example.com“ in
   `examples/mobile` succeeds over bundled `libcurl` + OpenSSL with
   `cacert.pem`; each button in ”触感 Haptics“ plays its feedback on a
   physical iPhone's Taptic Engine; `Secrets` stores, reads and deletes in
   the iOS Keychain; `Clipboard` copies and pastes text and PNG images
   with other iOS apps; local notifications show a banner and report their
   click to `App::onNotificationClick`; an embedded `WebView`
   (`Context::webView`) loads HTML/URLs, exchanges IPC messages with PHP
   via `window.myphp`, and answers `Page::eval()`.

## Android

0. [x] **Running, hot reload and release building** (`myphp doctor`, `myphp devices`,
   `myphp run -d android <dir>`, `myphp build -platform android/arm64 <dir>`):
   `myphp doctor` shows the Android SDK, NDK, and runtime built without
   `memfd_create` (`ac_cv_func_memfd_create=no` so an `Enforcing` SELinux
   emulator or stock phone allows OPcache's lock in `cacheDir`); `myphp run`
   bundles `.php` assets for live hot reload; `myphp build` compiles the
   application and pruned framework into `lib/arm64-v8a/libapp.so` (16 KB
   page-aligned, ~8.3 MB APK, zero `.php` source files in the APK or extracted
   to `filesDir`) and writes `.myphp-assets-list` so `MyphpActivity` copies
   only app-owned resources.

## Linux (Docker / Xvfb verification on macOS)

0. [x] **Containerized Xvfb verification and screenshot**: on a Mac without a
   Linux desktop, verify a built `linux/arm64` static binary (or source run)
   inside Docker (`myphp-linux-gui:latest`) under `xvfb-run -a` and capture
   a PNG via `myphp screenshot -out <path>.png <dir>` (or an X11 window dump)
   to inspect layout, GTK 3/OpenGL rendering and exit status.
