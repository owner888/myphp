# The myphp CLI

`bin/myphp` creates, runs and packages apps. It is plain PHP, with no
dependencies: `myphp help` lists its commands, and `myphp <command> -h` the
flags of one.

## Install

`curl -fsSL https://myphp.ai/install.sh | sh` checks PHP (8.4 or later, with
`ext-ffi`), installs Composer if it is missing, installs the package
`owner888/myphp` with `composer global require`, and puts `myphp` on your
PATH. A checkout of MyPHP runs it as `bin/myphp`; a project that has MyPHP
as its dependency has it in `vendor/bin/myphp`:

```sh
bin/myphp init my-app
cd my-app && myphp dev
```

`myphp doctor` checks that the machine has what MyPHP needs: PHP 8.4 or
later with `ext-ffi`, and the system's libraries.

The Composer SDK includes the matching `tests/` (including `Headless.php`),
`examples/`, public `docs/` and `AGENTS.md`. Find the global package with
`composer global show owner888/myphp --path`, or look in `vendor/owner888/myphp`
for a project dependency. Use `myphp test` in your app, not in the SDK.
`myphp build` does not copy the framework's development files into your app.

## myphp create (alias: init)

```sh
myphp create my-app                  # 2D declarative SwiftUI app
myphp create -template 3d my-3d-app  # 5-platform 3D scene (SceneView + PBR + particles)
```

Creates a new project. The `native` template shows a 2D declarative user
interface MyPHP draws on the GPU; the `3d` template scaffolds a 5-platform
3D scene (`SceneView` with Cook-Torrance PBR material, PCF soft shadows,
orbit controls and 3D particles). Both templates include `resources/icon.png`
and `tests/ui_test.php`, plus shared `README.md`, `AGENTS.md`, `ROADMAP.md`
and `docs/architecture.md`, `docs/development-log.md` for the [standard development workflow](project-workflow.md).
`init` and `create` are aliases and require an empty directory; existing
project documents are never overwritten. The global `myphp-app` skill is
installed separately (`myphp install-skills`), without copying `.agents/`
into the project.

