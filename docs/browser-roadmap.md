# Roadmap: Native Chromium browser

**Status: M0 in progress — SDK, helper and local host bundle build verified; GUI launch blocked before CEF initialization completes.** The initial target is an Arc-style desktop browser with a native MyPHP interface and Chromium web content. Nook is a reference for interaction and architecture, not an upstream codebase to port. The project is named AGC Browser; the icon and final branding are independent of Arc and Nook.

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

### M0 — CEF feasibility (first work)

- [x] Pin an official supported CEF/Chromium release and macOS arm64 distribution, SHA-256 and license inventory; document required SDK/toolchain and exact artifacts.
- [x] Load the pinned framework via PHP FFI and verify its C API version/hash; compile the sandbox-first helper without directly linking CEF.
- [x] Compile a test-only Cocoa/CEF host and stage an ad-hoc signed macOS development bundle with the five CEF helper app variants. Verify the bundle signature.
- [ ] Demonstrate a true Chromium page in a framework test host, with a working native GPU sidebar, correctly ordered input, navigation, title and load events.
- [ ] Prove safe message-loop integration, thread boundaries, reference ownership, sandboxed helper lifecycle, clean shutdown and repeated create/close. No disabling the sandbox to make a demo work.
- [ ] Validate resize, Retina/scale, mouse/keyboard/IME, accessibility, clipboard, native menus and an overlay or modal over the page; compare native hosting and off-screen rendering if necessary.
- [ ] Package, sign and launch a self-contained macOS build on a clean environment. Verify that a normal MyPHP app does not load or bundle CEF.
- **Gate:** reproducible macOS proof of concept, measured CPU/memory at idle and under navigation, verified packaging and sandbox. Choose the actual public API and compositor based on these results. If a blocker remains, record it and resolve it rather than replacing Chromium with WebKit.

#### M0.1 — SDK and helper build results

- Official [automated build](https://cef-builds.spotifycdn.com/index.html): CEF `158.0.7+g8900448+chromium-158.0.8127.108`, macOS arm64 minimal archive `cef_binary_158.0.7+g8900448+chromium-158.0.8127.108_macosarm64_minimal.tar.bz2` (140,860,980 bytes). The downloaded archive matched the official index SHA-1 `065a3f6ef3b792f634a000043e66904435a40b9f`; pin its computed SHA-256 `45a375d112040bd5b1aa38df1dedb6152b5bc44fd5cf5ee5fca85a3050aa7647`. Extracted SDK about 358 MiB. Retain `LICENSE.txt` and `CREDITS.html` from the archive for future distribution.
- Tested macOS arm64, PHP 8.5.12, Xcode SDK 27.2. `php -d ffi.enable=1 scripts/cef-sdk.php probe` explicitly prepares and verifies the cached SDK, then reads CEF's version and stable API `15800`, macOS ABI hash `ef54ab815fa59ca460eb89037ac5fbab8c2f6299` through FFI. No renderer starts. `php -d ffi.enable=1 scripts/cef-sdk.php helper` also compiles the macOS subprocess with the official wrapper sources, C++20, `WRAPPING_CEF_SHARED` and API 15800. `otool -L` verifies that the helper does not directly link Chromium; the helper initializes the sandbox before loading the library, and fails on an ABI mismatch. Launching it within a real browser bundle and testing sandbox behavior remain pending.
- SDK files live in the developer cache, not Git or normal application builds. The tool and C++ helper source are under `Native/Build`; no automatic SDK loading is added to `App`, `Window` or `Page`. Headless `cef_sdk` checks pin integrity, rejection of invalid files and exclusion from application images. No public Chromium API yet.
- CEF 158's `cef_window_info_t` documents shared-texture enablement as Windows-only; validate macOS child view hosting before considering off-screen composition.

#### M0.2 — Local browser host (build verified, runtime gate open)

- `Native/Build/cef/host-macos.mm` implements a test-only `CefAppProtocol` NSApplication subclass, C API ref-counted native handlers and a main-thread pump, page title/load events and close callbacks. No callback from CEF enters PHP. `tests/cef_macos_smoke.php` drives these through FFI beside a MyPHP declarative Metal sidebar using a deterministic local data page. Placement is a provisional child view above the right pane, not the public WebView/compositor. The 10 ms timer is a provisional smoke cadence, not a measured production scheduler.
- `php -d ffi.enable=1 scripts/cef-sdk.php smoke` builds a fresh development bundle using the host PHP, CEF versioned framework layout, notices and the five Helper app variants. Local ad-hoc signing and `codesign --verify --deep --strict` passed. The smoke tool bounds launch to 45 s, retains bundle and log in the developer cache, and requires the page title/load and close/shutdown markers to succeed. This is not a self-contained distributable or a production signature.
- On the remote Mac's current session, the signed development app blocked before `cef_initialize`, inside `+[NSApplication sharedApplication]` → `TCCAccessLaunchDisclosurePromptIfNeeded` → synchronous XPC reply. A separate LaunchServices `open` attempt stalled in libxpc startup; a control call to plain PHP's NSApplication succeeded. A diagnostic run outside the bundle reached `cef_initialize` but reported CEF `Sandbox setup failed`; this is not a supported fallback. The repeat bounded smoke exited with an explicit timeout. No sandbox or OS protection was disabled; no title/load/close evidence or rendered page yet.
- Next gate: run the signed smoke bundle in an interactive Mac session and resolve the OS launch/permission issue using normal system approval if prompted, then verify CEF initialization, renderer/GPU helper startup, actual local page and clean shutdown. Only after that verify resize, input, composition and idle scheduling. Do not mark M0 complete on the strength of compilation or signature alone.

### M1 — Reusable Chromium plugin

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
- **Gate:** close/restore loops and long sessions leave no sustained leak, hidden tabs have a measured resource bound, and native UI focus/overlays/split view stay responsive. Set release targets from M0/M2 measurements, not assumed language speed.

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
- [x] Build the test-only Cocoa/CEF host and local ad-hoc signed development bundle.
- [ ] Runtime proof of concept, browser process lifecycle and GUI tests. No public Chromium backend or browser application has been implemented yet.
