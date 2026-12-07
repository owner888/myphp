# Roadmap: Native Chromium browser

**Status: M0 and M1.1–M1.4 measured interactive event/lifecycle gates passed after prompt dismissal. Explicit synthetic fixture keychain experiment built; public adapter and production credential verification remain open.** The initial target is an Arc-style desktop browser with a native MyPHP interface and Chromium web content. Nook is a reference for interaction and architecture, not an upstream codebase to port. The project is named AGC Browser; the icon and final branding are independent of Arc and Nook.

## Scope and decisions

- Build two deliverables: an optional, reusable Chromium Embedded Framework ([CEF](https://github.com/chromiumembedded/cef)) integration for MyPHP, and a PHP browser application in the independent `owner888/agc-browser` repository. The MyPHP repository owns the engine and its integration test hosts; the browser repository owns the product and its release cycle.
- Use PHP 8.4+/8.5, MyPHP SwiftUI-style declarative native UI, [Automatic Observation](ui/views.md#change-the-state-from-outside-the-view), and [Data](data.md) over SQLite. Do not use HTML for the browser chrome, Electron, Node.js, Qt, or Swift application helpers.
- Keep the OS webview the default for existing applications. Chromium is an explicit opt-in and is the required engine for this desktop browser; unavailable Chromium must report an actionable error, never silently switch engines.
- Start with macOS Apple Silicon, then Windows amd64 and Linux amd64. Evaluate other desktop architectures against available CEF builds and real testing. iOS/iPadOS and Android are later companions using their system webviews; do not promise desktop parity or cross-platform portable native session blobs.
- Reference [Nook](https://github.com/nook-browser/Nook) (WKWebView, GPL-3.0) for the product model. Independently implement it without copying GPL code, assets, name or icon into MIT MyPHP. CEF uses a BSD license; account for Chromium and bundled components' notices and distribution obligations. Approve and pin the external native dependency before adding it.
- CEF embeds Chromium, not the entire Chrome product. Chrome Web Store, extensions, DRM, codecs, Google account synchronization and browser autofill are not guaranteed by CEF alone. No claim of equivalence until verified.

## Existing framework and integration boundaries

The app can reuse `Window`, declarative `WebView`, `NavigationSplitView`, `ListView`, `HSplitView`, menus, shortcuts, and `examples/embed-webview` as its UI precedent. MyPHP Data supplies persistent models, relationships, queries and undo. `Page` already exposes navigation, downloads, permissions, find, zoom, PDF, capture and session APIs on desktop, but the exact support varies by backend.

`Page::__construct` currently calls `App::backend()->newPage()`; `WebView::__construct` then calls the platform window's `newWebView()`. Concrete hosts assume their system webview class. `Session::dataStore()` is also coupled to the platform application controller. Engine selection must therefore cover page creation, native placement, session/storage, and relevant callbacks, not just a new enum.

Proposed integration shape (not implemented):

- `src/Plugins/Chromium/`: CEF runtime and lifecycle, generated/versioned FFI declarations, event handoff, page and surface adapters. Implement existing `Platform\Page` and `Platform\WebView` contracts where semantics match; explicitly expose unsupported operations. Keep changes to core factories and platform hosts small and tested.
- Use one browser process runtime per application, CEF's own renderer/GPU/network/helper processes, and separate request contexts for profiles. A framework-owned native helper or minimal C/C++ ABI bridge is allowed only where CEF's thread/lifecycle constraints require it; application logic remains PHP, no custom PHP extension.
- All PHP callbacks run on the PHP/UI thread. CEF callbacks on foreign threads must be queued or copied by the bridge, not invoke PHP directly. Use the supported external message-loop integration, measure idle CPU, and close browsers before CEF shutdown. Follow official [C API](https://chromiumembedded.github.io/cef/using_the_capi.html), [message-loop/lifecycle](https://chromiumembedded.github.io/cef/general_usage.html) and [sandbox](https://chromiumembedded.github.io/cef/sandbox_setup.html) guidance.
- Validate native child-view hosting first and compare off-screen rendering only where needed for clipping, rounded corners, overlays and split views. Do not assume CEF has the same native view behavior as WKWebView or that accelerated surface sharing is available on all targets. Keep the chosen compositor explicit.
- Existing `NativeLibrary` and `myphp-plugin.json` describe individual shared libraries. A CEF distribution also needs resources, locales and helper executables; extend packaging only after identifying the actual pinned distribution layout. Preserve native signatures and sandbox, verify checksums, bundle all required artifacts and omit them from non-Chromium apps.

Tentative public shape, subject to the validation milestone:

`Window::newWebView(new WebViewOptions(url: $url, engine: WebEngine::Chromium))`, followed by the existing declarative `WebView($view)`. No such engine option exists yet. Browser-specific extensions to APIs should be justified by concrete feature needs.

## Milestones and acceptance gates

Do not start the next milestone while the previous gate is red. Keep actual results, measurements, limitations and completed items in this roadmap. No dates or performance promises until the first measurements.

### M0 — CEF feasibility (measured scope passed)

- [x] Pin an official supported CEF/Chromium release and macOS arm64 distribution, SHA-256 and license inventory; document required SDK/toolchain and exact artifacts.
- [x] Load the pinned framework via PHP FFI and verify its C API version/hash; compile the sandbox-first helper without directly linking CEF.
- [x] Compile a test-only Cocoa/CEF host and stage an ad-hoc signed macOS development bundle with the five CEF helper app variants. Verify the bundle signature.
- [x] Package the smoke host with MyPHP's real static PHP launcher, verify no non-system launcher dependencies, and observe CEF GPU and utility helper processes.
- [x] Interactive macOS test reaches CEF initialization and creates a browser instance (older copied-PHP smoke bundle).
- [x] Corrected static MyPHP bundle passes interactive CEF initialization, browser creation, local page title/load, before-close and shutdown.
- [x] Real local Chromium document next to native GPU sidebar, basic Chinese/English input, title/load, history back/forward and reload; developer confirmed live CSS viewport during resize.
- [x] External main-thread pump, repeated create/close and own handler zero counts; actual renderer/GPU/utility sandbox initializer path and observed helper cleanup. No disabling the sandbox.
- [x] Basic visual resize, pointer/keyboard/IME and native sheet overlay on interactive macOS; under-Metal native hosting chosen for M1.
- [x] Static self-contained macOS smoke bundle built, checked for system-only launcher dependencies, signed and launched on a second interactive Mac; ordinary MyPHP control and application-image exclusion tests passed.
- **Deferred qualification:** full accessibility, scale transitions, clipboard, menus, focus traversal, production signing/clean-machine distribution, full sandbox policy and encrypted persistent profiles are M1/product integration tests. They have not passed. M0 establishes feasibility of the chosen architecture; no release-quality claim.
- **Gate:** reproducible macOS proof of concept, measured CPU/memory at idle and under navigation, verified packaging and sandbox. Choose the actual public API and compositor based on these results. If a blocker remains, record it and resolve it rather than replacing Chromium with WebKit.

#### M0.1 — SDK and helper build results

- Official [automated build](https://cef-builds.spotifycdn.com/index.html): CEF `158.0.7+g8900448+chromium-158.0.8127.108`, macOS arm64 minimal archive `cef_binary_158.0.7+g8900448+chromium-158.0.8127.108_macosarm64_minimal.tar.bz2` (140,860,980 bytes). The downloaded archive matched the official index SHA-1 `065a3f6ef3b792f634a000043e66904435a40b9f`; pin its computed SHA-256 `45a375d112040bd5b1aa38df1dedb6152b5bc44fd5cf5ee5fca85a3050aa7647`. Extracted SDK about 358 MiB. Retain `LICENSE.txt` and `CREDITS.html` from the archive for future distribution.
- Tested macOS arm64, PHP 8.5.12, Xcode SDK 27.2. `php -d ffi.enable=1 scripts/cef-sdk.php probe` explicitly prepares and verifies the cached SDK, then reads CEF's version and stable API `15800`, macOS ABI hash `ef54ab815fa59ca460eb89037ac5fbab8c2f6299` through FFI. No renderer starts. `php -d ffi.enable=1 scripts/cef-sdk.php helper` also compiles the macOS subprocess with the official wrapper sources, C++20, `WRAPPING_CEF_SHARED` and API 15800. `otool -L` verifies that the helper does not directly link Chromium; the helper initializes the sandbox before loading the library, and fails on an ABI mismatch. Launching it within a real browser bundle and testing sandbox behavior remain pending.
- SDK files live in the developer cache, not Git or normal application builds. The tool and C++ helper source are under `Native/Build`; no automatic SDK loading is added to `App`, `Window` or `Page`. Headless `cef_sdk` checks pin integrity, rejection of invalid files and exclusion from application images. No public Chromium API yet.
- CEF 158's `cef_window_info_t` documents shared-texture enablement as Windows-only; validate macOS child view hosting before considering off-screen composition.

#### M0.2 — Local browser host (build verified, runtime gate open)

- `Native/Build/cef/host-macos.mm` implements a test-only `CefAppProtocol` NSApplication subclass, C API ref-counted native handlers and a main-thread pump, page title/load events and close callbacks. No callback from CEF enters PHP. `tests/cef_macos_smoke.php` drives these through FFI beside a MyPHP declarative Metal sidebar using a deterministic local data page. Placement is a provisional child view above the right pane, not the public WebView/compositor. The 10 ms timer is a provisional smoke cadence, not a measured production scheduler.
- At this stage, `scripts/cef-sdk.php smoke` built a development bundle using the host PHP, CEF versioned framework layout, notices and the five Helper app variants. Local ad-hoc signing and `codesign --verify --deep --strict` passed. The smoke tool added a 45 s launch watchdog and requires page title/load and close/shutdown markers. It was not a self-contained distributable. M0.3 replaces that launcher and staging location.
- On the remote Mac's current session, the signed development app blocked before `cef_initialize`, inside `+[NSApplication sharedApplication]` → `TCCAccessLaunchDisclosurePromptIfNeeded` → synchronous XPC reply. A separate LaunchServices `open` attempt stalled in libxpc startup; a control call to plain PHP's NSApplication succeeded. A diagnostic run outside the bundle reached `cef_initialize` but reported CEF `Sandbox setup failed`; this is not a supported fallback. The repeat bounded smoke exited with an explicit timeout. No sandbox or OS protection was disabled; no title/load/close evidence or rendered page yet.
- The next attempt replaces the copied host PHP with MyPHP's static application launcher; see M0.3 below. Do not mark M0 complete on the strength of compilation or signature alone.

#### M0.3 — Actual MyPHP packaged host and child-process startup

- `CefSdk::smokeBundle()` now invokes the real `myphp build -platform darwin/arm64 -launcher micro -skip-dmg -sign -`, keeping the fixture and MyPHP code in the static executable. It stages the CEF framework and five helper apps and signs the finished bundle. `otool -L` verifies the launcher depends on macOS system libraries only, not Homebrew or host PHP. The local bundle is about 365 MiB. This is a test-only ad-hoc signature, not a notarized release or a supported public Chromium packager.
- A normal static MyPHP control application in the temporary directory reached `App::whenReady` and quit on the same remote machine. The CEF probe from the SDK cache had stalled in AppKit/TCC. With the identical signed micro bundle in a fresh ordinary temporary directory (not the SDK cache), startup reached `cef_initialize`; `ps` observed real `gpu-process` and `utility` children. A sample of the browser process showed `AuthenticationServicesCore` `-[ASCAgentProxy isDeviceConfiguredForPasskeysWithTestOptions:]` blocked waiting for a synchronous XPC reply. There is still no renderer/page, successful CEF initialization return, or normal shutdown evidence. The remote session cannot switch to the interactive audit session (`Operation not permitted`); do not weaken system protections or sandbox to make the test pass. The watchdog stopped the test and no probe processes remained.
- `php -d ffi.enable=1 scripts/cef-sdk.php smoke-build` now builds and prints a standalone test app path without launching it. `smoke` builds and launches it with an isolated profile and a watchdog (initially 45 seconds, extended for repeat cycles in M0.5), leaving the log and bundle in the temporary directory. The fixture also accepts a Finder launch with no arguments, creating a fresh profile in its own cache; the application writes a session log under `~/Library/Logs/MyPHP CEF Probe/`. The automated mode closes after the real title and load callbacks if they arrive. M0.5 adds repeat cycles and manual operation. `smoke-package` creates a ZIP containing the entire signed test app, extracts it into a separate temporary directory and verifies the signature again; it reports ZIP size and SHA-256. The round trip passed with a 156.4 MiB ZIP. This is a local test artifact, not notarized or a browser release.
- The next interactive test reached CEF initialization and browser creation; see M0.4. The remote session limitation remains.

#### M0.4 — Interactive browser creation and C API ownership correction

- The developer ran the earlier copied-PHP smoke host on an interactive Apple Silicon Mac. Logs confirmed `CEF initialized` and `CEF browser created in native window`, then the process exited with status `-1` before the page/title or shutdown markers. This verifies creation on that environment, not page rendering or teardown; the exact termination signal was not recorded by that version.
- Comparing the SDK's generated `CefCToCppRefCounted::Wrap` and `CefCppToCRefCounted::Wrap` implementation shows each refptr crossing transfers one reference. The smoke host erroneously released the `app` and `client` references again after `cef_initialize` and `cef_browser_host_create_browser_sync`, creating a lifetime bug. Remove those releases; consume transferred callback browser/frame references in title, load and close handlers, while the host separately owns the browser reference returned from create. The revised native host compiles and the static smoke bundle signs successfully. The observed crash is not yet proven resolved; repeat the interactive smoke.
- The older interactive host also triggered a macOS permission prompt for the shared `Chromium Safe Storage` keychain item. Do not grant access to another browser's data. CEF API 15600+ provides `keychain_service_name` and `keychain_account_name`: the test host now names its own `MyPHP CEF Probe Safe Storage` service and `MyPHP CEF Probe` account. Encryption remains enabled; the isolated test profile never needs existing Chromium credentials. Actual prompt behavior awaits retest.
- The smoke runner now retains the final `proc_get_status` exit code and termination signal instead of reporting only `proc_close`'s `-1`. The corrected static bundle passed the next interactive smoke; see M0.5.

#### M0.5 — First full interactive lifecycle smoke passed

- On an Apple Silicon MacBook Air, the developer tested commit `7063e0bc` in a clean worktree. Logs: `CEF initialized`, `CEF browser created in native window`, `CEF real page title and load event received`, `CEF close callback and shutdown completed`, `CEF GUI smoke passed`. This is observed evidence of a real local CEF document's title and load events and clean CEF lifecycle in a MyPHP static bundle. It confirms the previous early-exit symptom is resolved for that test. The OS also logged `sandbox_extension_issue_file_to_process ... Operation not permitted` but the test succeeded; this is not proof of the full renderer sandbox policy. No visual screenshot, keyboard, IME, resize or long-running memory measurement has been provided yet.
- Extend `smoke` to run three create/load/close cycles sequentially in one CEF runtime, verifying a unique document title and a close callback for each before final shutdown. The runner requires all three markers rather than a single successful load; the updated bundle compiles/signs, interactive runtime validation pending. `smoke-ui` creates one browser, holds the window for manual resize and keyboard/IME verification until the user closes it (three-minute watchdog), then checks shutdown; manual results are separate from the automated title/load check.
- The repeat smoke reached all three close callbacks but failed final shutdown; see M0.6.

#### M0.6 — Repeated pages pass, teardown watchdog failure retained

- On an interactive Mac at `fa1869ff`, the developer observed all three browser create/title/load/close markers. Final `cef_shutdown` did not return: Chromium's own `Teardown watchdog expired; recording dump and terminating` exited with status 2 about ten seconds after cycle 3 close. This is an adverse run, not a passed repeat test.
- The screenshot showed a permission prompt for the test's own `MyPHP CEF Probe Safe Storage` item, confirming the separate service name is used. Fresh ad-hoc builds can prompt again for their own item. The prompt may be a contributor to shutdown waiting, but is not an established causal finding. Do not enter or collect credentials for this fixture, disable encryption or sandbox, force a healthy helper to exit, or extend Chromium's teardown watchdog.
- Add native live-object counts for the smoke's C API page/runtime handler wrappers and log counts after each close, immediately before and after shutdown. These count our allocated handler objects, not all CEF references or tasks; they are not a leak proof. `smoke-diagnostic` is opt-in and runs the same three cycles; if shutdown has started and not returned for two seconds, it captures a two-second `sample` of the browser process into `shutdown.sample.txt` beside the retained bundle/log. Sampling can perturb timing and is reported separately; no runtime fix claimed. Native compile/signature and headless checks pass.
- The next diagnostic run passed after the prompt was denied; see M0.7. Preserve the earlier adverse run.

#### M0.7 — Three-cycle shutdown passed with test keychain denial

- On interactive Mac at `1207f8e1`, all three create/title/load/close callbacks passed. Each close reported `live page handler objects 0`; shutdown began at `0/1` page/runtime handler objects and returned at `0/0` after approximately 78 ms. Final `CEF GUI smoke passed` confirms normal automatic test exit, not a crash. No stalled-shutdown sample was triggered. This is a passing repeated lifecycle run, not a guarantee against all future stalls.
- The developer promptly denied the test-only Safe Storage prompt. CEF logged `userCanceledErr` and `Encryption is not available` for password storage, then completed shutdown. This supports the permission-wait hypothesis but does not prove it was the sole cause of the earlier watchdog failure. The fixture uses a fresh profile and no credentials; denial is acceptable only for this local-page test. Production must establish its own stable signed keychain identity, successfully obtain encryption under normal user consent, and test persisted profile data; never silently disable encryption or claim password storage works on denial.
- The developer ran `smoke-ui`; see M0.8 for visual and input evidence.

#### M0.8 — Real native/Chromium UI and composition experiment

- Developer-provided screenshot from interactive `1207f8e1` shows the genuine MyPHP-rendered dark sidebar alongside the CEF local document and a focused HTML field with committed Chinese and English text. The manual session ran about one minute and normal close/shutdown returned with own handler objects `0/0` in about 65 ms. The log contains TSM and IMK warnings; the visible field evidence shows basic input worked despite these messages. This verifies the original side-by-side native child and basic keyboard/IME, not controlled resize measurements, native overlays, all input methods or Tab traversal.
- The original host places CEF above Metal, which cannot support an in-app sheet over the page. Add explicit test-only `smoke-composition`: a `Representable` surface marker reuses the engine's native-hole `webPlaces` and `webViewAt` hit testing, places the CEF child below the Metal view, uses the laid-out frame to move it when resized, sets the Metal layer nonopaque and preserves input for painted native UI. A native sheet with a text input and Done button is shown from the sidebar. This is an internal M0 prototype, not a public `Page`/`WebView` adapter; clipping and full keyboard traversal still need M1. The new static bundle compiles and signs; visual/runtime test pending.
- The developer's composition screenshot verified the native overlay and input but reported a resize defect; see M0.9.

#### M0.9 — Overlay observed, live-resize correction

- Developer screenshot at `45ca1164` shows the native sheet visibly above a dimmed Chromium page and text entered in the native sheet field. This establishes basic under-Metal overlay composition and native input. The developer reported the white webpage region shrinking into the lower-right corner during window resize; resize acceptance fails. Sheet layout styling is not product UI.
- The prototype placed its NSView in the CEF polling `App::after` timer and let the child autoresize. AppKit's live resize instead synchronously draws the new Metal frame in the window delegate, while default-mode timers may pause; the hole and actual page frame can therefore diverge. Move test placement onto `Runtime::afterFrame` (same turn as native frame presentation), re-arm a retained weak callback without asking continuous frames, and apply the initial frame immediately. In under-Metal mode explicitly set the host frame from layout and the CEF NSView to its parent's bounds, rather than allowing independent autoresizing. Include host height in the flipped-coordinate placement key. Report mismatches and expose the local page's actual CSS viewport dimensions. This is a targeted correction to the prototype; the exact original rendering symptom still needs interactive re-verification.
- Revised host compiles and signs; headless webview/declarative tests pass. The developer reported all checks normal after the correction, but the CSS viewport counter changed only after releasing the resize drag. See M0.10.

#### M0.10 — External message pump during live resize and idle

- Developer reported corrected white-region placement, resize and sheet interaction normal at `931e80a2`; the page's CSS viewport number still changed only when dragging stopped. This is incomplete live resize, consistent with CEF's provisional PHP default-mode timer pausing during AppKit event tracking. Native geometry and actual renderer updates are separate tests.
- CEF 158's `cef_app_capi.h` and `cef_browser_process_handler_capi.h` recommend enabling `external_message_pump`, scheduling `on_schedule_message_pump_work` from any thread onto the main thread, and a maximum approximately 33 ms fallback even without callbacks. Implement a single native CFRunLoop timer in common, event-tracking and modal modes, marshal scheduling through `CFRunLoopPerformBlock`, cap delays to the documented interval, prevent recursive pumps and invalidate timer/ignore queued work before shutdown. No PHP callback from CEF threads. This replaces the fixed PHP 10 ms pump in the M0 host, not a production API.
- PHP polls only while waiting for open/load/close; after a page loads, no state poll is scheduled until close. Log loaded interval duration, native pump count/rate and PHP state-poll count at close (not CPU or a calibrated idle benchmark). Native compilation, signing and targeted tests passed. Interactive results and the idle test are in M0.11.

#### M0.11 — External pump smoke passed; idle and helper observation

- Developer logs on `931e80a2` show many matching native geometry frames during drag, and clean CEF shutdown near the manual runner's three-minute deadline; the runner itself timed out. Retain that result as a runner timeout, not an engine crash. The next `cd9fd630` external pump run passed: native geometry matched during repeated resize, loaded interval 28.78 s, 2500 native pumps (86.9/s), zero PHP state polls, clean final shutdown with own handlers `0/0`. This interval includes heavy interactive resize; pump frequency is not idle CPU. The logs establish native geometry, not whether the CSS viewport number visually updated throughout drag; ask for confirmation rather than infer.
- Add explicit `smoke-idle`: load one under-Metal local page, automatically hold for 15 seconds then close, report browser-process CPU time from `getrusage` over the loaded interval, native pump rate and PHP polls. The runner samples only the test process and descendants via `ps` once per second: summed RSS (shared pages may count twice) and rolling CPU estimate, observed helper identities and whether they remain visible after browser exit. The helpers emit test-only type/PID and successful official sandbox initializer markers; absence of the renderer marker is reported as unverified, not presumed pass. This proves which launch path ran, not the complete OS sandbox policy. No helper is forcibly killed for cleanup evidence; do not change sandbox flags. The test fixture uses no credentials, dismiss its keychain prompt promptly, then leave untouched. Native compilation/signature pass; idle and helper runtime evidence pending.
- The automatic idle smoke passed; see M0.12.

#### M0.12 — Idle and helper observation passed; navigation experiment

- Developer ran `smoke-idle` at `8f378b9f`: loaded interval 15.00 s, 531 native pumps (35.4/s), zero PHP state polls; browser-process CPU 0.30 s (2.03% of one core). Placement summary 1 matched frame, 0 mismatches. Process tree 14 samples: RSS sum mean 647.4 MiB, peak 650.3 MiB (shared pages may be counted twice), `ps` CPU mean 1.43% (rolling estimate, not equivalent to the measured browser-process CPU delta). This is an initial one-page idle baseline including prompt dismissal, not long-term memory/leak or comparative performance evidence.
- Actual GPU, utility and three renderer helpers each reported successful official sandbox initializer. Seven helper identities were observed during process-tree sampling and none remained visible after browser exit. Final CEF shutdown returned with own handlers `0/0`, runner passed. This verifies the intended sandbox initialization path and observed cleanup, not every renderer policy or all possible transient children. Keychain denial again logged encryption unavailable; test has no credentials, production profile encryption remains M1 validation under stable signing and normal consent.
- Add `smoke-navigation` with two distinct deterministic local data documents, then history back, forward and reload. Test the native C API's `load_url`, title, main-frame URL, `is_loading`, `can_go_back`/`can_go_forward` and reload completion count. Each returned frame and UTF-16 userfree URL is explicitly released. Runner requires the history smoke marker and final close/shutdown. Build/signature and targeted tests pass; actual navigation runtime pending. No external website or native IPC is exposed by this fixture, and it is not a public Page API.
- The developer confirmed live CSS viewport updates during drag and ran `smoke-navigation` at `37e88a23`. Logs show A loaded, B loaded/back available, back to A/forward available, forward to B, reload B and history smoke passed, close/shutdown handler counts `0/0`; final `CEF GUI smoke passed`. The navigation interval was 0.09 s, ~0.06 s main-process CPU and 86 native pumps; a short active workload, not an idle or network benchmark. M0's measured feasibility gate passes; record the remaining production qualifications above and begin M1.

### M1 — Reusable Chromium plugin (in progress)

#### M1.1 — Native per-page handles

- Refactor the single-browser native prototype into monotonic page handles and a main-thread registry of per-page state. Each client/display/load/life handler retains its own page state; titles, URL, load count, close and native NSView no longer share process-global variables. `on_before_close` releases that page's browser; the explicit handle release is accepted only after close, and shutdown refuses while any handle remains. This is native groundwork, not a public `WebEngine`/Page API yet.
- Adapt all existing single-page smoke modes to the new handle ABI. Add `smoke-multi`: two CEF documents in one native window, navigate A while B retains its original title and history, close/release A, expand and navigate B, close/release B and require zero handles and successful shutdown.
- Developer ran `smoke-multi` on `d7222b2e`. Both documents loaded with distinct handles, independent title/history passed, remaining B navigated after closing A, shutdown zero handles and own handler objects `0/0`, final smoke passed. M1.1 native per-page state/lifecycle gate passes; later public integration must preserve this behavior.

#### M1.2 — Reusable PHP FFI ownership boundary

- Add internal `Plugins/Chromium/Runtime.php` and `PageHandle.php`: one explicit FFI declaration set and runtime bootstrap, macOS arm64/missing-bundle/start-before-App::run guards, import native view pointers by address, typed page methods for placement/focus/navigation/status, and asynchronous close followed by explicit release. Released handles reject later operations; native shutdown refuses outstanding handles. No global implicit loading, automatic fallback, or public engine option yet.
- The entire smoke entry now uses the typed runtime and handle objects rather than raw FFI declarations, including multi-page and navigation tests. The static bundle compiles/signs and headless guards pass.
- Developer ran both `smoke-multi` and `smoke-navigation` at `a08f3d43`. Both passed page state/history, close, zero own handles/handlers, and shutdown. Typed wrapper regression passes. Helper sandbox initializer markers were again observed for GPU, utility and renderer; these are Chromium subprocess executables, not PHP/Swift application assistants. The browser process owns lifecycle and UI, renderer processes handle web documents/JS, GPU handles compositing/graphics and utility processes host services such as networking/audio; one tab is not always one process.

#### M1.3 — Ordered native page event stream

- `PageState` now queues actual CEF address (including same-document), title, main-frame commit, successful finish, failure, loading/history status and close events from UI-thread callbacks. Keep commit/address distinct rather than guessing a commit from URL polling. Refptr callback arguments and userfree frame URL are released. Queue length is bounded to 256 entries, overflow produces explicit drain failure; production byte limits/backpressure and permissions remain to be qualified.
- `PageHandle::nextEvent()` uses one preallocated FFI struct and copies the URL/text into typed `PageEvent`/`PageEventKind` before native storage is reused. No CEF callback enters PHP and no JSON serialization is needed. The smoke tests drain actual events for navigation A/B/reload and verify independent title/close events per handle.
- Developer ran both `smoke-multi` and `smoke-navigation` at `e9d08ec6`; `independent title, history and native event stream passed` and `native navigation event stream passed`, then zero own handlers and normal shutdown. M1.3 queue ABI and per-page event verification passes.

#### M1.4 — Event-driven PHP dispatch

- When a native CEF callback posts an event, set a pending wake flag. After `cef_do_message_loop_work` returns, the main-thread native pump may signal a retained FFI wakeup; it never calls PHP inside CEF callbacks. Native-call depth guard prevents nested pumping from create/load/place/focus/close calls. Clear the wakeup and timer before shutdown. Retain the Runtime singleton until explicit shutdown so the callback trampoline stays valid.
- PHP wakeup only coalesces `App::later` dispatch, and dispatch drains the weakly registered `PageHandle` objects through `onEvent` listeners. Release clears listeners; a released handle cannot drain native state. Smoke uses listener callbacks rather than directly polling/draining event queues; state checks wait for asynchronous delivery, including final close event. Runtime still does not install or expose a webpage PHP bridge.
- Developer tested `12719f1c`: multi-page listener/independent history and final shutdown passed (own handles/handlers zero). Navigation title/history and real native event stream passed, and the page closed with own page handlers zero, but final CEF shutdown again hit its ten-second teardown watchdog (exit 2). The failed navigation log lacks a keychain denial marker; permission waiting is plausible but not proven. The multi run had nonfatal macOS `task_policy_set` warnings and keychain denial. Preserve both outcomes; M1.4 full runtime regression has not passed.
- Add optional `--diagnostic` to the actual smoke mode, so `smoke-navigation --diagnostic` retains its exact workload and captures the stalled parent stack in `shutdown.sample.txt` before the unchanged CEF watchdog. Do not change lifecycle logic without evidence, disable real encryption/sandbox, or extend engine watchdog.
- Developer clarified the failed navigation prompt was not dismissed in time. `646e226e` diagnostic navigation passed after prompt denial: page events/close passed, `userCanceledErr` then shutdown `0/0` and final smoke passed. No sample triggered. This supports permission waiting as a concrete test blocker; retain the previous watchdog failure rather than claim every teardown condition fixed. M1.4 measured event-dispatch regression passed with prompt dismissal.

#### M1.5 — Explicit local-fixture keychain option

- Repeated ad-hoc signing can trigger authorization for the app's own Safe Storage item. The test runner should not depend on the person reacting before CEF's watchdog; real app credential handling must use stable signing, app-specific identity and normal OS consent. For only these synthetic local-page smoke tests add optional `--fixture-keychain`, which selects Chromium's test-double keychain in the smoke-only native host. It does not access or change the person's real Chromium/login keychain; the PHP runtime refuses a nonempty profile and the runner always creates a new one. Real keychain remains the default. No sandbox/settings weakening or credential access; never use the fixture option for real sites or credentials.
- The switch code is compiled only with `MYPHP_CEF_SMOKE`; a non-smoke native build rejects fixture mode and was compiled with no switch string present. Static smoke bundle and headless guards pass; interactive fixture-keychain run pending. If it works, automated local fixture regressions can use it without prompt timing, while M1 production credentials remain a separate real-signing test. Next: `smoke-navigation --fixture-keychain --diagnostic` and public Page/WebView adapter work. No mock-keychain option in a production public API.

- [ ] Opt-in engine selection with existing system webview behavior unchanged; explicit capability/errors for unsupported operations.
- [ ] Page creation/destruction, navigation, redirects, title/URL/loading state, back/forward, stop/reload, zoom, find, context menus and DevTools.
- [ ] Profile-scoped persistent and ephemeral request contexts, cookies/storage clearing, permission/authentication dialogs, certificate validation, popup routing and downloads with completion/error events.
- [ ] Handle renderer failure and browser recovery; lifecycle/ownership and bridge-isolation regressions; verify multiple simultaneous and hidden pages.
- **Gate:** the same public `Page`/`WebView` operations work on a supported Chromium page and existing system pages, with documented differences. A packaged demo loads without a development SDK.

### M2 — Browser MVP (macOS alpha)

- [ ] Native window, resizable/hideable sidebar, address/search field, vertical tabs, tab switch/new/close/reorder, keyboard-first command palette (Cmd+T, Cmd+L, Cmd+W and tab-switching shortcuts according to platform conventions).
- [ ] Spaces, favorites, pinned tabs, folders, history, downloads, settings, default search engine and startup restoration.
- [ ] Use Data models for tabs/spaces/folders/profiles/history; persist stable identity and order, not native handles. Restore URL and app-level state reliably; native back/forward history restoration only where supported, clearly distinguish from full live document state.
- [ ] Open external websites as untrusted pages. Never expose app IPC, filesystem APIs, database, or native FFI to them. Route navigation, new windows, file pickers, permissions and downloads through explicit user/browser policy. Preserve secure default certificate behavior; no auto-accept of certificate errors.
- **Gate:** a user can use the packaged browser daily for basic browsing, restart it without losing their workspace, and navigate ordinary websites without framework privileges leaking into content. Headless model/UI tests plus real browser integration and GUI checks.

### M3 — Arc-style workflow and performance (macOS beta)

- [ ] Multiple spaces and profile isolation, private windows, drag/reorder, split view, Peek link preview, small external-link window, archive/restore tabs, workspace themes.
- [ ] Lazy webview creation, background tab eviction with explicit protection of playing media, downloads, unsaved forms where detectable and active split panes; retain app-level tab identities and restore as supported. No infinite unbounded live view pool.
- [ ] Content blocking with a documented rules format and exceptions, permissions/site-data settings, downloads, find, zoom, printing, page capture, accessibility.
- [ ] Benchmark cold/warm startup, tab switching, idle CPU, total process-tree RSS, layout/paint timings, scrolling and sustained browsing with 1/10/50/100 tabs. Compare the same pages and conditions with Nook and another Chromium browser; report workload, OS, versions and measured tradeoffs.
- [ ] Package size and update costs: keep the full engine through M0/M1; after functional validation, measure installed bytes, compressed download size and upgrade bytes per architecture. Evaluate documented locale selection, optional resources, distribution compression and differential updates one change at a time, with regression tests. No removal of required sandbox, GPU, ICU, V8 or security-update components. Establish a release budget from measured functional builds rather than guessing an arbitrary target.
- Baseline (M0 arm64 smoke, not the product): apparent installed size 364.1 MiB; CEF binary 233.0 MiB, CEF resources 88.5 MiB (including 50.2 MiB in 220 locale directories), supporting libraries 16.1 MiB, MyPHP static launcher/app 20.7 MiB, other resources 5.3 MiB, and helpers/signatures. Verified ZIP 156.4 MiB. The product needs runtime evidence before shrinking resources.
- **Gate:** close/restore loops and long sessions leave no sustained leak, hidden tabs have a measured resource bound, and native UI focus/overlays/split view stay responsive. Set release targets for runtime performance, memory, package and update size from measured M0/M2 functional builds; verify size optimizations do not regress behavior.

### M4 — Desktop platform parity

- [ ] Windows amd64, then Linux amd64: CEF runtime packaging, native surface integration, DPI, IME, accessibility, permission UI, menus, shortcuts, profiles and shutdown.
- [ ] Verify browser/CEF regression tests and signed Windows/macOS bundle or Linux package on clean systems; preserve existing WebView2/WebKitGTK behavior for ordinary apps.
- [ ] Evaluate default browser registration, OS URL/file associations, import from supported browsers, and updater rollback/recovery; do not register until the user opts in.
- **Gate:** same PHP browser core and UI across three desktop systems; each platform passes its own integration and packaging gates. No unsupported platform advertised as complete.

### M5 — Optional advanced features and mobile

- [ ] Investigate supported CEF extension APIs and permission model; verify compatibility with selected extensions before exposing any store/install workflow. Do not bypass platform extension protections.
- [ ] Password management/autofill using audited system credential storage and origin matching; sync only after a defined privacy model and explicit consent. Study DRM/media codec licensing and compatibility independently.
- [ ] iPhone/iPad and Android companion with platform HIG, shared non-secret app state, system WebView, explicit platform-specific capabilities. Never assume a mobile WebView shares Chromium desktop's session or extension features.
- **Gate:** each advanced feature separately reviewed and tested; no broad parity claim.

## Security, releases and maintenance

- Keep web content separate from browser chrome and its trusted internal pages. Use least-privilege renderer sandboxing, profile isolation, explicit permission decisions and secure certificate defaults. Validate foreign content cannot reach native bridges; use local deterministic fixtures for these regressions.
- Track upstream CEF/Chromium security releases; pin and verify a reproducible build, keep licenses and notices, retest core behavior on each engine change, and make security updates a release requirement. A stale unsupported engine cannot be shipped as a daily-use browser.
- Build the independent browser project with the existing MyPHP CLI. Pure PHP models and headless views have targeted tests (`myphp test` / `php tests/run.php <name>...`); use real desktop GUI, resize/IME checks and clean packaged runs for the actual browser and process isolation. Test an ordinary app after every change to engine selection or packaging. CI owns the full test suite.
- Update MyPHP GitHub docs and app-writing skill, and Smart Book English/Chinese docs when the implemented API changes. Mark planned features as planned until verified.
- Keep reusable Chromium integration and its tests in MyPHP; keep application state, views, resources and product releases in `owner888/agc-browser`. Coordinate releases via verified MyPHP dependency versions. The project is named AGC Browser; it is independent of Arc and Nook.

## Current baseline

- [x] Inspected Nook and MyPHP's current browser/data/UI APIs.
- [x] Confirmed Arc's desktop engine is Chromium; Nook's is WKWebView (WebKit). Choosing CEF is a deliberate product decision, not a port of Nook's engine.
- [x] Identified page factory, platform-specific placement, session and multi-file packaging as the initial integration seams.
- [x] CEF dependency approved, macOS arm64 SDK pinned and verified via FFI, native sandbox-first helper compiled.
- [x] Build the test-only Cocoa/CEF host and local ad-hoc signed static MyPHP bundle; observe GPU and utility child processes.
- [x] Interactive CEF initialization and browser creation reported; fix transferred-reference lifetime bug and build corrected host.
- [x] First corrected static-bundle interactive page title/load and shutdown smoke passed.
- [x] Three-cycle interactive repeat lifecycle and final shutdown passed with test keychain denial; all own handler allocations returned to zero.
- [x] Real side-by-side screenshot and basic English/Chinese page input, manual close/shutdown passed.
- [x] Native sheet visually overlays real CEF page and receives typed text in the under-Metal prototype.
- [x] Corrected native resize placement and sheet interaction reported normal.
- [x] External native pump interactive smoke passed with native geometry matched and zero loaded PHP state polls.
- [x] Automatic idle baseline, renderer sandbox initializer and observed helper cleanup passed.
- [x] Developer confirmed live CSS viewport and automated navigation/back/forward/reload plus shutdown passed; M0 measured feasibility passed.
- [x] M1.1 native multi-page independent history/close and zero handles/handlers passed.
- [x] M1.2 typed PHP runtime/handle multi and navigation interactive regression passed.
- [x] M1.3 ordered native page events multi/navigation interactive regression passed.
- [x] M1.4 event-driven listener delivery, multi-page clean shutdown observed.
- [x] M1.4 diagnostic navigation retest passed after prompt denial; historical watchdog failure retained.
- [ ] M1.5 fixture-keychain interactive retest; public adapter, focus/accessibility/clipboard/menus, sandbox policy and production credential lifecycle. No public Chromium backend or browser application has been implemented yet.
