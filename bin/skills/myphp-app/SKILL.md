---
name: myphp-app
description: Build, debug and optimize PHP apps with MyPHP's native GPU SwiftUI-style views on macOS, Windows, Linux, iOS, iPadOS and Android. Use for project setup, headless tests, screenshots, packaging, UI automation and replay, performance profiling, scroll jank, repeated view builds, memory leaks, slow HTTP requests, CPU/GPU bottlenecks and regression testing.
---

# Writing MyPHP Apps

Use `myphp upgrade --check` for a read-only check. A requested `myphp upgrade` can change the global SDK major constraint and affect all apps using it. Verify with `myphp version`. Project-local dependencies are separate; never change their constraints as part of a global SDK upgrade.

For examples and regression tests matching the installed SDK, locate it with `composer global show owner888/myphp --path` (or `vendor/owner888/myphp` for a local install). Read its `examples/`, `tests/` and public `docs/` in place. Do not copy those directories into the app.

## Performance debugging and optimization

For a reported slowdown or a performance check, measure the affected action before editing. Routine feature work does not require profiling. Check `myphp version`, `myphp profile --help` and `myphp replay --help` against the project's SDK first. If a command is missing, report the mismatch; don't silently change SDKs.

| Symptom or task | Start here |
|---|---|
| Stutter or slow scrolling | Capture `MYPHP_FRAME_TRACE=120` in desktop development; `myphp profile --frames --budget-ms 8.333 frames.log` (120 Hz example) separates build, layout, paint and callback costs. Check `workload.scrollFirstTwo` vs `scrollLater`, `nodesBuilt`, `lazyBodiesReused`, `recordNs` inside `otherNs` and `imageLevelNs` inside `paintNs`. Check total P95 and over-budget counts, not just median paint. Measure press cancellation, steady touch scrolling and first image paint separately. Reused rows still update hit geometry and paint. Plain text and matching card shadows can reuse drawing work automatically; compare paced and continuous runs. Do not split cards or duplicate the image cache to work around scroll costs. |
| Repeated or expensive view builds | Add `--frame-views` to native desktop replay for project sites; check Inspector for rebuild reasons. For a slow push, compare outgoing and incoming row calls over the first two transition frames, separate from the press. |
| High PHP CPU | `myphp profile --cpu cpu.log` needs a separate capture with the optional trusted host probe. |
| Memory growth after navigation | `myphp profile --memory memory.log`; compare repeated closed states after GC. |
| Slow or duplicate requests | `myphp profile --http http.log`; check transport, timing, retries and intent. |
| GPU bottleneck | `--frame-gpu` for macOS replay or iOS frame tracing; check Metal coverage, not inferred FPS. |
| Android or iOS draw costs | Development `--frame-trace` and `myphp profile --frames phone.log`, not desktop replay. |
| Unknown cause | Prefer `myphp profile --diagnose report.json` on existing evidence. For a safe native desktop scenario, use `myphp replay --diagnostics`. |
| Verify a fix | `myphp profile --compare before.json after.json` or paired desktop `--diagnostics --rounds 3 --against PROJECT`. |