| Flag | |
|---|---|
| `-name name` | the application name (default: the directory's name) |
| `-template native\|3d` | the project template (default `native`) |

## Chromium preview (opt-in)

For an app with `"chromium": true` in `myphp.json`, use `myphp build -platform darwin/arm64 -skip-dmg` or `myphp run -d macos`. The CLI builds a static micro app, stages the pinned CEF framework/Helpers before signing and verifies the bundle. `run` signs with the keychain's Apple Development certificate, or the identity `-sign` names (`-` for ad hoc), so that macOS keeps the app's permissions from one build to the next ([signing](distribution.md#signing-and-notarization)). `run` builds and opens the exact packaged app through macOS LaunchServices (normal foreground launch), following stdout/stderr from private temporary files until the app exits, without hot reload. Use Cmd+Q, or Ctrl+C with pcntl for a graceful quit request. The CLI reports LaunchServices launch/wait status, not the app's native exit code; inspect the app log for failures. The app has normal Finder launch working-directory semantics; pass absolute paths as arguments. A Chromium build refuses to replace its bundle while that app is running; quit it (Cmd+Q) before rebuilding. A second launch from another copy with the same profile is forwarded to the existing browser and exits normally. Other targets, exec launcher, Developer ID/notarization/custom entitlements, `dev` and `screenshot` are explicitly unsupported for this preview; ordinary apps do not include CEF. See [configuration](configuration.md#chromium-preview-packaging).

## myphp analyze

```sh
myphp analyze [dir]
```

Checks PHP syntax (`php -l`) across the project, enforces hot-reload rules (no
`class` or named `function` declarations in `view.php` or `pages/*.php`),
catches common Swift/PHP mixups (`Color.`, `->foregroundColor()`), and prints
SwiftUI best-practice hints.

## myphp fmt (alias: format)

```sh
myphp fmt [flags] [path ...]
```

Formats PHP files using `mago` (Apache-2.0 OR MIT). It uses `MYPHP_MAGO` or
`mago` on `PATH` when installed (for example `brew install mago`), and
otherwise downloads the pinned prebuilt binary once to `~/.myphp/mago-<version>`.
When a project has a `mago.toml`, it is respected automatically; otherwise
`myphp fmt` applies MyPHP's defaults tuned for SwiftUI-style declarative views
(`print-width = 120`, preserving broken argument lists, conditionals, and
modifier chains, and excluding `vendor/`, `build/`, `dist/`, `.myphp/`, and
`locales/Locales.php`).

| Flag | |
|---|---|
| `--check`, `-c` | exit non-zero if any file needs formatting, without writing |
| `--diff`, `-d` | print a diff without writing files (alias: `--dry-run`) |
| `--staged`, `-s` | format git-staged PHP files only |
| `--stdin`, `-i` | read PHP from stdin and write formatted output to stdout |
| `--config file` | use an explicit `mago.toml` configuration file |

## myphp clean

```sh
myphp clean [dir]
```

Deletes build artifacts (`build/`, `dist/`, `.myphp/`, and `myphp.json`'s `out`
directory) inside the project.

## myphp logs

```sh
myphp logs [-d device] [-v] [dir]
```

Streams live logs from a running Android device/emulator or booted iOS
simulator without rebuilding or reinstalling the app.

## myphp profile

Record a short **native UI** workload in a development process, quit normally,
then analyze its log. From a framework checkout on macOS:

```sh
MYPHP_FRAME_TRACE=120 php tests/replay-macos.php 2>frames.log
myphp profile --budget-ms 16.67 frames.log >report.json
myphp profile --frames - <frames.log >details.json
```

For your own desktop app, set `MYPHP_FRAME_TRACE` in the process running its
PHP entry point before creating any windows. Keep INFO logging and console
output enabled. This is opt-in, ignored in production, and records the first
1–600 native draws **across all windows**. Choose a short, repeatable action;
startup is included. No network listener or remote code execution. The
`MYPHP_FRAME ` events contain counts and timings, not UI content. The rest
of the log may contain private data; share the report, not the raw log.

`myphp profile [--budget-ms N] [--frames] <log|->` reads a file or stdin
and writes one JSON document. No device connection is needed for analysis.
A desktop environment variable does **not** enable capture on a phone.

- Check `complete` first. Exit 0 means complete input, **not** fast frames.
  Exit 2 still prints JSON: no samples, missing end marker, gaps, duplicate,
  invalid or unsupported records. Exit 1 is a usage or input error. Split logs
  longer than 32 sessions. The recorder defers batches and flushes on normal
  quit; abrupt termination can lose the tail.
- Compare only like `groups` (session, window and mode), using the same
  device, workload and build settings. `seq` is process-wide; `frame` can
  repeat on a repaint. `--frames` adds ordered samples. `startNs` is relative
  to trace start on the app's monotonic clock, not log arrival time.
- `drawNs` covers `buildNs`, `layoutNs`, `paintNs` (recording drawing
  commands) and `otherNs` (including runtime bookkeeping). `throughCallback`
  adds `submitNs`, wall time until the backend callback, including native
  work and waits. `drawOnly` has no callback, e.g. a timed Metal readback;
  `submitNs` is null and the readback itself isn't measured.
- `p95Ns` uses nearest rank. `worst.longestPhase` identifies the largest
  interval in that group's slowest sample. Passes, text layouts, quads and
  GC runs are clues, not durations. `overBudget` counts samples strictly over
  the explicit budget and is null without one. A CPU-side overrun is not
  proof of a dropped frame. CPU phases do not measure GPU execution, screen FPS or PHP call stacks.

### Slow scrolling and first image paint

Capture the same action and device cadence before and after a change. Include view locations when possible. For example, for a 120 Hz target:

```sh
myphp profile --frames --budget-ms 8.333 scroll.log >scroll.json
myphp profile --diagnose scroll.json
myphp profile --compare before.json scroll.json
```

With work counters on every draw, `--frames` includes `groups[].workload`. `all` covers the entire group. `scroll` means draws receiving nonzero scroll input, not proof of displacement. `scrollFirst` isolates the first draw of each run. It is a subset of `scrollFirstTwo`, not an extra draw. Compare its `nodesBuilt` and `totalNs` with `touchDown` and `scrollLater` to spot extra work at the start. `scrollFirstTwo` and `scrollLater` split runs of consecutive such draws; a draw with no scroll delta resets the run. These are **not** gesture boundaries. `imageLevel` overlaps other sets. Empty sets are absent. Older traces without counters keep their existing output.

- Each set has `samples`, `overBudget`, nearest-rank `p50` and `p95`, and a `peak` sequence and top reported builder, if available. A builder on the peak draw is context, not proof of cause. The `frame_work_over_budget` finding identifies the affected set.
- For stutter during navigation, inspect `slideForward` and `slideBack` separately. These sets count draws with an automatic forward or backward page slide, not API calls, fades or interactive edge drags. The corresponding `work` counters include repeated passes and nested routers. Compare `nodesBuilt`, `lazyBodiesReused` and `buildNs` on the first draw (which may mount a page) and later draws, even with `scrollInputs` zero. Older traces omit these counters.
- `buildImageDecode` groups draws that completed `Image::fromBytes()` while building the view, including `fromFile()` cache misses. `work.buildImageDecodes` counts these calls; `work.buildImageDecodeNs` is their elapsed time **inside** `buildNs`, including decoder waits. It excludes file reads, HTTP, background work outside the build, texture uploads and later bitmap levels. Compare a cold navigation with a repeat in the same process. A draw can belong to both `slideForward` and `buildImageDecode`; do not add these times. Older traces omit the pair.
- For a cold navigation with a [local image](ui/image.md#first-decode-and-first-paint), `imageStart` groups draws that submitted a native decode during the build. `work.imageStarts` and `work.imageStartNs` measure submissions, not worker duration. `work.imageAdvanceNs` is the cost of checking progress and advancing jobs on later draws. For a queued iOS slide image, this is a check or collection, not time spent scaling on the worker. `imageJoin` groups draws that finished a pending job on a pixel read (`work.imageJoins`, `work.imageJoinNs`, including any wait). A ready bitmap collected before use needs no join. On Android the first file decode is not a queued slide start; look for `imageStart` on a smaller variant after a larger successful decode. Join time can overlap `imageLevelNs`. Inspect the full slide, not just one frame; never sum nested times or interpret missing fields in older traces as zero.
- `paintImageRestore` groups draws that recreated released CPU pixels during paint. `work.paintImageRestores` counts restorations; `work.paintImageRestoreNs` measures their elapsed time **inside** `paintNs`. This can include decoding again, rebuilding smaller levels or rasterizing an SVG. A restore can happen inside `imageLevelNs`; do not add the two. Compare the cold build with the first visible paint, not necessarily the same draw. No path or image data is recorded. Older traces omit both fields.
- Include finger contact, release and the pause before the next gesture. `touchDown` groups touch draws with a primary press, including taps; `scrollEnd` groups draws with an explicit scroll end, not the end of momentum. See `work.touchDowns` and `work.scrollEnds`. These sets may overlap `scroll` or have no delta. Older logs omit these counters. Compare `nodesBuilt` at each boundary with later motion. A retained subtree may skip even the lazy scope, so zero `lazyBodiesReused` alone is not proof of rebuilding.
- Check `frames[].work`: `nodesBuilt`, `scopesBuilt`, `lazyBodiesReused`, `nodesMeasured` and `movedNodes` distinguish rebuilding from moving a retained row. `nodesRebound` counts existing nodes assigned to incoming Android list items, not new allocations or moves of the same item. Older traces omit it. `recordNs` is time recording the hit tree **inside** `otherNs`. `imageLevels` and `imageLevelNs` cover newly built bitmap levels **inside** `paintNs`, including native filtering on phones. Compare at the same display scale. A cached level adds no new level; a first pixel read can include a decode wait. Do not add nested times again. `quadsReplayed`, `glyphsReplayed` and `shadowPlansReused` count different kinds of reuse.
- Compare `threadCpuNs` with `drawNs` on the **same** frame (or `peak`). On Apple and Linux targets including Android, development traces use the calling thread’s CPU clock when available. `drawNs` is elapsed wall time, excluding `submitNs`. A large gap can include waits or time off CPU; it is not a measurement of GPU work. Do not subtract separate percentiles. `p50.threadCpuNs`, `p95.threadCpuNs` and `p99.threadCpuNs` require every draw in that set to have a reading; Windows and older traces omit them. `--diagnose` pairs `peakThreadCpuNs` with `peakDrawNs` for a workload over budget.
- `p99` uses the same nearest-rank rule. For fewer than 100 samples this is the maximum; compare several runs and check `samples`.
- Add `MYPHP_FRAME_GPU=1` to a macOS development trace (or `--frame-gpu` on iOS). In each workload, `gpu.samples` counts **measured** Metal buffers and `gpu.statuses` accounts for every draw. `gpu.p50Ns`, `gpu.p95Ns`, `gpu.p99Ns`, `gpu.overBudget` and `gpu.worst` exclude unmeasured draws and are null without measurements. Compare like sets with `--compare`, e.g. `scrollLater.gpu.p95Ns`. CPU and GPU work can overlap. Neither a timed offscreen capture nor its GPU interval measures screen presentation.
- Check total P95 and the number over budget even if median paint fell. Neither is a display FPS measurement. For repeated downloads use a separate `myphp profile --http` capture.

### Diagnose a profile

`myphp profile --diagnose [--baseline BEFORE] INPUT` prints a local,
deterministic review list. Use one complete single-session profile JSON
(frame, CPU, memory or HTTP), or the directory from
[`replay --diagnostics`](#isolated-diagnostics). Give a matching input of
the same kind for baseline checks. This does not launch an app, load a
probe, contact a model or execute instructions from a report.

```sh
myphp profile --diagnose frame.json >findings.json
myphp profile --diagnose --baseline before.json after.json
myphp profile --diagnose --baseline before-all after-all
```

- Successful diagnostic replays already include this result in
  `diagnostics.json` under `diagnosis`. Offline analysis rebuilds it,
  ignoring stored findings and comparison files. Pass the **directory**,
  not the manifest. Specify the baseline again for offline comparisons.
- Read `complete`, `region` and `coverage` before `findings`. Each finding
  identifies its `kind`, `group`, optional project-relative `file` and
  `line`, numeric `evidence`, what to `check` and how to `retest`. Sequence
  numbers refer only to that pass. No source is guessed for a missing site.
- `priority` orders review (1 first, 2 investigate, 3 context). Up to 32
  findings are returned; see `omittedFindings`. `confidence` distinguishes
  an observation from a suspected problem, not a probability.
- `newSignal: true` means the rule was absent in the corresponding baseline
  **group**, not that a URL or source line is new. `false` means it was
  already present. `null` means no such comparison: e.g. sampling hotspots,
  capped runs or partial GPU coverage for a GPU rule. Check the
  [rule limits](ui/performance.md#reading-diagnostic-findings).
- Replay directories must match settings and scenario. The reader checks
  report and profile digests and trace boundaries. It does not verify PNGs,
  authenticate the author or prove equal workloads. Each profile and
  manifest is limited to 4 MiB, each step report to 64 KiB.
- Exit 0: usable evidence, **not** a clean bill of health. Exit 1: invalid
  arguments, malformed or inconsistent input. Exit 2: incomplete or
  incompatible evidence, no findings. Split multi-session logs and generate
  one profile per session first.

### Compare two profile reports

`myphp profile --compare before.json after.json` compares **two local JSON
reports**, not logs, directories or UI regression reports. Use two runs of
the same workload on the same device, PHP version, build settings, source
root and capture options. For a single-session app:

```sh
myphp profile --frames --budget-ms 16.67 before.log >before.json
myphp profile --frames --budget-ms 16.67 after.log >after.json
myphp profile --compare before.json after.json >change.json
```

- Use `--frames` on **both** input commands for phase p95s. Compact frame
  summaries also work together (`summaryOnly`); their distributions can't
  be rechecked. For memory, HTTP or CPU, generate both reports with the
  corresponding mode, then compare without any mode flags.
- By default each input must have one nonempty session. For example, the
  macOS replay starts multiple processes. Only after confirming identical
  scenario order, use `myphp profile --compare --by-order before.json after.json`.
  This pairs sessions by position, not by random session ID. Groups match
  by window number and callback mode, memory phase or transport, never
  pooled. Matching keys do not prove that the screens or devices match.
- Exit **0** means comparable reports, not an improvement. Exit **2**
  gives JSON with `complete: false`, `reason` and no deltas for incomplete
  or incompatible evidence, including different budgets, wire versions,
  capture limits or group sets. Exit **1** means invalid usage, malformed
  data or an unreadable file. Limit: 4 MiB per file; split large logs by
  complete sessions before generating reports.
- Inspect `groups[].flags` first. Unequal sample counts, a single draw,
  reaching the cap, partial GPU coverage or non-success HTTP outcomes
  qualify the evidence. `metrics` gives before, after, signed `delta`
  (after minus before), `percent` and `change`. A zero baseline or signed
  memory growth has no percentage. Missing observations are null. `higher`
  and `lower` describe values, not a pass/fail threshold.
- For frames, compare `p95Ns` and `gpu.p95Ns` separately. Phase p95s are
  independent and must not be summed. `worstSeq`, `gpuWorstSeq` and builder
  `hotspots[].seq` are `[before, after]`; follow each in its own session.
  Sites match exact identities including source lines. A moved or unranked
  site is not zero work. CPU `selfSamples` are leaf counts, not time saved.
- Memory compares final gauges and first-to-last growth for equal-length
  phases. HTTP includes outcome counts, first-body coverage, latency and
  repeated GET group counts; target aliases are local to a run. These reports
  may include opted-in source locations. Follow the [verification workflow](ui/performance.md#checking-a-performance-change)
  before accepting a change.

### Metal GPU execution

For macOS development add `MYPHP_FRAME_GPU=1` to a frame trace. For iOS
use `--frame-gpu` with `--frame-trace` on `run` or a debug `build`.
Source locations remain a separate opt-in. Examples from a checkout:

```sh
MYPHP_FRAME_TRACE=120 MYPHP_FRAME_GPU=1 php tests/replay-macos.php 2>metal.log
myphp profile --frames --budget-ms 16.67 metal.log >metal.json
myphp run -d ios --frame-trace 8 --frame-gpu tests/fixtures/frame-trace >ios.log
myphp profile --frames ios.log >ios.json
```

1. Check `complete` for log integrity **and** `groups[].gpu.statuses` for
   coverage. Only `measured` has a positive `gpuNs`. The rest have null:
   `unchanged` (no redraw), `noDrawable`, `notSubmitted`, `pending` (still
   unfinished when capture ends or the one-second poll deadline expires),
   `error` or `unavailable` (no usable timestamps).
2. `gpu.samples`, `gpu.p95Ns`, `gpu.worst` and `gpu.overBudget` use only
   measured buffers. No measurements means null statistics, not a fast GPU.
   The optional budget is applied independently to CPU and GPU. Compare
   `gpu.worst.seq` with `frames[].seq` in that group, not log arrival order.
3. `gpuNs` is Metal's end minus start on the primary command buffer. The
   CPU can overlap it. **Do not add the two durations.** `drawOnly` can have
   GPU time for an offscreen render, not its CPU pixel copy. Keep these
   samples separate from `throughCallback`. Neither proves presentation.
   See [rendering](ui/rendering.md) for scope.

Capture has been checked on macOS and the iOS simulator, not a physical
iPhone. Android rejects `--frame-gpu`. Desktop backends without Metal warn
and keep CPU-only frame data. Analysis works without a GPU.

### PHP CPU call trees

`myphp profile --cpu <log|->` reads observations from a **separate
development run**. The optional probe builds for the host's 64-bit NTS
CLI PHP only. Use a trusted framework checkout, a matching `php-config`
and `cc` on macOS or Linux. The macOS capture has been exercised; the
Linux build path is unverified. No probe is required to read a report.

```sh
probe=$(php scripts/build-cpu-probe.php "$(mktemp -d)/probe") || exit 1
MYPHP_CPU_TRACE=128 MYPHP_CPU_SOURCE="$PWD/tests" \
  php -d "extension=$probe" tests/replay-cpu.php 2>cpu.log
myphp profile --cpu cpu.log >cpu.json
```

Repeat with `--reuse` after `tests/replay-cpu.php` and a new log. Compare
the result printed on stdout and measure again **without the extension**.
For an app, replace the script with its PHP entry and point the source
root at the app. Use `-d ffi.enable=1` if needed. Load the probe only in
the measured process, not globally in php.ini or in a packaged Runtime.
A parent PHP process's `-d` flags don't pass to child interpreters.

- `MYPHP_CPU_TRACE` takes 1–128 observations starting at `App::ready`.
  Keep INFO console logging enabled and quit normally: the buffer is
  written at exit, even when full. Production and packaged apps ignore it.
- Reports include PHP function and class names. Only `MYPHP_CPU_SOURCE`
  adds relative filenames and **definition** lines under that directory.
  Arguments and object values are not captured. Review names before sharing.
- Check `complete`, then `groups[].hotspots` for leaf counts. Follow
  `tree` from caller to callee; `inclusiveSamples` includes children and
  `selfSamples` counts observations ending here. `truncatedTree` holds
  suffixes of stacks deeper than 16 PHP frames; their roots are not entry
  points. Closures without a distinct location may be grouped together.
- These are [CPU-clock samples](ui/performance.md#cpu-sampling), not
  invocation counts, precise function durations or a native stack.

### HTTP request diagnostics

`myphp profile --http <log|->` analyzes `URLSession` and `MyPHP\Http`
requests made through `Http::send`. From a framework checkout, replay a
local server workload with no external service:

```sh
MYPHP_HTTP_TRACE=20 MYPHP_HTTP_SOURCE="$PWD/tests" php -d ffi.enable=1 tests/replay-http.php 2>http.log
myphp profile --http http.log >http.json
```

For your own desktop development process, set `MYPHP_HTTP_TRACE` to
1–600 before the first request. Keep INFO console logging enabled, capture
stderr and quit normally. The cap counts request **starts**, even when
Fibers finish out of order. Check `complete` and the exit code first,
as for frames. A complete report can include failed requests. In-flight
requests at shutdown leave gaps. Production ignores the switch.

- `groups` separates sessions and transports (`php` or `curl`).
  `requests` is in start order (`seq`). `startNs` is relative to the HTTP
  session; do not align it directly to a frame session.
- `responses` includes HTTP errors (`httpErrors`: status 400–599).
  `p95Ns` and `slowest` cover returns with responses only. `cancelled`
  counts cancelled `URLError`s, `failed` other throws, including callback
  errors. Neither reports a final status or partial response as complete.
- `headersNs` and `firstBodyNs` are elapsed from the request start to the
  final response headers and first nonempty decoded body chunk respectively.
  `durationNs` includes redirects, callbacks and waiting. `requestBytes`
  measures the original payload supplied, `responseBytes` the final decoded
  body, even when written to a file. These are not wire sizes or DNS,
  connection, TLS or server timings. Empty bodies have no `firstBodyNs`.
- `target` is the first sequence for the exact initial URL in this session.
  `repeatedGets` lists matching GET attempts in a group. Headers, bodies and
  redirect destinations are not compared. Repeats may be intentional.
- Only set `MYPHP_HTTP_SOURCE` to a narrow source directory if relative PHP
  call sites may be logged. `site` is null without a match. Events omit
  URLs, headers, content and exception text. Other logs can contain private
  data. Review the report before sharing it.

See [coverage and retesting](plugins/fetch.md#diagnosing-requests).

### Memory snapshots

`myphp profile --memory <log|->` compares post-GC checkpoints, separately
from frame timing. For a six-cycle open/scroll/close test in the framework
checkout on macOS:

```sh
MYPHP_MEMORY_TRACE=20 MYPHP_MEMORY_VIEWS="$PWD/tests" php tests/replay-macos.php --grid 2>memory.log
myphp profile --memory memory.log >memory.json
```

For a desktop app, set `MYPHP_MEMORY_TRACE` to 1–120 before startup in
development. Keep INFO console logging on and capture stderr. The existing
10-second memory watch emits `periodic` samples; for a short test use
[Automation checkpoints](automation.md#memory) after the UI settles.
The limit is shared across all phases and windows. Quit normally to finish
early. The recorder opens no socket. Production ignores the setting.

Check `complete` first. The frame reader's exit codes apply. Skipped object
registrations (over 16,384 simultaneously tracked objects) also give exit 2.
Read `groups` by session and phase. `delta` is last minus first, or null for
one sample. `strictGrowth` lists gauges increasing at **every** step over
at least three checkpoints, not proof of a leak. Review the ordered
`snapshots` and compare the same action after a fix.

Optionally point `MYPHP_MEMORY_VIEWS` at the smallest app source directory
to include up to five relative definition sites by count of live `Computed`
builder closures. `sites` is null without source tracking. A definition is
not a retaining path. Review filenames before sharing. See [memory
coverage and interpretation](ui/performance.md#memory).

### Capture a phone trace

On a development host with the intended target available, select it explicitly.
`myphp run` writes the formatted device log to **stdout**, unlike desktop PHP's
stderr. For example, from the SDK checkout:

```sh
myphp run -d ios --frame-trace 8 --frame-views tests/fixtures/frame-trace >phone.log
myphp profile --frames phone.log >phone.json
```

Use a specific simulator or device ID from `myphp devices` when several match.
The fixture deliberately stalls a `Text` builder for 30 ms at sample 2. For
your own app, replace the fixture path and choose 1–600 draws. Omit
`--frame-views` for timings only. This switch includes builder locations
relative to the packaged PHP root, mapping `app.php` back to the entry
filename. Review source names and ordinary logs before sharing.

Tracing turns off hot reload for that run. Keep INFO logging enabled.
Recording stops at the limit or when the app first resigns active, which
can include an interruption. Background an idle app to finish early. The
CLI stops following on the footer; check `complete` and compare `end`
with `limit` before interpreting the sample count. If the app crashes or
the stream stalls, stop capture and check for an incomplete trace. Relaunch
to record again. Android follows the app process in logcat; iOS reads the
launch console, not a log stream attached after startup.

For separate packaging, `myphp build -platform android/arm64 -debug --frame-trace 60`
or the corresponding `ios/arm64` build embeds the setting in that development
package on every launch. Build without the flags to remove it. Release, AAB
and upload targets reject tracing. The simulator path has been exercised;
physical Android and iOS log delivery still need device verification.

### Android system frame traces

Build with `myphp build -platform android/arm64 -debug --frame-trace 600 .` and install the APK on the intended device. Record a system trace with the app package in Perfetto's `atrace_apps` and the `gfx`, `view`, and `input` categories; start before the gesture (or launch). Only development frame captures emit `MyPHP/` slices. Open the trace in Perfetto; `myphp profile --frames` still reads the separate phone log.

- `displayList` covers the PHP frame callback, including view work and creation of draw commands. `platformViews`, `glesSubmit` (CPU-side GLES calls), and `eglSwap` (elapsed CPU-side swap call) are separate slices. Neither a GLES slice nor a swap measures GPU execution or display cadence.
- Where the EGL driver supports frame timestamps, join `eglSubmit` to `eglResult` by process, `surface` generation and `id`. The reported `readyNs`, `latchNs` and `presentNs` are monotonic nanoseconds for rendering completion, compositor latch and display present. Use the values, not the timestamp of the polling marker. Unsupported fields are absent; `-1` means invalid and `-2` pending. The final draws may have no result. A frame equal to the last one is not swapped and has no `eglSubmit`. Compare valid presents with the content layer in SurfaceFlinger; rendering completion is not the start or duration of GPU work.
- `frameInfo` includes Choreographer's frame time when known and a count and last time of nonzero MOVE samples queued since the previous draw. Times with suffix `Ms` are monotonic milliseconds. They record neither raw touch sampling nor which moves changed the displayed content. Do not subtract them from `presentNs` to claim end-to-end input latency. Check diagnosis separately from a normal package used for cadence comparisons.

### Locate expensive view builders

To include source locations, also set `MYPHP_FRAME_VIEWS` to the **narrowest
application source directory** containing the builders. For the sample replay:

```sh
MYPHP_FRAME_TRACE=120 MYPHP_FRAME_VIEWS="$PWD/examples" php tests/replay-macos.php 2>views.log
myphp profile --frames views.log >views.json
```

This adds relative PHP filenames and line ranges to logs and reports. Leave
it unset for timing only. Review filenames before sharing. The analyzer
accepts CPU-only (v1), CPU with builder sites (v2), Metal timing (v3)
and Metal timing with builder sites (v4). Do not edit or
hot-reload the source during a recording.

1. Check `complete` and `sessions[].version`. Choose a group by window and
   mode. `hotspots` ranks up to five locations by their **peak single-draw**
   cost. Follow `seq` into that group's `frames`. The slowest overall draw
   can be different; `worst.views` lists its builders.
2. Inspect `file:line` through `endLine` in the recorded revision. `kind`
   names the builder (`root`, `Computed` including implicit closure children,
   data `ListView` rows, `TableColumn` content or `ScrollViewReader`).
   `view` names its returned framework view or `other`. The location is a
   closure definition, not a statement-level CPU sample.
3. `calls` counts invocations in that draw, including repeat passes.
   `selfNs` adds their wall times excluding nested traced calls; `maxNs`
   is the longest such call. Both are **within** `buildNs`, not extra time.
   Directly called helpers remain in the caller. Reused builders don't run.
   Framework traversal, layout and GPU work are not attributed to a builder.
4. Each draw keeps five sites. `omittedCalls` counts excluded sources
   (including outside the root), limits and lower-ranked calls. A complete
   log is not exhaustive source coverage. Closures sharing a range, kind
   and result type are combined. Compare the same action after a fix,
   verify pixels and state, and check again without view instrumentation.

## myphp install-skills

```sh
myphp install-skills
```

Links the bundled `myphp-app` agent skill (`bin/skills/myphp-app`) globally into
`~/.agents/skills` (shared by pi, pig, Codex, Cursor, etc.) and `~/.claude/skills`
when `~/.claude` exists on macOS/Linux, and copies on
Windows (automatically refreshed by `myphp upgrade`).

The skill description advertises performance debugging before an agent
loads it. New native and 3D projects also name the tools in `AGENTS.md`.
Agents differ in how they select skills. If the commands are missing,
check `myphp version` and `myphp profile --help` in the app directory.
Make sure the CLI and installed skill come from the intended SDK.

Upgrades do not rewrite existing project rules. To make the tools
discoverable without a skill loader, add this to your project's `AGENTS.md`:

> For a performance issue, use `myphp-app` to measure before editing.
> Inspect saved profiles with `myphp profile --diagnose`. Use
> `myphp replay --diagnostics` only for repeatable native desktop scenarios
> with disposable data. Use `--frame-trace` on phones. Recheck the same
> action, state and screenshots after the change. Skip profiling for routine work.

See [profile diagnosis](#diagnose-a-profile) and [desktop replay](#myphp-replay).

## myphp dev

`myphp dev --no-jit .` disables the PHP JIT for the desktop app and its restarts, not for packaged builds or the system PHP configuration.

Develops the app with live reload. The development app is `<name> Dev` with the
identifier `<identifier>.dev`, in `.myphp/dev`: a real bundle, with the
app's icon and resources, whose launcher runs the project's files.
What follows the folder goes to the app, its `$argv`, at each launch:
`myphp dev examples/photos ~/Pictures` opens that folder; a path is made
absolute, as the app runs in its project's folder.

Saving a [view file](ui/views.md#view-files-and-hot-reload)
(`Content::file`) hot reloads it in the running app, keeping its state.
The CLI waits for the app to confirm which view files loaded, which were
rejected (the previous views stay loaded), and which changes need a restart.
A view that loads but throws during rendering shows an error in the window
until it is fixed (`UI\ViewError`; a packaged app still ends on the error).
PHP cannot replace classes already loaded into the process. The CLI or the
app reports changes that require a restart: the entry, framework,
configuration, icon, resources, message catalogs, and PHP files in a
project with TypeScript bindings. This does not close the running app.
Save your in-memory work before pressing `R` to restart. PHP-only edits
reuse the existing bundle unless they change its native dependencies. The CLI
rebuilds when bundle inputs change, such as the entry path, assets or signing
configuration. When shortcuts are unavailable, run `myphp dev` again.

Use `--auto-restart` to opt in to automatic relaunches on changes the watcher
already knows require a restart, such as edits to the entry or resources. A failed rebuild keeps the previous
app running. In the default mode, an abnormal app exit is reported in the
terminal and further saves do not relaunch it. A normal quit ends `myphp dev`;
an explicit `App::relaunch()` still relaunches. Frontend changes are left
to the dev server.

On a terminal, as in Flutter's `run`, press `r` (no Enter) to hot reload,
`R` to restart the app (rebuild only when needed), `c` to clear the console, `q` to quit,
`h` for help.

| Flag | |
|---|---|
| `-lang tag` | run the app in this language, a BCP 47 tag such as `de` or `zh-Hant`, or a pseudo locale, `en-XA` (accented and longer text) or `ar-XB` (right to left), without keeping it |
| `-sign identity` | the signing identity of the development app (default: the keychain's Apple Development certificate; `-` for ad hoc) |
| `--auto-restart` | allow file changes that require a rebuild to restart the running app |

## myphp build

Builds the production app for each platform. It runs `buildCommand`, then
makes `<out>/darwin-<arch>/<name>.app`: the app's PHP files and the
framework's, the `frontendDist` files, served at `myphp://localhost/`, the
contents of the resources directory and the resources listed in the
configuration, signed with `macos.signingIdentity` (else the keychain's Developer ID),
and `<name> <version> <arch>.dmg`, whose window invites dragging the app to
Applications.

For `linux/amd64` and `linux/arm64` it makes `<out>/linux-<arch>`: the
launcher, named after the slug, with the app's PHP files and the
framework's, the frontend, the resources, a desktop entry and the icon;
the app as `<slug>-<version>-linux-<arch>.tar.gz`; a Debian package, which
installs it in `/opt/<slug>`; and a PKGBUILD for Arch Linux.

With `updates` in the configuration and the key of `myphp keygen` in
`MYPHP_UPDATER_PRIVATE_KEY`, each platform also gets a signed update
archive, delta updates from the last versions published, and
`update-<platform>.json`.

| Flag | |
|---|---|
| `-platform list` | comma separated targets: `darwin/arm64`, `darwin/amd64`, `darwin/universal`, `linux/amd64`, `linux/arm64` (default: this machine's) |
| `-format apk\|aab` | the Android package: `apk` (the default), or `aab`, the app bundle Google Play takes (signed with the upload key of `ANDROID_KEYSTORE_*`; Play makes the APKs and signs them with its own key) |
| `-launcher micro\|exec` | `micro` (the default) makes the app one static binary of PHP, which runs where no PHP is installed (see `myphp micro`); `exec` makes a launcher that runs the PHP that built the app, by its path. Windows apps hold the PHP that builds them, phones' their own runtime |
| `-php version` | the PHP version of micro.sfx |
| `-debug` | keep development features such as the inspector |
| `--frame-trace N`, `--frame-views` | [phone diagnostics](#capture-a-phone-trace) in a debug APK or iOS development build; source locations require a count |
| `-skip-build-command` | do not run `buildCommand` |
| `-skip-dmg` | do not create a disk image |
| `-skip-notarize` | do not notarize even when `macos.notarize` is set |
| `-sign identity` | the signing identity (default: `macos.signingIdentity`, else the keychain's Developer ID; `-` for ad hoc) |
| `-o dir` | the output directory (default: `out`, or `dist`) |
| `-upload` | upload the disk images and updates to the GitHub release of this version, as a draft, or to the bucket of `updates.s3` |

`MYPHP_INSPECTOR=1` keeps the [inspector](inspector.md) of native UI in a
production build. See [Building and distributing](distribution.md).

## myphp replay

Drive a trusted native desktop app from a [JSON scenario](automation.md#desktop-scenarios).
Use a new output directory for each run. From a framework checkout:

```sh
myphp replay --out /tmp/replay-before tests/fixtures/replay/navigation.json tests/fixtures/replay
myphp replay --baseline /tmp/replay-before --out /tmp/replay-after tests/fixtures/replay/navigation.json tests/fixtures/replay
```

Syntax: `myphp replay --out NEW_DIR [--baseline DIR] [--frame-views] [--frame-gpu] scenario.json [dir | file.php]`.
Use `--frame-views` to include relative builder locations in the project,
`--frame-gpu` for Metal execution on macOS. Keep INFO console logging on.
The runner launches the PHP entry like `screenshot`, with temporary app
data, no hot reload and one pinned native window. Use a test account and
fixtures: this is **not** a sandbox. Applications can still touch external
files, services and credentials. No WebView, packaged, production or phone runs.

- `report.json` and stdout describe the steps, draw boundaries and any
  failing step/reason, not the raw app logs or element text. `profile.json`
  is the detailed [frame report](#myphp-profile) after a completed trace.
  `step-NNN.png` exists only for requested captures. Images can be private.
- `--baseline` checks the same scenario, OS family, PHP version and trace
  flags, checks saved file hashes, compares requested PNGs **byte for byte**
  and writes `comparison.json` using [profile comparison](#compare-two-profile-reports).
  Keep the machine, display, theme, locale and inputs identical. A changed
  encoding can change PNG bytes; zero captures means no visual check.
- Exit 0: scenario passed, **not** a timing verdict. Exit 1: bad arguments,
  scenario or baseline. Exit 2: failed run; inspect `failure.step` (one-based
  after expansion, null outside steps) and `failure.reason`. Earlier captures
  stay in the directory. Never use an incomplete run as a baseline.

Tested on macOS. Linux and Windows desktop backends still need native replay
verification. For timing caveats see [performance](ui/performance.md#checking-a-performance-change).

### Profile one operation

[Named regions](automation.md#profile-one-operation) work with both
ordinary replay and `--diagnostics`. From a framework checkout, scroll to
a button, profile opening its detail, then check the return trip:

```sh
myphp replay --diagnostics --out before-detail tests/fixtures/replay/open-detail.json tests/fixtures/replay
myphp replay --diagnostics --baseline before-detail --out after-detail tests/fixtures/replay/open-detail.json tests/fixtures/replay
```

Use the same optional flags on both runs. In particular, add the trusted
`--cpu-probe FILE` below for CPU samples. Look for `region.name`,
`beginStep`, `endStep` (one-based expanded marker positions) and
`scenarioSha256` in the reports. `profile --compare` refuses a region
versus a whole run or a different region (`differentRegions`). A short
region with no CPU observations fails with `noCpuSamples`; try a
repeatable group of operations within the markers instead of inferring
zero cost.

### Isolated diagnostics

Add `--diagnostics` to replay the same trusted scenario **three times**:
frame, memory, HTTP. A fourth CPU run requires `--cpu-probe FILE`.
All actions, including writes and network requests, happen again in each
fresh process. Use disposable fixtures, not live accounts. Allow up to
60 seconds of Automation per pass plus startup and cleanup.

```sh
myphp replay --diagnostics --out before scenario.json .
myphp replay --diagnostics --baseline before --out after scenario.json .
```

For all four passes on macOS, from a framework checkout:

```sh
probe=$(php scripts/build-cpu-probe.php "$(mktemp -d)/probe") || exit 1
myphp replay --diagnostics --frame-views --frame-gpu --sources --cpu-probe "$probe" \
  --out before-all tests/fixtures/replay/navigation.json tests/fixtures/replay
myphp replay --diagnostics --frame-views --frame-gpu --sources --cpu-probe "$probe" \
  --baseline before-all --out after-all tests/fixtures/replay/navigation.json tests/fixtures/replay
```

- Only load a [CPU probe](#php-cpu-call-trees) you built and trust. This
  executes native code. The CLI checks the module in a separate process.
  Do not install it globally. Use the same binary on both sides.
- `--sources` opts into project-relative CPU, memory and HTTP locations.
  `--frame-views` controls frame attribution independently. Neither option
  enables the CPU probe. Use identical options with a diagnostics baseline.
- Read `diagnostics.json` (also stdout) first: `settings.kinds` lists
  requested passes, `runs` gives observed counts, groups, comparison
  flags and signed deltas. [Diagnosis](#diagnose-a-profile) gives the
  ordered findings after all requested passes succeed. Inspect the per-pass `report.json`,
  `profile.json` and, when compared, `comparison.json` under `frame/`,
  `memory/`, `http/` and optionally `cpu/`. Only `frame/` takes screenshots.
- `complete` means the requested runs passed their evidence checks.
  `captureLimitReached` means the CPU evidence describes only a bounded
  prefix, not necessarily the last interaction. An HTTP `noRequests`
  requires a verified empty trace; there is no latency profile for it.
  If only one side saw activity, `activityChanged` replaces the numeric
  comparison. No traffic here does not rule out other networking APIs.
- Failure stops subsequent passes (`notRun`). Check `failure.kind`,
  `failure.step` and `failure.reason`. A missing footer, outstanding HTTP
  request or lost memory tracking fails the run. Reaching the frame,
  memory or HTTP limit also fails it. Do not reuse incomplete baselines.
  See [measurement limits](ui/performance.md#checking-a-performance-change).

### Repeated diagnostics

Use `--rounds N` (3–10) with `--diagnostics` to measure run-to-run variation.
Add `--against PROJECT` to run two trusted projects in each round. This
takes a **live reference app** (directory or PHP file), not a saved report.
The positional app is the candidate. Do not combine with `--baseline`.

```sh
myphp replay --diagnostics --rounds 3 --out repeat scenario.json .
myphp replay --diagnostics --rounds 5 --against ../before --out pairs scenario.json .
```

Both projects execute real actions. Use disposable data and fixed responses.
Each command launches N × apps × passes processes (up to 80 app launches).
Do not edit projects, scenario, probes or outputs mid-series. Use a new output
directory. Pin the environment yourself: matching settings and actions
cannot guarantee equal external state, data or load.

- Read `series.json` (also stdout). `runs` lists completed executions in
  order: reference then candidate in odd rounds, reversed in even rounds.
  Each directory holds the usual `diagnostics.json` and pass evidence.
  To diagnose offline pass a **run directory**, not the series root.
- Every subsequent execution uses the first (`anchor`) for compatibility,
  requested PNG checks and its nested comparisons, including `newSignal`.
  `screenshotsCompared` counts matches against that anchor, not paired
  tests. Zero means no visual check. Assertions still run in every pass.
- Only a completed series has `metrics`, `signals` and `retest`. The first
  replay failure stops the series (exit 2); inspect `failure` and the
  individual reports. There are no statistics over survivors. Input or
  setup errors can exit 1 without a series file.
- For paired runs read `metrics[...].pairedDelta` (**candidate minus
  reference in the same round**), not the nested comparison files. A
  successful exit is not a speed verdict. See [reading a series](ui/performance.md#reading-a-replay-series).

## myphp screenshot

```sh
myphp screenshot [dir | file.php] [-out shot.png] [-tree tree.json] [-window N] [-size WxH] [-theme light|dark] [-data dir] [-timeout seconds] [--delay seconds] [--no-jit]
```

Lets a coding agent, or a script, see an app: it runs the app of the
project in `dir` (default `.`, its `entry` from the configuration) once,
from its files, or the script `file.php` as the entry of the project in
its folder (`myphp screenshot examples/counter-native/main.php`), waits until its window shows and has settled (the
automation plugin's `idle`: native UI asks for no frame; a web page has
loaded, and then the calls of PHP methods it made were answered and it drew
two frames more, twice in a row, so what it renders from their replies
shows), saves the window's capture as a PNG
(default `<dir>/.myphp/screenshot.png`), prints the roles, labels and keys
of the elements it shows, and quits the app as Quit does (SIGTERM). The
app needs no change. On macOS the native window capture is the GPU-drawn UI layer, not a capture of the composited desktop window: system materials behind that layer may appear transparent, and separately presented video is not part of that image. Run from its project in development with
`MYPHP_AUTOMATION` set, it is driven by the [automation
plugin](automation.md#turning-it-on), here on a socket of its own.

`-tree` writes the elements as JSON too, the `tree` request's answer, for
agents that read no images. A window showing a web page has none: the PNG
is saved alone, with a warning, and the page is read with the automation
plugin's `eval` (docs/automation.md). On Linux
without a display (`DISPLAY` and `WAYLAND_DISPLAY` unset), the app runs on
an X server the command starts, Xvfb (`apt install xvfb`). A frontend shows
from `frontendDist`, built: `devCommand` and `devUrl` are left alone. It
exits with status 1, saying why, when the app exits before it is captured
(its output is shown), shows no window, or does not settle in time.
Stopped by a signal (Ctrl-C, the SIGTERM of a tool's timeout), it ends the
app and its Xvfb first, as on a failure; only a SIGKILL leaves them
running.

| Flag | |
|---|---|
| `-out file` | the PNG (default `<dir>/.myphp/screenshot.png`) |
| `-tree file` | write the window's elements as JSON too (a web page: none, a warning) |
| `-window N` | the window, by the ID the automation plugin lists (default: the focused window, else the first that shows) |
| `-size WxH` | resize the window's content to W×H points before capturing |
| `-theme light\|dark` | show the app in that appearance, whatever the system's |
| `-data dir` | keep the app's data in `dir` (made if missing), apart from the user's |
| `--no-jit` | launch the app with PHP JIT disabled; useful for diagnosing a first-frame hang |
| `--delay s` | capture after window setup and optional resize instead of waiting for idle, e.g. `--delay 0.5` for a continuous animation. This does not guarantee network requests have finished. |
| `-timeout s` | seconds to wait for the window and for it to settle (default 30) |

`-theme` sets `MYPHP_THEME`, which `App::run` applies as
`Theme::setSource(ThemeSource::Light)` or `Dark` would, as it starts: over
a `Theme::setSource()` the app called before `App::run()`, but under one
it calls later, from `whenReady()` or a saved preference applied then,
which wins, as it would for the user. An app that fixes its UI theme with
`App::setTheme()` keeps it too. To capture such an app in the other
appearance, have it read its preference from its data and give it one with
`-data`. On Linux the appearance reaches GTK and WebKitGTK as it does
outside the command (`gtk-application-prefer-dark-theme`), so a web page's
`prefers-color-scheme` follows `-theme`. `-data` gives the app a data directory of its own, so that what it
saves as it starts, or a window's state, goes there and not into the
user's: on Linux the command sets `XDG_CONFIG_HOME`, `XDG_CACHE_HOME`,
`XDG_DATA_HOME` and `XDG_STATE_HOME` to `dir/config`, `dir/cache`,
`dir/data` and `dir/state`, so `App::path(PathName::UserData)` is
`dir/config/<name>` (`<name>` is `App::name()`, what `App::setName()` set);
on the Mac it sets `MYPHP_DATA_HOME`, which `App::path` reads in place of
`~/Library`: UserData is `dir/Application Support/<name>`, Cache
`dir/Caches/<name>`, Logs `dir/Logs/<name>`. The Keychain (`Secrets`) and
the system's own preferences stay the user's. Put files the app should
find there before the run, as a sample document:

```sh
mkdir -p /tmp/shots/config/Notes && cp sample.json /tmp/shots/config/Notes/notes.json
myphp screenshot -data /tmp/shots -theme dark -out dark.png
```

Both variables count only where the automation plugin does: in a run from
the project's files in development (`App::isDev()`, not packaged).

## myphp run

`myphp run [-d device] [-v] [dir]` builds the app and runs it: on an
Android phone over adb (the APK packaged and signed, installed, started),
in an iOS simulator (the .app installed and launched), or on the desktop,
and follows the app's log. A phone's log is printed short, for the people
and coding agents reading it — `11:00:21.767 W [cache] the cache is full`:
the time, the level as a letter (E error, F fault, W warning, I info, D
debug, V verbose), colored in a terminal, and the message — and only what
tells something: the app's own lines (`Logger`'s, at the level it logs
at), PHP's warnings and errors, and the system's warnings, errors and
faults about the app. The build's output shows only when it fails. `-v`
prints the build's output and every line of the log. `-d` takes a device id or name from
`myphp devices`, or a platform (`android`, `ios`, `macos`, `linux`). The
first run for a phone builds its PHP runtime (libffi, OpenSSL, libcurl,
libphp; 10-20 minutes), built again when its build script changes; `myphp
doctor` tells where it stands. As Flutter's `run`, it is the one way to a
device: the scripts under `scripts/` are its internals (docs/mobile.md).

For an ordinary desktop app, `myphp run` runs the local PHP process with
`MYPHP_HOME` set to the CLI's MyPHP checkout (or the one selected by
`myphp.json`'s `framework`) and returns the app's exit status. Use
`myphp dev` for desktop hot reload.

For [phone traces](#capture-a-phone-trace), `--frame-trace N` replaces hot reload with a bounded recording.

On an ordinary phone run it reloads the app without a build,
the log going on. A PHP file saved (the app's or the framework's) is
copied into the installed app: a hot reload, the app's views of files
(`Content::file`) loaded again with the state kept, the log naming any
other file changed, which a restart takes ([view
files](ui/views.md#view-files-and-hot-reload)). On a terminal the keys are
Flutter's, pressed without Enter: `r` hot reloads, `R` hot restarts (the
app starts again with the files, its state lost), `c` clears the console,
`q` quits, `h` lists them. A change to native code (the launcher, the
Java, the runtime) needs `myphp run` again. On Android the APK `myphp run` builds is
debuggable, as Flutter's debug builds, for `run-as` to copy the files in;
`myphp build`'s is not.

## myphp devices

Lists the phones connected over adb and the iOS simulators, with their ids
and states, for `myphp run -d`.

## myphp emulators

As Flutter's `emulators`: lists the emulators — the Android SDK's virtual
devices (AVDs) and the iOS Simulator — and starts or makes one. A started
one is a device for `myphp run -d`.

```sh
myphp emulators                              # their ids and names
myphp emulators --launch pixel_11_pro        # starts it, waits until it has booted
myphp emulators --launch apple_ios_simulator # the Simulator app
myphp emulators --create                     # an AVD of the newest system image and the newest Pixel, downloaded as needed
myphp emulators --profiles                   # the device profiles, for --device
myphp emulators --images                     # the system images for this machine, those installed marked *
myphp emulators --delete pixel_11_pro        # deletes an emulator
myphp emulators --uninstall "system-images;android-35;google_apis;arm64-v8a"   # an image no emulator uses
myphp emulators --create --name p9 --device pixel_9_pro --image "system-images;android-36;google_apis_playstore;arm64-v8a"
```

`--create` does what the SDK's tools would be asked for one by one: it
installs the emulator and the platform tools when they are missing, takes
the newest system image for the machine's architecture (arm64-v8a on Apple
Silicon, which runs natively and is the one myphp's runtime is built for;
API 31 and over), Google Play's first — an installed one, else the newest
the SDK offers, which it downloads (1-2 GB), accepting the SDK's licenses
— and the newest Pixel profile, a Pro first, and names the AVD after the
profile. It needs the SDK's command-line tools (Android Studio's SDK
Manager installs them, or `brew install --cask android-commandlinetools`).
`--cold` boots afresh rather than from the last snapshot.

## myphp micro

Gets the static PHP (phpmicro of static-php-cli, with the extensions MyPHP
uses) that the apps `myphp build` makes carry: the prebuilt one of this
machine, downloaded from MyPHP's releases, else built here once, which
compiles PHP. `myphp build` does the same the first time it needs one.
Source builds use pinned StaticPHP 3.0.0; Linux uses its Zig toolchain
with glibc 2.17 as the minimum for FFI loading. On Linux ARM64 MyPHP targets
`aarch64-linux-gnu.2.17` with `-mcpu=baseline` in a separate build directory.
Managed runtimes must carry the ARMv8-A marker even with JIT off: a native CPU
build can require SVE before any PHP runs. If no compatible prebuilt is available,
build on Linux ARM64 with `MYPHP_BUILD_FROM_SOURCE=1 myphp micro`. To package
from another OS, put that verified binary in a directory as
`myphp-micro-linux-arm64-php-8.5.sfx` and set `MYPHP_PREBUILT_URL` to the
directory's `file:///` URL. Rebuild the app to replace its embedded runtime.

Cross-platform app packaging still uses prebuilt runtimes; a direct macOS-to-Linux source build is not supported yet. `MYPHP_BUILD_FROM_SOURCE=1 myphp micro` rebuilds the host runtime even when a cached one exists. macOS/Linux micro packages enable OPcache and tracing JIT by default. Use `MYPHP_MICRO_JIT=0 myphp build` to turn both off or use an older runtime. With JIT on, MyPHP replaces an older host runtime with a patched prebuilt or source build. Cross-packaging requires a patched prebuilt for the target; until it is published, build on the target. The interpreter opt-out only relaxes the JIT requirement. The desktop runtime publication workflow verifies plain scripts and PHARs with `php -d phar.readonly=0 scripts/check-micro-opcache.php <micro.sfx>`, including Hardened Runtime on macOS. Android and iOS are unchanged.

## myphp generate

Writes the TypeScript client of the bound services and declared events
(see [bindings](bindings.md)) and the accessors of the
app's catalogs of messages (see [languages](i18n.md)). `myphp dev` and
`myphp build` run it, so you rarely do.

## myphp ffigen and myphp jnigen

Generates type-safe PHP 8.5 wrapper classes for C headers (`.h`), Apple
Objective-C `@interface` headers (`-objc <Class> -framework <Framework>`),
and Android Java/Kotlin classes (`myphp jnigen <java.class.Name>`). See
[Native interop](interop.md).

## myphp i18n check

Checks the app's catalogs of messages, as `myphp dev` and `myphp build` do:
see [checking the catalogs](i18n.md#checking-the-catalogs).

## myphp keygen

Creates the Ed25519 key pair that signs updates, in `~/Library/Application
Support/myphp/update-keys` unless `-out` says otherwise: the public key goes
in `updates.publicKey`, and the private one stays secret, in
`MYPHP_UPDATER_PRIVATE_KEY` where builds run.

## myphp doctor

Checks that the development environment is ready: MyPHP itself (whether a
newer release is out), PHP and its extensions, Xcode's tools on macOS, GTK
and WebKitGTK on Linux. Failed checks exit with status 1.

## myphp upgrade

```sh
myphp upgrade           # try to install the latest release
myphp upgrade --check   # only say whether there is one
```

For a global Composer install, `myphp upgrade` targets the latest stable release.
Within the same major it runs `composer global update owner888/myphp`. When
crossing majors it changes the global MyPHP requirement to the new major
(e.g. `^2.0`) with `composer global require`. This affects every app using
that SDK. Use `--check` first to review breaking changes without installing.

The CLI then reads the installed version from disk. If Composer exits successfully
but the version is still below the target, the command reports the actual version
and exits with status 1. It also fails if it cannot verify the version.

Older CLIs may report success while still on 1.x. After reviewing
[the 2.x playback changes](ui/video.md), use this one-time upgrade if needed:

```sh
composer global require owner888/myphp:^2.0
myphp version
```

For a project dependency, update it in the project with `composer update
owner888/myphp` and review the project's own constraints. A standalone Git
checkout uses `git pull --ff-only` and refuses local changes.

## myphp test

```sh
myphp test                     # tests/*_test.php of the project in this directory
myphp test tests/ui_test.php   # the files given
```

Runs the project's tests, as `flutter test`: each file in a PHP of its own
with FFI on and `$MYPHP_HOME` this MyPHP (or the checkout `myphp.json`'s
`framework` names), which the project's `boot.php` and its tests load the
framework from. It fails when one of them does.

The generated `tests/ui_test.php` loads `tests/Headless.php` from the framework,
not the app. If a global Composer install such as v2.0.1 is missing that file,
install Git and run `composer global reinstall --prefer-source owner888/myphp`.
This keeps the installed version. Run `myphp test` again in the same project;
there is no need to recreate it.

## One MyPHP for every project

MyPHP is installed once on a machine, as the Flutter SDK is, and need not be
a Composer dependency of a project: `myphp dev`, `run`, `test`, `screenshot`
and `build` hand the project the MyPHP they belong to. A successful global
upgrade affects all projects using that installation. A project says the least
version it needs in `myphp.json`:

```json
{ "myphp": "1.205.4" }
```

(`">=1.205.4"` and `"^1.205.4"` say the same.) With an older MyPHP every
command that reads the project stops and says `myphp upgrade`. A project that
sets `framework` to a checkout of its own is not checked.

## myphp version

Prints the MyPHP version.

## Environment variables

| Variable | |
|---|---|
| `MYPHP_ENV=production` | makes any run behave as a production build (`App::isDev()` false) |
| `MYPHP_DIRECTION=rtl` | lays every window of native UI out right to left (`ltr` left to right) |
| `MYPHP_FRAME_GPU` | macOS: set to `1` during a frame trace for [Metal execution timing](#metal-gpu-execution) |
| `MYPHP_FRAME_VIEWS` | opt into [builder source locations](#locate-expensive-view-builders) under this directory during a frame trace |
| `MYPHP_FRAME_TRACE` | development only: record 1–600 native draws for [myphp profile](#myphp-profile) |
| `MYPHP_FRAME_STATS` | logs slow frames of native UI, see [rendering](ui/rendering.md) |
| `MYPHP_STATS=1` | logs JSON draw-rate and memory summaries every second of drawing (use `30` for a 30-second interval; requires INFO logging) |
| `MYPHP_GENERATE=path` | makes `App::run()` write the TypeScript client and return |
| `MYPHP_INSPECTOR=1` | keeps the inspector in a production build |
| `MYPHP_UPDATER_PRIVATE_KEY` | the private key that signs updates |
| `MYPHP_CPU_TRACE` | [CLI CPU probe](#php-cpu-call-trees) only: collect 1–128 PHP stacks |
| `MYPHP_CPU_SOURCE` | opt into relative PHP definition locations below this directory |
| `MYPHP_HTTP_TRACE` | development only: record 1–600 calls for [HTTP diagnostics](#http-request-diagnostics) |
| `MYPHP_HTTP_SOURCE` | opt into relative HTTP call sites under this directory during capture |
| `MYPHP_HTTP=curl` | switches `Http`, `URLSession`, the updater (`Updater`) and the WebSocket plugin (`Plugins\WebSocket`) back to the system's libcurl (`Http::useTransport('curl')` does the same from code); by default they run over MyPHP's own pure-PHP network stack (`stream_select` + fibers, HTTP/1.1 and HTTP/2, TLS by PHP's `openssl` extension, published as `owner888/php-async` (runtime) and `owner888/php-http` (protocols)) |
| `MYPHP_AUTOMATION` | lets another process drive the app, with the [automation plugin](automation.md); a run from the project's files in development listens without adding it |
| `MYPHP_THEME=light\|dark` | in a run from the project's files in development, the appearance the app shows (`myphp screenshot -theme`) |
| `MYPHP_DATA_HOME=dir` | in a run from the project's files in development on the Mac, where `App::path` looks in place of `~/Library` (`myphp screenshot -data`) |
