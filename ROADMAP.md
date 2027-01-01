# MyPHP framework backlog

Keep application logic and declarative UI in PHP. Prefer platform APIs for native work. These are goals, not claims of support: extend existing capabilities rather than rebuilding them. Check an item off with a link to the change, the platforms verified and any remaining limits. Record implementation evidence in [the development log](docs/development-log.md).

## P0 — Native capabilities

- [ ] **P0-01 Professional playback.** Use platform-native playback behind the existing player API. Android uses system media APIs only; do not bundle ExoPlayer or mpv. Check authenticated streams and HLS segments, MKV, track and subtitle switching, fallback with position preserved, hardware decode, HDR/Dolby Vision output and PiP. Keep the default player lightweight.
  - [x] **P0-01a** [Per-asset HTTP User-Agent](docs/architecture.md#per-asset-http-user-agent-p0-01a) for direct media and HLS. See [verification and platform limits](docs/development-log.md#framework-and-developer-workflow).
  - [x] **P0-01b** [Scoped HTTP cookies on desktop and iOS](docs/architecture.md#scoped-playback-cookies-p0-01b). Redirect and replacement checks in the [development log](docs/development-log.md#framework-and-developer-workflow).
  - [x] **P0-01c.1** [Android direct file cookie isolation](docs/architecture.md#android-direct-file-cookies-p0-01c1) with system MediaPlayer, MediaDataSource and HttpEngine. Host reader tests and APK checks only.
  - [x] **P0-01c.2** [Scoped HLS on Android](docs/architecture.md#android-scoped-hls-p0-01c2) with system MediaPlayer and HttpEngine. Tested the adapter on the host, not Android hardware.
  - [ ] **P0-01c.3** [Android hardware verification](docs/manual-checks.md#android-scoped-playback-p0-01c3): concurrent accounts, redirects, HLS, seeking, audio selection and release.
  - [x] **P0-01d** [Recover within a queue item](docs/architecture.md#same-item-source-recovery-p0-01d) using explicit alternate assets and the original playback position.
  - [x] **P0-01e** [Android media selection](docs/architecture.md#android-media-selection-p0-01e): native audio selection verification, timed text and text subtitle callbacks. Hardware checks in P0-01c.3.
  - [x] **P0-01f** [Hardware codec queries, local Matroska checks and PiP lifecycle](docs/architecture.md#hardware-capabilities-and-presentation-p0-01f). The [player fixture](tests/fixtures/avplayer) exercises the software paths.
  - [ ] **P0-01g** [Output acceptance](docs/manual-checks.md#shared-player-testsfixturesavplayer): confirm actual hardware decode and HDR/Dolby Vision on capable hardware, PiP entry/exit on unlocked supported devices and Windows playback. No simulator, build or capability query substitutes for this.
- [ ] **P0-02 Native library integration and packaging.** Verify loading, callbacks, signing and distribution of app-provided libraries on each target, including a Go library. Avoid duplicate binaries and dependencies in unrelated apps.
  - [x] **P0-02a** [Package a C ABI library](docs/interop.md#packaging-an-app-library) with one generated PHP binding. [Go callback probe](tests/testdata/ffi-go) exercised on macOS, [Windows x64](https://github.com/owner888/myphp/actions/runs/51804174981/job/160154055027), Linux ARM64 (`exec`) and the iOS simulator. Android APK/AAB inspected, not run.
  - [x] **P0-02b.1** [Linux ARM64 runtime baseline](docs/architecture.md#linux-arm64-micro-baseline-p0-02b1). Local ARMv8-A build verified on a non-SVE host, including JIT, GTK and packaged Go callbacks. Not published.
  - [ ] **P0-02b.2** [Distribution and device acceptance](docs/manual-checks.md#packaged-c-abi-probe-p0-02): released Linux ARM64 runtime adoption, signed Windows distribution, phone hardware load and callbacks, production signing checks.
- [ ] **P0-03 Background tasks.** Cover suspension, cancellation, expiration and resume under each OS's scheduling rules.
  - [x] **P0-03a** [Short in-process work](docs/app.md#finishing-work-before-suspension): UIKit execution time and expiry, Android activity stop, desktop suspend, explicit end and cancellation. iOS simulator lifecycle and Mac/Linux foreground probes passed; Android APK verified.
  - [ ] **P0-03b** System-scheduled work: registration, delivery, cancellation and completion under OS policy. Keep durable checkpoints separate from process-local task identifiers.
    - [x] **P0-03b.1** [iOS/iPadOS scheduler bridge](docs/ios.md#system-scheduled-work): register before scene creation, submit refresh or processing requests, cancel pending work and complete each delivery once. Simulator registration and injected callbacks verified; real system delivery belongs to P0-03c.
    - [ ] **P0-03b.2** Android JobScheduler: cold-start without an activity, enforce constraints and handle stop/reschedule without entering PHP from a worker.
    - [ ] **P0-03b.3** Desktop system schedulers: check platform policies, packaging requirements and explicit unsupported cases.
  - [ ] **P0-03c** [Device and resume checks](docs/manual-checks.md#background-execution-p0-03) including forced termination, cold launch and OS pressure.
- [ ] **P0-04 System media controls.** Verify lock-screen metadata, transport commands, interruptions and handoff between players.
- [ ] **P0-05 Native download management.** Verify pause, resume, background transfer and recovery after relaunch.
- [ ] **P0-06 System sharing.** Share text, links and files through the platform UI; handle cancellation and temporary file access.
- [ ] **P0-07 In-app purchases.** Cover StoreKit and Google Play Billing purchases, restoration, pending transactions and entitlement changes.
- [ ] **P0-08 TV platforms.** Verify Android TV remote navigation and focus restoration; establish tvOS runtime and input feasibility before claiming support.
- [ ] **P0-09 Accessibility.** Test semantic roles, labels, actions, focus order and text scaling with platform assistive technologies.

- [ ] **P0-10 Android Keystore.** [Storage and upgrade path](docs/architecture.md#android-keystore) checked on the host and in a packaged APK. Pending on stock Android: upgrade, process restart, StrongBox and standard providers, deletion and new-device login.

- [ ] **P0-11 Native component audit.** Review existing controls in batches, starting with `confirmationDialog` and `alert`. For each applicable OS and device family, check the relevant SDK, design guidelines, actual system control and backend call path. Test macOS window-attached `NSAlert`, iPhone action sheets and iPad popover anchoring separately. Check host-specific adaptations on Windows, Linux and Android. For future targets, assess their own interactions (e.g. tvOS remote focus, visionOS spatial input) when in scope. Record action roles, focus, dismissal, accessibility, appearance and verification gaps per target. Apply the same checks to new components.

  - [x] **P0-11a.1** [macOS window sheets](docs/architecture.md#window-attached-alerts-and-confirmations-p0-11) for both modifiers. AppKit events, binding, responder, AX metadata, two windows and teardown exercised on 27.3.
  - [x] **P0-11a.2** [Scene-owned UIKit dialogs](docs/architecture.md#scene-owned-uikit-dialogs-p0-11). Independent SwiftUI references and MyPHP XCUITests on iPhone and iPad simulators (26.0 and 27.2), including anchored outside cancellation and chained actions. Rotation tested on 26.0.
  - [ ] **P0-11a.3** [Windows owner dialogs](docs/architecture.md#owner-modal-win32-dialogs-p0-11). Win32 keyboard messages, focus, timers and dismissal tested on Windows 11 without a swap chain. Verify the complete D3D window on a logged-in desktop, Windows 10, DPI changes, Narrator and high contrast.
  - [x] **P0-11a.4** [GTK 3 owner dialogs](docs/architecture.md#gtk-3-owner-dialogs-p0-11). Debian 12 X11/Xvfb: two MyPHP GL windows, native response and destroy signals, isolated grabs, XTest keys and click, ATK metadata, light, dark and 2× samples. Real desktop sessions and Orca still pending.
  - [ ] **P0-11a.5** [Android Activity dialogs](docs/architecture.md#android-activity-dialogs-p0-11). Native buttons and lists implemented. API 36 Layoutlib previews and the ARM64 APK checked; verify the installed app, Back, rotation, resizing, focus and TalkBack on phones and large windows separately.
  - [ ] **P0-11a.6** [Foreground and accessibility checks](docs/manual-checks.md#alerts-and-confirmations-p0-11). Foreground Mac, Apple hardware, desktop window managers and assistive technology remain open.

  - [ ] **P0-11b** Modal presentations: `sheet` first, then `fullScreenCover` and `popover`. Use [Apple's sheet guidance](https://developer.apple.com/design/human-interface-guidelines/sheets) with macOS 27 HIG as the desktop reference and iOS 27 HIG as the mobile reference. Check iPadOS 27 independently. Host-native controls retain their defaults.
    - [x] **P0-11b.1** [macOS document sheets](docs/architecture.md#macos-document-sheets-p0-11). macOS 27.3: SwiftUI and AppKit probes; MyPHP Metal sizing, separate input, two owners, nested alert, dismissal, teardown. [Foreground, accessibility and appearance checks](docs/manual-checks.md#document-sheets-p0-11) remain open under P0-11a.6.
    - [x] **P0-11b.2** [Scene-owned UIKit sheets](docs/architecture.md#scene-owned-uikit-sheets-p0-11). SwiftUI references and MyPHP XCUITests on iPhone and iPad simulators, 26.0 and 27.2: 24 container frames matched; typed input, rotation, drag dismissal, locked and withdrawn sheets, nested alerts and reopening passed. [Hardware, resizing, multiple scenes and accessibility pending](docs/manual-checks.md#document-sheets-p0-11).
    - [ ] **P0-11b.3** [Windows and Linux document sheets](docs/architecture.md#win32-and-gtk-document-sheets-p0-11). Shared binding and sizing, native owner modality. [Acceptance checklist](docs/manual-checks.md#document-sheets-p0-11):
      - [x] GTK 3: independent probe, OpenGL windows, owner isolation, sizing, XTest input and teardown on X11/Xvfb. Real window managers, Wayland and Orca still need checking.
      - [ ] Windows: User32 ownership, focus, bounds and teardown passed on Windows 11. Complete the D3D fixture on a logged-in desktop and verify mixed DPI, Windows 10 and Narrator.
    - [ ] **P0-11b.4** [Android system dialog host](docs/architecture.md#android-modal-surfaces-p0-11). One Activity, independent input and surface. Six Layoutlib window sizes, synthetic gestures and packaged arm64 launcher checked. [Installed phone/tablet EGL, IME, Back, recreation and TalkBack pending](docs/manual-checks.md#adaptive-modal-presentations-p0-11).
      - [x] [Android sheet gestures](docs/architecture.md#android-sheet-gestures-p0-11b4): track the finger, interrupt or resume detent animation, hand off vertical scrolling without lifting. Verified with simulated input; installed-device acceptance stays open above.
    - [x] **P0-11b.5** [Full-screen tasks and adaptive popovers](docs/architecture.md#adaptive-modal-presentations-p0-11). Four SwiftUI reference and four MyPHP XCUITest runs on iPhone and iPad, 26.0 and 27.2. Desktop cover explicitly remains a MyPHP in-window extension. AppKit and GTK popover lifecycle checked. Android execution and the Windows interactive desktop are tracked separately.
    - [ ] **P0-11b.6** [Remaining acceptance](docs/manual-checks.md#adaptive-modal-presentations-p0-11): device and accessibility checks, Windows presentation in a logged-in session and actual desktop window managers. Do not infer device support from Layoutlib, simulator or service-session tests.

  - [x] **P0-11c.1** [Sidebar toolbar symbols](docs/architecture.md#sidebar-toolbar-symbols-p0-11). Fixed the 50.3 pt pitch regression without adjusting layout. Verified both arrow buttons at 33.6 pt center spacing on Windows and Linux, and checked local direction against SwiftUI. [Evidence and outstanding host checks](docs/manual-checks.md#toolbar-symbols-p0-11).
  - [x] **P0-11c.2** [Toolbar buttons and overflow](docs/architecture.md#toolbar-overflow-p0-11c2). First layout, resize and scaled text, keyboard and pointer input, compact and regular touch, fallback accessibility names, nested actions, scrolling and GTK popup lifetime. [Evidence and remaining hardware checks](docs/manual-checks.md#toolbar-overflow-p0-11c2) including Windows interactive D3D, Android and screen readers.

## P1 — Developer experience

- [ ] **P1-01 IDE completion.** Improve suggestions for views, modifiers, named arguments and callbacks.
- [ ] **P1-02 Static type checking.** Catch invalid bindings, callback signatures and view composition before launch.
- [ ] **P1-03 SwiftUI API coverage.** Compare missing or divergent APIs against the relevant SwiftUI signatures, availability, defaults and behavior for each applicable OS and version; test parity per target.
- [ ] **P1-04 Diagnostics.** Point runtime and build errors to actionable app source locations.
- [ ] **P1-05 DevTools.** Inspect view identity, state changes and layout constraints in a running app.
  - [x] **P1-05a** [Inspector scope reasons](docs/inspector.md#why-did-this-view-update). [Sibling and batch tests](tests/frame_profile_test.php); macOS timed capture and headless checks. Only scopes built while inspecting are traced.
- [ ] **P1-06 Performance profiler.** Attribute slow frames to build, layout, recording, native calls and rendering.
  - [x] **P1-06a** [Scenario profiles](docs/ui/performance.md#reproduce-an-update-framework-checkout). [JSON benchmark](tests/bench.php) and work counts verified headless on macOS; no GPU timings.
  - [x] **P1-06b** [AI-readable app diagnostics](docs/cli.md#myphp-profile). Opt-in, bounded native draw events and offline JSON profiling. [Parser and capture checks](tests/frame_trace_test.php); verified macOS callback and draw-only reports separately.
  - [ ] **P1-06c** [Phone frame traces](docs/cli.md#capture-a-phone-trace). Debug packaging, launch logs, early flush and entry mapping implemented. iOS Simulator build stall and Android package checks passed. Physical device transport, layout pressure, overhead and release silence remain in the [device handoff](docs/device-performance-handoff.md).
  - [x] **P1-06d** [Locate expensive builders](docs/cli.md#locate-expensive-view-builders). Root, reactive children, data list rows, table cells and scroll reader content. [Injected logview slowdown](docs/architecture.md#builder-source-attribution) localized in both themes; all ten checkpoints unchanged. Other callbacks and full CPU stacks are not covered.
  - [x] **P1-06e** [HTTP diagnostics](docs/cli.md#http-request-diagnostics). Per-request timing, outcomes, repeated GETs and optional caller locations on `Http` and `URLSession`. [Loopback replay](tests/replay-http.php) and macOS concurrent PHP/curl tests. Not a packet trace or native WebView profiler.
  - [x] **P1-06f** [PHP CPU call trees](docs/cli.md#php-cpu-call-trees). Opt-in host CLI observer, sampled user stacks and definition sites. [macOS replay](docs/architecture.md#php-cpu-call-trees): injected LogView work localized, ten visual checkpoints unchanged. No native stacks, GPU execution or phone capture.
  - [x] **P1-06g** [Metal command buffer timing](docs/cli.md#metal-gpu-execution). Primary UI buffer, explicit coverage, independent CPU/GPU budgets. [macOS and iOS simulator verified](docs/architecture.md#metal-execution-timing); hardware iPhone, non-Metal backends and screen presentation remain separate.
  - [x] **P1-06h** [Offline profile comparison](docs/cli.md#compare-two-profile-reports). Frame/Metal, CPU samples, HTTP and memory deltas with evidence checks and exact site matching. [Three alternating macOS replay pairs](docs/architecture.md#comparing-diagnostic-reports); a comparison is not an optimization verdict.
  - [x] **P1-06i** [Evidence-based findings](docs/cli.md#diagnose-a-profile). Automatic replay and offline review of single-session profiles, group-level baseline signals, source hints, coverage and retest steps. [macOS validation](docs/architecture.md#diagnostic-findings).
  - [x] **P1-06j** [Repeated diagnostics](docs/cli.md#repeated-diagnostics). Alternate live projects, retain round-level signals and paired deltas, and stop on functional or visual failures. [macOS validation](docs/architecture.md#replay-series).
  - [x] **P1-06k** [LogView find and retest](docs/ui/performance.md#example-searching-a-large-log). Real search work, no injected delay. Five paired macOS runs, matching selection and stable captures, and [untraced confirmation](docs/architecture.md#logview-find-and-retest). Further frame work remains.
  - [x] **P1-06l** [Make diagnostics discoverable](docs/cli.md#myphp-install-skills) through skill metadata, a symptom index and both starter projects. [Discovery checks](tests/test_command_test.php).
- [ ] **P1-07 Memory profiler.** Track retained views, PHP allocations, native buffers and cache growth across repeated navigation.
  - [x] **P1-07a** [Repeated navigation](tests/grid-cycles-macos.php). Six macOS grid cycles: live cell scopes 36 → 0, local loads drained and warmed atlas size stable. [Unmount test](tests/scope_lifetime_test.php) also covers uncached timelines. Not process-wide memory profiling.
  - [x] **P1-07b** [Post-GC memory snapshots](docs/cli.md#memory-snapshots). Weak tracking of reactive scopes, `Computed` wrappers and bodies, resident image buffers and atlas usage. [Six-cycle macOS retention control](docs/architecture.md#post-gc-memory-checkpoints). Not a heap graph, full native allocation trace or phone verification.
- [ ] **P1-08 Cross-platform UI automation.** Replay the same interactions across targets and retain screenshots and failure evidence.
  - [x] **P1-08a** [Deterministic replay](tests/replay_test.php). Repeated headless geometry and focus; widgets and logview checkpoints passed with [macOS Automation](tests/replay-macos.php). Other native targets remain under P1-08.
  - [x] **P1-08b** [Visual regression evidence](docs/ui/performance.md#compare-ui-revisions-macos-framework-checkout). Ten light/dark macOS checkpoints; a 4-point toolbar spacing change identified `label:Italic#1` at `light-widgets-open` and generated a pixel mask. [Semantic and environment tests](tests/regression_report_test.php); other native capture backends remain under P1-08.
  - [x] **P1-08c** [Regression runner](tests/regression.php). A local Git revision against the worktree, alternating profiles, rerun command and evidence. [Control and injected slowdown](docs/architecture.md#visual-and-performance-regression-evidence) verified on macOS; timings are advisory, not a CI gate.

  - [x] **P1-08d** [Desktop JSON scenarios](docs/automation.md#desktop-scenarios). State assertions, repeated native actions, PNG baselines and frame comparison. [macOS verification](docs/architecture.md#desktop-scenario-replay); Windows, Linux and phone automation remain open.

  - [x] **P1-08e** [Isolated replay diagnostics](docs/cli.md#isolated-diagnostics). Run the same assertions in independent frame, memory, HTTP and optional CPU processes; compare like-for-like reports. [macOS evidence and limits](docs/architecture.md#isolated-replay-diagnostics).

  - [x] **P1-08f** [Profile one operation](docs/automation.md#profile-one-operation). Deferred CPU, frame and HTTP sampling, memory boundaries, and region-aware comparison. [macOS evidence](docs/architecture.md#operation-scoped-replay).

## P2 — Measured performance improvements

Capture a reproducible baseline first. Compare before/after on the same device, build and workload. Include frame-time p95/p99, CPU and memory where relevant. Use real apps from P3 to identify bottlenecks, not just synthetic benchmarks.

- [ ] **P2-01 Frame allocations.** Reduce transient PHP objects and closures on measured hot paths.
- [ ] **P2-02 Layout.** Reduce redundant measurement and arrangement in large, dynamic trees.
  - [x] **P2-02a** [Paint-only text styling](tests/frame_profile_test.php). Headless on macOS: equal writes, foreground color, wrapping, font changes, backing scale, zoom and hit targets. Plain text still measures at construction; no general layout bypass.
  - [x] **P2-02b** [Keyed anchor stress](tests/list_behaviour_test.php). macOS headless: seeded inserts, deletes, reorders, delayed heights and tail following, with and without `keepOffset`. See [measured anchor handling](docs/architecture.md#measured-scroll-anchors-and-text-work).
- [ ] **P2-03 FFI call count.** Identify and remove repeated native queries and conversions per frame.
- [ ] **P2-04 Batched native calls.** Compare batched and individual operations, including marshalling costs.
- [ ] **P2-05 Preallocated buffers.** Reuse hot-path storage and verify bounded memory under load.
- [ ] **P2-06 Image caching.** Measure poster-grid scrolling, eviction and memory pressure recovery.
- [ ] **P2-07 Text layout caching.** Improve shaping and layout reuse; test invalidation on width, font, scale and locale changes.
- [ ] **P2-08 Native acceleration.** For a demonstrated CPU bottleneck not covered by a system API, evaluate Go first for coarse-grained work and reuse of existing libraries. Compare end-to-end speed, build complexity, binary size, GC latency and FFI costs against PHP before adoption.

Go is a candidate, not a required SDK dependency. Test the actual target toolchain (including cgo and platform linking), not just a standalone executable. Keep PHP callbacks on the system UI loop. Avoid per-element crossings and measure frame deadlines before moving latency-sensitive code.

- [ ] **P2-09 Idle wakeups.** After a scroll, animation or image load ends, measure submitted frames and UI wakeups separately. A settled static window should submit no further frames and leave no periodic UI work active. Verify input, a scheduled state change and resume still wake it; distinguish application timers from UI polling.
  - [x] **P2-09a** [Covered macOS window](tests/grid-cycles-macos.php): sample presentation callbacks and reactive requests separately, check frame demand and scheduled update. [Headless](tests/scope_lifetime_test.php) checks a removed animation does not request ticks or timers.
  - [ ] **P2-09b** Verify foreground frame submissions and actual UI wakeups after scroll, animation and image completion, then input and resume on visible native targets. A covered window cannot establish this.

## P3 — Validation in real applications

- [ ] **P3-01 AGC Player.** Prototype playback and existing Go widget-runtime integration before a rewrite. Compare startup, seeking, overlays, output quality, power and long-session stability with existing clients.
- [ ] **P3-02 AGC Browser.** Validate navigation, tabs, process lifecycle and recovery against the [browser roadmap](docs/browser-roadmap.md).
- [ ] **P3-03 Professional video editor.** Exercise precise seeking, timeline scrubbing, preview latency and export cancellation.
- [ ] **P3-04 Media manager.** Exercise large libraries, indexing, thumbnail loading and search during scrolling.
- [ ] **P3-05 Large desktop app.** Test multi-window state, shortcuts, large datasets and long-running memory use.
- [ ] **P3-06 2D and 3D games.** Measure input latency, frame pacing and resource lifetime in representative scenes of both kinds.

## Loom study — what to adopt

Start with repeatable inputs (P1-08a) and work counts (P1-06a). Use them to catch a one-frame scroll jump (P2-02b) or unnecessary layout (P2-02a) before changing the renderer. Keep PHP closures (`fn() =>`), Automatic Observation and the existing GPU backends. Borrow the testing and measurement methods, not the language or compiler.

- [Frame replay and profiling](https://github.com/TelegramMessenger/Loom/blob/main/docs/performance.md) · [List stability](https://github.com/TelegramMessenger/Loom/blob/main/docs/list-stability.md) · [Regression comparisons](https://github.com/TelegramMessenger/telegram-macos/blob/master/docs/loom/tools/sentinel.md). Alternate baseline and candidate runs. Record unsuccessful experiments, measured costs and reasons to revisit them in the development log.
- **Deferred:** remote UI documents. Only revisit for a concrete external widget requirement. First review [host permissions and resource limits](https://github.com/TelegramMessenger/Loom/blob/main/docs/security.md); neither arbitrary PHP nor externally supplied bytecode is a safe UI format.
