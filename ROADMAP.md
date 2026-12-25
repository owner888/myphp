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

## P1 — Developer experience

- [ ] **P1-01 IDE completion.** Improve suggestions for views, modifiers, named arguments and callbacks.
- [ ] **P1-02 Static type checking.** Catch invalid bindings, callback signatures and view composition before launch.
- [ ] **P1-03 SwiftUI API coverage.** Compare missing or divergent APIs against Apple SDK signatures, defaults and behavior; test parity.
- [ ] **P1-04 Diagnostics.** Point runtime and build errors to actionable app source locations.
- [ ] **P1-05 DevTools.** Inspect view identity, state changes and layout constraints in a running app.
- [ ] **P1-06 Performance profiler.** Attribute slow frames to build, layout, recording, native calls and rendering.
- [ ] **P1-07 Memory profiler.** Track retained views, PHP allocations, native buffers and cache growth across repeated navigation.
- [ ] **P1-08 Cross-platform UI automation.** Replay the same interactions across targets and retain screenshots and failure evidence.

## P2 — Measured performance improvements

Capture a reproducible baseline first. Compare before/after on the same device, build and workload. Include frame-time p95/p99, CPU and memory where relevant. Use real apps from P3 to identify bottlenecks, not just synthetic benchmarks.

- [ ] **P2-01 Frame allocations.** Reduce transient PHP objects and closures on measured hot paths.
- [ ] **P2-02 Layout.** Reduce redundant measurement and arrangement in large, dynamic trees.
- [ ] **P2-03 FFI call count.** Identify and remove repeated native queries and conversions per frame.
- [ ] **P2-04 Batched native calls.** Compare batched and individual operations, including marshalling costs.
- [ ] **P2-05 Preallocated buffers.** Reuse hot-path storage and verify bounded memory under load.
- [ ] **P2-06 Image caching.** Measure poster-grid scrolling, eviction and memory pressure recovery.
- [ ] **P2-07 Text layout caching.** Improve shaping and layout reuse; test invalidation on width, font, scale and locale changes.
- [ ] **P2-08 Native acceleration.** For a demonstrated CPU bottleneck not covered by a system API, evaluate Go first for coarse-grained work and reuse of existing libraries. Compare end-to-end speed, build complexity, binary size, GC latency and FFI costs against PHP before adoption.

Go is a candidate, not a required SDK dependency. Test the actual target toolchain (including cgo and platform linking), not just a standalone executable. Keep PHP callbacks on the system UI loop. Avoid per-element crossings and measure frame deadlines before moving latency-sensitive code.

## P3 — Validation in real applications

- [ ] **P3-01 AGC Player.** Prototype playback and existing Go widget-runtime integration before a rewrite. Compare startup, seeking, overlays, output quality, power and long-session stability with existing clients.
- [ ] **P3-02 AGC Browser.** Validate navigation, tabs, process lifecycle and recovery against the [browser roadmap](docs/browser-roadmap.md).
- [ ] **P3-03 Professional video editor.** Exercise precise seeking, timeline scrubbing, preview latency and export cancellation.
- [ ] **P3-04 Media manager.** Exercise large libraries, indexing, thumbnail loading and search during scrolling.
- [ ] **P3-05 Large desktop app.** Test multi-window state, shortcuts, large datasets and long-running memory use.
- [ ] **P3-06 2D and 3D games.** Measure input latency, frame pacing and resource lifetime in representative scenes of both kinds.
