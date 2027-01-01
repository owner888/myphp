# AGENTS.md — MyPHP

Entry point for coding agents and contributors. `docs/architecture.md` has the reasoning, the numbers and the pitfalls behind the rules here.

## Rules

1. **This file stays under 200 lines** (`wc -l AGENTS.md`): near the limit, condense what is here first; only then move detail to `docs/`.
2. No third-party packages without asking the developer; small things are written here (`composer.json`: `php`, `ext-ffi`).
3. Commit and push changes when the developer requests submission; no release is required. Create release tags only when the developer requests a release.
4. Files in git never carry the developer's name: "the developer" / 「开发者」 when one is needed.
5. Run GUI examples with `myphp run -d <platform>` or `myphp screenshot` on the local Mac/devices (ask the developer only when no display or device is attached); `php -l` and pure-PHP checks run anywhere.
6. Small and literal: no speculative abstractions, no silent fallbacks, no magic numbers that make a symptom go away. Ask before changing only when requirements or design are ambiguous; fix clear bugs directly.
7. Delete dead code when you touch it; never comment it out.
8. `bin/myphp` stays executable: `chmod 755 bin/myphp` after any change, checked with `ls -l` (file syncs drop the bit).
9. **Declarative SwiftUI is the sole public UI paradigm** (the developer's rule): apps, examples, templates and docs use SwiftUI's view names, modifiers and Apple HIG / platform metrics (`VStack`, `HStack`, `TabView`, `NavigationStack`, `ListView`, `SceneView`, `SpriteView`); the imperative `Context` builder is `@internal` engine IR, reached by apps only inside a `Representable`.
   **Apple API parity across the entire framework** (the developer's iron rule): before adding or changing public APIs, check signatures, availability, defaults and behavior in the relevant Apple framework for each applicable target OS and version. Do not infer cross-platform availability from a single SDK. Use SwiftUI for views and modifiers, AVFoundation/AVKit for media, and the corresponding Apple framework elsewhere. Match type, property and method names, argument labels and order, defaults, lifecycle and behavior. Only where PHP cannot express the original use the closest idiomatic equivalent. Keep platform differences in backends so apps and agents can write one implementation across supported targets. Document genuine capability limits and clearly distinguish MyPHP extensions from Apple APIs.
10. **PHP 8.4+ / 8.5 native idioms & performance first** (the developer's rule): leverage PHP's reference-counted CoW strings/arrays, `ext-ffi` preallocated `CData` buffers on hot per-frame paths, and single-thread `Fiber` concurrency; avoid per-frame closure allocations or unnecessary array/string packing.
11. **Native is native** (the developer's rule): a system view (glass, materials, controls) is used as the system draws it, its defaults left alone; never force its appearance, tint or style to chase a look. For new components and reviews of existing ones, identify the target OS, device family, window context and input methods first. Check each target’s SDK, applicable design guidelines and actual system behavior. Share intent and lifecycle through one SwiftUI-style API, not one presentation. Reuse native controls in platform backends. Verify interaction, accessibility and appearance per target before claiming parity; document adaptations and unverified cases.
12. **An arrow function copies what it reads as it is made**: a closure run later that must see a variable change (`CurlLoop::waitUntil`, `App::wait`, a stored `->key`) is `function () use (&$v)`; `$this` and objects are fine. A closure something keeps that holds its keeper is a cycle (a node's `draw` holding the node or the Context, a recursive `$walk`): `static`, the node its third argument, `$walk = null` when done; `tests/memory_test.php` checks.
13. **What comes and goes is keyed** (`->id()` / `Each($items, id: 'id')`): a node's id is its parent's mixed with its place there, so content shown or hidden renumbers the siblings after it. Key conditional or dynamic siblings so scroll, focus and animation state stay attached.
14. **Logs go through `MyPHP\Logger` at their level** (the developer's rule): `verbose` (step by step), `debug` (what it did), `warn` (went on without something), `error` (failed), with a subsystem; never `error_log`/`echo`/`fwrite(STDERR)`. Dev apps log debug up, `myphp build` warn up.
15. **Cross-platform HIG alignment** (the developer's iron rule): **Desktops (`macOS`, `Windows`, `Linux`) unified on macOS 27 HIG** (`13pt` base font, `220pt` sidebar, unified toolbar row with quiet `28×28` borderless `sidebar.left` toggle, dark hairline split divider, neutral translucent selection pill, uniform `ButtonStyle` heights); **Tablets (`iPadOS`, `Android Pad`) follow the iOS 27 HIG family with iPadOS 27 behavior checked separately** (`17pt` UIKit font, `260pt` landscape sidebar with `>=44pt` touch rows & status-bar safeArea clearance, morphing to/from centered floating top glass capsule TabBar, system sheet sizing on iPad, centered default dialogs up to `700pt` in regular Android tablet windows); **Phones (`iOS`, `Android`) unified on iOS 27 HIG**. These are design references, not a closed list or a substitute for the host SDK. For other device families use their own references, e.g. tvOS on Apple TV (remote and focus navigation) and visionOS (spatial presentation, gaze and gestures). Check iPadOS behavior independently of iPhone even where APIs are shared. A reference does not imply runtime support.
16. **Nothing a user sees carries upstream's name** (the developer's iron rule): an example's, a template's or a doc sample's
    text, links, URLs, source comments and diagnostic messages use MyPHP's own identity (`https://github.com/owner888/myphp`); historical comparisons are neutral, credit stays in LICENSE and the README attribution section. `tests/branding_test.php`.
17. **Every feature change updates both GitHub and `smart-book` docs** (the developer's rule): whenever adding a feature or modifying existing behavior, check and sync both this repo's `docs/` (`README.md`, `bin/skills/myphp-app/`) and the `app/Views/myphp/docs/` of the `agc-server` checkout (formerly `smart-book`; both English and `zh-cn/`); a feature the Chinese docs lack altogether (English has it, `zh-cn/` does not) is added there too, not passed over because this change did not touch it. Only guides for people who use MyPHP go to the website: the internal records — `docs/architecture.md` (the historical engineering notebook), `docs/development-log.md`, `docs/browser-roadmap.md` and `docs/manual-checks.md` — stay in this repository, are never copied there, and no public guide links to them (the developer's rule); `docs/native-architecture.md` is the current public guide mirrored as the website's `architecture.md`.
18. **This repo is public: nothing of the developer's machine or identity in its files or its history** (the developer's rule): no user name, home path, private address, real node or key; commits are authored with the GitHub noreply address. After staging and before committing, run `php scripts/check-privacy.php` and review the diff; export rules do not hide Git history. `smart-book` is private and exempt. A leak already in the history is weighed against the tags and releases a rewrite would move before it is rewritten.
19. **`myphp build` never obfuscates** (the developer's rule): no renamed classes, functions or members, and nothing left out as looking unused (only other platforms' backends and the build tools, `AppImage::keepFrameworkFile`); PHP plugins call the framework's and the app's classes by name at runtime, and would break. `tests/no_obfuscation_test.php`.
20. **Example apps use PHP, not Swift helpers** (the developer's rule): use FFI/JNI and the framework's PHP APIs for native functions; extend those APIs as needed. Framework platform launchers are not example app code. `tests/examples_no_swift_test.php`.

21. **Classify Runtime impact before handing back a change.** Rebuild affected bundled PHP binaries when changing PHP/phpmicro/Embed sources, statically linked dependencies, extensions, or compile-time settings (JIT, ABI, minimum OS/glibc, page alignment). Changes limited to app or framework PHP, assets, docs, or launcher/INI settings already supported by the existing binary do not require a PHP rebuild; repackage the app when needed.
    With authorization to publish Runtime assets, use `.github/workflows/phone-runtimes.yml` (`desktop` for macOS/Linux micro, `phones` for Android/iOS Embed, `all` only if both are affected). Check cache invalidation when an archive keeps its name. Verify the target CI smoke tests and the downloaded assets (SHA-256 and any applicable compatibility marker) before reporting them updated. Previously distributed apps need repackaging to pick up a new bundled Runtime. For target selection, cache checks, and release evidence, use the internal [Runtime maintenance skill](bin/skills/myphp-runtime-maintenance/SKILL.md).
22. **Keep repository skills in `bin/skills/`.** Link contributor skills from this file. Do not create `.agent/`, `.agents/`, or `.claude/` at the repository root, or add tool-specific skill symlinks, unless the developer explicitly requests it. The global `myphp install-skills` command is unchanged.

23. **One system UI event loop, no private PHP thread.** All five platforms share `src/RunLoop.php` (deferred work, deadlines, Fiber waits); only the OS dispatches native UI events. `Net/StreamScheduler.php` adapts the shared network stack to native socket notifications. Desktop stream descriptors use exported PHP APIs, never private layout offsets. The phone Embed ABI stays in `Platform/PhoneHost.php`. Never pump a nested loop to wait; suspend a Fiber, keep rendering and JNI on the native stack. Do not add `pthread_create` or ad hoc threads unless a blocking operation truly cannot use a system async API or shared pool; document the necessity and lifetime first.

## What this is

A 5-platform native application and 2D/3D game framework for PHP 8.4+ / 8.5 with SwiftUI-style declarative views: windows and mobile screens with native UI and 3D scenes drawn on the GPU (Metal, Direct3D 11, OpenGL 3.3, OpenGL ES 3.0) or a system WebView, reaching the OS through `ext-ffi` and direct JNI (`myphp ffigen` / `myphp jnigen`). No custom PHP C extension required.

## Layout

```
bin/myphp          CLI for every platform: init, dev (hot reload views, R to restart; build only if needed, TS client, --lang), generate,
                   ffigen/jnigen (C, Apple ObjC & Android JNI bindings), i18n check, run -d android|ios|macos|linux (packages, installs, starts, follows the log; builds a phone's PHP runtime the
                   first time, scripts/ are its internals, never run by hand), devices, doctor, build (.app/.dmg, .deb, APK, .ipa), micro,
                   screenshot (runs the app once: a PNG of its window, its elements; Xvfb without a display); bin/cldr-tables, bin/cldr-dates, bin/cldr-scripts, bin/cldr-numbers, bin/cldr-names
src/               App (whenReady/run/quit/theme/menu/path/later/after/undoManager; onOpenURL/File, single instance, recent
                   documents, open at login), Dock, Shell, Screen, Theme, Window (+ on(event), CloseEvent, FileDropEvent,
                   WindowState(+Store), newWebView), Page (+ PageOptions, on(event), eval, find, PDF, downloads, permissions),
                   WebView (Context::webView: a hole in the Metal view), Event, Network, Clipboard, Secrets, Cookies, WindowOptions,
                   Menu, MenuItem, Dialog + *Options, Tray (+ TrayOptions: SF symbols, dual-line title), GlobalShortcut, Notification (+ Options), Process (a child polled on the run loop), Http (+ HttpResponse: requests, CurlLoop), Ipc (bound services,
                   window controls), Channel (+ ChannelClosed: streaming to pages), TypeScript (client), Protocol (+ Request/Response), autoload.php,
                   Locales (the language the app shows, the regional formats: App::locale/setLocale/setLanguages/
                   region/on*Changed), Region, I18n (tags, parents, plurals, dates, numbers, names; ext-intl + CldrTables; without ext-intl, dates by Native/DateTable + CldrDates; a language's likely script by Native/CldrScripts; numbers by Native/NumberTable + CldrNumbers; locales' own names, languages named in others and codes of three letters by Native/CldrNames; grapheme_strlen by PCRE's \X),
                   Message, Catalog, L10n (MyPHP's own strings, src/l10n: a library catalog "myphp", 34 languages, 30 of them machine-translated and unreviewed), Native/I18nGen (accessors);
                   the core calls the system only through App::backend() (Platform\Backend, by PHP_OS_FAMILY)
src/Platform/      the shared platform interfaces (Backend, Window, Page, WebView, Dialogs, Fonts, Tray, ...);
                   Darwin/ (macOS), Linux/ (GTK 3 + GL), Android/ (EGL/GLES), iOS/ (Metal/UIKit) over src/Native/
src/Native/        ObjC (runtime bridge: msg, defineClass, block/noopBlock/callBlock, addr/import), Jni (Android direct JNI bridge), Build/FfiGen+JniGen, SystemLocale (AppleLanguages,
                   the locale's formats), Carbon (hot keys), Drop (NSDraggingDestination methods for file drops), Metal (MTKView, one quad pipeline,
                   buffer ring, atlas texture), CoreText (shaping, glyph bitmaps, caret x), View (MTKView subclass:
                   events into UI\Input, NSTextInputClient), WebView + bridge.js (window.myphp), Appearance
                   (dark/light, accent), Pasteboard, CoreImage (images off the main thread), ImageIO (icons), Mem (calloc/free, address memcpy),
                   Curl/Zlib (system libs), Fibers (App::go), Update/ (Updater: Ed25519, tar, bsdiff, Publish), FileWatch/, CoreMedia/Renderers/AssetReader/MediaTicker (Media\AVPlayer over internal DesktopPlayback; Linux: Av*, Pcm; phones: Native\PhonePlayback)
src/Net/           MyPHP's own network stack: Async/ (event loop over stream_select and fibers, sockets, DNS) and Http/ (HTTP/1.1, HTTP/2) are pig's, copied by scripts/sync-net.php and never edited here; PhpHttp carries Http's requests over them (Http::useTransport('php'), MYPHP_HTTP=php)
src/Text/          the text system: System, Layout, Engine (Native\TextEngine, StubEngine); src/Audio/ audio (Mixer, Stream, Output → Native\AudioQueue, Wav, Vorbis/ in PHP, SystemDecoder); src/Media/ video (Player; Matroska, Mp4, Ts, Hls in PHP; Context::video)
src/UI/Markdown/   Parser and the views: Markdown::view/stream, ViewState, SpanBuilder, Theme, Reveal
src/Plugins/Terminal/ Terminal (+ Options, Theme, Keybind, View), Vt (libghostty-vt over FFI; Library finds the pinned build), Pty (/dev/ptmx; spawn.php in a PHP of its own becomes the program)
src/Data/          SwiftData's models over Plugins\Sqlite: #[Model] + PersistentModel, ModelContainer, ModelContext (identity map, save diffs, autosave via Native\Docs\Host), Query, Predicate (closure → SQL over UI\Reactive\ClosureSource), Schema (@internal)
src/Plugins/Sqlite/ SQLite plugin (Sqlite::open, DB, Blob; plugin(), client/); Fetch/, WebSocket/ (Native\Curl); Watch/ (App::watchFiles); Updater/ (Checker, Session in fibers, page.html; Native/ in native UI); Game/ (Game::view, Camera, Gamepad/); Scene/ (5-platform 3D engine: SceneView, Mesh OBJ/GLB, GPU Instancing, PCF shadows, PointLight, ParticleEmitter3D, Tween3D); Glass/
src/UI/Svg/        the SVG renderer in PHP: Elem (XML + style sheets), Style, Compiler → Node/Shape/
                   Gradient/ClipDef/MaskDef, Path, Matrix, Scanner, Polys, Stroker, Rasterizer, Layer, Renderer,
                   Doc (pixels/rotated), Mask (a UI\Path's mask for Text::pathQuad), Colors
src/UI/Declarative/ SwiftUI declarative views and modifiers (`View`, `VStack`, `HStack`, `ZStack`, `LazyVStack`, `LazyVGrid`, `ListView`, `Table`, `NavigationStack`, `NavigationSplitView`, `TabView`, `Form`, `Section`, `Picker`, `Toggle`, `TextField`, `Slider`, `DatePicker`, `Chart`, `Canvas`, `GeometryReader`, `TimelineView`, `KeyframeAnimator`, `Representable`, `functions.php`)
src/UI/Reactive/   Automatic Observation (SwiftUI `@Observable`): ordinary PHP state objects are automatically observed by views, no annotation, base class or hooks required; `Observer` tracks closure dependencies via `PhpToken` and compares properties, `Scope` retains closure children / `Computed`; `State<T>` and PHP 8.4 Property Hooks give precise deeper tracking; weak references avoid cycles
src/UI/            Node, Direction, Inspector* (dev tools), Track, Path, SVG (over Svg\Doc: icon masks, pictures), Canvas (render to texture), Chart/, Editor/ (CodeEditor, DiffView), RichText/, Shader/ (Kage -> MSL/HLSL/GLSL compiler), Context (`@internal` engine IR builder under Declarative views), Material (+ MaterialBuilder, LinearGradient: Plugins/Glass/), Font (style
                   bits), Span (rich text run), TextStyle (inherited), Layout (flex, margins),
                   DisplayList (quads with clip), Painter (tree -> list), Text + Atlas (glyphs R8), ImageAtlas (RGBA pages, a texture array)
                   + TextMetrics, Image (decoded once, atlas slot on first paint), TextState (editing model,
                   undo, readOnly, onPaste/onTextKey hooks), TextLayout (wrapped lines of a text area),
                   Input, Runtime (last frame's rects, clicks/hover/focus, scroll routing, thumb drag, passes),
                   TextMetrics/TextPainter (what layout, then the painter, need of a text engine), Scrollable + ScrollState + ListState (anchor, choice, reorder, scrollTo), Selection (several rows, by key), GridState (a grid view: choice, reorder), Scrollbar, Glide, Theme, Content
examples/          native (inbox over a million rows), form (fields, text area, IME), desktop (menus, dialogs, tray,
                   shortcuts, notifications), webview (Notes service, channels, myphp.ts), logview, notes,
                   photos, http (real tools — a log viewer, Markdown notes, a photo browser, an HTTP client
                   over curl — the API's proving ground), files (a file manager: sidebar, breadcrumbs, grid or table of
                   the folder, one Selection shared by both, find bar, image preview, Trash), glass (Liquid Glass over a
                   photo), widgets (the small controls), titlebar, game (Plugins\Game), scene3d/game3d (Plugins\Scene 3D), piano (Audio); additional examples (v1.11): hello … gallery, run headless by examples_test.php
tests/             headless tests: php tests/run.php [name] — Headless.php (a fake TextPainter of 7×16 cells, events as the
                   view sends them, paint into an FFI buffer, the widgets and files examples without their windows), *_test.php
                   (check()/same() assertions, no PHPUnit; svg_test reads the renderer's pixels); php tests/bench.php [frames] times build/layout/record/paint
docs/              the guides (docs/ui/README.md: native UI, examples run by tests/docs_examples_test.php); docs/architecture.md  design notes, measurements, pitfalls
```

## Architecture, in short

- **Immediate mode**: each frame rebuilds the tree, `Layout`
  measures and arranges, `Painter` emits quads. Frames run on demand
  (`Metal::requestFrame`: `draw` from the run loop, paced by the view's
  display link, never from MTKView's dispatch-queue paths). A replaced tree's nodes lose their context (`Runtime::detach`): freed without the GC.
- **Last frame answers this frame's questions**: `Runtime` keeps rects by
  node id (creation order, or xxh64 of the key path under `Context::key`;
  list rows by their item's key, `ListState::$key`, else index); `clicked()/hovered()/focused()` hit-test
  them while building; a click that changed state re-runs the build (≤3 passes).
  Text wraps at the width layout gives it (`Layout::wrapTexts`); `->focusable()` puts any node in the Tab order; `->size(w, h)`
  fixes a container's size over its content's; `->fit(Node::COVER…)`/`->grayscale()` on images; `->justifyItems()`/`->justifySelf()` in grids; `->reverse()`; `->basis(0)` with grow shares
  the room equally and keeps content from widening the parent.
- **Scrolling on either axis**: `->scroll($state, horizontal:, vertical:)`;
  a container takes the room it is given on the axes it scrolls and its
  content's size on the other; wheel dx/dy, thumbs and drags per axis.
- **Lists are virtualized** (`Context::list`): `ListState` =
  anchor row + offset; rows for 1.5 views of estimated height are built,
  heights learned from layout. A million rows cost the rows in view.
  `selected` (-1) turns on click/arrow/Home/End choice; `scrollTo` glides
  (`Glide::TAU`), thumbs show on hover and drag; bar geometry in `Scrollbar`;
  `followEnd` keeps a list at its end as rows are appended (chat, log).
- **One GPU buffer per frame**: `DisplayList` writes 16 floats per quad into
  a shared `MTLBuffer` (ring of four); rects, glyphs, images, shadows, rings
  and glass share one pipeline and one instanced draw (kind 0–9), so draw
  order is list order; clip rect per quad. A backdrop quad (glass, blur,
  hard scroll edge) splits the draw: what is below it is copied and blurred
  (half size, two passes) into the backdrop it samples, then the pass resumes.
- **Atlases start over when full** (the glyph atlas; an image page): `Text::$repaint` makes
  `Window` paint the frame again, so nothing points at slots that are gone;
  `App::rescale()` (windowDidChangeBackingProperties) re-rasterizes glyphs
  at the largest backing scale among open windows (`Uniforms.atlasScale`).
- **Text through CoreText** with a glyph atlas; shaped lines cached by size
  and string (`UI\Text`), swept by frame age; fonts keyed by `CFHash`.
- **Keys through `interpretKeyEvents:`**: the input context calls
  `insertText:`/`setMarkedText:`/`doCommandBySelector:` on the view, which
  edits `Input::$focus` (the focused `TextState`) at once and answers the
  NSTextInputClient queries from it (the class declares the protocol).
- **Theme, never literals**: `$c->theme` is light/dark after the system with
  its accent (KVO on `effectiveAppearance`); widgets default to it.
- **Page IPC protocol**: `{t:"call", id, k, m, a}` via a
  WKScriptMessageHandler, `Ipc::handle` on the main thread, reply through
  `window.myphp.__deliver`; events `{t:"event", n, p}`; per-window secret.
  A `Channel` parameter streams `{t:"chan", c, k, p|end}` (page: `new
  myphp.Channel()`, `chan-close` back); a Generator return streams each
  yield one run-loop turn apart (`App::later`). `myphp:window.*` calls are
  the page's window controls; `PageOptions::$preloadScript` runs before the page.
  `MYPHP_GENERATE=path` makes `App::run` write the TypeScript client. Only trusted pages call (`Native\Frontend`).
  PHP plugins (`App::use`): service "plugin:<name>"; `CallContext` param = the page's life; `Channel::wait`; generators wait on flow control.
- **FFI discipline**: one FFI instance per bridge (structs are not shared
  across instances; foreign pointers pass `ObjC::import`); `objc_msgSend`
  cast per "ret:args" signature (`ObjC::MAP`), never variadic; callbacks
  kept alive in holder structs; blocks via `ObjC::block`; `RunLoop::completed` wakes tasks waiting for native replies without reentry; PHP is entered on the main thread only.
  `FFI::new/cast/type` only on an instance (static: deprecated since 8.3);
  a pointer's address is `Mem::addr`, never a cast of `void*` to an integer (it reads through it); a slot
  for a pointer is an `unsigned long` of it (`->cdata` takes none); no `?:` on a maybe-`"0"` string (`mb_chr`, `substr`, `basename`).

Measured on an M-series Mac: 9 000 nodes rebuilt, laid out and painted in ~4–6 ms per frame at 60 fps; a million-row list ~1.3 ms, 8 MB flat.

## Projects and bundles

**One app identity:** use the root `myphp.json` for the product name,
`identifier`, release version and icon artwork across targets. Adapt packaging,
permissions, signing and icon formats, not the product identity. Document and
confirm exceptions before splitting IDs. Never change a shipped ID just for
consistency.

`bin/myphp` is the framework CLI (`myphp help`; templates, skills in `bin/`);
myphp.json configures the project. `build` makes
`<out>/darwin-<arch>/<name>.app` (carrying a static PHP, phpmicro, prebuilt per platform: `ensureMicro`; or
`-launcher exec`: a C launcher that execs this php), signed, and a .dmg; on Linux
`<out>/linux-<arch>`: the app, its .tar.gz, a .deb, a PKGBUILD (`Build\Linux`); `dev` runs "<name> Dev"
from .myphp/dev. Work in `src/Native/Build/` (`tests/build_test.php`). Project `vendor/` (Composer packages) is bundled automatically across all 5 platforms. To release: `php scripts/version.php <v>`, `php scripts/generate-api-reference.php`, commit, tag `v<v>` (`release.yml` creates the GitHub release). Regenerate the bundled API reference after indexed source changes; CI checks it. Slugs' pinyin: `php scripts/gen-pinyin.php` (Unihan).

## Working on it

- **Standard project workflow**: `myphp init` / `create` scaffold `README.md`, `AGENTS.md`, `ROADMAP.md`, `docs/architecture.md`, `docs/development-log.md` and headless tests from `bin/template/common/` plus the selected app template. Agree on scope and architecture, prioritize risks, implement and verify a milestone task, record actual evidence and blockers, then update the plan. See `docs/project-workflow.md`.
- PHP ≥ 8.4 (8.5 recommended) with `ext-ffi`; `myphp run` and `myphp dev` set `ffi.enable=1` and OPcache JIT. `bin/myphp` stays dependency-free PHP.
- Before handing back: `php -l` on changed files; run only the tests of what you changed (`php tests/run.php <name>...`), never the whole suite (the developer's rule: all of it is CI's); verify GUI changes with `myphp screenshot` / `myphp run -d <platform>` when a display or device is available; `php tests/bench.php` after per-frame changes. Include the tests that *read* a file you changed (`grep -l <file name> tests/*.php`: a test of a launcher's source, a script's text): `embed_ini` broke on a comment added to the Android launcher, and was seen only in CI. Before pushing, run `sh scripts/check-dev-preflight.sh` (API manifest and shared-process reload tests); CI still owns the full suite.
- New ObjC calls: selector/types from Apple's headers, letters in `ObjC::MAP`, structs via `ObjC::$c->new`/`ObjC::rect`, no variadics (`arrayWithObjects:`). ObjC++ async blocks capture C++ references as references: pass a `shared_ptr` by value into a queue function so its copied block owns the state (CEF favicon ownership probe).
- Record each solved problem in `docs/architecture.md` (one paragraph); read and update `docs/development-log.md` for each feature, defect or regression with problem, cause, fix, test/commit, platform and actual status. Preserve failed attempts and pending checks; do not equate compile/headless with GUI verification. Change an example in `docs/`, `bin/skills/myphp-app/` or the website's `zh-cn/` with the API it shows: `php tests/run.php docs_api` reads every ```php block against the classes, static methods, constants, argument names and chains that ship, including the `no-test` blocks `docs_examples` leaves out.
- **A phone is checked on a stock one**: a permissive SELinux (a rooted or custom ROM phone) and the iOS Simulator hide what a user's device refuses (OPcache's lock, the sandbox's `/tmp`, `fork`). Use an `Enforcing` `user`-build emulator image (Android TV's arm64 one) and, for iOS, a device; the details are in `docs/architecture.md`, "What a stock phone refuses".
- **4-platform app verification**: after feature changes on an app, run headless `tests/ui_test.php`, `myphp screenshot` / `myphp run -d macos`, `myphp run -d ios`, `myphp run -d android`, and on a Windows VM over SSH (`ssh win`, equipped with native PHP 8.4/8.5 + `ext-ffi` + MinGW because `myphp build` bundles the host Windows `php.exe`), run `ui_test.php`, `bin\myphp.cmd build -skip-installer`, and trigger `bin\myphp.cmd screenshot` in the logged-in desktop session (`schtasks /IT`) then `scp` the PNG back.
- CJK in the iOS Simulator from the Mac's keyboard: switch the input method inside the simulator (iOS's keyboard), not the Mac's input source.

## Roadmap

Track framework work in [ROADMAP.md](ROADMAP.md): P0 native capabilities, P1 developer experience, P2 measured performance improvements, P3 real-app validation.

Done: macOS (Metal/Cocoa/WKWebView), Windows (D3D11/Win32/DirectWrite/WebView2), Linux (GTK 3/OpenGL/WebKitGTK), Android (EGL/GLES 3), iOS/iPadOS (Metal/UIKit), and 5-platform native 3D (`Plugins\Scene`). Not targeted yet: tvOS (needs its own `appletvos`/`appletvsimulator` `libphp.a` slice with `fork`/`system`/`popen` disabled), visionOS. Android TV shares Android's `libphp.so` and starts, but has no D-pad focus engine; Android is 64-bit only (the framework takes 64-bit PHP integers): both in `docs/architecture.md`, "What a stock phone refuses".
The UI is declarative, as SwiftUI's (docs/swiftui.md, docs/ui/views.md): every example, doc page and the skill show views; the builder (`$c->column()…`) is the engine's own, `@internal`, which apps reach only inside a `Representable`.
Remaining: what building real apps turns up (examples/logview, notes, photos, http, mobile, model-viewer). The optional CEF plugin and the independent `owner888/agc-browser` application are planned in `docs/browser-roadmap.md`: start with the macOS feasibility gate; keep existing system WebViews unchanged. MyPHP owns the reusable engine and tests, the browser repo owns the product. For each AGC Browser feature, first inspect Nook's relevant interaction, lifecycle and resolved issues; record references/lessons, then independently implement with MyPHP and Chromium, never copy GPL code or blindly port WebKit workarounds (the developer's rule).
With each new platform (Windows, Linux's bridges), update the app-writing skill `bin/skills/myphp-app/` with it: its description and opening (which GPU API draws where), "Verify before you say it is done" (how to run, screenshot and read the log there; `myphp devices`/`emulators`/`doctor` as they grow), and `references/` where its behavior differs.