Read [capture and replay instructions](#capture-and-replay) before launching. Replay repeats real actions; use trusted projects and disposable data only. Verify the same state and stable screenshots after one change, then check without probes. Report incomplete evidence rather than claiming a speedup.

## App development

MyPHP renders SwiftUI-style declarative views directly on the GPU in pure PHP 8.4+/8.5 (`src/UI/Declarative/functions.php`). Use SwiftUI's view names and modifiers in **valid PHP syntax** — never invent React, HTML, or CSS APIs.

For a photo viewer use `ZoomableView()(Image($photo)->resizable()->scaledToFit())`. On iOS, iPadOS and Android repackage with the current launcher for two-finger zoom. For custom scaling `MagnifyGesture` reports the total factor since the pinch began, not a per-frame multiplier.

Use `DragGestureValue::translation` for touch drags. A changed lift position can arrive in `onChanged` immediately before `onEnded`.

On touch hosts, use `->popover()` for an anchored in-window panel. Do not create a second window for it. Desktop flyouts keep their normal behavior. The content sets the panel size. Put `padding()` inside its `frame()`; do not subtract platform insets. A wide anchor does not stretch the panel.

On iOS, `ShareLink($item)` in a view or menu presents UIKit activities, not a clipboard fallback. For a custom action, `MyPHP\Native\iOS::share($item)` reports presentation, not delivery. Share only intended public web links or plain text.

On iOS call `$page->downloadCurrentPDF($confirmedURL)` only on explicit Save for the current isolated HTTPS PDF. This is a new same-address GET with PDF MIME required, not a cached byte copy. Observe `downloadExported` for the Files outcome.

On iOS `$page->print()` requests the system print panel for a visible, trusted isolated HTTPS page. Call only from an explicit user action. An unavailable panel throws; presentation is not print completion.

On iOS `$page->articleParagraphs($confirmedURL)` returns a bounded list of untrusted plain strings for an explicit reading action on the active isolated HTTPS document. Expect `[]` on refusal or unsuitable content. Render verbatim, never as HTML or commands.

From an app task, `$page->viewportThumbnail($confirmedHTTPSURL)` returns a small JPEG of the upper visible viewport of a secure isolated iOS page, or null. Check page identity again before presenting. Never retain private snapshots. Rebuild the matching launcher.

On iOS, current-frame `keyboardShortcut` registrations can also use Command with digits, brackets, comma or `-`, `=`, `+`, and Shift-Command with an ASCII letter. Editing A/C/V/X/Z remains with the responder. System shortcuts may win. Repackage the launcher and PHP together.

On iPadOS 13.4+ the Metal surface routes indirect pointer hover and continuous or discrete scroll gestures. Set `UIApplicationSupportsIndirectInputEvents` to `true` in `ios.infoPlist` for distinct pointer events. Existing scroll containers handle deltas. WebKit owns input in web regions. `Env::$supportsTouch` describes the window’s touch controls, not the last event. `Env::$pointerActive` means a pointer is currently inside the window, not that a mouse is connected. Both can be true. Use `onHover` and `onContinuousHover` for pointer feedback: a finger can still press, drag or scroll but does not enter hover. Never remove a touch action just because a pointer entered.

Pinching a native view, hovering over a control and scrolling a list with a wheel use separate events in the same iPad window. Package the launcher and PHP bindings together; a live PHP reload cannot update the native event layout.

Use `dropDestination(for: new \MyPHP\Transfer\DropOptions([\MyPHP\Transfer\Format::URI_LIST, \MyPHP\Transfer\Format::TEXT]), action: ...)` on a visible native iOS control. One copy only: HTTP(S) URL or a UTF-8 plain text provider up to 16 KiB. No file paths, HTML, drag source, hover feedback or privileged meaning. Review before use. Rebuild the launcher and PHP together.

On iOS, a declarative dialog or menu on top temporarily excludes the underlying WKWebView from the accessibility traversal. Keep action labels and values meaningful; test dismissal and focus with VoiceOver. Rebuild the launcher.

On iPad, opt into UIKit scenes with `UIApplicationSceneManifest` in `ios.infoPlist` (enable `UIApplicationSupportsMultipleScenes`, retain the Default MyphpSceneDelegate application configuration). After startup preparation, call `MyPHP\Native\iOS::windows(connect:, resign:, openURL:)` once. Connect receives an integer connection ID and the UIKit session identifier; synchronously construct one declarative `Window` per connection. Resign receives the connection ID, and openURL receives that ID and an untrusted string. Release state on `closed`, not on resign. To allow later connections, install an `App::onWindowAllClosed()` listener. `iOS::openWindow()` requests activation from the active scene, not proof of creation. Use independent state, keep long-lived tasks bound to explicit windows and recheck ownership after suspension. Repackage with the matching launcher.

`MyPHP\Native\iOS::openWindow(bin2hex(random_bytes(16)))` can correlate a new scene. Check the third connect argument against a short-lived, single-use pending ticket (empty for ordinary connections); never trust it alone or place document data in the activity. `$view->moveTo($window)` can transfer a settled, isolated iPad WKWebView including history, not a new load. Require compatible page/session policies. Keep the original tab until success.

An isolated iPad address load now also captures the outgoing history entry’s geometry before WebKit starts loading. This helps an immediate Back that would otherwise land at the top. Restore only on a live matching entry with automatic restoration, not from the URL alone.

On iPad use `draggable(value: $object)` without public data and `dropDestination(for: YourClass::class, action: ...)` for a long-press transfer to another connected window. Keep the object stable until delivery. No URL or bytes are exported. The receiver must check ownership, eligibility and whether to move the underlying resource.

On isolated iOS 18+ WebKit, `Page::certificateChain()` returns display metadata for the committed HTTPS chain, leaf first (`subject`, `sha256` uppercase hex, `notBefore` / `notAfter` Unix seconds). Empty means unavailable, including a cached page without a trust object. Inspect after load, discard on navigation and never use it to grant a TLS exception.

On iOS, `App::onMemoryPressure()` delivers UIKit `Warning` events only; release reproducible caches, not unsaved work. There is no recovery callback.

The standard `Window::newWebView()` uses the system engine. On iOS it keeps the normal WebKit canvas unless `WebViewOptions(transparent: true)` is requested. Keep controls above the page hit-testable: UIKit excludes their rectangles from web input. `WebEngine::Chromium` is an experimental macOS arm64 **restricted preview** requiring an explicitly initialized bundled CEF development runtime, untrusted documents, no bridge, default local fixtures and separately enabled restricted HTTP(S) mode; explicitly opt in with `"chromium": true` for the macOS arm64 static/ad-hoc development bundle (`myphp run -d macos`); no hot reload, full production permissions/profiles or release signing yet. Bundled remote mode uses default and optional named native persistent profiles in UserData/Chromium, including session cookies; `smoke-profile` tests restart with synthetic loopback data, both cookie types and LocalStorage verified with normal real keychain consent on macOS; at-rest encryption and stable signing/authorization pending. Never use real credentials in this preview. Chromium `Page::clearSiteData($confirmedURL, fn(bool $ok) => …)` clears the current HTTP(S) origin via a fixed native operation; user confirmation, stale-origin rejection, async result, and live-page re-creation/shared cookie caveats. `MyPHP\Plugins\Chromium\Profile::resetOnQuit()` schedules all-profile engine-root reset after confirmed normal quit; cancelResetOnQuit/resetPending manage delayed quit, takeResetResult on next launch. `smoke-profile-reset` isolated test passed; app data and downloaded files outside root kept. Named profiles: persist Profile::newId(), prepare(id) inside App::go/whenReady before newWebView with chromiumProfile: id; no fallback, keep immutable page context and scoped tab/icon routing; same ID shares, distinct IDs isolated. `smoke-profiles`/reset pass; developer Default/Work real-keychain product restart passed; three-context desktop smoke and production at-rest encryption pending. Named resetNamedOnQuit/deleteNamedOnQuit only retire selected child after shutdown, read namedResetResult and save successful catalog delete before ackNamedResetResult(token); app-confirmed, no Default deletion; actual named-reset and packaged product lifecycle smoke pass. PrivateProfile::create() inside App::go/whenReady, chromiumPrivate: context on that window's WebViews (exclusive of named profile), close after window/page teardown; explicit memory-only app state, no persistent IDs, menu owner routing. `smoke-private` and packaged menu/lifecycle/restart pass; no external-trace/anonymity claim. Chromium setPermissionHandler uses explicit user Allow/Deny/Dismiss, secure exact origin/main media frame and generic no-subframe policy, native TCC for media, current-site sitePermissions/resetSitePermissions only; real notification/geo-denial/profile restart and packaged scope test passed. Actual location grant/delivery and detailed system consent pending; real macOS camera/mic verified. Chromium setAuthHandler explicit secure same-navigation-origin Basic/Digest, native login in app Fiber, no saved app credentials, strict TLS no exception; setFileSelectionHandler requires actual user-selected regular files via Dialog::open, single/multiple main-only, no folder/save/default path. Real auth/TLS/multipart smoke and packaged auth lifecycle pass, desktop dialogs separate. Chromium preview adds `Page::stop`, `reloadIgnoringCache`, `setZoomFactor`/`zoomFactor`, `zoomIn`/`zoomOut`/`resetZoom` (CEF native steps, system factor steps), `loadingChanged` (loading, back, forward), and `addressChanged` (main-frame URL including same-document, not a new document commit); system backends retain their existing events and query APIs. Chromium `newTabRequested` optionally routes main-frame user-gesture HTTP(S) tab URL/background requests to the app, never native popup/opener/POST replay; without a listener nothing opens. Chromium native `Page::findInPageAsync($text, $completion, new FindOptions(...))` delivers one final FindResult; await it before next/previous, stopFindInPage clears/cancels, new query supersedes. Pinned CEF M158 upstream #4372 prevents find scroll despite count/highlight; `smoke-find-scroll` is the viewport gate, do not emulate or downgrade. Chromium has restricted native page/link/image/selection/edit context menus; an app's `newTabRequested` listener enables open-in-tab, no PHP menu customization or DevTools. Chromium download opt-in via `willDownload` with empty default path; explicit user Save As absolute path or cancel, `downloadProgress` and owning Page pause/resume/cancel; retain active source, quarantine checked, no automatic open. Chromium `faviconChanged` opt-in yields native cookie-free bounded PNG with document URL; use a session origin cache and `Label('Title', image: $bitmap)->tag()` for native sidebar. Keep the active WebView mounted from navigation request, independent of commit/finish; internal `smoke-progressive`/`smoke-stop` test early rendering opportunity and cancellation (visible paint needs interactive verification). Chromium `myphp run -d macos` uses normal LaunchServices foreground app launch, tails temporary stdout/stderr until quit (not exact app exit status); macOS activation is cooperative/asynchronous; for an initial hidden window use `readyToShow` then `App::later` to show after its first frame, and observe `App::onDidBecomeActive()` rather than repeatedly requesting focus. Prefer system WebViews for ordinary apps (`examples/chromium-preview`).

For iOS/iPadOS system launches, declare `BGTaskSchedulerPermittedIdentifiers` and `UIBackgroundModes` (`fetch` for refresh, `processing` for processing) in `ios.infoPlist`. Register each identifier once with `BGTaskScheduler::shared()->register(forTaskWithIdentifier: $id, using: null, launchHandler: $handler)` **before** `App::run()`. A job may run before `whenReady` and without a window. Persist checkpoints; install a fast `expirationHandler`, then call `setTaskCompleted(success: $ok)` in `finally`. Handle registration failure and submission exceptions. Never promise a wake time. Other platforms do not yet schedule these requests. See `docs/ios.md`.

For a short save already in progress, `UIApplication::shared()->beginBackgroundTask(withName: 'Save', expirationHandler: $stop)` requests time, not a worker. Check `UIBackgroundTaskIdentifier::invalid()` and pair each valid token with `endBackgroundTask($id)` in `finally`. Expiration must not wait; cancel work cooperatively and resume from a checkpoint, not the old token. Only UIKit grants extra execution time. Android expires at activity stop and desktops on reported suspend. This is not a scheduler or a guarantee after process death. See `docs/app.md`.

On phones keep `App::run()` last: it registers callbacks and returns to the OS. Put teardown in `App::onQuit()`; save on resign-active. All five system UI loops share MyPHP scheduling. `Button` and menu actions, `whenReady`, `App::after()` and page `domReady`/`didFinishLoad` listeners run in Fibers. From other callbacks use `App::go()` for pending waits, HTTP or native dialogs. `App::after(0, $fn)` defers a task that may suspend. A pending wait on the UI stack throws, never pumps another frame. `App::later()` is for short main-stack calls (including raw Android JNI), not blocking work. For raw JNI with a return value use `MyPHP\Native\Jni::onMain($fn)`. Keep `App::after()`’s timer id and use `App::cancelTimer($id)` if the callback should not start. A disappearing or rekeyed `->task()` cancels its sleep; after I/O check `App::isTaskCancelled()` before updating UI. Start HTTP in `whenReady` or later for native socket readiness on all five platforms. A preselected standalone network loop or missing desktop stream exports logs a compatibility warning. Large queues yield between callbacks, not during synchronous work. Use system async APIs rather than adding threads or polling loops.

Use `VTIsHardwareDecodeSupported(kCMVideoCodecType_HEVC)` to choose among encodings, not to label a playing item as hardware decoded. HDR eligibility and PiP availability are separate checks. Verify actual output on device. `tests/fixtures/avplayer` exercises fallback, tracks, hardware queries and PiP.

For Android track selection, query the prepared item's audible or legible group. Select audio before playback on restricted devices; handle native refusal. WebVTT/SubRip samples are plain text when the system exposes them. Do not assume every MKV stream has playable tracks.

For equivalent video sources only, use the MyPHP extension `AVPlayerItem(url: $url, fallbackAssets: [new AVURLAsset(url: $backup)])`. Configure each candidate's credentials separately. Re-query the current asset and selection groups on replacement; use queues for different episodes.

For a media server requiring a specific User-Agent, pass `new AVURLAsset(url: $url, options: [AVURLAssetHTTPUserAgentKey => 'MyPHP/1.0'])` to `AVPlayerItem(asset: …)`; never include credentials. For scoped media cookies, pass `AVURLAssetHTTPCookiesKey` a list of `MyPHP\Cookie` objects. Android keeps system MediaPlayer. Scoped cookies require system HttpEngine (API 34 or S extension 7+): HTTP 206 direct files use MediaDataSource, HLS uses a per-asset loopback listener. For scoped HLS, allow only `127.0.0.1` in `android.cleartextDomains` if needed. Never log temporary playback URLs. Rebuild phone launchers and verify HLS segment requests on target devices.

Video on all five platforms: keep `new AVPlayer(url: $url)` in app state. `VideoPlayer(player: $player, videoOverlay: fn() => Text('Lesson'))` draws the inline overlay under the transport bar; `->showsPlaybackControls(false)` hides the bar. Prepare paused, then `play()` / `pause()`, `seek(to: new CMTime(seconds: 12, preferredTimescale: 600))`, `replaceCurrentItem(with: new AVPlayerItem(url: $url))`, `replaceCurrentItem(with: null)` to release. Observe `timeControlStatus`, `currentItem`, `status`, `error`, `rate`, `volume`, `isMuted`. Keep `addPeriodicTimeObserver(forInterval: 0.5, queue: null, using: $callback)` tokens and call `removeTimeObserver($token)`. See [video signatures](references/api/video.md). `AVPlayer::availableHDRModes()` reports advertised phone formats, not playback status. Rebuild and verify on hardware. `VideoPlayer` takes only an optional AVPlayer and videoOverlay. No alternate player types or options. All five platforms support `addBoundaryTimeObserver(forTimes: …, queue: null, using: …)` and `removeTimeObserver`. Use `onReceive` with `AVPlayerItem::didPlayToEndTimeNotification`. See [player usage](references/usage.md#videoplayer-and-avplayer) for queues, loops, custom controls, full screen, track selection and picture in picture.

For network audio or Android MP3/AAC/M4A use `new AVPlayer(url: $url)` without a view. Use `Audio::newPlayer($path)` for local WAV/Vorbis mixer voices. Use `MyPHP\Camera::capture()` from a task (temporary JPEG, null on cancel, failure throws). Set `NSCameraUsageDescription` and `NSMicrophoneUsageDescription` in `ios.infoPlist` as needed; add Android RECORD_AUDIO in `android/manifest-permissions.xml` only for recording. Ask on tap via `MyPHP\Audio\Capture::authorize()`; `open(16000)` for PCM or `record($absoluteNewM4a)` then `stop()` before upload. Prefer HTTPS. Put app C/Objective-C/Objective-C++/Swift in `ios/native`, export `myphp_ext_*` C functions; `ios.frameworks` adds system frameworks. Rebuild and test on stock phones.

Use `NavigationStack()($page)->toolbarBackground($gradientView)` for a continuous background. `TabAction('Photo', $capture, image: $bitmap, imageSize: 56)` between equal groups raises a center action without selection. The phone icon size defaults to 24 points. There is no accent disk unless you pass `showsBackground: true`. `TabRole::prominentInline` is selectable in place; `prominent` remains trailing. Android supports `eye`, `eye.slash`, `mic`, `mic.slash` and their `.fill` variants.

Set `android.splashBackground` in `myphp.json` to an opaque hex color matching the first screen (defaults to the configured opaque hex `android.iconBackground`, otherwise white). Rebuild to apply. Android holds the system splash until the first successful EGL swap or a visible main WebView. Keep startup nonblocking; the five-second fallback needs the main loop.

On Android, use `Window::newWebView()` with declarative `WebView($view)` inside a native window (clipped rectangular overlay, activity pause/resume and focused keyboard dispatch; native popovers cannot cover it), or `WindowOptions::html` / HTTP(S) `url` for a main system WebView without EGL (`examples/html-window`). Main pages do not expose PHP IPC; bundled frontend/file URLs, bridge/preload scripts and full page callbacks are not implemented. Android's system Back follows keyboard, presented UI or page history first; Back at the root backgrounds the task without `App::quit()`. Reopening resumes the PHP session if the process still lives. For mobile galleries, use `Dialog::open` with image-only `FileFilter`s and `multiple: true` (system picker; only returned files). For hierarchical drill-down use `NavigationStack`; for a selectable list and detail use one adaptive `NavigationSplitView`. See `examples/form` for adapting fixed desktop field rows to full-width fields and a touch Send button using `GeometryReader`, without branching on OS. Put runtime resources in the project's `resources/` directory or list extra directories/files in `myphp.json`'s `resources` array. All five packagers collect them by the same rules; platform subdirectories such as `resources/android-arm64` and `resources/ios-arm64` are merged only on their target. Read with `App::path(PathName::Resources)` in packaged apps.

For games, navigation or playback, use `App::setIdleTimerDisabled(true)` in `App::whenReady()` and `App::setIdleTimerDisabled(false)` when done. Default is false; `App::isIdleTimerDisabled()` reports the app's own request, not the display's actual state. Prefer this to changing system power settings; use `Power::keepAwake()` for independent scoped requests.

Desktop micro runtime source builds use StaticPHP 3.0.0 (Zig/glibc on Linux); prebuilt runtimes remain the default. macOS/Linux micro packages enable OPcache and tracing JIT by default and reject older runtimes in this mode. Use `MYPHP_MICRO_JIT=0 myphp build` to turn both off. This does not relax the managed Linux ARM64 baseline check: use an ARMv8-A marked prebuilt or run `MYPHP_BUILD_FROM_SOURCE=1 myphp micro` on Linux ARM64 and repackage. macOS adds only the main executable’s `allow-jit` entitlement. iOS and iPadOS explicitly enable OPcache and cache fresh scripts in the long-lived Embed request, but keep PHP JIT off for ordinary distribution; use the benchmark (including `opcache_loaded`, `script_cached` and INI values) to verify actual caching on a stock device, not just simulator startup. Android ARM64 enables tracing JIT by default in debug and release and downloads the matching prebuilt runtime when available; set `MYPHP_ANDROID_JIT=0` for `myphp build -platform android/arm64` or `myphp run -d android` to use the separate non-JIT runtime. Verify the actual release on stock devices. To diagnose an Android native-text stack failure, build with `MYPHP_ANDROID_STACK_PROBE=1` and compare the same app with JIT on/off; the probe measures the existing UI thread stack and flags calls outside it. See `docs/android.md`. The `examples/jit-benchmark` app compares actual PHP file workloads with JIT off/on; Start Monitor logs repeated PHP timing, heap, GC, OPcache and JIT buffer samples (not FPS or RSS); see `docs/android.md`. For real app profiling use `MYPHP_STATS=30` with INFO logging to capture actual elapsed-time draw rate, CPU draw duration and memory; see `docs/ui/rendering.md`.

**Automatic Observation (SwiftUI `@Observable`)**: ordinary PHP state objects bound to views (e.g. `Content::file(..., $state)`) are automatically observed. No annotation, base class, `State<T>` wrapper, Property Hooks or manual refresh is needed for ordinary properties. `Observer` tracks closure dependencies and detects changes after UI actions, fibers, timers and app events. Use closure children (`fn() => …`) or `Computed` to retain unchanged subtrees. For deeper nested mutations or state reached through globals/statics, use `State<T>` or explicit Property Hooks (`Observer::get` / `Observer::set`). See `docs/ui/views.md` and `docs/ui/performance.md`. To diagnose updates, open Inspector → Elements → Properties: `scope` describes the latest pass, `last build` the reason for the last rebuild (dependency names only). In a framework checkout, `php tests/bench.php --json` counts headless work, not GPU time; `php tests/run.php replay` compares fixed-clock checkpoints. Compare `work.textMeasures` separately from layout visits. `php tests/replay-macos.php` checks grid scope release and warm atlas stability. A covered window is not evidence of foreground idle power.

## Capture and replay

For a repeatable native desktop workflow, inspect `myphp screenshot -tree nodes.json .`, then write a bounded JSON plan (`docs/automation.md#desktop-scenarios`). Run `myphp replay --out NEW_BASE scenario.json .` then `myphp replay --baseline NEW_BASE --out NEW_RESULT scenario.json .`. Use the same optional `--frame-views` and macOS `--frame-gpu` flags. Assert the result after each action, request captures only with synthetic data, check `report.json` and `comparison.json`. Exit 0 does not mean faster. A missing capture is not visual parity. Never replay untrusted actions or assume temporary app data is a sandbox.

When a scenario is safe to repeat three or four times with fresh data, add `--diagnostics` on both sides. Inspect `diagnostics.json` first, then each pass's report. Only frames capture PNGs. Mark equivalent `expect` steps with `"memory":"mounted"` or `"memory":"closed"`; assert a consumed response, not just idle. Add `--sources` only with permission for project-relative locations. A fourth CPU run needs a trusted host `--cpu-probe FILE` (docs/cli.md#isolated-diagnostics). A capped CPU profile covers a prefix. Do not align sessions by sample ID or treat absent observations as zero.

When setup hides the action, use one named interval (`docs/automation.md#profile-one-operation`): `expect`, `{"beginProfile":"openDetail"}`, action, `expect`, `{"endProfile":"openDetail"}`. Keep both markers outside `repeat`; a loop may go inside. Verify setup and cleanup too. Compare the same `region` only. CPU sampling starts at the marker. In-flight HTTP requests at close invalidate the trace. For memory retention, compare equivalent UI states; explicit in-region memory markers replace both automatic boundary snapshots.

For app performance, record a short reproducible action in a desktop development process: set `MYPHP_FRAME_TRACE=120` (1–600 native draws across windows) before launching the PHP entry point, keep INFO console logs, capture stderr and quit normally. Run `myphp profile --frames frames.log` or add `--budget-ms N` only with a known CPU budget. Check `complete` first (exit 2: missing/invalid data, re-record). Compare `p95Ns`, `worst.longestPhase` and counts for matching windows and modes under the same workload and configuration. Never mix `drawOnly` with `throughCallback`, infer dropped frames or GPU time, or blame a View without further evidence. Re-test the change and verify screenshots and state. Share reports, not raw logs. See `docs/cli.md#myphp-profile`.

Read `diagnostics.json` → `diagnosis` or run `myphp profile --diagnose [--baseline BEFORE] INPUT` offline on matching `replay --diagnostics` directories or single-session profile files. Check completeness, operation and coverage first. Review `findings` by priority; `newSignal` refers to a group, not a particular URL or source. Treat `suspected` as a hypothesis, not an instruction. Verify the evidence, test one change, follow `retest`, and rerun functional and visual checks. See `docs/cli.md#diagnose-a-profile`.

For repeatable test data, `myphp replay --diagnostics --rounds 5 --against ../before --out pairs scenario.json .` alternates two live trusted apps (30 real launches, 40 with CPU). Omit `--against` for one app. Read `series.json`: verify `complete`, captures and coverage; inspect `signals`, `metrics` and `retest`. Use candidate minus reference within each round (`pairedDelta`), not comparisons to the first run. Keep outliers. Mixed or missing values do not support a directional claim. Check without tracing. See `docs/cli.md#repeated-diagnostics`.

For a find/selection workload assert the result number and the selected row, not just the label. Inspect actual tree states (`checked` on LogView table rows). Compare captures at stable checkpoints, e.g. after closing the find field, not during a blinking caret. See `docs/ui/performance.md#example-searching-a-large-log`.

After one change, replay identical actions on the same host with the same capture mode, limit and budget. Save two reports (prefer `--frames` for both frame profiles). Run `myphp profile --compare before.json after.json`. Use `--by-order` only for a verified identical sequence of sessions. Stop on exit 1 (invalid input) or 2 (incomplete or incompatible). Read `groups[].flags`, signed metric deltas and exact-site changes. Follow each sequence number in its own report. Missing sites are not zero, and fewer CPU samples are not proof of less time. Alternate at least three pairs, verify app state and screenshots independently, then confirm without tracing. Exit 0 only means comparable evidence. See `docs/cli.md#compare-two-profile-reports`.

For Metal execution, add `MYPHP_FRAME_GPU=1` on macOS or `--frame-gpu` with `--frame-trace` on iOS. Check `groups[].gpu.statuses` and `gpu.samples` separately from log completeness. Follow `gpu.worst.seq` to the same group's frame. Compare `gpu.p95Ns` separately from CPU wall time, never sum them. Unavailable or unfinished work is not zero. Neither a command buffer interval nor a backend callback proves a screen presentation. See `docs/cli.md#metal-gpu-execution`.

For a build bottleneck, also set `MYPHP_FRAME_VIEWS` to the narrowest app source directory **during capture**. Use `myphp profile --frames frames.log`; check version 2 (4 with Metal timing), then `groups[].hotspots` and match `seq` to the same group's frame. Inspect `file:line`–`endLine` in the exact source revision. Compare `calls`, `selfNs` (exclusive sum) and `maxNs` (single invocation) against `buildNs`. This is peak cost per site in one draw, not total CPU or instruction-level blame. Check `omittedCalls` and `worst.views`; not all build costs are tracked. Reports now contain relative filenames. Repeat without attribution and verify unchanged UI and actions. See `docs/cli.md#locate-expensive-view-builders`.

On a host with a selected phone target, use `myphp run -d DEVICE_ID --frame-trace 60 --frame-views . >phone.log` then `myphp profile --frames phone.log`. Capture stdout, not stderr. Keep INFO logs on. No hot reload during capture. Background the app to end early; interruptions also end it. Check `complete`, `end` and `limit`. The flags are explicit, not inherited desktop variables. Standalone diagnostic builds require `-debug`; never ship them. Verify real-device behavior separately from simulators and package checks. See `docs/cli.md#capture-a-phone-trace`.

For PHP CPU hotspots follow `docs/cli.md#php-cpu-call-trees`: build the optional local Zend Observer with matching CLI headers, load it only for the measured development process, and use `MYPHP_CPU_TRACE=128` plus optional `MYPHP_CPU_SOURCE`. Quit normally, then `myphp profile --cpu cpu.log`. Check `complete`, `hotspots`, `tree` and `truncatedTree`. Samples at PHP call boundaries are neither invocation counts nor exact durations. Retest without the observer and verify unchanged output, state and pixels. Never add this module to a Runtime or php.ini.

For `URLSession` / `Http` diagnostics, set `MYPHP_HTTP_TRACE=40` for the desktop development process, capture stderr and use `myphp profile --http http.log`. Optionally point `MYPHP_HTTP_SOURCE` at the smallest app source directory for relative call sites. Require `complete`; separate HTTP statuses from cancellation and exceptions. Compare time to final headers, first body and return within one transport. Repeated GETs share the exact initial URL but can have different headers or intents; verify before deduplicating and replay the same action afterward. No DNS, TLS or wire timing inference. See `docs/cli.md#http-request-diagnostics`.

For retention, run the desktop app with `MYPHP_MEMORY_TRACE=20` and capture stderr. Use `memory` with `phase: mounted` / `closed` in existing Automation runs after verifying each state, or wait for 10-second periodic samples. Quit normally. Run `myphp profile --memory memory.log`; require `complete` and compare repeated closed snapshots only within the same session. `strictGrowth` is a lead, not a leak verdict. Opt in to relative `Computed` closure definition sites with `MYPHP_MEMORY_VIEWS`. Separate PHP heap, resident CPU pixels and warm atlas capacity; none is process RSS or GPU usage. See `docs/cli.md#memory-snapshots`.

For a macOS framework regression review, use `php tests/regression.php run worktree NEW_DIR` to sample repeatability, then `php tests/regression.php run HEAD ANOTHER_NEW_DIR` for a trusted local revision. Review `report.json`, the trees and the PNGs together. Pixel comparisons skipped for environment differences are not passes. Timing is advisory; see `docs/ui/performance.md`.

## Navigation and platform integration

For unsaved work, put `->onBack($action)` on the destination or `NavigationStack`. It consumes user Back; confirm then call `$path->removeLast()` explicitly. `navigationBarBackButtonHidden()` only hides the chevron. On iOS/Android, `PhotosPicker('Choose', selection: $app->photo, maxDimension: 1280, quality: 0.8)` or image-only `OpenDialogOptions` with the same arguments requests temporary JPEGs. Omit both for original files. iOS native playback uses the Playback audio category, not the ringer. Rebuild existing phone apps after upgrading the launcher.

**UI and diagnostics (2.0.1)**: `myphp dev --no-jit .` or `myphp screenshot --no-jit .` isolates a suspected PHP JIT hang without changing packaged builds. Use `myphp screenshot --delay 0.5 .` for continuous animation; the delay bypasses idle, not a blocked UI thread. On phones, avoid collisions with framework paths (`src/App.php`); the build and hot sync reject them. On Android `Device::isDesktop()` works before ready; check for tablets at ready. See [image phases, drawing and math](references/usage.md#image-phases-drawing-and-math).

Use `tcp://[::1]:port` for an IPv6 loopback stream. On iOS, `gethostbyname failed` for `::1` can indicate an old PHP Embed runtime without `getaddrinfo`. Rebuild for the affected device or simulator; hot reload does not replace PHP. This is separate from WebKit content rules.

On iOS/iPadOS, use `PageOptions(untrusted: true, devTools: DevTools::Disabled)` and base-less `loadHTML()` with restrictive CSP for isolated fixtures. Put CSP before resource references. Check `MyPHP\Native\iOS::isolatedURLMode()` before creating a view. Configure `Page::setFormResubmissionPrompt()` with localized labels if users may confirm a POST replay; otherwise it is denied. On 26 (`scriptless`) explicitly use `PageOptions(untrusted: true, allowsContentJavaScript: false)` for static HTTPS. For 26 only, Boolean `ios.infoPlist.MyPHPWebKitSystemLocationOnIOS26: true` with no location declarations or grant opts into `system-location`: scripts run, location is system-managed and may remain pending. No 27-only media prompts, popups or form returns. Standard mode needs iOS and SDK 27+. A compiled content rule cannot establish geolocation denial. Never evaluate site code from the host. Treat `blockedLink` as an untrusted draft only, never a gesture. Use `securityChanged` after finish, not an HTTPS prefix, for connection state. Subscribe to `faviconChanged` before loading if a bounded same-origin icon is needed. Never work around a refusal by fetching remote HTML or using a trusted view. For native iOS resource filtering compile `ContentRules::compile($id, $json)` in `App::whenReady()` or `App::go()` before view creation, pass `PageOptions(contentRules: [$list])`, then replace via `Page::setContentRules($next)` or clear with no arguments. Do not start an unfiltered view on failure. Anchor exceptions to the exact URL or origin, including the slash after the authority. Verify redirect receipts and cached script execution. URL rules do not classify resolved IPs. Do not rely on the local network prompt for WKWebView (Apple TN3179). Rebuild with the matching launcher. Neither navigation handlers nor CORS prevent all subresource requests; check server receipts. No IPC, preload or scripted `domReady`. Never auto-confirm `downloadLink`: call `downloadURL` only after explicit review of the exact same-origin offer; UIKit exports a copy. Observe `downloadProgress` and cancel the current token with `Page::cancelDownload()` on the originating page. Allow at most 256 MiB of concurrent declared export payload. Brief UIKit time is best effort; Files requires a revalidated foreground scene. For iOS 26+ continued processing over 32 MiB, opt in via `processing` and the exact `<bundle-id>.myphp.download.*` scheduler prefix. A silent iOS export fails after 30 seconds of network inactivity, never while paused or waiting in Files. Progress can reflect staged bytes even without resume support. Offer `pauseDownload()` only for `canPause`; wait for Paused before `resumeDownload()` on that page. With explicit consent, `deferDownload()` replaces one named-store checkpoint; require a fresh approved link within 24 hours. `downloadExported` can append the generated staging basename and verified size after `saved`, never a Files path. For secure main-frame file inputs only, `allowsFileUploads: true` opts into the native iOS Files picker; keep off by default, especially for private pages. Only share website data by passing the same `Session::newEphemeralSession()` object to isolated pages with identical script policy. Last close drops its store. For explicit persistence only, use `Session::newSession($name)` with an isolated iOS view. Script policies use separate named partitions. After closing all session pages, clear both via `$session->clearData(SiteData::ALL)` in an app task. No direct cookie access. From an app task use `Page::websiteDataRecords()` for isolated iOS group summaries, then `removeWebsiteDataRecord($displayName)` only after confirmation of the exact WebKit group. Camera/microphone are blocked by default. For user-chosen Ask use the current `mediaCapturePrompts()` context and `setMediaCapturePrompts()` to permit WebKit to prompt, never grant. Do not install `setPermissionHandler()` or `setWindowOpenHandler()` callbacks on isolated iOS pages: they throw `Platform\Unsupported`. Missing web APIs do not prove permission denial. On iOS, `MyPHP\Native\iOS::locationUndeclaredAndUngranted()` is a main-loop snapshot of app metadata and authorization, not a website permission decision. On an isolated iOS page, `mouseDown` reports a queued touch beginning (even for a scroll). Use it only for selection after checking visibility, never as an authorization or tap. Keep one isolated `WebView` per tab, destroy it on close, and handle Cache Storage misses even after reload. Use `didNavigate` for commit and `loadingChanged` for history/loading, not injected scripts. For `didFailLoad`, match `LoadError::$domain` and `getCode()` together. The domain can be null. Avoid exposing failed URLs or raw diagnostics. On `renderProcessGone`, cancel document work and offer manual reload of committed base-less HTML. Before first commit, supply your own initial document again. After `stop()`, wait for loading to settle, not a finish callback; do not reissue HTML yourself. Isolated HTML without a base rejects links natively; a deferred veto cannot reliably undo a hash change. Test with `scripts/check-ios-webkit.sh <booted-UDID>` on a source checkout (Xcode and simulator 27+, not a GUI test). For a local iOS 26.x simulator baseline use `scripts/check-ios-webkit.sh <booted-UDID> --ios26` with Xcode 27. A reduced SDK test is not an OS 26 test. Use the matching launcher on 26 to preserve `about:blank` fragments; never decode `%23` into a delimiter. Only add `--example-https` to the full 27+ run for an explicit online check against example.com. Isolated iOS pages reject certificate exception handlers; HTTPS does not grant app trust. Use `goBack()` and `goForward()` for explicit history commands, never page scripts. Keep the same view through iOS 26 process swaps; a second history check need not mean a second command. Never use request metadata alone to authorize a reload. The iOS 26+ history item check rejects unrequested cross-origin traversal; it does not replace navigation identity. On isolated pages use `findInPageAsync()` after commit; await the result before `findNext`, and call `stopFindInPage()` on close. Never use a document script for isolated find. Use `PageOptions(zoomFactor: 1.25)` or `Page::setZoomFactor()` for native iOS page zoom, not injected CSS. `zoomFactor()` includes queued steps; layout can still be pending. Only a matching provisional navigation can follow a new origin’s same-origin redirects; older systems may refuse them. See `docs/mobile.md`; native navigation policy does not isolate subresources. Repackage the matching launcher and qualify on-device before any external browsing.

## One UI across window sizes

**Start with the existing view and model, not a second mobile or landscape view.** Choose by navigation intent, not OS:

| Intent | Use |
| --- | --- |
| Swipe between pages | `TabView(...)->tabViewStyle(TabViewStyle::page)` follows the finger and settles on release. Do not layer a drag gesture on top. |
| Top-level destinations (Home, Settings) | `TabView(...)->tabViewStyle(TabViewStyle::sidebarAdaptable)` |
| Select a data item (note, thread, browser tab) and show its detail | `NavigationSplitView` + `ListView($items, id: 'id', selection: ...)` |
| Push a sequence of pages | `NavigationStack` + `NavigationLink` |
| Long data / settings / title and actions | `ListView` / `Form` + `Section` / `navigationTitle` + `toolbar` |

On touch windows, a list of explicit rows with `->listStyle(ListStyle::plain)` uses full-width sections without inset cards. Add `->scrollContentBackground(Visibility::hidden)` to reveal your own background. Hiding the scroll background alone keeps automatic grouped cards.

Implicit tablet sidebar toolbar symbols follow the scaled footnote base. Let the toolbar handle spacing and overflow; explicit fonts still win.

For a plain or custom label button, set `->controlSize(ControlSize::regular)` directly on the button to reserve the theme’s touch target around the artwork. Size the label, not the outer button.

`NoiseTexture()` reuses an active Chromium renderer when present. Drawing a texture never loads the browser plugin; other hosts keep the cached local tile.

`$env->prefersAuxiliaryWindow()` is a MyPHP presentation preference, not a SwiftUI API or a check for multiple scenes. Desktop windows prefer a separate utility window. In a size-class environment use a sheet, even on a wide tablet with a pointer. Use the preference when opening, not to move a live sheet during resize. Only open a window if the host supplies one.

Declare one split and selection. In a custom declarative view's `build`, `$env->horizontalSizeClass` and `$env->verticalSizeClass` are `UserInterfaceSizeClass::compact` or `::regular` on touch windows and `null` on desktop. These are per-window MyPHP layout metrics, not a query of UIKit traits. If companion controls need to follow the split, use `$env->navigationSplitViewCollapsed()` (a MyPHP extension), not a device check or tab-bar placement. It reports stack layout, **not** whether the user hid a column.

A regular split stays side by side even in a roomy portrait window. The sidebar ListView can own its toolbar on tablets as on desktop. Regular tablet tagged rows default to a 44 pt minimum; use `->controlSize(ControlSize::small)->frame(height: 36)` only for an explicitly dense source list, and verify taps. Keep navigation available in compact detail. Compact touch windows automatically push the selected detail; Back clears selection. A split `bottomAccessory` stays with the compact source list, not its pushed detail. Use a nullable stable ID, one `columnVisibility:` binding for the built-in toggle, and put create in the sidebar toolbar. Keep selection and page objects in state, not in the layout. In a mixed sidebar tag the selectable rows and leave actions untagged. Test tapping a row after Back, not only resizing with a selection. Keep the detail navigation bar reachable on touch: visibility preference does not imply two visible columns. [Tested example](references/usage.md#one-adaptive-list-and-detail).

On touch, put reorder gestures on a separate grip. A wheel handler on the scroll container does not claim a control drag between rows.

Use `->draggable(value: $item)` with no data to move a non-null PHP value only inside this window. This MyPHP extension pairs with a typed `->dropDestination(for: …)`; no system drag, transfer options or exported text. On touch, swipe to scroll or pause for 0.2 s before moving to lift. A stationary long press can still open a context menu. A separate `DragGesture` on the same source takes movement immediately, so reserve that combination for dedicated grips.

On touch screens, a local value drag can scroll a list while the finger stays at its edge. When combining a local source with `DragGesture`, use the change in `startLocation` to account for scrolling: `translation` alone measures movement in the window. A cancelled touch stops the drag without calling `onEnded`.

On iPad, use a `Button` for repeatable toolbar actions. Consecutive taps inside one enabled button stay with that button. Leave the title and empty space free for window gestures. Do not fire an action on touch-down or replay a cancelled tap.

Deleting a sidebar item from its touch context menu retires the lifted preview and the menu actions when the dismissal animation ends. No extra tap or manual refresh is needed.

Use `onScrollGeometryChange` for scrolling offsets. With a direct `LazyVStack` child the offset includes row spacing. Height and offset use the measured average for virtual rows, so variable heights are estimates. Return a scalar or array from the transform, not a fresh object.

For a short list inside a tall window, put `LazyVStack` directly inside `ScrollView` and frame the scroll view. After layout the row budget follows the list’s own height, plus overscan. Keep row creation free of side effects: initial estimates and resizing can build extra rows.

Use one `ScrollView` per `ScrollViewReader`: `$proxy->scrollTo($id)` reveals a built `Each` item or `->id($id)` view with minimal movement. Request it on selection change, not every frame. Use `ListView` for unbuilt rows and explicit anchors.

Keep secondary actions in a `Menu` when the toolbar is crowded. On a touch stack, Back keeps its 44 pt target and the inline title leaves 8 pt clear on each side. The title truncates before Back shrinks.

**Never reproduce framework breakpoints, orientation tests or separate visibility preferences for standard navigation.** Reserve `GeometryReader` for genuinely custom content (e.g. a chart), not as a wrapper to decide which standard navigation to render. Separate platform engines, permissions and startup from shared UI. When a standard component fails, reproduce with a minimal view and fix/report the framework defect instead of adding an app workaround. Test the same view across desktop, tablet portrait/landscape and compact touch, including resize, Back and empty selection; check real target rendering separately.

## 1. Canonical App Shape (Copy This First)

**One app identity:** use the root `myphp.json` for the product name,
`identifier`, release version and icon artwork across targets. Adapt packaging,
permissions, signing and icon formats, not the product identity. Document and
confirm exceptions before splitting IDs. Never change a shipped ID just for
consistency.
Check installed names, bundle/package IDs, versions, icons and ID-derived registrations before distribution.

Always start new projects with `myphp create <dir>` or `myphp init <dir>` (or `-template 3d` for 3D `SceneView`). Both generate the standard workflow documents. Read `README.md`, `AGENTS.md`, `ROADMAP.md`, `docs/architecture.md` and `docs/development-log.md` before coding; agree on scope, record decisions, choose the current milestone and a testable task, verify actual behavior, then update the roadmap's evidence/blockers and the development log's feature/problem/cause/fix/verification rows. Preserve failed attempts and pending checks. Never mark unrun checks as passed. Optional `CrashReporter::start(new CrashReporterOptions(enabled: true))` before `App::run()` records sanitized local evidence; upload separately opt-in with runtime write-only token/HTTPS ACK, no raw messages/logs/paths/device IDs or PHP native signal handler. Separate `shareEndpoint`/`shareLatest()` only after explicit public-link consent, never automatic public upload; retained latest after private ACK, discard clears. See `docs/crash-reporter.md`. Use `myphp install-skills` globally, not a copy per project. See MyPHP's `docs/project-workflow.md`.

```
my-app/
  README.md         product goal, scope and run commands
  AGENTS.md         shared human/AI development rules
  ROADMAP.md        milestones, acceptance criteria and evidence
  docs/architecture.md  decisions, reasons, lessons
  docs/development-log.md feature/problem/cause/fix/verification index
  myphp.json        {"name":"MyApp","displayName":"My App","identifier":"com.example.myapp","entry":"app.php","myphp":"1.208.3"}
  boot.php          loads MyPHP
  app.php           creates state, opens Window, calls App::run()
  src/AppState.php  plain PHP state properties & actions (no UI code)
  view.php          returns fn() => View (closures ONLY, $this = AppState)
  pages/*.php       NavigationStack sub-pages, each returning fn($param) => View
  tests/ui_test.php headless test run via `myphp test`
```

```php
<?php // src/AppState.php
declare(strict_types=1);

use MyPHP\Window;

final class AppState
{
    public string $tab = 'main';
    public string $name = 'Untitled';
    public string $preset = 'balanced';
    public int $count = 10;
    public bool $autoSave = true;
    /** @var list<array{id: int, text: string}> */
    public array $logs = [];
    public ?Window $window = null;

    public function run(): void
    {
        $this->logs[] = ['id' => count($this->logs) + 1, 'text' => "Ran {$this->name} ({$this->preset}, {$this->count})"];
    }
}
```

```php
<?php // view.php — $this is AppState (closures only)
declare(strict_types=1);

$main = fn() => Form()(
    Section(header: 'Settings', footer: 'Changes apply immediately.')(
        TextField('Name', text: $this->name, prompt: 'Untitled'),
        Picker('Preset', selection: $this->preset)(
            Text('Fast')->tag('fast'),
            Text('Balanced')->tag('balanced'),
        )->pickerStyle(PickerStyle::segmented),
        NumberField('Count', value: $this->count, in: [1, 100], step: 1),
        Toggle('Auto-save', isOn: $this->autoSave)->toggleStyle(ToggleStyle::switch),
    ),
)->navigationTitle('Workspace')->toolbar(
    Button('Run', action: fn() => $this->run())->buttonStyle(ButtonStyle::borderedProminent),
);

$logs = fn() => ($this->logs === []
    ? ContentUnavailableView('No Logs', systemImage: 'terminal', description: 'Run a task to see output.')
    : ListView($this->logs, id: 'id')(fn(array $r) => Text(verbatim: $r['text'])->monospaced())->listStyle(ListStyle::plain)
)->navigationTitle('Logs');

return fn() => TabView(selection: $this->tab)(
    Tab('Workspace', systemImage: 'slider.horizontal.3', value: 'main')($main()),
    Tab('Logs', systemImage: 'terminal', value: 'logs')($logs())->badge(count($this->logs)),
)->tabViewStyle(TabViewStyle::sidebarAdaptable);
```

```php
<?php // app.php
declare(strict_types=1);

use MyPHP\{App, Device, Window, WindowOptions};
use MyPHP\UI\Content;

require __DIR__ . '/boot.php';
require __DIR__ . '/src/AppState.php';

$state = new AppState();
App::setName('My App');
App::whenReady(function () use ($state): void {
    [$w, $h] = Device::isDesktop() ? [960, 680] : [402, 874];
    $state->window = new Window(new WindowOptions(
        title: 'My App', width: $w, height: $h, stateKey: 'main',
        content: Content::file(__DIR__ . '/view.php', $state),
    ));
});
App::run();
```

## 2. Hard Rules (Never Violate)

1. **Zero hand-drawn chrome**: Never write `$card` helpers (`->background()->cornerRadius()->border(Color::separator)`) or manual top headers (`HStack(Title, Spacer, Button)`). Use `Form()(Section(header:, footer:)(...))`, `->navigationTitle()`, and `->toolbar(...)`.
2. **Minimal `WindowOptions`**: Never pass `vibrancy: 'sidebar'`, `titleBarStyle: 'hiddenInset'`, or `backgroundColor` for standard apps — `TabView(.sidebarAdaptable)` and `NavigationSplitView` enable native macOS vibrancy/titlebar and Win11 Mica automatically.
3. **Automatic `Form` labels**: Put `TextField('Label', text: ...)`, `Picker('Label', ...)->pickerStyle(PickerStyle::segmented)`, `NumberField(...)`, `Stepper(...)`, and `Toggle(...)` directly in `Section(...)`. Never wrap them in `HStack(Text, Spacer, ...)` (use `->labelsHidden()` to opt out).
4. **PHP syntax only**: Use `Color::secondary`, `Font::headline`, `INF`, `->foregroundStyle()` — **never** Swift syntax (`Color.blue`, `.secondary`, `.infinity`, `->foregroundColor()`).
5. **Closures only in views**: Never declare `class` or named `function` inside `view.php` or `pages/*.php` (breaks hot reload). Put classes/methods in `src/`.
6. **Direct bindings & stable keys**: FocusState uses `->focused($this->editing)` (true requests, false resigns; macOS explicit native requests make the content view first responder even after hiding embedded pages; key fields by editable item ID for a fresh focus request when the item changes). Text field key handlers leave marked IME candidate/commit keys to the system input method. Bind directly to state (`isOn: $this->items[$i]['done']`, never a loop copy `$item['done']`). Always pass `id:` to `Each($items, id: 'id')` and `ListView($items, id: 'id')`.
7. **Pure view build**: Never mutate state or do disk/network I/O while building `view.php`; only inside callbacks (`action:`, `onSubmit`, `onAppear`, `task`, `onChange`).
8. **Built-in I/O & images**: Use `URLSession::shared()` inside `App::go()` fibers (state bound via `Content::file()` auto-updates UI — no manual refresh). Use `AsyncImage($url)` for remote images; decode local `MyPHP\UI\Image::fromBytes()` once in state. Resolve bundled assets via `App::path(PathName::Resources) . '/file.png'`. For audio effects, WAV/Vorbis or synthesized PCM use `MyPHP\Audio\Audio` (Android uses the system AAudio output); `examples/piano` demonstrates the shared mixer and responsive keyboard. Android capture, platform codecs and video decoding are not provided by this PCM backend.
9. **Empty states & charts**: Write `Chart($data)(...)` directly (single points auto-scale). Hide empty metric `Section`s or show `ContentUnavailableView` — never draw big empty placeholder boxes.
10. **Minimal scope & progressive disclosure**: Build **only** the screens, controls, and actions requested. Never add unrequested gradients, decorative banners, custom colors, or extra tabs. Keep list screens clean — put create/edit forms behind `->toolbar(...)` + `->sheet(...)` or a `NavigationStack` sub-page, and collapse advanced/optional settings (>4 fields) inside `DisclosureGroup`.
11. **Cross-platform symbols**: For `Tab(..., systemImage:)` and `Label`, prefer symbols mapped in `src/Platform/Android/MaterialSymbols.php` so Android tab icons never draw empty.

## 3. Common Views & Exact Signatures

For unfamiliar APIs, start with [`references/api/index.md`](references/api/index.md) and read **only** the relevant category page. The generated declarations and manifest match the bundled SDK version; if the project uses a different SDK, check its exact source instead of assuming the signatures match. See [`references/usage.md`](references/usage.md) for headless-tested binding, disabled buttons, finite desktop Form sheet dimensions, typed navigation and dynamic selection patterns. Reuse information from unchanged files; consult source only for a specific unresolved question.

- **Syntax**: `Container(args)(child1, child2, ...)` — `$cond ? View : null` (`null` ignored; arrays flatten). Use `Text(verbatim: $raw)` for user/dynamic strings.
- **Layout**: `VStack(alignment: HorizontalAlignment::leading, spacing: 12)(...)`, `HStack(alignment: VerticalAlignment::center, spacing: 8)(...)`, `ZStack(alignment: Alignment::center)(...)`, `ScrollView(Axis::vertical)(...)`, `LazyVGrid(columns: [GridItem::adaptive(minimum: 160)])(...)`, `HSplitView`, `Spacer`, `Divider`.
- **Floating iPad windows**: Leave room for system controls via the default safe area. Do not hardcode a top spacer.
- **Isolated iOS WebKit**: `PageOptions(untrusted: true, swipeNavigation: true)` opts in to page-edge swipes. The live page moves without snapshots. Keep `swipeNavigationHost` off for private or sensitive workspaces; even a hostname may identify a site. Host history and `willNavigate` checks still apply; no implicit history grants. Repackage the launcher.
- **Link menus on isolated iOS pages**: `Page::setLinkMenu()` opts in with four localized labels. Only act on `linkAction` after rechecking the active page and destination. A `blockedLink` or `mouseDown` is not permission to open a tab.
- **iOS related windows**: Use `Page::popupContext()` and only offer a choice for nonzero tokens. Call `allowNextSameOriginPopup($context)` only on explicit approval for that page. One same-origin HTTPS GET with a live opener in the next 20 seconds, not a tab or a payment decision.
- **iOS long-press download**: The optional fifth `download` label on `Page::setLinkMenu()` offers a same-origin save command on eligible iOS pages. It emits `linkAction($url, 'download')` without starting a transfer. Recheck the active page and call `downloadURL($url)` only for that selection. Omit the label to disable it. The same size, MIME and Files rules apply.
- Use `PageOptions::$formReturnLimit` to bound multi-step iOS 27+ provider forms (1–3, default 1).
- **iOS file export**: `allowsSameOriginDownloadRedirects: true` on `PageOptions` permits up to three same-origin HTTPS GET hops on a new approved download. No redirected pause or resume.
- `PageOptions::$allowsCrossOriginFrames` opts isolated iOS views into HTTPS GET embeds. Supply restrictive content rules.
- **iOS form returns**: On isolated iOS 27+ pages, `allowsFormReturn: true` is a separate `PageOptions` opt-in requiring `allowsCrossOriginRedirects`. If a direct GET changes origin once, the landing document can submit a main-frame POST to itself and receive a bodyless GET redirect back to the starting origin. WebKit navigation identity and `willNavigate` are required. No cross-site POST, replay or third origin. The site must still authenticate the response and validate state.
- **iOS redirects**: For direct URL loads in an isolated iOS view, `PageOptions(untrusted: true, allowsCrossOriginRedirects: true)` opts into up to eight HTTPS origin changes per host GET. Validate each destination with `willNavigate`. Default off. This does not authorize page clicks, new windows, form submissions, reloads or history to change origins. Repackage with the matching launcher.
- **iOS desktop/mobile requests**: `setWebsiteContentModes()` replaces an isolated view’s exact HTTPS-host map for subsequent main navigations. Apply it before `loadURL` and retain the existing reload/POST policy. Never change script or trust decisions to select a layout.
- **iOS alerts**: In `Dialog::message()` use a safe `defaultButton`, `cancelButton` and `destructiveButtons`. UIKit can reorder buttons; check the original index. Repackage with the matching launcher.
- **iOS text prompt**: Call `Dialog::prompt` in `App::go()`. Handle `null` on cancel or inactive scene. Use an in-window form for credentials.
- **Nested touch menus**: Use ordinary `Menu` children. Back returns within the same panel and only a leaf invokes its action.
- **iOS keyboard**: Declare Command letters on the active view, not global shortcuts. Keep system editing keys free; native responders may take priority.
- **Navigation**: `TabView(selection: $this->tab)(Tab('Title', systemImage: 'house', value: 'home')(...))->tabViewStyle(TabViewStyle::sidebarAdaptable)`, `NavigationStack(path: $this->path)(...)->navigationDestination(for: '/item/{id}', destination: __DIR__ . '/pages/item.php')`, `NavigationLink('Title', value: '/item/1')`, `NavigationSplitView(sidebar:, detail:)`, `->navigationTitle()`, `->toolbar(...)` (desktop sidebar may own it with compact native controls; fixed `safeAreaInset` retains native tagged selection; untagged Button/Divider can share that native scroll; tagged row `sidebarTrailing(fn(bool $hovered) => …)` provides independent actions, explicit id survives tag changes; explicit split color/gradient spans both columns, `pointerStyle(MyPHP\UI\Cursor::ResizeColumn)` for an app resize handle; detail `toolbarVisibility(Visibility::hidden, for: ToolbarPlacement::navigationBar)`), `->searchable(text: $this->query)`. For plain single-line Text, `->lineLimit(1)->truncationMode(TruncationMode::head)` retains hostname suffix; `middle`/`tail` also supported.
- **Form & Controls**: `Form`, `Section(header:, footer:)`, `LabeledContent('Key', $val)`, `Text`, `Label('Title', systemImage: 'star')`, `Button('Save', action: ..., role: ButtonRole::destructive|cancel)` (`->buttonStyle(ButtonStyle::borderedProminent|bordered|plain|borderless)`), `TextField('Title', text: $this->s, prompt: 'Hint')` (`->onSubmit()`), `SecureField`, `TextEditor`, `NumberField('Qty', value: $this->n, in: [0, 100], step: 1)`, `DecimalField`, `Stepper`, `Slider(value: $this->v, in: [0.0, 1.0], step: 0.1)`, `Toggle('On', isOn: $this->on)->toggleStyle(ToggleStyle::switch)`, `Picker('Mode', selection: $this->m)(Text('A')->tag('a'))` (`PickerStyle::automatic|segmented|menu|radioGroup`), `DatePicker`, `ProgressView(title:, value:, total:)`, `ContentUnavailableView($title, systemImage:, description:)`, `ListView($items, id: 'id')(fn($item, $i) => ...)`, `Each($items, id: 'id')(...)`, `Image($img)->resizable()->scaledToFit()`, `AsyncImage($url)`, `Chart($rows)(fn($r) => [AreaMark(...), LineMark(...)])`.
- **Page bars and geometry**: put `toolbarVisibility` on the page, not a manual offset or a delayed callback. Build `GeometryReader` content from size and observed state; translation alone can reuse it. In `overlay()` or `background()`, the reader measures the modified view, not the decoration it builds. Android also maps `calendar`, `circle`, `exclamationmark` and `camera`.
- **Alert input**: `->alert()` accepts `TextField` and `SecureField` in `actions:` alongside buttons. Bind a draft when Cancel must leave the original unchanged.
- **Modals & Modifiers**: `->frame(width:, height:, maxWidth: INF, alignment: Alignment::leading)`, `->padding(16)`, `->disabled($bool)` (disabled buttons, including toolbar icons, have no hover/press/action; do not hand-style them), `->sheet(isPresented: $this->open, content: fn() => ...)`, `->alert('Title', isPresented: $this->open, actions: [Button('OK')], message: '...')`, `->confirmationDialog(...)` (a separate localized `ButtonRole::cancel` title, or the default Cancel in the view's locale), `->swipeActions(...)`, `->contextMenu(...)`, `->refreshable(...)`, `->toast($this->toast)`, `Dialog::open(new OpenDialogOptions(directory: true))`.
- **Compact task status**: Put `ProgressView()` and a borderless `Button('Cancel', ...)` in the same `HStack` with `->controlSize(ControlSize::small)` when both controls should be smaller. The enclosing modifier does not resize ordinary text; put the cancellation action in app state.
- **Colors & Fonts**: `Color::primary|secondary|accentColor|green|orange|red|blue`; `Font::largeTitle|title|title2|title3|headline|subheadline|body|caption`.

*(Load `references/*.md` ONLY if needed: `references/widgets.md` for Table/3D SceneView/Game/ffigen/all controls, `references/async.md` for URLSession/SQLite/Secrets, `references/windows.md` for multi-window/menus/tray, `references/pitfalls.md` for debugging.)*

For custom sheets and full-screen covers, apply padding to the inner content, not outside the background. A filling frame and background can reach every panel edge. Attach `onAppear` / `onDisappear` to each page, not the persistent navigation stack. Use `TextFieldStyle::plain` for borderless vertical fields or plain-text editors, `foregroundStyle(Color::black->opacity(0.3))` for translucent text, and `font(Font::system(18, Weight::medium))` for Markdown body text, including streams.

## Voice input and spoken translation

See the independent [Live Translation app](https://github.com/owner888/live-translation) for a macOS and Android app with bilingual captions and optional spoken translations. Use `MyPHP\Audio\Capture` on macOS: set `macos.infoPlist.NSMicrophoneUsageDescription`, request permission on an explicit microphone action, and read PCM16 after `Authorized`. Android uses a JNI audio bridge on the main pthread stack with `android.permission.RECORD_AUDIO`. `PcmStream` feeds PCM16 into the existing mixer, and `MyPHP\Plugins\WebSocket\Client` provides nonblocking `poll()`/`sendText()`/`sendBinary()` without a WebView. Close capture, connections and playback on disconnect. Clone its repository, run `myphp dev` or `myphp run -d android` and configure the Gemini API key. Disclose that audio is sent to Gemini during a session. The default `gemini-3.5-live-translate-preview` takes a fixed target language and accepts 16 kHz PCM in 100 ms chunks. Two Live sessions allow reciprocal speaker turns (real PCM only for the active speaker; silence otherwise), with `MyPHP\Audio\DevicePcmStream` for independent macOS outputs. Use `inputAudioTranscription.languageCodes` as a source-language hint, not a forced result, and keep detected `languageCode` separate from the requested hint and target.

## 4. Verify & Package

For internal iOS testing, `myphp testflight -build 1` creates an unsigned Release device archive only. Use a fresh `-o` directory and set `ios.minimumVersion` (default `"16.0"`) to match the product. The archive stays unsigned. `-export` signs the IPA with Xcode. A registered identifier is not an App Store Connect app record. Never infer upload consent. `-export` can update Apple signing assets, `-validate` also sends the IPA to Apple, and only `-upload` distributes after validation. See `docs/mobile.md` for credentials, privacy manifest and verification boundaries. Never retry an ambiguous upload without checking App Store Connect.

For a native iOS icon, supply `ios/Assets.xcassets/AppIcon.appiconset` beside the entry script (`Contents.json` and an opaque 1024 px square PNG). Repackage; check `Assets.car` and the Home Screen for each target family.

Ordinary desktop `myphp run` sets `MYPHP_HOME` to the resolved framework checkout and returns the app's exit status. Desktop `myphp dev` hot reloads `Content::file()` views on save (or `r`) in the same process and waits for the app's result. Changes the current process cannot apply are reported without restarting it. Save your work and press `R` to restart; a PHP-only edit normally reuses the existing development bundle. `--auto-restart` is opt-in.

1. `myphp fmt` — formats modified PHP files with `mago` (`myphp fmt <file ...>` or `myphp fmt --check`); respects project `mago.toml` or uses MyPHP's declarative-view defaults.
2. `myphp analyze` — checks `php -l`, view hot-reload rules, Swift/PHP typos, and SwiftUI hints (must report **0 errors, 0 hints**).
3. `myphp test` — runs headless `tests/*_test.php`. The generated test loads `tests/Headless.php` from `MYPHP_HOME`, not from the app. If a global Composer archive lacks it, use `composer global reinstall --prefer-source owner888/myphp` with Git installed, then retry:
   ```php
   $h = new Headless(Content::file(__DIR__ . '/../view.php', $state)->view, 960, 680);
   $h->frame();
   $h->clickText('Run'); $h->frame();
   same(1, count($state->logs), 'ran');
   ```
4. `myphp screenshot -size 960x680 -out /tmp/shot.png .` — inspect PNG: no bordered hand-drawn cards, title/toolbar aligned with `sidebar.left`, automatic Form labels (no duplicates), no empty dark placeholder boxes, no unrequested extras. Test invalid actions, empty/changed data and public state/API contracts as well as the happy path. After the final edit, repeat affected checks and finish when acceptance is met; avoid speculative extra changes. On macOS this is the native GPU UI layer, not the system-composited window: native material holes may be transparent and separate video layers absent. Do not force a native material's appearance to make a screenshot opaque.
5. Package with `myphp build -platform darwin/arm64|windows/amd64|linux/amd64|ios/arm64|android/arm64` (Windows builds run on Windows via `myphp.cmd build`). Mobile dev: `myphp run -d ios|android .`, live logs: `myphp logs`.
