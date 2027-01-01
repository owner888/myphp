# Native UI performance and reactivity

`php tests/bench.php [frames]` times the PHP half of a frame — build, layout, record (the runtime's hit-test rectangles) and paint (quads into a buffer) — for the examples' views and dense benchmarks, headless. Measured on PHP 8.5 with the JIT on an M-series Mac (see [`docs/architecture.md`](../architecture.md)):

| View | ms per frame | Quads |
|---|---:|---:|
| widgets, General page | 1.4 | 448 |
| files, 2000 entries, icons | 0.7 | 598 |
| list, a million rows | 0.5 | 343 |
| table, a million rows × 5 | 2.0 | 627 |
| 2000 texts, not virtualized | 6.3 | 1971 |
| declarative 10×25, one value changing: one closure, stacks kept by value | 1.6 | 806 |
| declarative 10×25, one value changing: closure children (`Computed`) | 0.28 | 807 |

The two declarative rows are the same 500-node page with one value changing each frame. Kept by value, the stacks are neither laid out nor painted again (layout 0.02 ms), but the view closure still makes their views and `ViewKey` compares them, leaving out what is at its class's default (build 1.3 ms); in closure children whose state did not change, nothing of them is made (build 0.09 ms). Closure children stay the way to keep a page cheap; stacks kept by value catch what was not split.

A node costs about 4 µs to build, 0.5 µs to lay out and 0.7 µs to record; 9,000 nodes are rebuilt, laid out and painted in about 4–6 ms a frame at 60 fps, and a million-row `ListView` or `Table` costs about 1.3 ms and 8 MB flat, as only the rows in view are built.

## Fine-grained PHP 8.4+ reactivity (`State`, Property Hooks & `Computed`)

A nested form can bind a `DateTimeImmutable` property directly to `DatePicker` and a Boolean to `Toggle`. Observation snapshots do not write back through either binding. Replace the date value rather than mutating a deeper object in place.

MyPHP combines immediate-mode GPU rendering with **Automatic Observation** (SwiftUI `@Observable`) and fine-grained reactive subtree retention (`MyPHP\UI\Reactive\Observer`). Ordinary view-bound PHP objects need no annotation, base class or hooks:

1. **Zero-boilerplate plain properties**: Any state object bound with `Content::file(__DIR__ . '/view.php', $app)` is automatically tracked via cached closure token analysis. Mutating `$this->count++` in a button action, an `App::go()` fiber, or a timer wakes the window and invalidates only the scopes that read `$this->count`.
2. **PHP 8.4+ Property Hooks & `State<T>`**: For deeper nested mutations or state reached via globals/statics, wrap a value with `$count = State(0)` (or use `Observer::get` / `Observer::set` in PHP 8.4 property hooks) for precise, direct push invalidation. See [tracking limits](views.md#change-the-state-from-outside-the-view).
3. **Retained subtrees (`Computed` & closure children)**: Passing a closure child `fn() => ...` or `Computed(fn() => ...)` inside `VStack`, `HStack`, `ZStack`, or `ListView` creates an isolated reactive `Scope`. When its tracked dependencies have not changed, MyPHP reuses the exact retained `Node` subtree from the previous frame with **0 rebuilds**.

```php
$store = new class {
    public int $a = 1;
    public int $b = 2;
};
$view = fn() => VStack(spacing: 8)(
    // Each closure child is an independent reactive scope: mutating $store->a skips rebuilding B.
    fn() => Text("A: {$store->a}"),
    fn() => Text("B: {$store->b}"),
    Button('Increment A', action: fn() => $store->a++),
)->padding();
```

## Reproduce an update (framework checkout)

Run `php tests/bench.php --json` for one cold open, a counter change, an equal
write, a foreground color change, wrapping text and a 120-point scroll in the
same 60-row view. Compare `work.scopesBuilt` (reactive
children, not the root closure), `nodesMeasured` (measurement visits, including
repeat passes), `textMeasures` (calls to the headless text metrics) and
`quadsReplayed` (cached quads copied into the display list). With a color change
alone, plain text still measures once at construction; applying its color does
not measure it again. A new font, width or scale can still require new layout.
`ns` separates build, layout, remaining runtime work including hit testing,
and paint. The first frame includes setup. These are individual headless PHP
samples with stub fonts, not averages, native timings or GPU measurements.

`php tests/run.php replay` repeats the widgets toggle and log append with a
fixed frame clock, comparing bounds by element ID and focus. On macOS,
`php tests/replay-macos.php` runs the same actions through Automation in
real windows. It checks the resulting state, not pixel equality. A covered
window uses offscreen Metal capture rather than waiting for a display tick.

The Mac replay also opens, scrolls and closes a 36-cell grid six times with
the same local JPEG. It reports live cell scopes, allocated image atlas page
bytes and pending fixture loads. Expect the scopes and pending loads to drop
to zero, not the warmed atlas. This is not total process or GPU memory.
After closing, the probe counts presentation callbacks and reactive redraw
requests over 250 ms and checks a scheduled update. `visible=no` tests a
covered window, not foreground energy use or system wakeups.

## Compare UI revisions (macOS framework checkout)

Use new output directories, preferably outside the checkout. Only run trusted
local revisions: the first argument to `run` selects the code to execute.

```sh
php tests/regression.php run worktree /tmp/myphp-noise 9
php tests/regression.php run HEAD /tmp/myphp-review 7
```

`worktree` runs the current sources on both sides to show run-to-run noise.
A Git revision instead exports its `src` and two examples into a temporary
directory and uses the same current drivers on both sides. No checkout or
reset. The revision must support those examples and Automation. `run.json`
identifies the inputs (including a worktree fingerprint) and replay command.
`base/` and `candidate/` contain the light and dark widgets open/focus/toggle
and log open/append checkpoints. `report.json` lists the first change,
element differences, changed pixel counts, bounds and magenta-on-black masks.
If only pixels changed there may be no element key. A difference needs
review; a missing glyph fixed in the candidate is also a difference.

To capture or compare already saved checkpoints separately:

```sh
php tests/replay-macos.php --capture /tmp/myphp-current
php tests/regression.php compare /tmp/myphp-review/base /tmp/myphp-current /tmp/myphp-diff
```

Trees match by key, otherwise by label or role and occurrence. Parent, role,
actions, states, order and focus do not depend on local numeric IDs.
Only compare geometry and pixels under matching render environments (Metal,
OS, appearance, scale, locale, region, system font hashes and smoothing).
A skipped comparison is not pixel parity. Capture is macOS-only; semantic
comparison accepts equivalent Automation trees from other backends.

`profiles.json` holds alternating headless sample pairs (at least three).
The report compares stable work counts shared by both revisions and shows
median and observed min–max for the sum of all phases. Disjoint ranges
are flagged `slower` or `faster`; `overlap` is inconclusive. These are
diagnostics, not statistical confidence intervals or a CI timing gate.
Exit status: 0 no comparable differences, 1 visual or tree differences,
2 invalid input or incomplete run. Timing alone does not fail the command.

For actual app draws rather than a headless benchmark, use [myphp profile](../cli.md#myphp-profile). Check sample completeness and compare the same callback coverage before drawing conclusions. For slow builds, [trace builder source locations](../cli.md#locate-expensive-view-builders) and check whether one call is expensive or many small calls add up.

## What a frame costs

Judge myphp's speed from these mechanisms and from measurements (`php tests/bench.php`, `MYPHP_FRAME_STATS=1`), not from "PHP is slower than native": most frames do far less than build, lay out and paint the whole view. Which of four kinds a frame is decides what it costs:

1. **Nothing changed: no frame.** A frame is drawn only when an input event arrives, a `State` or watched property changes, or an animation or `TimelineView` asks for the next tick. An unchanged window does not submit new UI frames. The application may still use CPU for timers, I/O or other work.
2. **Only drawings move: paint only.** A drawing that moves as it is painted (one calling `Painter::animationFrame()` while it paints, as an indeterminate progress bar does) asks for frames that only paint again: when nothing else happened — no input, no state change, the window the same size and zoom — the last frame's nodes are painted again at the new time, and the view is neither built nor laid out (`Runtime::mayRepaint`, `Runtime::beginRepaint`). An animation of the view's values (`withAnimation`, a transition) asks while the view is built, so its frames are of the next kind. A drawing that finds the view was built for another box than layout gave it (a width read from the frame before) calls `Painter::invalidate()` instead: the next frame is built anew.
3. **Some state changed: the root and what changed are built.** The root view closure runs again, making its views anew. Each closure child (`fn() => …`) or `Computed(fn() => …)` whose `Scope` is clean, and each stack of 8 views or more whose value is the frame before's (SwiftUI's diff of view values, below), is not built at all: its node subtree from the frame before is placed again as it was laid out — measured as it was and only moved where it now goes (`Layout::arrange`) — and what its build registered (the clicks it takes, the states inside it) is given back. While it sits where it did, under the same clip, opacity and theme, its hit-test recording is replayed (`memoReplay`) and its quads are copied (`memoRepaint`); moved, under a transform or a mask, or holding the focus, it is recorded and painted again, still not built. Only the subtrees whose dependencies changed are built and laid out anew.
4. **Everything is built.** A view written as one closure with no closure children, whose stacks are not told by value (they hold buttons or other controls), is built, laid out, recorded and painted in full on every frame it draws. This is where the per-node costs above add up to the whole page: 2,000 non-virtualized texts take about 6 ms of PHP, close to the 8.3 ms a frame has at 120 Hz. `tests/bench.php` measures this kind for each view in the table above, and `declarative 10×25 Computed` against `declarative 10×25 full rebuild`, the same page with one value changing each frame.

A kept subtree is built again, not reused, when:

- a property it read changed (its `Scope` is dirty), or, for a stack kept by value, its value changed;
- it is offered another size than it was laid out at: forgotten, and built again in another pass of the frame;
- what it is built in changed: the theme, the scale, the window's size, its environment (font, tint, styles, disabled, locale…), its inherited text style;
- it holds controls (clicks, a field, a list, a scroll view) and a pointer event fell inside it, the focus or the press moved into or out of it (or of a node around it), or state every control may read changed (a menu or modal opened, the window's focus, a drag, a tooltip, the text selection, full screen, Reduce Motion, right to left), or the frame is in its second pass after its first handled an input;
- it reads keys and keys came, or the focus is inside it when keys come;
- a scroll position, list or text field inside it moved;
- its build asked for a frame of its own (an animation, a timer, a measurement) or handled an input: such a build is not kept.

**Navigation transitions.** A `NavigationStack` can reuse unchanged closure rows while the outgoing page stops accepting input, even if a tap triggered another pass. Moving focus to the new page container without a visible ring does not by itself rebuild its rows. The destination still builds the first time. Controls with real focus changes, lifecycle handlers, shortcuts and rows with changed dependencies still update. To check a slow push, compare row builder calls on the first two transition frames with `myphp replay --frame-views`; count the initiating press separately.

**Stacks told by value.** A `VStack`, `HStack` or `ZStack` of 8 views or more is compared with the frame before's as a value (`ViewKey`), as SwiftUI diffs its views: the same value, environment and states keep its subtree with no closure child needed. It is told by value only when everything in it is `Text`, `Label`, `Image`, `Spacer`, `Divider`, a color, a shape or such a stack, with modifiers that only box, place or paint (`padding`, `frame`, `background`, `overlay`, `opacity`…) and no closure, binding, state object, event, transition or animation anywhere in it. Any other stack is built as before: put its changing parts in closure children.

In list rows, MyPHP can skip building a comparison key for a stack that is too small to reuse. Clip shapes and overlays can count as views too. This saves comparison work, not the first layout of a new row. No special grouping or app setting is needed.

When a column has just one child in the normal flow, MyPHP can often place it without calculating how to share space among siblings. It still measures the current content. When profiling a scroll, compare layout time for frames that add rows and frames that only move existing rows separately.

To keep frames cheap:

- Split a page into closure children (`VStack()(fn() => …, fn() => …)`) along the state each part reads, so a change rebuilds only its part. The root closure should read little and build little.
- Use `ListView` or `Table` for long collections: only the rows in view are built.
- Use `->drawingGroup()` for a static subtree that is expensive to paint.
- In development, a declarative view whose frames build 1,000 nodes or more anew, 30 frames in a row, is told once in the log and the inspector to split into closure children.
- Measure before optimizing: `MYPHP_FRAME_STATS=1` logs frames over 8 ms with their build, layout, quad recording and time through the backend callback.

## Scrollable list pitfalls

**Touch scrolling.** On Android a drag starts moving content on the sample that crosses the threshold. For example, an 18 pt vertical move in an ordinary scroll view scrolls by 12 pt, not zero or 18. When a one-axis control competes for the gesture, crossing its 8 pt perpendicular threshold hands only the excess to the scroll view. Later moves use the full delta. To test the start, drag from rest; a wheel event bypasses touch recognition. `scrollFirst` counts nonzero input, not time from finger contact to display.

Once scrolling cancels a press, the finger's starting point routes the scroll; it is not another press on each button that passes underneath. Unchanged reactive rows can move as a unit. There is no need to split a card into small groups for this. As a simple retained row moves, MyPHP can reuse its focus order and hit targets. It updates hit rectangles, clipping and drawing bounds in one walk. To measure that work, compare `recordNs` within `otherNs` at similar `movedNodes` counts, not just the number of rows on screen. Nested groups can move with the row and keep their own visible bounds. The row still paints at its new position. Nested scroll views and transformed content use the full recording path. Scroll containers, editors, custom input handlers and live pointer hover still see input. Measure the initial press, steady scrolling and the first appearance of a large image separately. The framework builds and keeps smaller bitmap levels automatically; resizing an image for display does not require a second application cache.

**Bitmap levels.** Check `work.imageLevels` before attributing stutter to resizing. A 320×320 bitmap drawn at 80×80 points needs one half-size level at 2× display scale (160 pixels) but none at 3× (240 pixels). A cached level also needs no new work. Compare `imageLevelNs` at the same scale and check for overlapping restores and first reads.

**Slow builds.** A state-bound view file still builds its root each time. MyPHP can reuse subscriptions for the same closure and observed objects, but reads current values after each build. A list of rows can observe one property without an app-side subscription cache. Measure a first mount separately from repeated scrolling: creating subscriptions, reading their values and reusing a clean subtree have different costs. For a slow draw compare `threadCpuNs` (when available) with `drawNs` on that frame before optimizing PHP. Wall time also includes waiting. Check `recordNs` separately for the cost of updating hit targets.

**Navigation stutter.** Check `workload.slideForward` and `slideBack` in `myphp profile --frames`. A slow first visit may include a `buildImageDecode`; check `buildImageDecodeNs` on that draw, not just the top builder. Check `paintImageRestoreNs` on later draws too: [released pixels](image.md#first-decode-and-first-paint) can cost time when an image first becomes visible. For a queued image, compare `imageStartNs` on entry with `imageAdvanceNs` and `imageJoinNs` on later draws. An immediate read may still block. On iOS, the queued operation can finish scaling between draws. A small `imageAdvanceNs` measures a progress check, not the duration of the native work. Compare the first visible draw and the whole slide at the same display scale. On Android, compare a first file load with a smaller request after a larger decode of the same bytes, not with a same-size cache hit. Returning mounts fresh nodes even if the description is reusable. Look for repeated builder calls on subsequent frames, not just a high first-frame cost. Changing a tracked property or the current path or query read by a builder invalidates it even mid-slide. Use observable state for changing data; a clock read or a global variable is not a tracked dependency.

**Returning to a list.** The immediate previous page can keep a clean lazy description, not an active task or the old hit targets. Its list keeps the scroll anchor independently. A changed dependency, a new builder or a resize can require a fresh description. Larger builders may also rerun: the window budgets 2 MiB of estimated PHP heap growth across saved descriptions, not a hard cap on native resources. Reported memory pressure drops inactive descriptions on the next sweep. No app cache is required.

**Lazy pages.** A stack already treats a closure child as `Computed`: pass a stable page builder as `VStack()($page)`. `VStack()(Computed($page))` is equivalent. Calling `$page()` first builds eagerly, and a new `fn() => $page()` on each parent build changes the identity. For `LazyVStack`, the framework can keep the description during a single finger press, scrolling, release and draws without input, including navigation animations. It still renders the list, updates hit targets and mounts newly visible rows. Pressing the page background between controls does not press all its rows. When a retained row contains only passive views and plain buttons with custom labels, a finger going down and then starting a scroll need not rebuild the row. A tap still invokes its action on release. Controls with pressed feedback and rows with gestures or hover handlers still process the press. Compare `touchDown`, `scrollFirst`, `scrollFirstTwo`, `scrollLater` and `scrollEnd` separately. Tracked changes, a different builder, geometry changes and by-reference captures require a fresh description. Use ordinary `LazyVStack` content, not a separate page cache or a global revision counter. To distinguish a repeated build from layout, hit recording, first image paint or a renderer wait, inspect [the scroll workload](../cli.md#slow-scrolling-and-first-image-paint).

**Reusing Android rows.** During a touch scroll, a retained `LazyVStack` can rebind a detached row to a different item in the same list. This is automatic for compatible simple stacks of verbatim text, stretch images and plain label buttons. The new item supplies its content and action. Keyed children, custom gestures, editable fields and incompatible layouts build normally. Keep the keys your data needs. Compare `nodesRebound` with `nodesBuilt` and total frame time; layout, hit testing and painting still run.

**Layout-only containers.** A stack that only arranges its children can pass painting straight to them. It still participates in layout and hit testing. A background, clip, opacity change or custom drawing can require the full paint path. Keep the modifiers your design needs; compare paint time rather than expecting fewer nodes.

**Painting moving rows.** A retained plain label can reuse its reading direction while the displayed text, including any ellipsis, stays the same. Its position still follows the current layout. MyPHP can reuse drawing commands for a repeated plain text line, placing each glyph at its current pixel-aligned origin. A different clip, opacity, color or subpixel phase needs fresh commands. Card shadows can reuse a matching drawing plan even when a side is clipped during vertical scrolling. Only the partition is reused; each frame still applies the current clip, color and opacity. When a new plan is needed, MyPHP stops subdividing a shadow once the most it could save in shaded area cannot justify another piece. This reduces CPU work without changing the shadow or the chosen pieces. No view modifier or app cache is required. Compare the paint phase with total frame time: faster painting alone does not establish a higher display frame rate.

On Android a retained row that a finger or a fling moves keeps what it drew, and only its place changes. A row with glass, a custom shader, a turned or scaled part, or a drawing that asks for frames is painted each time; keep such parts out of long lists. Compare `paintNs` of `scrollLater` draws.

Just like SwiftUI, a long scrolling list can drop frames even when the framework primitives are fast if the view defeats virtualization or triggers full-page rebuilds during scrolling:

- **Keep virtualization intact**: Use `ListView($items, id: 'key')(fn($item) => ...)` for data-backed lists so only visible rows invoke the row closure. When using `ScrollView`, `LazyVStack` must be its **direct** child (`ScrollView()(LazyVStack()(...))`)—wrapping `VStack` or `LazyVStack` in `HStack`/`ZStack` inside `ScrollView` falls back to eager full-tree rendering.
- **Keep row IDs stable**: while scrolling through changing data, a keyed list uses measured heights to preserve the reading position across nearby inserts, moves and late height changes. An explicit jump away from the end stops following appends until the end is reached again.
- **Avoid shared `onHover` mutations in scrolling rows**: Trackpad scrolling moves rows underneath a stationary cursor. Writing to a shared/parent observed property (e.g. `$state->hoveredId`) inside a row's `onHover` invalidates the parent view and rebuilds the visible list on every row crossed.
- **Avoid heavy draw primitives per row**: Per-row `Canvas` closures and `shadow()` blur passes on tall cards add substantial per-frame work. Prefer SF Symbols, plain text glyphs, and flat fills inside scrolling lists.
- **Memoize derived data and formatters**: Cache query results, grouping, localized labels, and `IntlDateFormatter`/`DateTimeZone` instances against a store revision counter or query key so scrolling frames never re-query SQLite or reconstruct formatters.
- **Verify with a headless benchmark**: Confirm new list views stay well below 8.3 ms/frame (120 Hz budget) as row count grows, with no `1000 nodes built anew` warning.

## Reading a replay series

[Repeat the same scenario](../cli.md#repeated-diagnostics) to distinguish
a recurring signal from one unusual run. Inspect `complete`, `runs` coverage,
`screenshotsCompared` and `retest` first.

- `metrics` keeps values in round order. Frame P95s stay separate by window
  and mode; GPU P95 needs full coverage. Memory growth is last minus first
  at the same phase. Zero HTTP requests means no latency observation.
  A missing value stays `null`. Check draw and request counts as well.
- Each summary gives `available`, `median` and `mad` (median absolute
  deviation from the median). With at least five observations, `outlierRounds`
  flags values beyond the quartiles by more than 1.5 interquartile ranges
  (linear interpolation at 25% and 75%). These one-based indices are for
  inspection only. No values are discarded. Otherwise the field is `null`.
- `pairedDelta.median` is the median of the within-round changes, not
  the difference of the two medians. `direction` requires all pairs:
  `lowerEveryPair`, `higherEveryPair`, `equalEveryPair`, `mixed` (including
  ties with changes) or `insufficient` (missing data). A consistent sign
  does not establish significance, causation or a meaningful improvement.
- `signals` counts each reported rule at most once per group per run,
  distinguishing memory metrics and CPU functions (closures by location).
  `everyRound`, `intermittent` and `notReported` describe the returned
  findings, not the probability of a defect. Inspect each run's sites,
  omitted findings, truncated stacks and CPU limits before inferring a fix.

For example, fewer requests in every pair can coexist with mixed response
times. Report the request reduction, not a latency win. Repeat under
controlled load and check user-visible behavior without tracing.

### Example: searching a large log

`examples/logview` displays a virtual table. With 200,000 test lines and
4,000 matches, stepping through a single query still scanned every filtered
line to supply the match count and current row. Frame evidence pointed to
the build; CPU samples pointed to `Log::hits()` and its filter callback.
The viewer now keeps just the current query's matching line indexes. It
checks only new complete rows on append and invalidates on a new query,
filter or file generation. The first search still scans the filtered log.

To check a similar change, warm up once, then alternate Next and Previous.
Assert both the result number and the actual row after each action. Capture
after closing Find so that a blinking caret cannot spoil an exact PNG check.
In a five-pair macOS test the candidate had lower draw-only P95 in each
pair, but both versions still exceeded the test budget. Verify the operation
without probes as well. This is not a display frame-rate measurement.

## Reading diagnostic findings

[Profile diagnosis](../cli.md#diagnose-a-profile) suggests a check, not
a patch. Start with one reproducible signal and verify it in the
corresponding profile. For example, two GETs to the same target may be
two legitimate refreshes. Isolate one click before changing request reuse.

| Evidence | What to check |
| --- | --- |
| `frame_budget_exceeded` | An explicit budget was exceeded. Inspect the largest phase on the worst draw, not a supposed P95 frame. Text layouts, passes and quads are counts. Without a budget, `frame_phase_peak` is context only. |
| `repeated_root_build` | On a build-dominated overrun the leading measured site was a repeated root. Even excluding its longest call, the other calls together could account for the excess. This does not prove any call can be removed. |
| `gpu_work_over_budget` | A Metal buffer exceeded budget during a page slide, touch down, scroll input, scroll release or image level creation. Inspect `part` and `seq`, and compare `measured` with `draws`. This does not attribute the buffer to a PHP builder. |
| `gpu_budget_exceeded` | Measured Metal execution crossed the budget. Check coverage and draw mode. Do not add this time to the CPU-side interval. |
| `cpu_hotspot` | At least two self samples. Prefer the leading located project leaf, otherwise a named function. A cap covers only a prefix; a missing sample does not mean zero cost. |
| `duplicate_http_request`, `serial_http_requests`, `http_failure` | GETs sharing an exact target within a transport, a sequence of non-overlapping responses to successively different targets, or a failure/status ≥400. Repeat examples with a known second call site are grouped. Check retries, separate actions and dependencies first. |
| `retained_builder_growth`, `image_growth`, `live_object_growth`, `heap_growth` | Strict increases at three or more same-phase post-GC checkpoints. A builder location requires the same site to appear and increase every time. Two checkpoints give only `memory_boundary_increase`. Check warm-up, cache limits and equivalent UI state. |

New-signal checks cover budget crossings, the first failure or repeated
GET group, and the onset of strict growth over equal snapshot counts.
The group can have changed in other ways even when `newSignal` is false.
Compare detailed reports, repeat with alternating baselines, and verify
state and requested images independently.

## Checking a performance change

If startup consumes the sampling budget, use a [named region](../automation.md#profile-one-operation).
The CPU probe is loaded with the process but starts sampling at `beginProfile`;
the limit still applies. Frame samples exclude setup draws. HTTP only counts
requests started inside the region; a request still in flight at the end
makes the report incomplete. Memory tracks live objects from startup;
snapshots are inside the region, but peak heap is process-wide. The
interval includes UI verification and any concurrent work in this process.
It is neither causal attribution to the button nor input-to-display latency.

[Isolated diagnostics](../cli.md#isolated-diagnostics) repeats the scenario
in separate processes. Compare each group to its own baseline; never line
up a CPU stack, request and frame by sequence or add their times. On a
covered Mac the non-frame passes update the display list without reading
pixels or encoding PNGs. Full-run samples still include app startup, UI and
Automation work. A sampled project hotspot is not necessarily the overall
leader. Missing samples are not zero cost. Inspect `strictGrowth` and the
last live builder sites at equivalent checkpoints, not just heap growth.
A repeated GET group means one exact target was fetched more than once
within that transport and run, possibly across different user actions.
Confirm that reuse is correct before caching anything.

Use [myphp replay](../cli.md#myphp-replay) for a repeatable sequence of
native actions and assertions. The macOS runner requests fresh offscreen
draws even when a covered window reports idle. These appear in `drawOnly`
and include the cost of drawing for verification, not the CLI's PNG transfer
or a display refresh. Inspect them separately from `throughCallback`. Check
the state and image evidence before interpreting `comparison.json`.

1. Record a short scenario and verify its final state. Keep the input data,
   window order, appearance, scale, device and warm-up the same. Save a
   baseline report and the corresponding source revision.
2. Make one change. Repeat the scenario with the same diagnostics. Run
   `myphp profile --compare before.json after.json` and check
   [compatibility and flags](../cli.md#compare-two-profile-reports).
   Follow a rising timing to the relevant phase, measured GPU buffer or
   source peak. Check for work lost to errors or a shorter run.
3. Alternate baseline and candidate runs for at least three pairs. Compare
   each pair separately. A small change that reverses between runs is
   inconclusive. Verify state and screenshots separately, then time the
   workload again without instrumentation. A report cannot verify pixels
   or prove that a cache still returns the correct data.

## Comparing GPU and CPU work

For a [Metal frame trace](../cli.md#metal-gpu-execution), compare the same
scene, resolution, scale, appearance and draw mode. Check `gpu.statuses`
before comparing timing distributions. Look up the slowest GPU draw by
`seq`; its CPU phases and builder locations may be ordinary. Conversely, a
slow builder need not make the GPU work harder. Verify pixels and state
after a change, and repeat without tracing to check its overhead.

## CPU sampling

Use the [optional CLI probe](../cli.md#php-cpu-call-trees) to look inside a
slow builder. It reads the current thread's CPU clock at PHP user function
boundaries and takes a stack when at least 1 ms of CPU has elapsed. A
Fiber switch restarts the interval. Sleeping does not advance the CPU
clock. Short tasks may yield no samples. A long loop with no function
boundary may produce only one. `maxGapNs` is the largest observed interval,
not time attributable to the leaf. Native work can appear under a PHP
caller. Never multiply sample counts by the threshold to get durations.

Loading the observer changes call overhead. Compare like-for-like runs,
check UI state and pixels, then remove the probe and measure the original
workload again. Use frame traces separately for wall-time regressions.

## Memory

Use [post-GC snapshots](../cli.md#memory-snapshots) to compare repeated
**closed** states after the same work. A mounted page generally costs more;
comparing open to closed measures a different thing. Allow for cache warm-up.
The process-wide counters track objects constructed since the development
memory watch started, not everything in the PHP heap.

- `computed` counts live `Computed` wrappers, `builders` their distinct body
  closures, `scopes` the reactive scopes including window roots. A shared
  body counts once. A scope can outlive the temporary view that created it.
- `images` includes cached images and smaller levels. `imageBytes` counts
  resident CPU RGBA pixels only, not encoded data or GPU canvases. `atlases`,
  `atlasBytes` and `atlasSlots` include glyph and image atlas capacity and
  occupancy. A warm cache need not shrink to zero.
- `heapBytes`, `allocatedBytes` and `peakHeapBytes` are PHP usage, allocator
  reservation and peak usage. `collected` is the cycle collector's return
  value. The trace uses weak keys but still consumes some PHP memory. Do not
  add these counters together or interpret them as RSS or GPU memory.

A development run (`myphp dev`, `myphp run`) logs memory every 10 seconds after collecting cycles (`MemoryWatch`), warning if memory grows steadily or if closures form reference cycles. All reactive `Observer` and `Scope` subscriptions use `WeakMap` and `WeakReference`, leaving `0` reference cycles (`gc_collect_cycles() === 0`).

The cycle an app most often makes itself is a closure that calls itself: `$walk = function (…) use (&$walk) { … }` holds itself, and everything else it captured, until the collector runs. Built every frame, that is what the warning counts. Set it to `null` after its last call (`$walk = null;`), or write it as a method.

## Offscreen caching (`drawingGroup`)

Use `->drawingGroup()` on a static subtree that is expensive to paint to rasterize and cache it as a single GPU texture across frames.
