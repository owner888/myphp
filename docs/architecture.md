# Architecture notes

Companion to AGENTS.md: the reasoning behind its rules, with the numbers. Historical comparisons refer to the reference implementation used in early development; the current public design is in [Native architecture](native-architecture.md).

The planned real-device frame profiler is tracked in the [device performance handoff](device-performance-handoff.md): reuse existing phase timers and device logs, but do not mistake CPU submission for GPU presentation.

## Diagnosing scroll work inside MyPHP

Phase totals hid repeated hit recording in `otherNs`, bitmap generation in `paintNs` and the difference between moving a retained row and re-evaluating the view that created it. For bounded development traces only, attach per-draw `FrameCounters` to the runtime and scope the painting counters to the current native paint with `finally`. Count nonzero input, not pointer coordinates, URLs or gesture IDs. `profile --frames` validates the optional block, reports nearest-rank distributions for overlapping sets and splits consecutive input draws after two to isolate onset. A gap or event coalescing can change the sample set, so compare the same workload and inspect sample counts. Detailed diagnosis and comparison re-run the reducer from validated frames; no guessing missing counters on older logs.

## Lazy descriptions and missing images

Removing a page-level revision cache exposed a separate cost: the scroller legitimately needs to build its viewport, but the stable builder first recreated every offscreen view. In four fixture pages with 384 input draws the combined median was 345 fresh nodes, against 37 with a manual cache. `Computed` keeps the lazy description in its mounted scope, checks builder identity, observation version and geometry/environment, and still renders the live list. Reference captures disable this path. A standard unkeyed row can reuse a node only for the same view and owner version; a newly built action is not inferred equal by source location. Updating the observed-property table in the weak map avoids separating the whole table once per field. The same workload now built 37 nodes at the median without the manual cache. This does not prove every draw is faster than hand caching.

A real storefront view with six fixture products and three missing covers received 150 inputs over nine seconds. A local HTTP server and `profile --http` counted five GETs with application protection, 27 after a naive conversion to `AsyncImage`, and three after the fix. Leaving the lazy viewport threw away the retry budget. Keep one bounded request history per weak list owner, with mounted rows holding their own request even when history fills. Missing HTTP assets back off for ten seconds; manual retry is still immediate. A different list can try anew. Headless and macOS checks used fixtures, not production accounts or a phone.

## Painting moving text and shadows

A moving row must repaint: the viewport cuts different children, glyphs snap to the pixel grid, and shadow bands can disappear at the edge. Reuse the safe parts rather than moving the old screen-space list. `Text::paint` still resolves and marks the hot atlas run; for an unchanged phase, tint, opacity and clip it copies one plain glyph batch per line and writes fresh positions from the original offsets. Eviction and the hot-line sweep drop the batch (64 bytes per emitted glyph plus metadata). Color glyphs, gradient masks, transforms and wide colors use normal emission. On macOS arm64 with tracing JIT, 24 moving labels of 24 glyphs took about 27 µs instead of 68 µs per draw over two runs of 500. Batching one glyph was slower, so it stays on the direct path. Rich labels skip run-bound scans for absent backgrounds and decorations. `DisplayList` keeps one band plan for fully visible outer shadows, translating by whole points. Normalizing every hole changed 474 of 18,000 seeded display lists because rounding a translated edge could cross an integer; comparing translation deltas alone still changed 16 repeated cases. Require exact agreement with the float32 hole in the second slot before normalization. The final single and paired sweeps matched the reference at nine scales (including unsnapped).

For four unchanged fixture pages, 1,536 headless comparisons, 384 fixed-clock offscreen Metal display lists and 16 mid-scroll pixel readbacks matched. With four runs switching paths every four inputs and balancing input indices, median paint time fell on every page. Tail time did not reliably improve: at a target 8.33 ms input interval, 25 of 768 baseline CPU draws exceeded that budget, versus 31 with the changes, 13 of each in the first two inputs. No draw recorded a GC run or an extra build pass. This is a CPU diagnostic, not a display or device result.

## Moving a retained hit record

Press cancellation stopped rebuilding touch rows, but each new origin still invalidated the whole record. For one 331-node card, recording the retained subtree took about 0.45 ms of a 1.6 ms headless draw. Skipping snapshots alone still walked all controls. During touch scroll, reuse the structural registrations of a simple, untransformed row, recomputing its rects, visible area, clips and ink from current layout. Keep the existing order adjustment and discard stale screen-space quads. On the first stationary frame, record normally to restore exact-position replay. The allowlist excludes nested records, input state, transformed hit regions and unknown registrations. The macOS offscreen benchmark used four unchanged application pages with fixtures. Separate timed processes varied with scheduling, so an additional diagnostic switched reuse every four inputs, rotating the starting phase between runs. At 20 ms intervals, P95 draw time dropped 9–14% on those four pages; paint did not improve. At 8.33 ms target intervals in separate processes two P95s rose, including one from 6.95 to 7.58 ms. Neither test measures presentation or device frame rate.

## Touch scroll routing and retained controls

The phone backends call `cancelTouchPress()` and continue sending precise scroll deltas at the gesture origin. That point routes the scroll but is no longer hovering or pressing the button under it. `RuntimeMemo` used it for both, rebuilding a whole reactive card each frame. Keep the point for ordinary memos and for reactive subtrees recorded with scroll or editor state or custom input. Other reactive rows still see the old pointer leaving, focus and press changes, state changes and real pointer events. No app-side batching. A 30-button card previously ran its builder 12 times in 12 scroll frames after cancellation, now zero. In an unchanged app with fixtures, 384 headless draws per page per version matched in quad and transform hashes on four pages. With the extra work removed, the heaviest card's continuous macOS offscreen CPU median fell from 3.73 to 1.71 ms. At 20 ms input intervals its P95 instead went from 11.40 to 12.13 ms: fewer node builds are not proof of a smoother display. The first capture read the last presented frame repeatedly; fresh offscreen captures are required for occluded windows.

## Packed image levels

`Image::halved()` formerly crossed the FFI buffer boundary for sixteen channel reads and four writes per output pixel. Read two horizontal pixels per signed 64-bit word, masking after shifts, and add alternating bytes in separate 16-bit lanes. Each lane holds at most 1022 including rounding. Assemble pairs from 32-bit pixels on odd widths rather than reading across rows; repeat the last row or column exactly as before. A four-read packed prototype took about 4 ms with tracing JIT; two reads took 2.19 ms versus 13.51 ms for the original on a synthetic 724 × 1024 level (macOS arm64 PHP 8.6, median of 11 fresh images; no JIT: 6.13 versus 27.13 ms). This is still synchronous work on first use, not decode, GPU timing or a phone benchmark. No change to the original image, cache policy, decoded resolution or gallery behavior.

## Pending keys on memo hits

An `Each` item returning a closure passes its key through a transparent `Group`. A fresh build consumes `Context::$nextKey` in `add()`. A retained node skips `add()` and used to leave the key for the next sibling, even outside the stack. Scrolling over the last button alternated hits and rebuilds, giving the following stack two identities. `Runtime` correctly swept the old IDs absent from `rects`, including their image requests. Both memo hit paths now consume the pending key in `took()` alongside the child position. Keeping orphaned locals longer or caching failed URLs would hide the identity error and change real remounts. In a 150-frame touch-mode probe with four loopback 404s and no timer dispatch, 2.3.4 and 2.3.5 each issued 202 requests; the fix issued four. The precise count depends on the input path.

## Image failure lifetime and tab tints

An `AsyncImage` and a desktop `popover()` on its own node both used `Runtime::local` with the same ID. Each replaced the other's object on rebuild. The popover now belongs to the modifier lifecycle. An already failed image may observe a pending peer's success but keeps its own failure and retry budget while waiting. With exception arguments enabled, an error raised before a fiber suspends can capture the caller's `Context` and `Env` through `Fiber::start`. A phase and its timer now hold a separate exception with the message and code, no previous exception and no trace. No global PHP settings or shared transport exceptions are modified. With a loopback 404, two warm-up builds and 128 updates of the same row, the popover case went from 130 requests to one before timer dispatch. Without a popover the stable row already made just one request. A fresh mount is intentionally different from a rebuild.

`TabView` used to clone the theme at every build for an inherited tint. The retained row key compares the theme by identity. Its mounted tab now keeps the derived theme and a snapshot of the source values in `Lifecycle`, separate from sidebar and minimization state. Reuse depends on the resolved accent and the full source theme, including changes made in place. An ordinary tinted stack without a `TabView` did not have the clone problem.

## Gradient backgrounds and GL coverage

`background()` used to convert even a decorated gradient to a paint, dropping the overlay before layout. Only an unmodified gradient can take the style path (including its safe-area bleed). Render a modified gradient through the existing background cell, behind its size-defining base. `gradient_background` covers all three gradient views and an event-only modifier.

For OpenGL and GLES, `box()` resolves stops and dither once. A flat branch for unmasked, borderless, square boxes then returns the same straight color with rectangular coverage before evaluating continuous corners. Axis gradients use the same coverage shortcut. Long capsules use the existing display-list split along one axis only; a 400 × 60 pt capsule at 2× keeps two 46 pt ends and a 308 pt middle (77% of bounding area, not a timing estimate). Treating all aligned gradients as fully covered changed some dithered channels by one level in the Mesa probe. Restrict that shortcut to untransformed, pixel-aligned solid rectangles: it avoids interpolation rounding in the straight middle without changing gradient bytes. See `cull` and `gradient`.

## Canvas row lifetime

A retained canvas draw closure captured the build environment, including `route → page → children`. Alternating updates to two rows linked the current page through the surviving row to every earlier page. Detaching the old context or collecting cycles cannot release reachable objects. Give `GraphicsContext` a fresh theme-only environment at build time, not a clone of the page environment or a new allocation on every paint. Solid colors, opacity and all gradient stops resolve against that theme. The renderer itself remains app-owned. In a 512-update headless probe, weakly tracked page counts after GC fell from 513 to 1. Memory trace reported 1,024 extra live builders before and none after; the post-fix heap was flat from update 32 through 512.

## Retaining rows across route changes

A push changed both the inert flag and the active router for the outgoing page. Keep the owning router in the reactive key, but track reads of active routing and inertness (including hits inside a retained parent) separately. Recording still propagates inertness to hit testing and focus order. A direct tap can cause a second pass: allow already placed clean rows on the departing page through that guard, not the control losing focus. Snapshot whether focus was parked on a page without a ring, since the old target can be inert by the next frame. Ancestors still observe that focus change; it does not propagate down to every row. A press, pinch, visible focus or ordinary focused control still counts.

With 72 interactive closure rows per page in a non-lazy stack, align samples on the first destination row, not launch or the initiating press. Against 2.3.2, five alternating macOS replay pairs and three iPhone 17 simulator pairs with builder tracing all changed row calls from 144 then 72 to 72 then 0. Both settled desktop PNGs matched; six fixed-clock headless push/pop runs matched all 48 display-list hashes. Simulator build medians were 38.93 → 31.71 and 6.83 → 1.29 ms. The first sample pair alone went the other way on the first frame. These are traced CPU timings, not device presentation times. The destination's first layout and the cost of recording two moving trees remain.

## Discovering performance tools

A host can select `myphp-app` from its description before seeing any capture instructions. Advertise debugging symptoms there, put a symptom-to-command index before the app guide, and include a short independent route in both generated `AGENTS.md` files. A project can then point to `profile` even without a skill loader. These are conditional instructions, not startup hooks: prefer existing evidence and never automatically replay real actions. A CLI and skill linked to an older checkout can both lack features present in a release. Verify the intended SDK and test installations in an isolated home. Discovery hints cannot guarantee a host's skill choice.

## Overlay measurement

A padded text row 56 points tall in a 460-point window supplied its overlay reader with heights 460, 446 and 432 in the first frame alone. The ordinary grid measured both children, so a line asking for the previous height minus 14 fed its height back into the next pass, even while stationary. Retaining by size cannot stop a changing proposal. Keep the primary child across background paint-order reversal; only it sets the cell's intrinsic size. Arrange both children in the allocated space. The same test now resolves to 56 on the first frame and uses one pass thereafter. An isolated callback test on 2.2.3, 2.2.5 and 2.3.0 used one build pass each for appearance and change: a later frame request is not another pass in the current frame. The extra page build in the original report came from hidden navigation chrome.

## LogView find and retest

M13 used two copies of `examples/logview`, identical except for `Log::hits()` and its private state, with a test entry setting the initial Find query `disk` and file before the window opened. Generate 200,000 lines (`line i ERROR disk full` for `i % 50 == 7`, `WARN slow` for `i % 30 == 3`, otherwise `ok`, starting at 0). No injected delay. The initial frame peak pointed to the reader builder; the callback and `Log::hits` took 83 of the first 128 self samples, not a duration estimate. Virtualization did not help two whole-result scans for count and selection. Retain one packed index list by query and existing generation, scan only the appended suffix, drop it on clear or close. A first search still costs a scan. `examples` covers partial lines, append, filter, case, clearing, truncation and reopening at equal row count.

The first paired run stopped on a 2×30 pixel caret difference; do not mask or accept it. Move the PNG checkpoint to after Done and check selection during the operation. A `selected` row check timed out; the tree actually exposed `checked`. After warming to result 2, repeat Next and Previous three times inside the region, verifying results 3 and 2 of 4,000 and checked rows 108 and 58 each time. Five alternating macOS pairs (18 offscreen draws per frame pass, nine anchor PNG matches) reduced the median run P95 from 55.03 to 35.89 ms, median paired change −18.47 ms. With 18 samples nearest-rank P95 is the maximum. Both sides still had six draws per run over 16.67 ms. All ten CPU traces reached the cap. One isolated Next still capped before; after, 108 samples pointed to `Observer::snapshot`. No inference of zero time from missing samples. In five separate untraced pairs, median of each run's six action-to-offscreen-refresh medians fell from 63.53 to 36.51 ms; all selected line checks passed. Neither measurement is presentation latency. Linux PHP 8.4 also built and tested the host CPU observer headlessly, not native UI playback.

## Testing a moving toolbar

Once Back moves with its route, the headless test must advance elapsed time, not count frames. The usage snippet test hit a partially clipped button on fast runners. Keep the real animation and check the entire Back control is in bounds before sending its click. The separate route test samples intermediate positions.

## Route-local bars and retained updates

A single bar above both pages changed their origin on the first frame. Each route now resolves its preferences in a keyed body before laying out its own bar. Its share of the viewport drives the phone tab bar, also on interactive pop. Retained builds replay bar visibility, scroll inset consumption and bar contributions. GeometryReader measures the outer container and retains its inner content by size and dependencies, not position. Lifecycle callbacks compare observed plain state before the enclosing scope takes its end-of-build snapshot. Removing unconditional invalidation exposed missing earlier-pass click registrations and cached field submissions: record actual clickable IDs and rebuild on submit.

## Mask edges and atlas pressure

The transformed gradient box included the SDF antialias fringe in its texture coordinates. Reject fragments outside the mask and align the final translated origin, not the UV extent. Reset must clear old gutter ink. A full R8 texture previously restarted mid-frame, and a second paint could restart it again, invalidating already emitted glyphs. Overflow uses the existing image array's alpha channel (normalized U starts at 2 plus the slice); revalidate by key and do not pin packed lines containing spilled glyphs. Large covers share identical tiles. Both pools remain bounded; if no space remains, warn and omit additional masks rather than aliasing a live glyph.

## Android outline icons

The symbol table contained filled variants but not four common bare names. Use the outlined Material Symbols paths for calendar_month, circle, priority_high and photo_camera; test actual alpha output for each, not just the dictionary.

## Replay series

A single replay can cross a budget just from run-to-run variation. `ReplaySeries` runs 3–10 fresh diagnostic rounds, optionally alternating two trusted app entries (AB, BA). The first run anchors all nested comparisons so even drift shared by both apps in later rounds can fail the PNG check. Series deltas instead use the same round's raw candidate minus reference values in either order. Only completed runs in this invocation contribute, with at most one vote per reported rule/group/metric or function per run. A failed series publishes no aggregate. Retain missing observations as null, never drop extremes or pool draws across launches. Median, unscaled MAD and inclusive quartile fences are descriptive, not statistical acceptance gates. No runtime or event-loop changes.

macOS: a temporary counter with three loopback actions, four probes and a 16.67 ms test budget. Five alternating pairs each drew 21 times per frame pass. Removing injected work reduced draw-only P95 in every pair (median paired change −18.42 ms in the final series), GETs 6→3 and closed builder growth +2→0, but both versions exceeded budget in all five runs. GPU and HTTP P95 directions were mixed. Six CPU traces reached the cap. A three-round single-project control reported two budget crossings. 36 and 8 PNG comparisons matched the respective anchors. Changing the font in a separate candidate stopped at round 1, frame step 1, without metrics. These experiments exercise the tooling, not a production speedup.

## Diagnostic findings

`ProfileDiagnosis` reopens one profile or a complete set of replay passes using fixed filenames, matches digests and trace boundaries, then runs the same input validators and comparison gates as `profile --compare`. Never interpret saved findings or comparison text as data. `ProfileFindings` emits bounded, ranked observations and review hypotheses. Novelty is limited to comparable group-level rules; per-run URL aliases, missing sites, truncated stacks and sample counts cannot establish a regression. No inference on the event loop or change to the Runtime. The first prototype flagged ordinary two-pass button handling even though the root occupied only about 0.07 ms. Require a build-dominated overrun, a leading root site and enough exclusive time outside its longest call to explain the excess before recommending review.

macOS: three alternating clean/injected pairs in a temporary loopback counter found the delayed builder at `view.php:7`, retained builders at `main.php:43`, repeated GET at `main.php:36` and sampled calculation at `main.php:21`. All requested PNGs matched. Two clean runs also exceeded the explicit 16.67 ms budget; only one pair acquired a new group-level overrun. An existing Metal load experiment, first complete session per side at an explicit 8.33 ms test budget, independently triggered the GPU rule. These are not display or end-to-end speed measurements.

## Operation-scoped replay

Post-filtering a bounded profile cannot recover an operation after startup consumes all samples. One pair of top-level markers brackets verified states; the child accepts `beginTrace` once, only for the deferred kind configured at launch. The frame session keeps its window callbacks, consumes and discards setup view sites, and starts its clock and sequence at the marker. CPU sampling starts then, not at app readiness. HTTP excludes requests already in flight; new requests must finish by close. Memory keeps tracking weak keys from startup to observe previously live objects, with post-GC snapshots at both boundaries unless explicitly placed inside. Close the probe before running the suffix, not the scenario: later assertions and PNG checks still count. Offline comparison requires the same name, expanded boundaries and plan digest. No cross-process causal or display latency claim.

macOS: a temporary counter with expensive first and third clicks reproduced the cap in both whole-process controls (128 samples, project leader `Counter::outside`, no sampled `Counter::calculate`). Scoping the second increment and reset found `Counter::calculate` at `main.php:21` in all three controls (13, 15, 15 self samples). Reusing a calculation and a response and dropping a retained builder changed two GETs to one and post-GC builder growth from one to zero in each pair. All six regional CPU runs stayed below the cap and all 21 PNG pairs matched, including setup and cleanup. The separate `open-detail.json` fixture recorded three offscreen draws in each run; an intentionally wrong return-state assertion failed at step 10 after the region closed. Two snapshots are not a leak diagnosis and sample counts are not durations.

## Isolated replay diagnostics

A forced GC or a CPU observer changes what a frame run measures, and a screenshot can dominate short CPU samples. `replay --diagnostics` therefore starts a fresh screenshot child and data directory for each enabled probe. Every pass checks the same assertions, but only the frame pass requests PNGs. On a covered Mac, `refresh` records the native display list and uploads changed atlas entries without submitting a readback. The memory pass replaces periodic snapshots with verified markers, not the normal development watcher's GC. The CLI verifies each session against `finishTrace` before accepting a profile: the child may receive SIGTERM before normal quit hooks. An empty HTTP footer is evidence of zero observed requests, not a latency measurement; a missing request completion invalidates the pass. The CPU sample cap is a prefix warning. Compare in matched groups, never by sequence across processes.

macOS, three alternating pairs in a temporary counter with a loopback peer: reusing one response and calculation per click and releasing a retained builder left all 12 requested image pairs byte-identical. Initially every click shared one URL, so a repeated GET group survived reuse; distinct targets per iteration isolated intra-action duplication. In all three pairs the requests fell from six to three, repeated GET groups from three to zero, and the growth between first and third closed checkpoints from two builders to zero. The leading project CPU leaf in each control was `Counter::calculate` at `main.php:21` (12, 13, 13 self samples); five of the six CPU runs reached the 128-sample limit. Not evidence of whole-run speedup. A memory-only state mutation stopped at step three before the HTTP pass. The navigation fixture independently verified ten neutral checkpoints and an empty HTTP trace.

## Desktop scenario replay

A fixed delay or idle window does not show that input took effect. `myphp replay` reuses the screenshot child, local Automation socket and cleanup, pins one native window and polls exact node predicates from the CLI. Only a bounded set of steps is accepted before launch. On macOS, refresh via timed offscreen capture before reading the tree, then bracket saved captures with a matching target. This adds draw-only samples, not display ticks. `frameTrace` marks the draw sequence, then explicitly closes the trace before the child stops, including on hosts where termination skips quit cleanup. Verify the footer, session and window before comparing reports. Store only requested PNGs, a step manifest and profile data, not raw app logs. PNG byte equality is deliberately strict; no full-screen compositing or tolerance claim.

macOS: the first list probe failed because a lazy row's nested button did not expose the assumed key; the next scrolled in the wrong direction. Inspecting the accessible tree and wheel routing gave the unique button role and label and negative `dy` for downward navigation. The final ten cycles completed 71 steps and 11 matching PNGs per run; both traces recorded 83 draws (82 offscreen). A wrong counter expectation failed at step 2, a font-weight change at capture 1. A temporary delay in the counter builder preserved all four screenshots and produced the leading offscreen hotspot at `view.php:7`. Not a foreground throughput test.

## Comparing diagnostic reports

Session IDs and HTTP target aliases belong to one launch. `profile --compare` pairs only one session by default; `--by-order` is an explicit assertion that the scenario order matches. Fail the whole comparison on incompatible budgets, versions, limits, detail or group sets. `ProfileInput` bounds each JSON file and replays detailed events through the same `TraceLog` validators and reducers, checking summaries against the results. Compact frame data lacks the distribution; mark that limitation. Reconcile CPU leaf totals with both trees. Match exact site identities, never the position in a ranked list. Report missing values as null, time and work separately and no global pass/fail score. No capture or Runtime change.

Three alternating macOS replay pairs with builder locations and Metal timing: temporarily delay LogView's line column by 1 ms per cell in a separate copy. All six LogView theme comparisons placed `logview/view.php:44` first for through-callback draws. Median of the three per-run Build p95 values: 10.714 → 39.902 ms light, 9.617 → 26.339 ms dark (two draws per group, so each p95 was the maximum). Partial GPU coverage in light was flagged. The independent UI comparison matched 30 checkpoints, no pixel skips. Reversing inputs reversed signed deltas. Replayed earlier memory, CPU, Metal and both HTTP transport reports too. These are diagnostic controls, not application speedup claims.

## Metal execution timing

The backend callback does not observe completion. During an opted-in trace, a timing token follows a fresh display list into `present` or the offscreen draw, never `lastFrame` readback. Retain the primary buffer through the autorelease pool; poll `status` on the UI run loop, never enter PHP from a Metal completion thread or add a render wait. A single 5 ms retry timer serves outstanding buffers for up to a second each; quit/resign drains immediately. Use the SDK's `GPUStartTime` and `GPUEndTime` (host seconds) only for completed buffers, release the retain even without usable timestamps and report missing coverage, not zeros. A v3/v4 record keeps the same sequence number even when results arrive late. Offscreen draws already wait for their pixels; the GPU interval excludes the CPU copy.

macOS replay: in a temporary copy only, encode the offscreen draw list 16 times per command buffer, then remove the extra work. Widgets light (six offscreen samples per run) GPU p95 went from 15.565 to 1.126 ms; dark from 13.024 to 1.134 ms. Both runs matched the uninstrumented baseline at all ten state and pixel checkpoints. The clean trace had 41 measured buffers and one unchanged draw. An iPhone 17 simulator run with both options measured 8/8 buffers: the delayed builder's draw took 32.354 ms in Build but only 0.790 ms on the GPU. Simulator timestamps are not physical phone results.

## PHP CPU call trees

Do not walk PHP stacks asynchronously. An early timer experiment worked in a CLI loop but repeatedly hung the macOS grid replay; the main thread sampled inside `zend_fetch_debug_backtrace` via PCNTL dispatch in a Fiber. Removed that approach entirely. A normal app has no signal handler, timer, extra thread or profiler dependency. An optional host-only module built with the matching `php-config` uses Zend Observer function boundaries in a dedicated NTS development CLI. No bundled PHP rebuild, persistent installation or JIT requirement. It reads `CLOCK_THREAD_CPUTIME_ID` before entering and when leaving user functions, attributing an entry observation to the caller. It restarts the interval on Fiber switches. Keep at most 128 observations, the last 16 user frames each, no argument values, paths only by opt-in. PHP emits sanitized records at normal termination. Samples at least 1 ms of thread CPU apart are biased towards boundaries: a long native call or a loop without calls can leave a large gap. Rank samples, not invented durations.

macOS CLI PHP 8.6.1: `tests/replay-cpu.php` localized repeated work to `subtotal` → `calculate` (line 12), with the same checksum 5446773717 after `--reuse`. Five alternating runs, JIT off, median process user + system CPU including launch: 329.70 → 46.45 ms **without** the probe, 348.48 → 52.77 ms with it. A separate JIT-on run also identified `calculate`. In a temporary LogView copy the number column did extra CPU work in `Log::renderIdentifier`. It ranked first in both themes (69 and 63 of 128 leaves) at `logview/main.php:22`, under `TableColumn::cell` and its closure. Ten state and pixel checkpoints matched both between normal and instrumented runs and between instrumented clean and injected runs. These are local observations, not an overhead guarantee for other workloads.

## Logical HTTP request traces

Instrument `Http::send` once, passing a request-local tracker to `Net\PhpHttp` or the curl callbacks, never using a global current request across Fiber suspension. The PHP client returns the final head after following redirects. Curl can report multiple status lines, so restart the response measurements there, and timestamp the first blank header line, not a trailer. Count nonempty body chunks even for downloads whose returned body is empty. Measure through the synchronous return to `Http::send`, including scheduling and application callbacks. The cap and footer count starts, not finishes: if a task is still waiting at quit, the missing sequence invalidates the report. A session-local keyed digest in memory maps exact initial URLs to the first sequence. Neither digest, key nor URL is emitted. Optional source lookup uses an argument-free bounded backtrace. No modification to the synced network libraries.

On macOS, `tests/replay-http.php` gave ten requests each over PHP and curl, including a redirect, HEAD, file download, HTTP 404, cancellation and two exceptions. A separate native `App::go` loopback control delayed one response head 240 ms and another first chunk 140 ms. Three concurrent calls completed 3, 2, 1; a fourth repeated the gzip request. Both reports restored 1, 2, 3, 4 and counted 64,400 decoded bytes per gzip response. Reusing the earlier result in the test removed the repeated GET on both transports with the same result lengths. Only this test changed reuse policy. Not a measurement of external network latency.

## Post-GC memory checkpoints

To test retention compare like states, not the difference between a loaded page and an empty one. `MYPHP_MEMORY_TRACE` starts one bounded weak map before ready callbacks, not a per-frame heap scan. Track new `Computed` wrappers, distinct body closures, scopes, images and atlases. Reuse the 10-second MemoryWatch collection or collect explicitly outside drawing at an Automation checkpoint. Read resident RGBA sizes without decoding released pixels. Do not buffer the records in Logger's viewer: that would grow the very heap being measured. Counts exclude allocations before startup, and the map itself, code and ordinary log entries can affect PHP usage. Optional source ranking reflects **live definitions**, not references holding them. Session, sequence and footer checks are shared with frame profiling; a tracking overflow also invalidates a memory report.

macOS `tests/replay-macos.php --grid`: six mounted/closed pairs, 37 → 1 scopes (root remains), one shared builder, one cached image, 20 MiB across the glyph and image atlases. First to last close: PHP heap +112 bytes, resident image delta 0. In a temporary copy, retaining one `Computed` with a fresh 256×256 RGBA image at each close produced identical grid assertions but five more wrappers, builders and images **between closes one and six**, +1,310,720 pixel bytes and +12,488 PHP bytes. The injected closure at line 73 had six live instances. Removing it restored the baseline. A separate macOS process answered two real Automation socket checkpoints and recorded one periodic sample before quit. With tracing off, five alternating runs of `tests/bench.php 60` against the parent gave median ms/frame 1.67 → 1.67 for widgets General, 0.36 → 0.36 for the Computed grid, 2.28 → 2.35 for the million-row table; not a device overhead guarantee.

## Phone frame capture

A host environment variable is not a phone launch configuration. Pass only the validated count and source opt-in to the debug packagers; the staged loader sets them before the entry is required, deriving its root on the target, including the writable iOS run copy. Keep the original entry basename for the `app.php` alias. Never persist a separate switch in Android's files directory: assets no longer present in a subsequent APK can survive an update. Diagnostic runs skip hot reload and use the launch console (`simctl launch --console` or `devicectl --console`) or the Android target PID, not a late simulator stream or another app's shared tag. On phones flush on first resignation as well as normal quit; process termination may never deliver quit. A footer ends the log reader, not the completeness check.

The [fixture](../tests/fixtures/frame-trace/main.php) produced eight complete iPhone 17 Simulator samples including startup. At `seq=3` the injected 30 ms sleep was attributed to the `Computed` builder at `main.php:16–21` (32.02 ms in 32.33 ms of build). A separate timing-only run ended on resignation at 13 of 120 without gaps. A normal simulator launch with the host variables set packaged the unchanged loader and logged no trace. ARM64 diagnostic, normal debug and release APKs passed signature, ZIP and 16 KB alignment checks; only the first configured tracing, release used the native app image. Simulated Android log lines are not real-device results. No changes to the PHP runtime or Embed ABI.

## Builder source attribution

`MYPHP_FRAME_VIEWS` is a separate opt-in because even relative filenames can be sensitive. Time the user closure at its actual invocation (after a memo miss), never the wrapper, cached placement or whole subtree. `ViewTrace` keeps scalar locations in a bounded weak cache. Subtract nested tracked calls and unwind in `finally`. Group by builder kind, returned view and source range across passes; bound the working set to 512 sites and log five per draw. `FrameProfile` validates the v2 extension against the build total and ranks peak per-draw costs, not sums of incomplete top lists. A v1 event cannot silently change a v2 session's coverage.

On macOS, two light/dark replays with `MYPHP_FRAME_TRACE=120` and the examples directory as source root used the same actions. In a temporary copy `usleep(1500)` in the log line cell builder changed neither the ten trees nor the ten pixel comparisons. Both draw-only logview groups led with `logview/view.php:44`, a `TableColumn` returning `Text` (17 calls in 38.59 ms and 18 in 40.32 ms at their peaks). Over a 16.67 ms example budget: 0/11 and 0/12 before, 8/8 and 8/8 after. Polling means draw counts differ. No claim about visible presentation. Six rotating rounds of the widgets capture protocol below measured 13.053 ms median on the preceding commit, 13.014 disabled, 13.368 with both traces, overlapping ranges. Median PHP heap after sampling: 30,762,568 / 30,783,016 / 30,860,080 bytes. Recheck performance with source tracing off.

## Native frame traces for agents

The [offline profiler](cli.md#myphp-profile) uses `FrameStats`' monotonic clock, not the animation clock or arrival time. Mark build and paint starts so setup and hit testing no longer inflate these phases; a paint-only pass must not reuse the preceding build count. A timestamp taken only at the renderer callback lost timed Metal draws. Instead queue a sample at the end of the window draw and fill `submitNs` only on callback. The process sequence distinguishes repaints with the same runtime frame number. Serialize outside drawing (after 16 records, at the configured limit, or on normal quit). A missing footer or sequence gap invalidates the report. Logger still runs on the main loop: a slow sink can perturb later draws. This is a short diagnostic, not continuous telemetry.

On macOS, `MYPHP_FRAME_TRACE=60 php tests/replay-macos.php` captured 36 draws across three processes (4 through the callback and 32 draw-only on this run). With `usleep(20000)` temporarily injected into the widgets root spacing expression, all three offscreen draws crossed a 16.67 ms example budget, with build the worst sample's largest phase, versus none of three before. A production-mode run emitted no events. Six rotating rounds of the widgets example (480×500, five warmups, 48 timed `AppDriver::capture` calls, yielding every eight) measured median elapsed ms/capture for v2.2.3 / tracing off / tracing on of 12.280 / 12.036 / 12.078, ranges 10.910–14.969 / 10.917–15.715 / 10.922–20.606. Median PHP heap after sampling: 30,746,336 / 30,764,872 / 30,809,568 bytes. Includes PNG encoding, readback and scheduling; overlapping ranges don't establish an overhead bound. Not visible presentation, GPU or phone measurements.

## Text input in an alert

The actions builder used to assume every element was a Button. Partition TextField and SecureField views from buttons before localization so button indices and cancel callbacks remain stable. Render the fields in the existing blocking overlay with their own bindings, traits and ordinary field identities. Opening focuses the first enabled input instead of the default button. Submit uses the last non-cancel button unless a field handles its own submit. The keyboard initially came up against the action row; pad the full-window scrim's content by the keyboard inset to center the panel in the remaining space without exposing underlying controls.

## Rounded containment and retained control hits

A rounded clip may replace the outer mask only when contained. For each corner, subtract the inner radius from the outer radius and test the inner center against the reduced quarter circle, after checking the straight edges. The same rule works for a square inner corner. Retained menus need their interaction bit at record time, when menuNodes exists, not when the builder completes. Text fields associate only their explicit padding and frames with their existing edit node; reusing every focusTo link also captured token removal and form labels in testing. Both focus paths prefer the topmost field over a background keeper, while release still decides a deferred touch and caret layout remains in the field.

## Interactive page turns

The old paged TabView built only the selection and ran a 30-point test on release. Instead a stationary clipped viewport declares a horizontal drag axis, so phone windows can give vertical moves to a scroll view. PageTurn tracks position in page widths from DragTrack, projects release velocity toward the exposed neighbor and uses MotionChannel to settle without crossing the target. Keep the selected page in flow and place just its visible neighbor alongside, with the same key before and after selection; dots stay outside. Record draggable nodes as interactive when collecting retained subtrees, including dotless pagers. A photo at minimum zoom no longer claims a pan it cannot use.

## Fitted images in columns

A resizable fit image gives up its intrinsic width and height. The previous flex pass resolved its height from the offered width only *inside* its parent, after a centered stack had already been placed as if the image were zero high. Mark the image and its auto-height column ancestors during measurement. At the actual cross width, replace each marked child's measured contribution with the proposed aspect height before the parent distributes space. The image can shrink when a bounded column runs out of height; ordinary text, fixed siblings and unbounded scroll content retain their existing rules. The painter still handles proportional letterboxing. In the atlas regression, the first image page is local page zero, not necessarily global texture slice zero: a prior canvas may have that slice.

## Pinches from the phone launchers

A UIKit pinch recognizer attached to the Metal surface receives both fingers while UIKit cancels the original single-touch path. Android's ScaleGestureDetector gets the surface stream, without stylus or quick scale. The second pointer cancels the primary press; keep suppressing raw events until the next down, including a last finger lifting after the detector has ended. Cancel an interrupted pull rather than releasing it. The launchers queue factors and sample times, not PHP callbacks. iOS uses the float before the aligned touch timestamp and Android aliases the configuration scale field on a new event type. Runtime captures local centers on the initial hit chain, multiplies successive deltas and delivers samples on the first build pass only. A gesture's recognition threshold lives across builds; a zoom container applies each factor around the captured point. The Apple SDK exposes a continuous start anchor; MyPHP's named UnitPoint cases cannot represent that, so use the actual local startLocation. Repackage both hosts; the PHP binaries are unchanged.

## Pull-to-refresh with retained rows

`refreshIndicator()` used to append a translation to each in-flow child on every build. A closure row kept by `reactiveMemo()` thus drifted even while the finger stood still, and hiding the spinner left the accumulated transform intact. Store the current rubber-band or animated distance on the scroll state instead. Flex layout adds it once to the content origin for both ordinary and virtualized scrolling, leaving absolute overlays, measured extents, scroll anchors and each row's own transform alone. Clear the distance when the indicator closes or the modifier is removed. `refresh_test` checks displayed positions across frames and verifies that the same node survives.

## Visual and performance regression evidence

**P1-08b.** [Replay](../tests/replay-macos.php) freezes the widgets date and frame clock, but waits for real file polling. Capture and inspect the same frame after the matching action, including while the window is occluded. [The comparison](../tests/RegressionReport.php) resolves numeric focus and parent IDs locally before comparing key/label occurrences. Only equivalent environments compare geometry and decoded pixels. A changed PNG encoding alone is not a visual failure. A temporary edit of the toolbar gap from 4 to 8 points moved `label:Italic#1` from x=81.19 to 85.19 at `light-widgets-open`; the diff mask contained 8,332 changed pixels. Conversely, release `v2.1.0` had missing glyphs in timed Metal captures even with all element trees matching. A pixel-only difference has no fabricated element ID.

**P1-08c.** [The runner](../tests/regression.php) exports a trusted local revision with Git, reuses the current test workload and fingerprints the worktree. The comparison does not replace the engine or add fake counters to older revisions. Only report work deltas for counts present and stable on both sides. Nine alternating pairs on identical sources had overlapping observed ranges for all six steps. In a temporary copy, a 6 ms sleep inside the measured color step separated its entire range from the control (seven pairs; medians 0.58 and 9.68 ms, including scheduling). This proves sensitivity to that injected delay, not a timing threshold. All six time ranges overlapped against `v2.1.0` too, despite the reduction from three text measures to one for color.

## Measured scroll anchors and text work

**P2-02a.** A plain foreground modifier sent `Layout::restyle` through two identical `TextMetrics::measure` calls after the view already measured the string. Apply ink and decorations first and compare the effective font size and font bits before measuring again. In the expanded six-frame [benchmark](../tests/bench.php), headless `textMeasures` for equal/color/wrap changed from 0/3/4 to 0/1/2. This saves redundant metric calls, not the entire layout pass. Backing scale participates in the headless context and repaint key as it does in a window; logical zoom changes wrapping, backing scale alone does not change the hit box.

**P2-02b.** Seed 4819 exposed a 29-point jump at frame 19 with keyed rows and a 9-point jump at frame 7 with `keepOffset`. `scrollBy` crossed a row using yesterday's height, before this frame knew a row had moved or grown. For nearby movement let layout count from the known anchor using measured heights, then normalize to the actual first visible row at recording, after wrapping. Otherwise that stale index can move the next frame too. Far jumps still use estimates; an explicit jump away from the tail overrides `followEnd`. The [test](../tests/list_behaviour_test.php) checks actual bounds on each frame rather than accepting a correction one frame later.

**P1-07a / P2-09.** A timeline can subscribe to state but never enter the memo cache. Sweeping only expired memos left its scope alive and able to request frames after removal. Also sweep scopes with neither a recorded rectangle nor a retained memo. The [native grid probe](../tests/grid-cycles-macos.php) counts live scopes by weak key, not total heap allocations. It uses a shared local JPEG, counts allocated image atlas pages separately, then measures presentations and reactive invalidations without forcing captures during the idle sample. An occluded window cannot establish foreground wakeup rates.

## Frame replay and inspection (P1-08a, P1-06a, P1-05a)

The two clocks used to disagree: the test timestamp drove motion channels but scroll glide used elapsed wall time. `Runtime` now takes the elapsed interval from the frame clock, including paint-only frames, with a nullable previous sample so zero is a valid start. [Replay](../tests/Replay.php) applies the same accessibility actions and log append to the fake-clock harness and to running macOS apps. Compare geometry and focus within the headless backend; on the Mac wait for semantic results, not identical coordinates or elapsed times. Occluded windows can report idle with a pending frame; the Mac runner then uses Automation's timed capture path.

[Scenario profiling](../tests/bench.php) attaches optional per-runtime counters at reactive rebuild, actual measurement (after the retained-node early return) and successful quad copy. Count work across all passes, not inferred changes in tree size. On the 60-row fixture the open/change/scroll sequence built 61/1/0 scopes. The Inspector holds pending dependency names by weak scope and a last-build reason by weak node; closing it clears both. Reuse of an ancestor means descendants were skipped, even when their own memo flags still describe a previous build. Neither mechanism retains the state values.

**Metal offscreen glyphs.** A timed capture showed the Inspector's headings but none of the newly selected properties. The element tree was correct and disabling partial rendering did not help. The offscreen draw populated the CPU atlases without the presentation path's dirty-row uploads. Both draws now call `uploadAtlases()` before encoding; reading back the last presented frame does not build another one. Verified the same timed capture showed both `scope: reused` and `last build: changed: left`.

## Current framework identity

Keep the project's own name in source-facing documentation, examples, CLI output and diagnostics. `App::use()` reserves only `myphp`; a valid ordinary plugin name has no historical restriction. The shader compiler's internal-symbol conflict message uses MyPHP, including the exact expected diagnostic in its compressed oracle. The branding test checks tracked files and shader fixtures, while leaving legal attribution intact.

## Composer SDK and built apps (SDK-DIST)

`export-ignore` controls distribution, not privacy. A Git archive now keeps the full tests, examples, public guides and `AGENTS.md`; only `.github` and the six internal engineering records are omitted. Check staged Git blobs with `php scripts/check-privacy.php` before committing. It flags common credential files, key and token signatures, home paths and private IPv4 addresses without logging matched data. It does not replace review, detect every secret or erase history.

A global SDK and a project-local Composer SDK both build against one bundled framework. Removing the nested SDK from `vendor/owner888/myphp` used to break Composer's eager `autoload.files` require before `boot.php` reached the bundled autoloader. Package just `bin/composer-entry.php` at that required path, loading the existing desktop `myphp/src/autoload.php` or phone `src/autoload.php`. The desktop copy, phone debug copy, hot sync and release image use the same entry. No Composer-generated metadata is rewritten. The original harness-only fix below describes the first response to #3.

## Shipping the headless test harness (CLI-3)

The native and 3D starters both require `$MYPHP_HOME/tests/Headless.php`. A checkout contains it, but `export-ignore` on `/tests` pruned the entire directory before Git could consider any exception. Exclude `/tests/*` instead and clear `export-ignore` for the harness alone. This preserves the path expected by existing apps without shipping the framework suite or fixtures. CI runs both starter tests with the archived CLI so checkout-only files cannot mask a packaging regression.

## UI, images and developer tools (UI-201)

`--no-jit` overrides the PHP directive in the desktop child only, including the dev launcher fingerprint. `--delay` measures from window setup, skips idle and web settling, and draws the requested Mac window offscreen rather than reading a stale ring slot on a locked screen. It cannot rescue PHP already hung in the first draw. Phone packaging and live sync check the destination before writing into the shared source tree. Android reports the mobile family before it can distinguish a tablet; desktop classification has no display dependency.

AsyncImage shares only successful decodes and pending transfers. An identity-local request holds the error and a bounded retry timer. Weak listeners per transfer wake every subscribed window without retaining the tree; a changed URL or stale retry token cannot overwrite a replacement. The new phase overload is distinguished by its type hint, or a named `phase` argument. The lazy stack consumes the same floating inset as an eager scroll and appends a noninteractive spacer. Sheet clipping follows the panel radii. Frames around shapes and images carry their shadow outline or forward grayscale to the actual pixels; rectangular clipping leaves prior radii in place. A vertical text field paints its own line-height box before padding. A touch switch reverses placement without reversing its on/off direction. Tab lift transforms the hit target with the artwork.

The glyph atlas shares the existing gradient path-mask encoding. One gradient origin spans all glyphs. StrokeStyle is applied to a clone, so another draw cannot inherit dashes or caps. Letter spacing goes through native shaping, line gaps enter the layout cache key, and truncated labels with an explicit minimum factor are reshaped at bounded candidate sizes. Markdown uses baseline boxes for fractions, indices, radicals and operators. Native rendering never executes TeX or expands macros. The bounded parser declines unknown, incomplete or excessively nested expressions, leaving readable source. Explicit math closures still take priority. The view opts into dollar math without changing the raw parser’s default flags.

## Integrating WebKit with the 2.x launcher

The isolated WebKit branch predates the phone media and headless task hosts. Keep CoreLocation alongside BackgroundTasks and the media frameworks, and keep the extended photo-picker arguments in the FFI declaration. The simulator test host includes the real launcher, so it too links the media frameworks and supplies a paused offscreen MTKView before starting Embed. Otherwise its foreground whenReady fixture waits forever, as it should on a background-only launch. A download may inherit the previous test's byte count until the first transfer event; the range assertion must observe a new token as well as the checkpoint size.

## Tint and alignment of progress indicators

Both indeterminate ProgressView variants pass the inherited tint and resolved alpha to the existing spinner painter, preserving the muted default. A SwiftUI frame is an alignment box, not a scaling transform. A native macOS SwiftUI Layout probe measured the same 32 pt indicator in 8 and 60 pt frames and placed the small one at −12 pt vertically. The flex algorithm clamped negative spare room to zero on its main axis only, so our indicator overflowed downwards. Frame wrappers now use signed room for alignment like the cross axis; automatic margins and ordinary stacks still use only positive spare space.

## Scroll anchors and touch refresh

An ordinary vertical scroll view checks whether it was at its end before rebuilding. An explicit position overrides following. The node carries the target (INF for bottom) through each layout and wrap pass, so clamping never uses the previous extent. A lazy stack instead resolves the target after syncing its count and before choosing the visible rows. Both scroll states now share pull and release tracking. Momentum scrolls content but can neither start a pull nor undo release; desktop elastic scrolling is separate. The built rows move under a local absolute indicator, which consumes no row index. The refresh action runs once in a Fiber and clears its flag in finally.

## Android inline object advances

Correcting the placeholder advance in Text\System is too late to move the following run or change a chosen break. AndroidTextEngine now positions one non-drawing box per object rune before its single-span fast path, advancing by the declared width in both measurement and final shaping. U+FFFC permits a break on either side; height, depth and baseline shift still belong to Text\System.

## Android fallback glyph identity

Glyph IDs are local to the font returned by `TextRunShaper`. A style/glyph map (including a style-zero alias) let a later shape replace the font of a queued glyph. `PhoneText` now retains the actual Android `Font` and requested weight, issuing a stable signed handle per face, negative for color. Both PHP paths use the same face/size/style registry and the existing atlas keys; no ID ranges can collide. Rich runs apply span weights and sizes both for line breaking and final positioning. The launcher reads the resolved SFNT or TTC face's variation and color tables once per weight, preserves non-weight axes, and synthesizes bold for static regular fallback. The input uses JNI `NewString` with explicit UTF-16 length, not modified UTF-8. Rasterization packs padded rows and hands premultiplied RGBA to the image atlas or coverage to the mask atlas. JNI reports required capacity rather than truncating, and PHP checks the returned size before passing rows to either atlas. The bridge ships in the app launcher, not the PHP Runtime.

## Markdown horizontal blocks

A scroll row normally reports only padding along the scroll axis. In a fit-content Markdown stack this gave a table the width of the neighboring paragraph (zero when alone). Opt the Markdown rows into `fitScrollWidth`: contribute the measured content to the preferred width, keep the scroll minimum small and distribute only positive free space to automatic margins. A built-in display formula asks for the available line, not just its own width. Other scrollers keep their existing sizing and positioning.

## Markdown paragraph width

Using the previous parent width to break Markdown lines formed a feedback loop in a fit-content stack. A full reply initially wrapped against the window and set an oversized minimum; a growing reply inherited its first few characters as the next width. The Markdown column now allows shrinking, and paragraphs and opt-in wrapped code use the current layout's wrap pass, including single long tokens. A short reply still measures to its text. Explicit `noWrap` and sideways scrolling for ordinary code remain unchanged.

## HTTP/1.1 reading time

A four-second idle pool worked for bursts but expired between screens. `scripts/sync-net.php` sets a 90-second fallback only on the MyPHP import, with a guard against a changed source default. The standalone packages keep their own defaults. Leave server hints, stale-socket checks, the per-origin cap, HTTP/2 and request timeouts alone. This is a reuse deadline, not a timer waking the app to prune sockets. `tests/http_keepalive_test.php` uses a persistent loopback server and ages the actual entries rather than sleeping through the test.

## Slider editing and spinner insets

A slider owns `Runtime::$sliding`, not a drag gesture record. Reading that state alone still misses a tap between frames. Count accepted track presses by node, consume them once across rebuild passes and reconcile the last hold against `sliding()` after writing the binding. This also ends the edit on cancellation. A spinner's fixed size describes its spokes: measuring only `max(size, padding)` leaves no content area for large insets. Add padding in measurement and paint the shorter dimension of the inset box about its own center.

## System-scheduled launches (P0-03b.1)

The original iOS startup waited for a scene. That misses `BGTaskScheduler` registration's `didFinishLaunching` deadline and a background launch may never connect a scene. A nonempty `BGTaskSchedulerPermittedIdentifiers` opts into synchronous Embed bootstrap in the delegate, before it returns. `App::run()` installs the same loop, but `whenReady` waits for the Metal view. A later scene wakes the host instead of starting PHP twice. Without declared jobs startup stays scene-driven. PHP registers before `App::run()`; the launcher also checks the registration window and allowed list. The OS retains pending requests, not PHP closures. Each delivery gets a distinct process-local token, including when a running job resubmits its identifier. Main-queue launch and expiration use dedicated PhoneHost turns (`-4` and `-5`); even an off-queue expiration never enters PHP directly. Completion removes both registry entries and clears the handler to break capture cycles. Expiration fails an outstanding delivery, but cannot preempt a synchronous callback or revoke a suspended Fiber's I/O. Keep application checkpoints durable and idempotent.

## Short execution time (P0-03a)

The launcher's existing assertion covers synchronous resign-active listeners only. `UIApplication::shared()` now also lets a task request its own time before an asynchronous save. The PHP registry owns handlers and monotonic identifiers, not the suspended Fiber. The iOS launcher maps each token to a UIKit assertion, independent of the resign generation. Its expiration enters the same guarded Embed turn with socket argument `-3` and token in place of frame time, never running unrelated timers, sockets or rendering; if PHP is already busy it defers the callback and still releases the assertion before returning to UIKit. Explicit end, automatic cleanup after expiry and native shutdown tolerate duplicate notifications. Android reports `onStop` separately from `onPause` (permission sheets and PiP); desktop uses existing power notifications instead of window focus. Neither asks for a screen lock, worker thread or indefinite execution. Stopping the operation and saving durable state are the caller's responsibility. No persistent scheduler is implied.

## Linux ARM64 micro baseline (P0-02b.1)

A native Zig target can compile PHP for the CI host's optional CPU features. An ARM64 Linux micro then faulted on an SVE `index` in `_zend_hash_init` before even an interpreter script ran. This was independent of FFI, Go and the glibc version. Use `aarch64-linux-gnu.2.17` with `-mcpu=baseline` for every StaticPHP package in a new `-armv8a` build directory. Guard the micro source against SVE and LSE compilation and register `MYPHP_MICRO_LINUX_ARMV8A_V1` independently of JIT. The release probe checks it at runtime; host and foreign caches check it before executing or embedding managed binaries, including with JIT off. A marker identifies this build policy, not a CPU test or proof for arbitrary user libraries. Verify on non-SVE hardware too. Only the Linux ARM64 micro needs recompilation; repackage existing apps after replacing it.

## App library packaging (P0-02a)

Keep a single, small C ABI across platforms. The generated binding resolves a bare stem through the desktop bundle, the Android linker or iOS process exports. Do not search a packaged desktop app's working directory for project resources. Desktop staging previously also copied the phone binaries into its app tree; skip the reserved phone input directories, not every directory named `lib`. Android validates the app ELF load segments independently of ZIP alignment and rejects collisions before copying. iOS `-force_load` pulls unreferenced archive members in for FFI; use separate SDK folders because ARM64 does not distinguish device from simulator. Preserve the `myphp_ext_*` export pattern under dead stripping. The probe keeps the borrowed PHP callback in C, calls Go with integers only and delivers the result on the original native stack after Go returns. Windows pins the DLL until process exit because a released FFI handle cannot shut down an embedded Go runtime. No hooks invoke Go during app builds, no embedded runtime changes, and no permission for background calls into PHP.

## Hardware capabilities and presentation (P0-01f)

`VTIsHardwareDecodeSupported` takes the SDK's 32-bit CMVideoCodecType. Use VideoToolbox directly on Apple (supplemental registration on Mac only), query only Android's regular hardware decoders, and check FFmpeg's decoder configuration together with a real D3D11VA or VA-API device on desktop. A capability never selects a decoder or establishes HDR output. Android checks only an ambiguous local Matroska/WebM audio-only result when a backup is configured, using a descriptor on the shared pool; a missing video track or explicit native decode failure can then trigger source recovery. Never open an authenticated URL a second time to probe it. PiP requires an attached surface, macOS guards the 14.4 layer selector and retries panel discovery without retaining a retired player. Keep Apple HDR samples and Android's direct SurfaceView path intact.

## Android media selection (P0-01e)

Android reports timed text separately from subtitle samples. Include supported WebVTT/SubRip subtitle tracks in the legible group without interpreting binary caption packets as UTF-8. Route timed text and selected subtitle samples through one caption state. Extract plain text from cue payloads, confirm overlap and expiry on the media clock, and use the earlier of cue and boundary deadlines on the existing main handler. Clear obsolete captions on seek, deselection and completion. Verify audio selection against MediaPlayer before publishing it: the Android SDK only guarantees audio selection in Prepared.

## Same-item source recovery (P0-01d)

Fallback is an explicit MyPHP extension, not an AVFoundation initializer label. Consume a bounded list of independent assets on failure, not on end or stall. Advance the attachment and engine generations, retire callbacks and PiP, reset metadata and selection handles, and open on a subsequent loop turn so a failed decoder never recursively opens another. The desktop error must precede the decoder's own pause or play intent is lost. Restore finite time, preserving a queued seek across preparation failures; only phones with another candidate need a periodic recovery checkpoint. Match explicit selections against the new groups, never old indexes. Queue identity, user observers and loop replicas survive; app removal cancels the pending load.

## Android scoped HLS (P0-01c.2)

A seekable MediaDataSource cannot supply the child URLs MediaPlayer opens for HLS. For assets with explicit cookies only, detect HLS by extension, HTTP type or signature, and provide a per-player loopback playlist. Require the existing network policy to allow loopback; never relax it implicitly. Bind an ephemeral port on IPv4 loopback only. Opaque random routes refer exclusively to resources discovered in a playlist. Ignore local headers except validated byte ranges, resolve relative links against the final URL, rematch credentials per upstream request and reject HTTPS downgrades. The listener accepts asynchronously; bounded requests use the shared pool. Stream binary bodies without assembling the film or entering PHP. Keep the current and previous live windows and close local channels before releasing MediaPlayer. Unsupported playlist features fail rather than retry without credentials. The native player, not the adapter, selects variants and processes media. This supersedes the direct-only limit below.

## Android direct file cookies (P0-01c.1)

`MediaPlayer` stays the only Android playback engine. Its cookie overload changes the process cookie store, so network assets with explicit cookies use `MediaDataSource` instead. Android's `HttpEngine.openConnection` does not use the default CookieHandler. Share the system engine without a disk cache, never credentials. Rematch host, path, Secure and expiry at every range and redirect, enforce network security policy, and reject HTTPS downgrades. The first 256 KiB range establishes the length before `setDataSource`; bounded reads use the common pool, never the UI or a PHP callback. Closing cancels the waiting decoder before release; an in-flight transfer may finish into its private block, never the caller's buffer. A distinct bridge command prevents older launchers from silently ignoring credentials. System HTTP requires API 34 or S extension 7. HLS needs separate requests for its resources and cannot use this file interface; reject scoped HLS, keep ordinary HLS on the original URL path.

## Scoped playback cookies (P0-01b)

A raw Cookie header can follow an HLS reference outside the intended scope. Snapshot the existing `Cookie` values when constructing the asset, validate the transfer representation, and give each desktop range, playlist, reload, rendition, map, key and segment its own libcurl handle with Netscape-format cookies. `CURLOPT_COOKIELIST` lets libcurl rematch even within a redirect chain. Do not pass credentials to page extractors. iOS passes `NSHTTPCookie` objects via `AVURLAssetHTTPCookiesKey` without changing the shared jar. Android MediaPlayer's public cookie overload delegates to `MediaHTTPService`, which inserts the supplied list into the default `CookieManager`. Reject this option there before contacting the server until a backend can provide real isolation.

## Per-asset HTTP User-Agent (P0-01a)

A URL alone lost request identity between `AVPlayerItem` and the decoder. Validate the public Apple option before scheduling any work and keep the value immutable on the asset. Direct desktop reads use the existing `HttpBytes` and `Hls` header paths, not the desktop window's mutable preference or a page extractor. iOS 16+ builds the native asset with the documented key. Android's `setDataSource(String, Map)` exists in source but failed SDK compilation because it is hidden; use the public context/URI/map overload. A User-Agent is not a credential. Arbitrary headers are not an equivalent substitute for scoped authentication across redirects and nested playlists.

## Player presentation, clocks and queues (AVPLAYER-ADVANCED)

AVFoundation registers real boundary tokens. Android posts only the next deadline on the activity Looper and confirms position against MediaPlayer, resetting on a seek and cancelling on stall, pause, failure and close. The PHP peer dispatches by both peer and token so removed observers cannot receive delayed events. Desktop binds to the decoder's crossing clock. A notification uses the current item's attachment generation, not a URL. `onReceive` scopes the latest filter and callback to a view lifetime, with a weak observer in the center. Deliver natural completion before advancing the queue, checking again that a callback did not replace the item. The queue owns pending items exclusively. The looper rotates three replicas sharing one asset; it does not preload three decoders or promise gapless output.

One stable inline anchor keeps view lifetime while the surface moves into a root modal. Standard phone full screen hands controls to AVKit or MediaController; custom content preserves the native output below Metal/EGL and moves only one view into the window's bounds. Android PiP requires manifest opt-in, temporarily isolates the video's surface and exempts only its player from the activity pause. iOS checks the app's audio background mode and system capability. On macOS the PiP delegate lookup must not retain the controller that unregisters itself on release. Audio-session holds are independent of automatic playback references and never supersede live input. Source metadata comes from preparation, and selectable groups belong to one output. iOS loads the group asynchronously; Android reports system audio and timed text; desktop text cues subscribe to the existing decoder clock only while selected.

## One playback timeline (AVPLAYER)

Keep SwiftUI's `VideoPlayer(player:videoOverlay:)` separate from `AVPlayer` and its current `AVPlayerItem`. Only `AVPlayer` or null may be passed to the view. `Media\DesktopPlayback` and `Native\PhonePlayback` are internal peers. The full desktop `AVPlayerViewController` installs its preloaded item in the same timeline and renders VideoPlayer with its bar hidden. Decoder events and exact desktop boundary observers detach on replacement, with boundary tokens rebound to the new clock. Embedded players open only the selected file; the desktop window alone discovers subtitle sidecars. Network audio uses AVPlayer, while local mixer voices take a decoder or local file in `Audio::newPlayer`. Preparation runs in the host's task when ready, JNI commands on the main stack. A generation per replacement rejects stale loads, errors and timer replies. Ownership is weak from the item and from the native event callbacks. Changing the item does not carry a pending seek to the next timeline. Duration can be indefinite. Property hooks wake views for metadata, buffering, errors and playback; the visible scrubber owns a removable time observer instead of asking a native position every frame. There is no polling timer while paused or when no one subscribes.

On iOS, place the video below the existing transparent Metal view and defer just its overlay subtree to that pass. A ZStack alone previously hid the controls behind the video. On Android, use the existing EGL alpha channel with an RGBA holder at media-overlay order, the decoder surface below, and the display list's video hole to clip it. The app's buttons receive touches in inline mode; native controls are full-screen only. Clear the EGL content for native full screen and redraw on return. Desktop keeps the renderer placement or frame path. None of these sends decoded video through the control bridge.

## Native mobile HDR (PHONE-HDR)

Send the original stream to the native player. AVPlayer already carries Dolby Vision samples and opts into HDR on its inline layer: a baseline run reported `high`, while explicitly assigning `automatic` changed it to `automatic`. Leave the inline layer alone. Keep per-frame metadata enabled and request high range only on the AVKit controller (iOS 26+). Do not change the Metal UI or reinterpret the transfer function. Android's TextureView can tone-map to SDR. The initial implementation used a clipped texture while partially visible, because a parent clip alone cannot reliably crop a second surface. The shared player now clips through the EGL layer instead, keeping the direct SurfaceHolder path even during a scroll. The player, timeline and audio focus outlive output changes.

`AVPlayer::availableHDRModes()` is an on-demand capability query before or during playback, not a stream classifier. It does not start the event drain. On Apple, gate the mode mask with current eligibility; the older mask is still the public per-format query. On Android, report the active display's types, not the profiles of an assumed decoder. An HDR display, RPU presence, playback progress or the HLG base of a Profile 8.4 stream alone cannot demonstrate Dolby Vision output. Repackage the launchers; the embedded PHP binaries did not change.

## Back requests, playback sessions and photo output (PHONE-220)

`navigationBarBackButtonHidden` recorded a wrapper that no renderer consumed. Read the active route's preferences after building its page, requesting a new bar pass only when the hidden flag changes. The entry keeps flags, never a callback retaining the app. A user Back from the bar, a committed edge gesture, a history control or the key path is delivered to the current page in a task. While the handler waits, additional requests are consumed. Direct history operations remain independent, so accepting a confirmation can pop once. Without a handler the root leaves Android Back to its existing host chain.

The default iOS session followed the ringer. Acquire `Playback` when starting AVPlayer or the audio queue, including playback through native controls. Track simultaneous outputs, let active capture use `PlayAndRecord`, and restore playback or the previous category, mode and options when the last corresponding user stops. Do not activate a session merely for app launch or a paused URL.

Photo compression is opt-in for image-only dialogs. Pass the same longest-side and quality arguments through the PHP, launcher and Android JNI signatures. Decode at target size from the provider with orientation applied (ImageIO thumbnail or ImageDecoder); finish the JPEG through the camera encoder. Process one selection at a time, keep ordered, unique output paths and delete partial output on failure. The iOS provider URL expires at callback return. Android uses the shared pool and posts results on the main thread. No additional permission or PHP binary change; both launchers require repackaging.

## Raised tab action artwork (UI-219-03)

TabAction shared the selectable prominent tab's fixed 24-point icon inside a 48-point accent disk. The bottom bar now receives the requested icon size for both symbol rasterization and layout and a separate disk flag. Default to no disk for actions, not for selectable tabs. Center a raised target of at least 48 points in the fixed bar, growing it with the art so the protruding edge remains tappable without pushing neighboring tabs around. Tablet bar and sidebar metrics are unchanged.

## Declarative presentation and text regressions (UI-219-02)

Fast text passed only node alpha to the glyph painter. Compose the local or inherited foreground alpha with node alpha before drawing glyphs, decorations or numeric transitions; the display list separately composes view opacity. The rich one-line transition calls the same painter.

A cover expressed as a large detent was clamped below the status bar and became a centered page sheet on tablets. Give it the window bounds and no sheet chrome. Declarative sheets let content own padding, with a handle over custom content; keep keyboard and detent clearance separate from margins and retain the engine helper's inset default.

Vertical fields chose the boxed textarea before testing the plain style. Measure wrapping and reserved lines without those insets for plain fields. Plain text editors use the unstyled area builders for both strings and buffers.

The router keeps local state in history, not appearances. End the lifecycle of a removed page or one rendered inert for a slide; ignore inert previews so cancelled swipes do not start tasks. Key the navigation content independently of the title bar whose presence is learned during a build.

Markdown paragraphs snapshot the parent style during construction. Pass the declarative environment to built-in adapters that need it, without changing user Representable callback arguments. Apply weight before building children and resolve size before caching spans. Explicit heading and strong weights still win.

## Test the timer snapshot separately from its budget (RUN-LOOP-04)

The v1.219.0 release runner saw only `first` where the test expected `first, third`. A five-millisecond delay inside the first callback reproduced exactly that result, followed by `first, third, next, resumed` at the next wake. Production correctly yielded. For the cancellation and exception-isolation assertions give the snapshot a nonbinding budget with headroom for the monotonic clock and drain the notification continuations. Keep the independent zero-budget tests of yielding, rearming, cancellation and FIFO. Do not increase the production frame slice for a test.

## Mobile media, capture, bars and app code (PHONE-MEDIA-01)

The phone backend receives frame and clip, not pixel buffers across FFI. The system owns the network, decoding and playback clock. Each open gets a new ID; queued results cannot address a later lesson. In the first simulator trial, MP4 finished but the next video-only HLS stayed at the seek time, despite receipt of every segment. The controller had been replaced without a view change: AVPlayer's new layer was never attached. Explicitly invalidate the window on open, including reopen, and start preroll without waiting for a seek completion. Full screen requests landscape and restores the old orientation or policy; the OS can refuse.

Camera, permission and file-recording replies share a small control queue. Native producers marshal back to the UI queue, signal the existing host, and the waiting task resumes only through `RunLoop::await`. A camera result is a temporary file, not a frame-sized string. The Android camera provider exposes only one random, revocable output URI. Re-encode off the UI thread on the system pool. PCM capture is separate from AAC file capture: Android reads AAudio with timeout zero, iOS uses the existing main-run-loop AudioQueue with an active recording session. The single microphone is exclusive. Only projects declaring microphone use may request it. HTTP exceptions are explicit per host, not a global cleartext opt-in.

Use a stack-sized background instead of repeating the gradient in bar coordinates. Skip the solid scroll-edge fade for that stack. A tab action is not a destination: reserve a normal slot, raise its face in place on phones, keep the original bitmap pixels and never mutate selection. On iOS build native app sources relative to the project rather than the entry file; Swift uses one module, all languages link into the launcher and export `myphp_ext_*` C ABI names past dead stripping. These are launcher and app changes, not a PHP Runtime change.

## Building the Quarry example (EXAMPLE-QUARRY-01)

`examples/quarry` reproduces a TablePlus-style dark database client and ran into engine behaviors worth keeping. (1) A vertical `ScrollView` takes its content's width across the scroll axis, so grid columns wider than the pane widen the whole window and push the fixed panes off-screen; a `GeometryReader` feeding those widths back does not converge either (it builds at the width some measurement pass proposed, e.g. 847 pt, while laid out at 689, and the rebuild does not settle — the rows render centered at the stale width). Fixed column widths summing to the default pane (753 pt at a 1344 pt window) align header and rows deterministically; `frame(minWidth: 0)` on a GeometryReader only removes its least width, it does not make the reader converge. Also: `array_map` over `array_column` keeps numeric keys — a width map keyed by column name must be built with an explicit loop, and the failure is silent (every cell falls back to natural width).

The other three the example hit at first were engine defects, fixed after the example was written. `preferredColorScheme(.dark)` seemed to make the window draw forever: its appearance KVO invalidates mid-build, and on a session reporting every window occluded (a locked screen) the engine holds that frame until some of the window shows — by design — while the automation's idle gate counted a held frame as work (UI-AUTO-01). Joined rich `Text` kept its full line width and overflowed the pane, widening frame after frame: a `wrapLast` rich node's minimum width was its whole wrapped line, so a column sized to its content overflowed the room, and its build-time wrap width knew no padding, so a stable window asked for a frame every frame (UI-RICH-01). `SearchField`'s `$prompt` was dropped before the engine (UI-SEARCH-01). With those, the example uses `preferredColorScheme(.dark)`, a joined bullet with an inline-code chip, and the sidebar's searchable prompt as it was drawn.

## Android first-frame splash (ANDROID-SPLASH-01)

The first Activity traversal is not the first EGL buffer. The old transparent background exposed the gap. Keep Android 12's system splash with an opaque window of the same color and the adaptive icon's `drawable` foreground. An Activity-local `OnPreDrawListener` vetoes drawing, not traversal: Android still dispatches the SurfaceView's own pre-draw listener and the Choreographer can deliver a frame. After a successful `eglSwapBuffers`, use the existing `Jni::callStatic` bridge once; reset the PHP flag when the surface dies because the Activity can be replaced without restarting PHP. A visible main WebView is the non-EGL path. The view's five-second timeout removes the veto and paints a temporary foreground over the SurfaceView's transparent hole; a late swap clears it. Cancel the timeout on release and destruction. This is not a watchdog for blocked UI-thread work and does not reduce initialization time.

## Desktop stream readiness and fair turns (RUN-LOOP-03)

`Net/StreamScheduler` replaces the phone-only adapter. `Native/StreamDescriptor` borrows a desktop stream through the current PHP frame's dynamic local (a direct zval from `zend_rebuild_symbol_table` and `zend_hash_str_find`, not an indirect compiled variable), `zend_fetch_resource2_ex` and the same cast as `stream_select`. PHP 8.4/8.5 export `_php_stream_cast`, 8.6 `php_stream_cast`. There are no Zend struct offsets, global resources, descriptor scans or helper threads. Darwin dispatch sources own close-on-exec duplicates until their cancellation handlers run; GLib watches the borrowed fd. Both report direction directly, including above FD_SETSIZE. Windows uses WSAAsyncSelect on its existing HWND; a Windows-only namespace adapter asks `proc_open` for a selectable socket pair for the resolver's stdout. Bare fd notifications are rechecked before delivery. A previously selected network scheduler is never migrated; missing desktop PHP exports and the preselected standalone loop retain the logged compatibility path.

A timer batch and deferred batch each get a quarter of a 120 Hz frame (about 2.08 ms), leaving half for input and drawing. This is a soft limit between callbacks, not preemption. Leave overdue timers in the heap so they can still be cancelled. Consume a deferred snapshot by index without copying the tail; its successors start only on a later turn. Ready Fibers beyond their slice are resumed through the same FIFO. GLib schedules overdue continuations at idle priority and Win32 gives input or paint a turn between posted batches. For 10,000 zero-delay counter callbacks, nine macOS trials gave median longest turn 32.35 ms unbounded vs 2.09 ms sliced (16 turns, total callback dispatch 32.45 ms). A single slow callback still needs to yield.

## Task failure, cancellation and phone I/O (RUN-LOOP-02)

With three ready waiters, the second throwing stranded the third outside the queue. Catch per callback and per resumed Fiber, not around the whole batch; native exceptions still go to the suspended caller first. The owner of a scheduled operation cancels the actual timer on replacement or teardown (window state, popover, mobile touch, audio and curl), not just an obsolete generation. View task state is keyed weakly by Fiber. A sleeper holding its own Fiber used to delay `finally` until GC even after cancellation: drop the local reference before suspending. Never throw into a third-party I/O continuation to cancel a view; the task can see the flag after completion. Eight batches of 100, 1,000 and 10,000 empty `App::after(0)` callbacks took median 0.34, 3.50 and 32.09 ms respectively to dispatch on macOS PHP 8.6. No arbitrary scheduling budget yet; a large batch can still span frames.

Use the network stack's `Scheduler` interface, not edits to its shared sources. Embed resolves live stream resources with `PHP_STREAM_AS_FD_FOR_SELECT` (never treat a resource number as its fd). The initial `Net/PhoneScheduler` (now `Net/StreamScheduler`) combines read/write interests, rechecks only the notified stream, and uses RunLoop for timeouts and deferred callbacks. The same mobile UI fd sources still serve libcurl. A preselected network loop stays in use with a warning; desktop PHP originally used nonblocking turns while watching streams, superseded by RUN-LOOP-03. With an identical 1.05 s loopback response after animations on iPhone 17 Simulator, the compatibility driver produced 423 host events vs 4 with socket readiness, 1,058 ms and no presentations in either run. These count PHP event entries, not CPU energy. An earlier measurement overlapped 10 animation frames. Android JNI now checks Zend's current vs main stack before `GetEnv`; a local FFI probe distinguished root and Fiber, not a test of ART.

## One scheduler for native UI (RUN-LOOP-01)

`src/RunLoop.php` does not own a thread or a second UI pump. AppKit, GTK, Win32, UIKit and Android deliver notifications. `later` drains a snapshot on the native stack. A min-heap of monotonic deadlines with sequence numbers orders timers; only the earliest wake is set, and an early/stale wake rechecks the deadline. Cancel drops the captured callback immediately. Cancelled records can sit behind the first live deadline; compact the heap when those records outnumber live ones. Cancelling 40,000 two-hour timers behind one one-minute timer retained 9,694,160 bytes before compaction and 160 bytes after in a local PHP allocator probe. `Window` replaces its delayed frame request on an intervening draw and cancels it on close; each renderer keeps its own display-clock handling. App `after`, button, menu, ready and page-load callbacks may suspend; an internal timer does not create a task just to resume another task. Native replies (including macOS sheets and WebView callbacks) wake suspended tasks after the callback returns. Only arbitrary time-dependent predicates use bounded-backoff timers; a standalone desktop test before launch can still drive a completion itself. Active UI code never calls a nested `step()` to wait. Retain a macOS panel across the suspension because a different autorelease pool reads its URLs, and transfer CEF startup readiness to a task before invoking application listeners. `Platform/PhoneHost` only adapts the Embed callback, OS frame and termination contract.

## Phone main-loop handoff (PHONE-LOOP-01)

This supersedes the older phone worker notes below. The two launchers used to hold `zend_eval_string` open on separate PHP workers, sleeping 4 ms on iOS or polling a second Looper with an 8 ms timeout on Android. A synchronous `step()` in a wait could enter a frame with a caller's stack still live. Keep one Embed request, not an open interpreter call: `App::run()` registers three handlers, bootstrap returns, and `Native/phone_embed.h` makes a fresh guarded call to `PhoneHost::turn()` on the OS UI thread. A negative result disarms the deadline (-1), ends the request (-2), or keeps an unchanged deadline (-3); a nonnegative result arms one timer. Android registers eventfd, timerfd and curl sockets with `ALooper_forThread`; Java WebView messages return to the UI queue first. UIKit main-queue events, dispatch sources and a paused-until-requested display link replace worker polling and synchronous main-queue dispatch. Only a display tick may present. The PHP transport now also receives socket notifications (RUN-LOOP-02). Dialogs suspend tasks; raw JNI needs the native stack, not just the right thread. Text failure is not a zero-ink glyph: discard the failed frame, retry once without a poisoned line cache. Complete a mobile close through `Window::closed()` before testing `shouldQuit`; calling quit recursively or ignoring native-only windows skipped termination. The diagnostic build only queries the existing stack. Launcher changes need app repackaging, not a new PHP Runtime.

## Project creation and a persistent development workflow

`myphp init` and `myphp create` already share the same implementation. Write `bin/template/common/` before the selected `native` or `3d` template, so README, AGENTS, ROADMAP, architecture and development log have a single maintained source rather than drifting copies. The project still starts in an empty directory, and no framework path or local agent skill copy is embedded. These documents are project-owned planning and evidence, not generated runtime state; initial verification remains unchecked. `tests/test_command_test.php` compares the generated files for both templates and the alias, runs the starter tests, and checks that recreating an existing project refuses to overwrite the roadmap or development log. See [project workflow](project-workflow.md).

The developer requested a compact feature/problem/cause/fix/verification comparison. `docs/development-log.md` is the searchable evidence index; roadmap remains the plan/acceptance record and architecture retains technical reasoning. Add the empty log scaffold to both templates and require updates in AGENTS and the app skill. Existing projects retain their history; no checks are pre-marked passed.

Ordinary desktop `myphp run` now passes the resolved MyPHP checkout as `MYPHP_HOME`, including an explicit project `framework` override, and returns the child PHP process's exit code. The old `passthru` call did neither; a scaffold without an inherited framework path could fail to boot yet report success to the shell. `desktop_run` checks both the default checkout and a pinned checkout with a nonzero exit. This is CLI-only and does not affect mobile or Chromium's LaunchServices path.

## Version-matched agent API knowledge

The bundled Skill keeps its platform and application rules, with a compact, generated `references/api/` catalogue read only when relevant. `scripts/generate-api-reference.php` reflects actual SDK declarations and extracts their source tokens (including references, defaults and parameter names); its normalized source/page hashes and CLI version make regeneration deterministic across checkout paths. CI runs `--check` so stale signatures cannot ship. Behavior is not inferred from declarations alone: `tests/skill_usage_test.php` runs the five snippets in `references/usage.md` against current native Headless interactions, including stale selection and finite-width-and-height Form sheet content. Earlier isolated AI experiments indicate reduced source lookup and cost, not guaranteed correctness. The disabled title-only Form Button bypassed `View::render()` in `ListView::row`; apply the row's own and inherited disabled environment before hit testing and executing the action, with regression checks for disabled, enabled and inherited states. Native platform verification remains separate from headless results.

The release gate also exposed two pre-existing Linux CI failures. The sidebar geometry test was written for three native icons but depended on an installed system icon theme: a missing symbol correctly falls back to title text, which can overflow. Use a real SVG label in this geometry-only test, preserving the standard 220pt sidebar and three present controls assertion. Existing system-symbol tests remain separate. The crash queue's directory scan used a runtime API not supported for all bundled application contexts; use `scandir`, fixed prefix/suffix filters and regular non-symlink files, preserving oldest-first report ordering. The static-app test and crash reporter recovery tests then pass. No platform icon/theme fallback or queue privacy policy was relaxed.

## Chromium feasibility: SDK and subprocess before page hosting

The CEF 158 macOS arm64 minimal distribution has an explicit versioned C API (`15800`), not the default experimental ABI. `Native\Build\CefSdk` pins the archive and original framework/sandbox binaries by SHA-256, and `scripts/cef-sdk.php probe` verifies the real loaded library's version and API hash via FFI. macOS CEF requires helper processes to initialize the sandbox **before** dynamically loading the framework. The build-only helper (`Native/Build/cef/helper-macos.cc`) uses CEF's official wrapper and scoped sandbox loader; the first compile failed because the generated `libcef_dll_dylib.cc` includes test headers, so use the SDK's own `WRAPPING_CEF_SHARED` definition as its CMake target does. The helper now builds and `otool -L` confirms no direct Chromium link. Neither the SDK nor these sources ship in ordinary app images. See [browser roadmap](browser-roadmap.md) for the pin, results and next gates.

M0.2 added a build-only Cocoa/CEF test host that keeps CEF callbacks native, uses a `CefAppProtocol` application before MyPHP's shared NSApplication access and exposes a small FFI surface for the main-thread pump and page lifecycle. The local development bundle uses CEF's versioned framework and five helper app variants; ad-hoc signing and strict deep verification passed. Launch in the remote session stalled at AppKit's `TCCAccessLaunchDisclosurePromptIfNeeded` synchronous XPC call; LaunchServices stalled earlier in libxpc, while a plain PHP AppKit control succeeded. An unbundled diagnostic reached CEF but failed sandbox setup, so it is not a fallback. The 45-second smoke watchdog now fails even if GUI timers never start. No browser page or clean shutdown has been verified; use an interactive Mac and normal system approval if prompted, not weakened sandbox or OS protections.

M0.3 replaced copied Homebrew PHP with a real `myphp build -launcher micro` smoke bundle: the test entry is in the executable's phar and uses `Native\Bundle` for its path and real executable, not `PHP_BINARY` (empty in micro). CEF components are staged only in this explicit test bundle and signed inside-out; strict signature verification and system-only launcher dependency inspection pass. Launching the same signed app in an ordinary temporary directory rather than the SDK cache got past AppKit/TCC; actual GPU and utility children started, then `cef_initialize` waited on `AuthenticationServicesCore`'s passkey configuration XPC query in the remote session. An ordinary static MyPHP control app reached ready and quit. The `smoke-build` command provides the test without launching, so the developer can run it in an interactive Mac session; `smoke` retains a bounded watchdog and evidence. No system permissions or CEF sandbox settings were relaxed. The runtime gate remains open. Keep the full SDK runtime through M0/M1: package optimization before a functional baseline would confound missing resources with engine integration bugs. `smoke-package` uses `ditto` to preserve the framework's symlinks, extracts the ZIP and verifies its deep strict signature again; the measured 156.4 MiB archive passes that round trip. The 364.1 MiB installed baseline and locale/resource candidates are tracked in M3, not treated as a release budget yet.

M0.4: an interactive Mac reported successful CEF initialization and browser creation on the original smoke bundle, followed by exit `-1` before page callbacks. The SDK's generated cross-library ref-count wrappers explicitly transfer one reference with refptr parameters/results: `CefCToCppRefCounted::Wrap` adds its smart-pointer reference and releases the incoming reference. The smoke host had incorrectly released `app` and `client` after transferring them to `cef_initialize` and `cef_browser_host_create_browser_sync`. Remove the extra releases, and release the separate transferred browser/frame arguments in title/load/close callbacks. The returned browser handle remains owned by the host until close. Native compilation and the corrected static bundle's signature pass; the runtime fix awaits interactive retest. Capture actual `proc_get_status` signal/exitcode in the smoke runner instead of losing it at `proc_close`. An interactive screenshot showed the default `Chromium Safe Storage` keychain permission prompt; do not access the shared browser item. The pinned stable API has `keychain_service_name` and `keychain_account_name` since 15600, so use an explicit, stable test-specific identity (`MyPHP CEF Probe Safe Storage`, `MyPHP CEF Probe`) without disabling OSCrypt. Verify actual isolation at the next interactive smoke.

M0.5: the developer ran the corrected static bundle at `7063e0bc` on an interactive Apple Silicon Mac; CEF initialized, created a browser, received the local fixture's real title/load callbacks, closed and shut down successfully. The OS sandbox-extension warning did not prevent the test from passing, but does not itself establish renderer isolation. Extend the explicit smoke to three sequential browser lifetimes in one runtime, each with a distinct title and required close marker; create the next on a later Cocoa turn after `on_before_close` rather than during its callback. `smoke-ui` keeps one verified local page open for manual resize/IME checks until close (bounded by its watchdog). Both compile and sign; actual repeated and manual runtime tests are pending at this point.

M0.6: the developer's interactive repeat run at `fa1869ff` reached all three create/title/load/close callbacks but final CEF teardown hit Chromium's own watchdog and exited 2. A screenshot showed the test's isolated Safe Storage keychain prompt; its causal relation to shutdown is unproven. Preserve the failure and the sandbox, encryption and watchdog settings. Count native page/runtime handler allocations (not internal CEF task sources), log before/after shutdown, and use explicit `smoke-diagnostic` to capture a process sample while shutdown is stalled before the watchdog. These are diagnostic changes, not a cure; next compare a run with the permission prompt promptly denied and collect the sample if failure persists.

M0.7: the interactive diagnostic run at `1207f8e1` passed all three page lifetimes; own page handler objects were zero after each close, shutdown returned in about 78 ms with own page/runtime objects `0/0`, and the runner reported `CEF GUI smoke passed`. The developer denied the isolated test keychain prompt, logging `userCanceledErr` and password-store encryption unavailable. This is acceptable for the fresh local fixture with no credentials, not for a real browser's persisted login data. The earlier watchdog failure remains recorded; a permission wait is plausible, not proven the sole cause. Production requires a stable signed identity and verified encrypted storage under normal consent. Manual UI, sandbox and idle scheduling remain open at that point.

M0.8: the interactive smoke-ui screenshot confirms the actual MyPHP sidebar, CEF page and committed Chinese/English HTML input; manual shutdown returned in ~65 ms with own handler objects zero. The original CEF child sits above Metal and would cover native overlays. The explicit composition experiment instead places it below the MTKView, reuses its native-hole layout and input hit-test via a test-only Representable surface marker, and moves it from the recorded frame on resize. A sheet and native text input test its overlay; no public API or general adapter is introduced. The native bundle builds and signs; actual composition and full traversal remain unverified until the next interactive test.

M0.9: the developer's sheet screenshot proves native overlay over CEF and typed native input, but live resize shrank the white webpage into the lower-right. The test was updating NSView geometry from a default-mode polling timer, whereas Darwin's resize delegate draws the new Metal frame synchronously. Move geometry to a retained weak `Runtime::afterFrame` callback, apply the initial layout immediately, include host height in flipped y conversion, and set both parent and CEF child NSView frames explicitly instead of competing with autoresizing. Log native-frame agreement and display the local page's viewport dimensions. The correction compiles and signs; interactive resize re-verification is still required at that point.

M0.10: the developer reported the corrected native region and sheet normal, but the CSS viewport changed only after drag ended. Native geometry alone does not advance CEF's renderer when the default-mode PHP timer pauses in event tracking. CEF 158 documents an external pump callback with a maximum ~33 ms fallback even without callbacks. The test host now uses a native CFRunLoop timer in common, tracking and modal modes with thread-safe scheduling onto the main loop, a non-reentry guard and cancellation before shutdown. PHP state polling stops after load and resumes only for close; loaded-interval pump/poll counts are logged, not equated with CPU. Compile/signature pass; live viewport and idle runtime retest pending at this stage.

M0.11: the old pump run reached clean CEF shutdown just before the outer manual watchdog terminated it, so retain the runner timeout. The external pump run at `cd9fd630` passed, with 28.78 s loaded, 2500 native pumps, zero PHP state polls and matched native resize frames; there was substantial resize interaction, so no idle CPU conclusion or visual CSS viewport inference. Add `smoke-idle` for a fixed 15-second unchanged-page interval: `getrusage` browser-process CPU delta and sampled descendant RSS/rolling CPU, helper initializer type/PID markers and observed process cleanup. The RSS sum may double-count shared pages; helper initialization markers are not a full sandbox audit. No forcibly killed helper or disabled protection counts as passing evidence. Native build passes; interactive idle test pending at this stage.

M0.12: `8f378b9f` idle smoke passed (15 s, 35.4 native pumps/s, zero PHP state polls, browser process ~2.03% of one core, sampled RSS sum 647.4 MiB mean, seven observed helpers all gone; shared pages may be counted twice). Renderer, GPU and utility helper initializer markers were received; not a comprehensive OS sandbox policy audit. Add a deterministic two-local-document navigation smoke: C API main frame `load_url`/URL, loading and history flags, back/forward, reload completion. The CEF-returned frame and UTF-16 userfree URL are released separately. The prototype compiles/signs; actual history behavior still required interactive test at that stage. Full persistent encryption and browser permissions remain M1 rather than treating denied fixture credentials as product success.

M0 finished its measured feasibility gate when the developer confirmed live CSS viewport and `37e88a23` navigation passed A/B/back/forward/reload and shutdown. M1.1 replaces the process-global browser state with explicit monotonic page IDs in a main-thread registry. Each CEF client and its handlers retain a shared page state, including its own title, URL, load status and NSView. The queued native teardown retains only that page; `on_before_close` releases its CEF browser, explicit handle release requires the callback, and final runtime shutdown rejects outstanding handles. Single-page smoke now uses the handle ABI; the new two-page smoke navigates one while checking the other's history, closes it, then navigates the survivor. Headless layout verifies distinct holes and expansion, native compile/signature pass; interactive multi-page and navigation regression remain pending. No public adapter or production qualification is claimed.

M1.1 interactive `d7222b2e` passed independent simultaneous page history, close A/keep navigating B, and final zero handles/handlers. M1.2 centralizes the FFI declarations and explicit native startup in `Plugins\Chromium\Runtime`, with `PageHandle` providing typed page operations and rejecting use after explicit release. The runtime refuses missing bundled libraries, unsupported platform or startup after App::run; native shutdown still enforces zero handles. Smoke now uses these classes and no raw FFI declarations. Compile/signature and headless guard tests pass; interactive regression pending before connecting the existing Page/WebView factory at that stage.

M1.2 both multi/navigation interactive runs at `a08f3d43` passed through the PHP wrappers. M1.3 records the actual CEF main-frame commit/load/error, title/address, loading/history and close callbacks in per-page ordered queues rather than inferring them from polling. Refptr arguments and userfree URL strings follow CEF ownership; the queue is bounded, with explicit overflow failure. `PageHandle` reuses an FFI struct and copies string fields before the native event storage moves. Native code never directly calls PHP from CEF callbacks. Smoke verifies committed A/B and independent page title/close events; compile/signature pass, interactive event regression pending. Production dispatch and byte limits/permissions are still separate integration tasks at this stage.

M1.3 event smoke passed both interactive modes at `e9d08ec6`. M1.4 sets a native pending flag from CEF callbacks, signals a retained FFI wakeup only after the main-thread pump returns, and coalesces a later MyPHP dispatch to weakly registered page listeners. A native call depth guard prevents nested pumps, the Runtime singleton retains the trampoline until explicit shutdown, and native wakeup/timer are cleared before shutdown. Listener release severs its closure; smoke now validates real scheduled delivery rather than direct queue polling. Build and headless guards pass, interactive dispatch regression pending before public adapter/permissions at that stage.

The `12719f1c` interactive M1.4 run passed multi-page listener delivery and shutdown, and navigation delivered its actual events and closed the page, but final CEF teardown watchdog exited 2. Unlike the passing multi run, the failed navigation output had no keychain denial marker. This does not establish causation. Extend the existing opt-in shutdown sampler to `smoke-navigation --diagnostic` (and other smoke modes) without changing the workload or engine watchdog. Capture actual blocked stacks if failure recurs; retain the adverse run and leave the public adapter gate open at that stage.

The developer confirmed the failed prompt was not dismissed in time; `646e226e` diagnostic navigation returned normally after denial. To make synthetic local-page regressions independent of manual authorization timing, M1.5 adds an explicit `--fixture-keychain` option for a new empty profile in the smoke-only host. Chromium's test-double keychain does not touch real user credentials. The flag is compiled out of non-smoke native builds (verified by compiling without `MYPHP_CEF_SMOKE`); real keychain remains default and production must verify normal OS-backed storage with stable signing. No sandbox/watchdog changes. The developer's `524d0130` test passed without a prompt; fixture mode is now a verified test-only path.

M1.6 connects the existing public WebView shape to a restricted local CEF preview: `WebViewOptions` selects an engine explicitly, default system unchanged; inject `LocalPage` into core `Page` so its actual title/commit/load events use `Page::on` while the core never sends bridge scripts or events to that backend. `LocalSurface` returns the native clip NSView and places its intersection while keeping the full child viewport. The window closes CEF pages before its native release. Native request policy permits only fixture documents/resources, denies external/default download handling and popups; unsupported operations/options throw, not a universal browser yet. `smoke-api` exercises existing public Window/WebView/Page layout, two independent pages, explicit remote rejection, destruction and shutdown. Native compile/signature and headless guards pass; interactive API/policy regression pending at that stage.

M1.6 `647d4c55` public local API smoke passed all events, independent pages, destroy and final `0/0`; nonfatal Blink Mojo widget warnings retained. M1.7 adopts explicit remote mode (default remains local), rejects synthetic fixture keychain with remote in both PHP/native, permits only HTTP(S) without credential authority plus local fixture documents, blocks forbidden resource schemes, popups/downloads, denies media/permission requests and file chooser, keeps CEF certificate validation default. The new HTTP smoke exercises public Page events, real HTTPS example, forbidden URL policy, local transition and back. Build/signature and headless policy guards pass; real HTTPS runtime, permissions and production bootstrap/package required interactive/next-stage verification at that stage.

M1.7 real HTTPS passed at `33c58b2c`. M1.8 adds opt-in `chromium:true` to the normal static macOS build: stage the verified CEF framework and app-specific Helpers before outer signature, compile the non-smoke host without fixture keychain code, and reserve the Info.plist marker. `App::run` starts bundled CEF before NSApplication creation, `App::ready` waits for context readiness, app identifier names the real OSCrypt service/account, and onQuit shuts down after close. `myphp run` builds/executes static Chromium on the local arm64 Mac; dev/screenshot explicitly refuse (no hot reload). The normal example bundle built and strictly verified at 364.1 MiB, ordinary hello stayed 20.7 MiB with no CEF marker/runtime. Interactive automatic bootstrap and window-driven shutdown still pending at that stage; ad-hoc preview only, no real signing/custom entitlement or persistent profile qualification.

The developer's `5b32a5a5` normal CLI packaged example passed automatic bootstrap, real HTTPS and automatic shutdown `handles 0, live handlers 0/0`, with no prompt observed for its app identity. This does not establish encrypted persistent credentials. The independent AGC Browser repository now uses the verified public API and `chromium:true` in a first M1 product integration prototype, native data-bound tab sidebar and toolbar, stable PHP tab records and typed address validation, nonpersistent pages only. Headless model/UI (20 checks) and ad-hoc static build pass; actual interactive application test pending. Keep remaining M1 production and M2 product gates open.

M1.10: initial actual AGC Browser screenshot/log showed native UI with real Google content. The data-bound sidebar selected rows with an accent fill; use the existing tagged source-list style and native accessory instead. A browser needs native menu shortcuts even while CEF owns keyboard. FocusState previously did not clear runtime focus on explicit false, and a changed true binding could leave AppKit's actual first responder inside the web view. `Lifecycle::focus` now invokes the explicit take/resign transition; `View::focused` records a native node focus request, and Darwin consumes the matching request once after placement, returning first responder only if a web view has keyboard. Ordinary redraws do not steal it. Headless focus/regression checks and a short bench pass; actual Cmd+L/CEF handoff awaits product GUI test.

A subsequent AGC rebuild while an existing same-profile instance was running produced Chromium's `Opening in existing browser session`, followed by our generic initialization exception. CEF documents false initialization as normal early exit for singleton forwarding; cache `cef_get_exit_code()` and treat `CEF_RESULT_CODE_NORMAL_EXIT_PROCESS_NOTIFIED` separately, exiting the new bundled process without further CEF calls. The existing runtime's relaunch callback activates its MyPHP window instead of default Chrome UI. CLI opt-in builds now match their exact main executable in `ps` and refuse to replace a live bundle; do not kill helpers or delete profile data. Compiled/static signature and headless guards pass at that stage.

M1.11: the developer's multi-tab product quit now reached `Window::closed` and called LocalPage's synchronous `App::wait` from AppKit's windowWillClose/applicationShouldTerminate stack; CEF close needs ordinary later turns, timed out, then PHP threw across FFI. Remove the nested wait. `Runtime::closePage` owns pending handles strongly, hides/initiates close, releases only when the native wakeup sees the authoritative `closed` state (even if ordinary document event queue overflowed), then notifies the window. Accepted window close/destroy defers before native teardown; after every child has acknowledged the original native close resumes, and explicit application quit retries on a later turn. Already-pending tab closes cancel/retry quit at Runtime too. Timeouts are warnings only, never force release. Public smoke waits for async release; packaged example quit includes visible HTTPS and hidden blank WebViews. AGC maps about:blank to native New Tab rather than a black page/spinner. Static builds and headless guards pass at that stage. The developer's actual multi-tab AGC quit retest then returned `handles 0, live handlers 0/0` without FFI crash.

M1.12 wires native CEF stop/reload-ignore-cache and host zoom level to the existing Page controls. PHP converts Chromium level with documented base 1.2 to the public factor (0.25–5); initial zoom override not yet qualified across navigation. Actual CEF loading/history flags now drive `Page::on('loadingChanged')` in the preview rather than guessing loading from start/finish only; ordinary system backends unchanged. Product uses `Menu::nextZoom`, Stop/Reload toolbar and native shortcuts. Public smoke tests factor/reset/reload events/stop command and async release, not actual slow-network stop or independent origin zoom. Compile/headless/build pass; interactive regression pending.

The developer observed 75% zoom but intermittent commands, and Stop sometimes removed the visible page; another multi-tab shutdown returned zero handles/handlers. The product's custom zoom menu omitted the native Cmd+= equivalent, and factor read/step/write duplicated Chromium's own zoom command machinery. Use native Menu roles and `Page::zoomIn()` / `zoomOut()` / `resetZoom()` (native CEF commands, existing factor steps on system engines). Log actual before/after factor, never URLs. The Stop/Reload action previously re-read loading after the click and could reload when a displayed Stop became idle; bind the displayed action and tab ID instead. Only document commits change the tab's committed URL; canceled loads retain that URL/view, with loading flags from CEF. `smoke-api` now checks consecutive native steps; `smoke-stop` streams a loopback-only synthetic HTML response with a delayed final chunk, stops after commit/title while still loading, then checks title/URL and idle state past the delayed chunk. Streaming fixture verified independently; native runtime/visible partial document and keyboard-focus regressions still need interactive verification.

Developer logs confirm repeated native zoom advances and reverses (100→110→125→110→100 and 66.7–100), Stop while loading leaves the URL unchanged, and shutdown again reaches zero handles/handlers. New symptom: pages appear all at once after a long wait. Product's New Tab conditional was based on committed URL; a first navigation left the native surface hidden until CEF commit. Separate `showWeb` presentation intent from committed URL and loading; set it on navigation request, keep it through late blank commit, load finish or cancellation. Only explicit blank request/untouched tab uses the placeholder. Add privacy-safe navigation/commit/loading/finish and native surface shown/hidden logs. `smoke-progressive` and enhanced `smoke-stop` use a visible loopback test WebView, inline first green section, two requestAnimationFrame callbacks before the delayed blue section; verify early rendering opportunity while loading and completion/cancellation. This is not a pixel assertion; compare the actual visible fixture in Chrome/AGC to separate engine/website render-blocking effects. Compile/headless/packaging pass; interactive progressive rendering not yet qualified.

The developer's macOS `smoke-progressive` actually passed: visible native surface before navigation, partial document animation frames while `isLoading()` was true, successful completed-response check about 5 seconds later, zero page handles and live handlers 0/0 after shutdown. This confirms early rendering opportunity, not a pixel assertion. The sandbox extension warning and rejected keychain/encryption warning did not prevent this run; neither is a production security qualification. Next verify the green-then-blue visible fixture directly in AGC and Chrome and run `smoke-stop` for the cancellation branch.

The developer confirmed the actual AGC progressive green/blue fixture and Stop retention. Logs show navigation request, CEF loading start, native surface shown ~27 ms after request and before commit/finish; Stop while loading retains URL, and reload completes about five seconds after commit. M1.12 progressive UI and cancellation behavior verified (standalone `smoke-stop`, force reload/focus regressions remain separate). New M1.13 report: cold launch via `myphp run` left the window behind until Dock click. Initial activation was requested inside AppKit's launch callback, before browser/UI readiness. Product now creates the initial window hidden and posts `show()` on a normal run-loop turn after `readyToShow` (first native frame), with active/key lifecycle logs. Darwin normal show/focus use the central app activation method: modern NSApplication `activate` on macOS 14+, legacy selector on older systems; CEF singleton relaunch uses the same API choice. No always-on-top or repeated activation, no change to nonactivating panels. This is an activation request, not an OS guarantee; cold launch foreground retest pending.

Cold-launch retest failed after the first-frame change: the actual window showed but logged `active=no, key=no`, and Dock click was still required. The CLI was executing the bundle's Mach-O directly from the terminal; macOS cooperative self-activation may decline that request. Replace the Chromium `run` branch with normal LaunchServices foreground launch (`/usr/bin/open -W -n` of the exact .app, no background flag). Follow separate private temporary stdout/stderr files until `open` finishes. Ctrl+C with pcntl requests SIGTERM only for the exact main executable, keeps waiting for acknowledged CEF shutdown, never kills Helpers or overrides OS focus policy. `open` reports launch/wait status, not the app's exact exit code; app logs retain lifecycle/fatal evidence. Keep first-frame show and active/key logs; normal system WebView CLI paths unchanged. Command/PID guards and headless tests pass; actual foreground and log/quit regression on the interactive Mac pending.

Developer cold-launch retest with LaunchServices passed: actual window came to the foreground without Dock interaction. Launch-time active/key snapshot was still transiently no/no while the keychain prompt was present, then window became key and application became active after the prompt was dismissed. Terminal received the app logs and returned after `Chromium bundled runtime shutdown complete; handles 0, live handlers 0/0`. M1.13 foreground, log forwarding and normal quit passed on macOS; Ctrl+C-specific regression, production keychain encryption and security qualification remain open.

M1.14 first slice: expose CEF main-frame Address as `Page::on('addressChanged', fn(string $url))`, separately from `didNavigate` (new document commit); no DOM/document reset on same-document history changes. System backends retain existing events. Product `NavigationInput::resolve` distinguishes direct HTTP(S)/bare host (including ports, IPv4/IPv6 and Unicode) from ordinary text, defaults to Google with one encoded query parameter; strict `url` remains for browser-owned targets, unsupported schemes/credential-shaped input rejected locally rather than searched. PHP `parse_url` can replace Unicode host bytes under C locale, so classify from original authority with structural/port validation; headless regression fixed. Separate pending URL and current address per tab, retain pending through late blank events, preserve typed text while focused, refresh history on CEF Address, clear pending on cancel/failure; avoid duplicate initial blank load. Extend `smoke-api` with script-driven fragment/back/forward and commit-count assertions; add local redirect/SPA fixture for GUI. Targeted framework 828 checks, product 53 checks (including focused draft preservation), build/signature and local fixture HTTP responses pass. Actual search, redirects, SPA, fragment runtime and keyboard-focus retest pending; new-tab link routing and find remain separate next tasks.

Developer screenshot/confirmation on M1.14: four tabs include GitHub direct navigation, English and Chinese Google result titles and Example Domain with HTTPS address. Direct URL/keyword search and displayed final address passed actual UI; local redirect/SPA/fragment and focused-edit regression are still separate checks. M1.15: keep CEF native popup creation denied. On main-frame `on_before_popup` / `on_open_urlfrom_tab`, only remote-mode user-gesture HTTP(S) foreground/background tab or new-window dispositions offer a URL-only `Page::on('newTabRequested', fn(string $url, bool $background))` notification; no listener means no open. Automatic requests, popup disposition, iframe requests, file/credential/unsupported schemes are denied; no JS opener, POST/form replay, popup dimensions or native window creation. PHP revalidates URL and product routes only still-active/live source on a later turn, background preserves selected tab and draft. Extend loopback navigation fixture with normal target-blank/Cmd-click, automatic and forbidden requests. Compile, targeted framework 682 checks, product 58 checks and app signature pass; actual new-tab interaction/denial, source history and cleanup pending. Find-in-page is next.

M1.13 foreground regression reopened: later LaunchServices run did become active before first frame, then logged `active=no, key=no` and keychain denial without subsequent activation; Dock click again required. Launch command and AppKit activation code are unchanged from previous success. Reference review of [Nook's window scene](https://github.com/nook-browser/Nook/blob/develop/App/NookApp.swift) and [application delegate](https://github.com/nook-browser/Nook/blob/develop/App/AppDelegate.swift) shows normal window scene, browser lifecycle wired after window registration; it uses WKWebView, so no direct CEF/keychain equivalence. No copied code or hiding other apps. AGC eagerly created a hidden CEF page for native New Tab before first-window show, a plausible prompt/activation race, not a proven sole cause. Make untouched blank tabs pure PHP state, create CEF only on first real navigation in the same stable tab, attach listeners before load; closing blank tabs needs no native handle. Create initial logical tab then normal visible window, trace first frame and active/resign/key, keep LaunchServices. Product 64 headless checks and signed build pass; repeated cold launch without navigating, first actual navigation and blank/real tab close regression pending. CEF runtime still initializes before AppKit; profile consent may still prompt independently. No mock keychain, forced foreground or security changes.

Developer confirmed the lazy New Tab foreground correction works on their Mac and `_blank` opens a tab. New UX issue: target-known tab briefly showed New Tab, then URL, then title. Reference [Nook normal URL-open intents](https://github.com/nook-browser/Nook/blob/develop/Packages/NookWeb/Sources/NookWeb/TabsController%2BIntents.swift): initial supplied title or host/full URL placeholder; its separate native WebKit popup adoption path uses New Tab. AGC's URL-only route is closer to the former; follow requested Arc behavior with full destination URL placeholder, not copied code. Write pending URL and fallback title before native create/load; mark fallback separately from real title, update fallback on address/redirect, ignore synthetic blank/empty title events and late blank commit, retain real title on same-document changes and cancellation; truly blank remains New Tab. Restore pre-request state if native create/load fails. Product 73 checks and signed build pass; actual title transition retest pending. Earlier foreground failure remains recorded, repeat cold launch and background/denied link checks separate.

Developer verified URL-first tab title transition, then reported disabled Back/Forward still hover-highlighted. This is a shared UI defect: `Declarative/Button` icon-only toolbar face used `Context::hovered` without the inherited disabled environment; runtime already denies disabled tooltips and clicks from the last frame. Gate both icon hover branches and native-style/touch press feedback by current `Env::disabled`, and guard action against stale last-frame click. Retain enabled hover and ordinary disabled opacity. Headless regression covers initially disabled, enabled, change to disabled while pointer rests, no tooltip/action/default cursor. 417 targeted checks, 30-frame benchmark and product build; actual mouse hover retest pending.

M1.16 — Find in page. Reference [Nook FindManager](https://github.com/nook-browser/Nook/blob/develop/Nook/Managers/FindManager/FindManager.swift) and [FindBarView](https://github.com/nook-browser/Nook/blob/develop/Nook/Components/FindBar/FindBarView.swift): window-scoped text/count, focus, tab-change re-search, clear highlights on close, fixed count width. Independently implement CEF native `find`/`stop_finding`/`cef_find_handler_t`, not its WebKit/JS implementation. CEF's FindTabHelper discards aborted/previous sessions; our native identifier floor and queued request token plus PHP generation discard stale results, final updates only. New query stops previous session; next only after current result; if initial count has no active ordinal, one native advance selects a match. Document commit invalidates pending search, close/stop clears it. Public `Page::findInPageAsync($text, Closure, FindOptions)` returns one final FindResult on app thread; sync system API unchanged, Chromium sync explicitly unsupported. Product native find bar Cmd+F, Cmd+G/Shift+G, Escape, Enter, match case, stable count, disabled next/previous while pending or no matches; clear old page and re-search new, close on blank, invalidate query/tab/case generations immediately, no timer-based clear. Extend `smoke-api` synthetic fragment fixture with count, ordinal, wrap/previous, case, Unicode, no match, rapid supersession, stop/restart and zero handler cleanup. 747 targeted framework checks, 82 product checks, CEF compile and signed app pass; actual smoke and visual focus/highlight/shortcuts/tab regression pending.

Developer interactive screenshot: native find highlights and the ordinal advances (4/37), but Enter does not scroll the active match into view. Source-confirmed upstream CEF regression [#4372](https://github.com/chromiumembedded/cef/issues/4372), still open and assigned M160. In pinned CEF 8900448, `CefBrowserHostBase::Find` passes five arguments to Chromium 158 `FindTabHelper::StartFinding`; the new fifth `scroll_to_match` parameter receives the old `false` intended for `run_synchronously_for_testing`, disabling scroll. CEF master still has the same call. Correct upstream change is to explicitly pass `scroll_to_match=true` then `run_synchronously_for_testing=false`; PHP/CEF public find API has no such parameter. Preserve pinned engine, native find and sandbox; no iframe/scroll-wheel emulation, arbitrary JS or silent downgrade. Add separate `smoke-find-scroll` with two matches separated by 2400 CSS pixels and a synthetic document-owned scrollY title marker; require ordinal and viewport both move down/up, clean shutdown even on failure. This gate is expected to fail on current M158, not mistaken for a repaired engine. Build and targeted checks pass; actual scroll gate blocked until verified fixed SDK, or developer-approved source-built CEF. Continue unrelated product tasks with limitation visible.

M1.17 — Native context menus. Reference [Nook WebContextMenu](https://github.com/nook-browser/Nook/blob/develop/Nook/Utils/WebKit/WebContextMenu.swift) and [FocusableWKWebView](https://github.com/nook-browser/Nook/blob/develop/Nook/Utils/WebKit/FocusableWKWebView.swift): context-specific groups, enabled state, link ownership and cleanup; no copied GPL or WebKit JS payload/timeout fallback. CEF supplies validated menu params, edit flags and native menu model. Install `cef_context_menu_handler_t`, clear default/custom model, build restricted page history/reload-or-stop/copy-address, HTTP(S) link/image open-background/copy-address, selection Copy and editable Undo/Redo/Cut/Copy/Paste/Delete/Select All with actual edit flags. Native commands handled explicitly on CEF UI thread; consume unknown commands, release all callback refptr/userfree values, count handler lifetime. Copy URL only from explicit menu click via system pasteboard; no logging. Open link/image only remote main-frame with an active `newTabRequested` listener (first/last PHP listener sets native opt-in), post existing event and app checks source; no native popup/opener. Native menu presentation stays CEF/AppKit, no PHP callback during menu tracking. Downloads, inspect/devtools, print, image bytes, lookup/translate and programmatic PHP contextMenu customization remain unsupported. Extend local navigation fixture with image, text and editable fields. Targeted 556 framework/82 product checks, native compile, signed build and fixture HTTP responses pass; actual right-click visuals/actions, clipboard, disabled state, tab routing and clean shutdown pending. CEF #4372 find scroll remains blocked separately.

Developer confirms M1.17 context menus normal in actual UI. M1.18 first download slice: reference [Nook DownloadManager](https://github.com/nook-browser/Nook/blob/develop/Nook/Managers/DownloadManager/DownloadManager.swift) for origin/state/destination, filename sanitization, coalesced progress, cancellation, quarantine and quit protection. Independently use CEF native download callbacks: first `willDownload` listener opts in, remote GET user-action `can_download` or explicit main-frame Save Link As records one URL approval, before-download consumes it, validates original/final HTTP(S), retains destination callback, returns handled (no unattended default). No original callback ref beyond its lifetime except retained destination/control, no retained download item. PHP later fiber invokes existing DownloadEvent with empty default path; product must choose absolute path in system Save As, cancel releases native callback. CEF progress snapshots coalesced by id in bounded queue, terminal state removes registry before releasing refs, pause/resume/cancel controls and deferred action before first control callback. Completion preserves existing macOS quarantine or supplies supported NSURL quarantine properties and checks xattr; unverified explicitly flagged and reveal disabled, no automatic execution. App session-only DownloadStore/source tab, sidebar Downloads sheet and Cmd+Shift+J; keep active source/quit open until terminal, native close safety cancels/releases; independent background transfers after tab close, persisted history, image-specific save and production Safe Browsing/security qualification remain separate. Fixture `/download` harmless slow 8 MiB text attachment. 803 targeted framework/95 product checks, CEF compile, application signature and fixture HTTP header/initial bytes pass; actual Save As, pause/resume/cancel/bytes, quarantine, source/quit and handler teardown pending.

Developer reports download success with actual Downloads sheet showing 7.0 / 8.0 MiB; confirms Save As/start and native byte progress, but screenshot is not terminal/quarantine/pause/cancel evidence. M1.19 favicon: reference [Nook FaviconCache](https://github.com/nook-browser/Nook/blob/develop/Packages/NookWeb/Sources/NookWeb/FaviconCache.swift) and [ItemFavicon](https://github.com/nook-browser/Nook/blob/develop/Packages/NookUI/Sources/NookUI/Rows/ItemFavicon.swift) live/cache/globe fallback, bounded cache and tab lifecycle. Independently use opt-in `faviconChanged` listener, CEF on_favicon_urlchange and download_image with is_favicon=1 (no cookies sent/accepted), only remote HTTP(S) or bounded data:image. Limit candidate count/URL and PNG dimensions/bytes, one active request per page, generation invalidation on commit/opt-out, next candidate on fail, copy binary bytes through event ABI; count callback ownership. Product origin-scoped session LRU 200 (scheme/host/port, no disk or future cross-profile claim), use decoded image digest reuse and fiber decode with tab token/origin guard; clear or cached icon on changed origin, globe fallback. Initial product HStack icon row broke tagged native sidebar selection in tests; extend MyPHP Label image to accept bitmap and Context sidebarItem full-color image instead, preserve native HIG/choice. Add `smoke-favicon` local HTTP two distinct PNGs/document association/handler cleanup. 703 framework/105 product checks, 30-frame benchmark, compile/signature and fixture HTTP PNG responses pass; real icons, switching, fallback and CEF smoke pending.

Developer then reported a crash immediately after first web commit/address change, no clean shutdown marker. Native ownership audit found a concrete bug in `queueFavicon(const std::shared_ptr<PageState>& page)`: Apple Objective-C++ blocks capture a C++ reference as a reference, rather than copying the shared_ptr. A temporary CEF display handler can disappear before main-queue block executes. Reproduced independently on macOS with a shared_ptr passed by const reference, queued block, caller reset: weak expired=1 then SIGSEGV; by-value function expired=0/value=42 and exits. Change queueFavicon to take shared_ptr by value, copied block owns it; existing closed/browser guards still prohibit late CEF calls. Add smoke-only real host ownership probe in `smoke-build` (no CEF initialization/GUI), verify source guard; C API strings/ref transfers and binary pointer copy reviewed, raw FFI binary test passed. Add privacy-safe PNG delivered/decoded/cache logs. Native smoke ownership probe passed, 704 framework/105 product checks, signed build pass. Exact user crash stack not available; clear ownership defect fixed, actual GUI navigation/favicons/exit retest pending; obtain crash report if still failing.

Developer macOS retest: no crash, real sidebar icons, icon changes, multi-tab open/close and quit all normal. `smoke-favicon` on real test keychain passed queued ownership, two distinct document PNGs, shutdown handlers 0/0 and GUI smoke. Keychain authorization was canceled (-128), so encryption remains unverified; globe fallback was not explicitly retested.

New Tab keyboard regression: developer reported Cmd+T followed by Cmd+V only works after clicking the address field. A reused address node can retain a true FocusState without issuing a new native request (reproduced headless); a hidden web view can also leave AppKit's first responder outside its clip. Key the address field by tab ID, and honor explicit native requests by making the content view first responder when needed, independent of the old web view's keyboard ownership. Ordinary redraws do not reclaim focus. 588 framework/109 product checks, analysis and signed macOS arm64 build pass; developer confirmed actual macOS Cmd+T/Cmd+V retest passed after updating to MyPHP `7ecfca3f` and AGC Browser `67005e2`.

M1.20.1 — Default persistent site data: reviewed Nook develop `d4cc502` [Profile.swift](https://github.com/nook-browser/Nook/blob/d4cc502afab09205cb16d73313f9e6103530ef57/Packages/NookWeb/Sources/NookWeb/Profile.swift), [BrowserConfig.swift](https://github.com/nook-browser/Nook/blob/d4cc502afab09205cb16d73313f9e6103530ef57/Packages/NookWeb/Sources/NookWeb/BrowserConfig.swift), TabsController `profile(forSpace:)` and TabsController+Intents `setProfile`. Stable store identity belongs to the space/profile, not the tab; private windows own ephemeral stores; changing store unloads the old page; cleanup must cover every storage type and not delete a shared store. Nook fixed restart sign-out by serializing WebKit session cookies; do not copy that workaround. CEF M158 `cef_types.h` explicitly says empty `cache_path` makes the global context incognito even with `root_cache_path`. Set both paths to the same app root for remote mode and enable native `persist_session_cookies`. Bundled root moves from evictable Cache to `App::path(PathName::UserData)/Chromium` (Application Support); leave old installation-only data untouched, quit old build before updating. Local-only fixture context stays ephemeral. No export of cookie values, mock keychain or crypto bypass.

Add `smoke-profile`: same signed bundle and loopback origin, separate seed/restore/empty processes; HTTP-only expiring cookie, HTTP-only session cookie, LocalStorage, page-produced 3-bit title, clean shutdown. First actual Mac mini run seeded all 3 but restored `001` with encryption unavailable; rerun confirms `111` seed, `001` restore, `000` different fresh root, seed/empty handlers 0/0. Overall smoke fails correctly. LocalStorage persistence and clean-root isolation observed, cookie persistence and encryption not qualified. Real test keychain authorization in a logged-in desktop session must be retested; no real account input. 466 framework checks, 109 product checks, native build/ownership probe and signed app pass. Multi-profile API, ephemeral private browsing, clear-data API, session tab restore and production signing remain open.

Developer MacBook Air real-keychain retest on `9d07d25c`: seed 111, restore 111, separate empty root 000, all handlers 0/0, `CEF persistent profile smoke passed`; no encryption-unavailable messages in the supplied log. The three independent processes each request access and newly built ad-hoc test bundles lack a durable signing identity, so repeated OS password prompts are expected with per-access approval. This verifies synthetic cookie/LocalStorage restoration, not encryption at rest, production stable signing or persistent authorization. Do not bypass consent or widen keychain ACLs.

M1.20.2 — Current site data: reviewed Nook [NookCommands.swift](https://github.com/nook-browser/Nook/blob/d4cc502afab09205cb16d73313f9e6103530ef57/App/NookCommands.swift) Clear All Website Data, [Profile.swift](https://github.com/nook-browser/Nook/blob/d4cc502afab09205cb16d73313f9e6103530ef57/Packages/NookWeb/Sources/NookWeb/Profile.swift) clearAllData, and [Spaces.swift](https://github.com/nook-browser/Nook/blob/d4cc502afab09205cb16d73313f9e6103530ef57/Packages/NookUI/Sources/NookUI/Settings/Spaces.swift) profile data action. WebKit's allWebsiteDataTypes avoids missing storage classes; CEF request context only directly exposes individual operations such as cookies/HTTP cache, not an equivalent generic site-storage clear. Independently use fixed Chromium [Storage.clearDataForOrigin](https://chromedevtools.github.io/devtools-protocol/tot/Storage/#method-clearDataForOrigin), storageTypes all, with CEF's canonical HTTP(S) origin and actual main frame origin comparison against the app-confirmed URL. No generic DevTools interface, port, result body or PHP bridge; one pending token per page, native observer owned until close, result/detach/timeout/close completion on later PHP turn. `Page::clearSiteData($url, $completion)` is Chromium-only; false means not confirmed, not necessarily no changes. Product Privacy > Clear Current Site Data… displays origin only, native destructive confirmation default Cancel, rechecks selected page/downloads and reports acknowledgement. Warn about shared domain cookies and live pages re-creating data; no automatic reload, unsupported claims of all partitions, HTTP cache, history, downloads, all profile data or forensic erasure.

Native `smoke-site-data` passed twice on Mac mini (favicon smoke regression also passed): same process two independent loopback origins (localhost and 127.0.0.1), each seeded HTTP-only persistent/session cookies, LocalStorage, IndexedDB, CacheStorage, Service Worker. Stale origin and duplicate pending requests refused. Cleared target `000000`, untouched other `111111`, shutdown handlers 0/0. Background encryption unavailable still logged, so deletion across encrypted restart not verified. 485 framework/109 product checks, analysis and native signed build pass. Developer interactive macOS log on `017fa820`/`288240c` confirms first navigation and `Browser site data clear acknowledged` after the menu interaction. Developer subsequently confirmed cancellation preserved Site 111111 and confirmed clear followed by /site-check displayed Site 000000. Interactive synthetic site-data gate passed; encrypted restart deletion remains a separate qualification gate. Profile-wide complete clear/reset requires its own gate; do not call cookie/cache-only removal a full reset.

M1.20.3 — Full default profile reset: revisited Nook Profile.swift `clearAllData`, NookCommands.swift `Clear All Website Data`, and TabsController+Intents.swift store deletion at `d4cc502`: Nook delegates to WebKit allWebsiteDataTypes and respects shared-store ownership. CEF M158 has no equivalent profile-wide complete website-data API; per-origin CDP and cookie/cache-only operations cannot prove all storage was removed. For the single current persistent CEF root, independently implement a deliberately broader reset of the entire engine profile (website storage, cache, engine settings, other profile data), not app settings or downloaded files, legacy Cache root or OS Safe Storage key. Trusted app calls `Profile::resetOnQuit()` after explicit destructive consent, then requests normal `App::quit()`; reset is in-memory only, survives asynchronous close retries, can be canceled with `cancelResetOnQuit`, and never runs on abnormal exit. After native `cef_shutdown()` succeeds and page/handler counts are 0, acquire exclusive lifetime guard before moving the exact root to reserved sibling `.reset-retired` and recursively unlinking it without following symlinks or crossing filesystems. Every new remote runtime holds a shared guard outside the root before CEF startup through shutdown, allowing normal CEF singleton forwarding but refusing reset/start overlap. Older non-cooperating preview builds must be quit and not relaunched against the same root during reset. On failure no false success; an interrupted retired root is unavailable to Chromium and reported incomplete, only another explicit reset retries its removal. Atomic compact result outside the root, `takeResetResult()` reports completion/failure once (retired remnants continue to warn); no path/credentials in status. No secure-erasure guarantee.

Product Privacy > Reset Browser Profile and Quit… explains scope, closes all tabs only on confirmation (default Cancel), guards downloads and pending current-site cleanup, exposes Cancel Pending Profile Reset when quit is delayed. Next launch reports result after first frame; no automatic relaunch. Debug-only `--profile-fixture=<16 lowercase hex>` isolates UserData/Cache/Logs under a token-specific temporary directory; window title identifies fixture, same token for restart, ordinary app data untouched. `smoke-profile-reset` passed twice on Mac mini (site-data smoke regression also passed), seeded Site 111111, exercised cancel and refused shutdown with live page, then completed shutdown/removal, verified retired root absent and sibling fixture settings preserved, reopened same root in new process Site 000000, consumed success once, handlers 0/0 both. Background keychain encryption unavailable; test is synthetic and not forensic or production signing qualification. 498 framework checks including 13 lock/symlink/interruption/result checks, 109 product checks, analysis and signed build pass. Developer macOS screenshots after `9c72c38f`/`5bcba92` show the next-launch successful reset dialog and /site-check title Site 000000. Interactive normal reset/reopen with synthetic data passed; explicit cancel/pending-cancel UI and duplicate instance regression remain separate checks. Multi-profile and private context ownership follow separately.

M1.20.4a — Named persistent profiles: revisited Nook `d4cc502` [TabsController.swift](https://github.com/nook-browser/Nook/blob/d4cc502afab09205cb16d73313f9e6103530ef57/Packages/NookWeb/Sources/NookWeb/TabsController.swift) profile(forSpace/session), [Profile.swift](https://github.com/nook-browser/Nook/blob/d4cc502afab09205cb16d73313f9e6103530ef57/Packages/NookWeb/Sources/NookWeb/Profile.swift), [Spaces.swift](https://github.com/nook-browser/Nook/blob/d4cc502afab09205cb16d73313f9e6103530ef57/Packages/NookUI/Sources/NookUI/Settings/Spaces.swift) profile picker/rename and TabsController+Intents setProfile: stable store identity independent of name/space/tab, sharing is intentional, a changed store requires unloading the page. Implement independent CEF RequestContext per opaque 32 lowercase hex ID; default null keeps the old global root, named context cache_path is direct `profile-<id>` child of the locked root, no caller path or symlink, persist_session_cookies. First actual synchronous context + browser creation failed (context still initializing); fix native `on_request_context_initialized` verifies exact cache path and no storage sharing with global or ready peers, then `Profile::prepare($id)` waits in App::go/whenReady Fiber, not nested Cocoa. `WebViewOptions(chromiumProfile: $id)` requires prepared remote named context, fails instead of falling back; system and local-only unchanged. Native registry owns contexts until all pages close, release before CEF shutdown and count context handlers. Product MyPHP Data `profiles.store` outside root keeps only stable ID/name; default original is implicit. Native Profiles menu creates, switches to existing matching tab or fresh blank, renames named stores; tab ownership immutable, Cmd+T and accepted link requests inherit source store, async selection generation avoids late switch. Sidebar prefixes named profile, favicon LRU key includes store ID. Full reset menu explicitly resets Default and all named data, retaining app metadata names; deletion of an individual named profile and private windows remain unimplemented. No Spaces or credential export yet.

Actual `smoke-profiles` passed after async fix: same loopback site default 111111, A empty then 111000, B empty then 001000, second A view shares A; clearing A from second view clears A's other view, default/B unchanged, re-seed A. All handlers 0/0. `smoke-profiles-restart` seed passed, Mac mini restored default 001111/A 001000/B 001000 with encryption unavailable, so separate non-cookie stores persist but full cookie restart correctly fails; test on real desktop keychain remains pending. `smoke-profiles-reset` passed all three populated contexts → root removed, sibling preserved, all three 000000 after fresh launch, handlers 0/0; default-only reset regression passed too. 870 framework checks (343 relevant API/Data + 527 build/declarative/memory), 122 product checks including disk metadata reload, immutable tab/profile routing, label and favicon scope, analysis and signed 367.3 MB macOS build pass. Developer MacBook Air product retest on `6ed92718` / `5f2bcfb` confirmed all requested steps passed: Default 111111, create Work, Work initially 000000 then 111000, Cmd+T in Work shares 111000, switching Default retains 111111, same fixture relaunch retains Work metadata and both stores' data under real keychain consent. This qualifies the two-profile synthetic interactive restart, not a separate three-context automated desktop smoke, rename interaction or production static encryption. No production at-rest encryption or cross-platform claim.

M1.20.4b — Reset/delete one named profile: revisit Nook `d4cc502` TabsController+Intents `setProfile`, `deleteSpace`, and TabsController `forgetProfile`: end/unload pages using the old store, only clear an unshared store, remove its metadata in coordination with the lifecycle. CEF named contexts are retained for the process; no live SQLite/storage deletion or guess at Default's internal path. `Profile::resetNamedOnQuit($id)` keeps the identity; `deleteNamedOnQuit($id)` requests removal of its catalog entry only after a successful result. One in-memory operation at a time, existing cancelResetOnQuit cancels either all or named request, normal App::quit and zero native handles/handlers before exclusive lifetime lock. Retire/delete only `profile-<id>` direct child; reject symlink/mount, unused identity is an empty success, other stores/root untouched. Write pending incomplete result before rename and success afterward, external token/id/deleteIdentity/completed marker. On next launch recheck target/retired absence (stale success downgraded), block reopening an unacknowledged completed target, incomplete retired data requires explicit retry. `namedResetResult()` non-consuming; app `BrowserProfiles::applyNamedResetResult` idempotently saves successful delete to Data, then `ackNamedResetResult($token)`; failure or abnormal exit never deletes metadata, DB failure leaves result for retry. No generic path deletion and no individual Default deletion. Product Profiles > Reset Profile Data… / Delete Profile… named submenus, default Cancel, guards active downloads/current-site clearing, explains all tabs close for engine shutdown, others/settings retained. Reopen manually, show result; no claim of erasing keychain or external downloads.

Actual self-tests on Mac mini: `smoke-profiles-named-reset` passed three independent processes with synthetic non-cookie storage (real keychain unavailable, no bypass): default 001111/A 001111/B 001000; A reset -> 000000, default/B unchanged; re-seed A then delete, default/B unchanged, target/retired absent, sibling settings preserved, handlers 0/0 each. `tests/profile_lifecycle_smoke.php` in AGC Browser builds a separate signed scratch app with the actual product BrowserState, BrowserProfiles/Data, view and bundled App::run; `profile_lifecycle_app.php` drives the confirmed action boundary, real App::quit, result/catalog acknowledgement and three fresh processes against an isolated root. Passed twice: Default/Work/Personal seeded; cancel pending, Work reset -> 000000, Work identity kept; reseed then delete -> target removed, Data initially kept until result, save removes only Work, replay safe, Default 001111 and Personal 001000 after both restarts; all three normal bundled shutdown 0/0, result ACK consumed, external fixture settings kept. 689 framework checks (32 profile fs/lock/result assertions), 126 product checks, analysis/signed product build and all-profile reset regression pass. Desktop visual dialog/click/cancel and encrypted Cookie deletion/preservation across restart remain distinct gates; the automated lifecycle passed without asking developer to repeat it.

M1.20.5 — Private windows: reviewed Nook `d4cc502` Profile.swift createEphemeral/destroyEphemeralDataStore and TabsController.swift attach/detach/profile(for session): a private window owns its temporary tree and data store, ends its private pages on close, never mirrors into saved regular window state. Independently introduce `PrivateProfile::create()` in App::go/whenReady and `WebViewOptions(chromiumPrivate: $context)`; mutually exclusive with named persistent ID, remote preview only, no fallback. CEF creates a separate zero-initialized request context with empty cache_path and no session-cookie persistence; verify actual path empty and no sharing with global/ready peers after async init. No ProfileDirectory creation or persisted ID. Share the object only within one private window. `close()` immediately refuses new pages, native release waits until all page handles of that context acknowledge and are released, even if owner closes early; release registry ref/erase, no forced CEF teardown; normal shutdown releases any remaining owners. Product BrowserApplication owns one regular window and separate private BrowserState per window (own tabs/address/find/download session/favicon cache and explicit memory-only metadata); File > New Private Window (Cmd+Shift+N), New Window opens/focuses regular. Private blank and [Private] sidebar marker, persistent profile menu/actions disabled, no private catalog entries. Capture actual window owner at menu click before deferring, focus-specific Find menu; reject stale regular Profiles submenu from private owner. Window::closed after native acknowledgements drops state and closes private context, all-window download guard on App quit; regular window can close/reopen while private remains. Saved files, OS/network/service traces and installation data outside the private store are not erased or promised absent; no claim of anonymity or forensic wiping.

Self-test evidence on Mac mini: `smoke-private` actual same-origin default 111111, private A 000000 then 111111, A2 shares, B initially empty then 001000, close A with live pages refuses new page but retains owner until acknowledgment, B/default unchanged, new C 000000, private registry and handlers return to baseline while regular page remains alive, final handlers 0/0; no named child directories. `php tests/profile_lifecycle_smoke.php ../myphp private` signed separate product app uses actual BrowserApplication menu and view; two processes, passed twice. Programmatically dispatch real Menu::clicked New Private Window/New Tab/address/Close Tab/New Window to actual window owners, reject stale regular profile submenu from private; actual distinct native windows, private A/B isolation and same A tabs, A close leaves B/regular, fresh C empty, close all private handlers returns baseline, close normal with D open and reopen normal, then quit. Restart verifies Default 001111/Work 001000 preserved (non-cookie fixture), new private 000000, only Work metadata/directory, no private named directory; bundled shutdown 0/0 both. Background encryption unavailable for regular stores (existing gate); private in-memory Cookie/LocalStorage/IndexedDB/CacheStorage/SW tested, not at-rest encryption or external trace audit. 720 framework/130 product checks, analysis, signed 367.3 MB product build, named profile lifecycle regression pass. Automated lifecycle/actual menu handlers verified locally; physical keyboard shortcuts, visual desktop and live private link/download interaction remain separate, no need to repeat automated steps on developer machine.

M1.20.6a — Site permission policy: reviewed Nook `d4cc502` [PageSession+UIDelegate.swift](https://github.com/nook-browser/Nook/blob/d4cc502afab09205cb16d73313f9e6103530ef57/Packages/NookWeb/Sources/NookWeb/PageSession+UIDelegate.swift) media authorization (quiet pages deny, combined camera/mic every part must allow), NookSettingsService/SitePermission.swift host policy. Use Chromium's native per-RequestContext settings, not a duplicate global host-keyed app grant table. Pinned Chromium [content_settings_registry.cc](https://chromium.googlesource.com/chromium/src/+/refs/tags/158.0.8127.108/components/content_settings/core/browser/content_settings_registry.cc) registers geolocation/camera/mic top-origin scopes and notifications requesting-origin scope, unsyncable ASK defaults. `Page::setPermissionHandler` explicit opt-in, bool or typed PermissionDecision Allow/Deny/Dismiss (system bool compatibility); default new prompts denied, no PHP in CEF callbacks. Allowlist camera/mic device masks, geolocation, notifications; refuse screen capture, local network, file system and every other mask; secure HTTPS or explicit loopback HTTP only. Bound one native pending token per page, retain media/prompt callbacks, dispatch on later PHP turn/Fiber, query still pending, remove before native continuation, cancel on navigation/commit, engine dismissal, close and opt-out. Media requires main frame and exact origin; generic CEF prompt lacks frame identity. Actual cross-origin delegated geolocation iframe initially reported top-level origin; fix generic prompt attribution by dismissing when any subframe exists or appears before decision, no assumed frame identity. This gates new prompts; already remembered Chromium choices remain native policy, not a promise of preventing all delegated/background accesses. User-approved media additionally requires app Info.plist usage strings, real AVFoundation TCC authorized (request only if undecided, native completion main-queue with page/token/origin/visible checks, combined request all authorized); no OS bypass or fake device.

Current-origin `Page::sitePermissions($url)` resolves four native content settings through owning browser's RequestContext, `resetSitePermissions($url)` sets only their DEFAULT exact origin scope, cancels same-context/same-origin pending sibling requests (not other contexts); no arbitrary setting/ALLOW or wildcard, does not stop already active captures (close related tabs). Product page registers permission handler before load; background/hidden/stale tab/window dismiss, native dialog explicit Allow/Block/Cancel default Cancel, Privacy > Site Permissions… reads status and confirms reset, custom macOS camera/mic/location usage descriptions. Actual `smoke-permissions-restart` passed: no-handler denied, notification granted, location denied (no actual position), independent named initially prompt then dismiss/default and block, private not inherited, stale origin reset refused, reset exact scope, cross-origin delegated prompt conservatively dismissed after first observed attribution failure; late allow after navigation/close/sibling reset ignored. Repeated dismiss caused Chromium notification prompt suppression, preserve it; separate synthetic context for cancellation tests, no embargo bypass. Restart default geo denied/notify granted vs named geo prompt/notify denied, reset default prompt/prompt, named block kept, handlers 0/0 both. `php tests/profile_lifecycle_smoke.php ../myphp permissions` actual signed product scratch app passed both processes: hidden tab product handler dismissed without remembered change, explicit synthetic notification choices persisted, wrong-tab reset refused and actual product confirmed-reset boundary changes only target, private fresh policy, shutdown 0/0. No real location, notification delivery or physical device test; macOS backstage keychain unavailable unrelated to persisted permission choices. 799 framework/131 product checks, analysis, signed product package and extracted three usage descriptions, packaged private regression pass. Developer MacBook Air screenshot on `f545d546`/`9ac75a6` shows /media with “Microphone granted; tracks stopped”, confirming real microphone stream acquisition and immediate track stop. The developer subsequently confirmed both camera and microphone tests passed, including “Camera granted; tracks stopped”. Real media stream acquisition/stop is verified on macOS; detailed dialog/TCC sequence, location grant and notification delivery remain separate gates; loopback /media fixture is explicit manual button, stops tracks immediately, no upload. Full all-site permission list and auth/certificate workflows follow separately.

M1.21 — HTTP auth / strict certificates / file selection: reviewed Nook `d4cc502` [PageSession+Navigation.swift](https://github.com/nook-browser/Nook/blob/d4cc502afab09205cb16d73313f9e6103530ef57/Packages/NookWeb/Sources/NookWeb/PageSession+Navigation.swift) challenge routing and [AuthenticationManager.swift](https://github.com/nook-browser/Nook/blob/d4cc502afab09205cb16d73313f9e6103530ef57/Nook/Managers/AuthenticationManager/AuthenticationManager.swift): no prompt for quiet/other-host resources; storage is profile-scoped, private never retained. Do not copy keychain persistence, proxy credential handling or local certificate exceptions. CEF pinned [login_delegate.cc](https://github.com/chromiumembedded/cef/blob/8900448/libcef/browser/net_service/login_delegate.cc) dispatches GetAuthCredentials on IO, AuthCallbackImpl posts continuation to its bound sequence. Native short mutex-protected single challenge slot per page, main-queue page ownership copied by value, exact main navigation origin/epoch/host/port, HTTPS or exact HTTP loopback, Basic/Digest only; deny proxies, other origins and schemes. Initial actual no-handler navigation opened Chrome's uncontrolled native login prompt and closing yielded SIGSEGV in Chromium/AppKit window teardown (synthetic .ips frames observed, exact stripped-symbol cause not proven). Fixed CEF documented [disable-chrome-login-prompt](https://github.com/chromiumembedded/cef/blob/8900448/libcef/common/cef_switches.cc) (delegates login to client, not auth/security bypass), production browser process only; no other runtime style/security changes. `Page::setAuthHandler` explicit opt-in, later app Fiber with canonical AuthRequest origin, AuthResponse sensitive fields, no credentials in event/log/catalog, cancel on navigate/stop/close/opt-out and discard stale tokens. Product visible selected window secure native Dialog::login, no app saved credentials; CEF may reuse its same-context session auth cache; no app password manager. Strict certificate on_certificate_error returns false; Chromium non-null setCertificateErrorHandler explicitly Unsupported, no exceptions or trust-store modifications; no client cert selection (continue without certificate), product cert error message. System backends unchanged.

File input: reviewed Nook [PageSession+UIDelegate.swift](https://github.com/nook-browser/Nook/blob/d4cc502afab09205cb16d73313f9e6103530ef57/Packages/NookWeb/Sources/NookWeb/PageSession+UIDelegate.swift) runOpenPanelWith (no agent page, window's panel, multiple/directories flags). Independently opt-in `Page::setFileSelectionHandler(fn(FileSelectionRequest $r) => ... selected files)`; native CEF on_file_dialog only OPEN/OPEN_MULTIPLE modes, main-only secure page (CEF no frame identity); ignore renderer title/default path, bounded literal extension hints/expanded list, no arbitrary filesystem/save/folder picker. One pending callback/token; navigation/stop/close/disable cancels, origin/frame rechecked before return. Trusted app returns explicit absolute regular user-selected files only, list/length/NUL/regular file/symlink/count checks native and PHP, cancel invalid. Product active visible selected window `Dialog::open` system picker, canonical origin, no default path, no concurrent auth/permissions/file prompt; no PHP bridge or filesystem disclosure beyond selected web file input. CEF enforces web activation; smoke-only fixed loopback fixture click symbol and helper absent from production; no general automation API. User-selected file may genuinely be uploaded by the website; no secret paths/logs. Folder upload, save mode and persistent file-system access remain unsupported.

Self-tests: smoke-auth real loopback Basic 401 without handler, correct grant, same-context cache, named retry after incorrect synthetic credential, private grant/fresh private 401, Digest grant, cancellation/cross-origin iframe no app callback, stale navigation and close answer rejected, handlers 0/0; after Chrome login routing correction no recurrence of initial crash. `smoke-certificates` newly generated self-signed TLS certificate without installing trust, actual -202 fail before auth, non-null exception handler refused, two passes incl final build; `smoke-http` real HTTPS/history/file-userinfo rejection passed. `smoke-upload` actual CEF user-input event and multipart POST with two generated text files verified bytes/count server-side, single/multiple grant, default deny/cancel/invalid directory/folder/stale/close, two passes, handlers 0/0. `php tests/profile_lifecycle_smoke.php ../myphp auth` actual signed scratch product, real BrowserState hidden-tab auth cancellation without dialog, explicit synthetic callback default grant/cache/new tab, named and private fresh 401, named grant, normal quit 0/0. 804 framework/131 product checks, analysis, final signed app 367.3 MB, nm confirms production host has no synthetic click symbol; persisted permission restart regression also passed. Physical secure login/open-panel clicks and real remote account/auth schemes, enterprise client certs and file folder upload remain separate—not qualified. No real credentials or files used; no need to repeat native transport tests on developer machine.

M2.1 — Spaces and Arc-style sidebar shell: developer explicitly requires UI 1:1 against Nook's current Arc-style reference, with independently implemented native MyPHP controls (no GPL code/branding/assets). Reviewed Nook `d4cc502` [dark screenshot](https://github.com/nook-browser/Nook/blob/d4cc502afab09205cb16d73313f9e6103530ef57/assets/screenshot-dark.png), NookDesign.swift sidebar inset 8, URL control 36, page inset 10/radius14, sidebar row/toolbar/footer, SidebarHistoryButtons.swift arrow.left/right/reload, SpaceSwitcherTitle.swift title/hover actions, SpacesList.swift and SidebarWidth.swift switcher (4pt gaps, 8..24pt items, compact dots below 22, horizontal overflow), TabsController+Intents/TabsController per-space selectedItemBySpace, dataStoreID/profile ownership. Preserve MyPHP desktop 220pt sidebar/HIG system metrics and natural material rather than faking Nook custom theme; layout placement matches reference (traffic-light-side navigation, address below, space heading, then tabs, bottom centered dock + add, no detail toolbar while sidebar is open). No fake favorites/pinned tiles yet; actual URL command palette, hover close, favorites/pinned/folders, custom themes/swipe and pixel comparison follow. Generic framework NavigationSplitView now honors desktop sidebar ListView::toolbar (toggle next to controls), safeAreaInset top/bottom while keeping native tagged row choice, tagged row contextMenu, and detail toolbarVisibility(hidden, for:navigationBar); default other apps unchanged. Product uses only those declarative APIs, address FocusState keyed as before, detail fallback toolbar when sidebar hidden, page inset/radius from reference, native symbol Space icons and hover heading actions, no external artwork.

Data: additive BrowserSpaceRecord table in existing profiles.store (no profile data migration), opaque ID/name/icon/position/selected/profileId, initial Personal with Default profile, one selected record, independent tab sets per space (immutable spaceId and profileId), visible tabs only active space; remembered selected live tab per space, Cmd+T/link inherits owner. Spaces menu plus bottom switcher create/switch/rename/icon/delete; choose existing named/default login context when creating, multiple spaces may intentionally share one profile. Selecting an unused profile creates its first named space; never silently move a page to another profile. Deleting space explicitly closes its tabs (active downloads guard), keeps profile data; at least one space, profile delete refused while referenced (also guard catalog result). Private window uses separate memory catalog, no persisted space. Selected space/name/icon/profile persist, tab URLs still session-only. Named context stays lazy until real navigation in Fiber, per-tab generation discards stale prep/close/Stop; restored named blank tab can safely navigate without startup keychain rush. Actual `php tests/profile_lifecycle_smoke.php ../myphp spaces` signed product passed twice: Personal/Research same Default 001111 separate tabs; Work initially 000000 then 001000, Work Research shares Work but separate tabs; actual native Spaces menu and new-tab owner, selected tab/draft follows, delete Research retains Default data, referenced Work delete refused; rename/icon/selected Work Research persists, next process has only one lazy blank then named navigation 001000, Default 001111, private fresh 000000, both normal shutdown 0/0. Packaged named/profile deletion (remove referencing space first), private, permissions, auth regressions passed. 762 framework/144 product checks (including additive M1 metadata migration and bottom-dock geometry), benchmark 30 frames and signed 367.4 MB product. Actual native screenshot attempted on Mac mini with isolated shell-only project (no CEF) twice, did not settle; control `examples/hello` also did not answer eval. No real screenshot/pixel parity asserted; developer macOS screenshot review required for UI target. No encrypted-cookie test repeated; earlier profile storage gates retained.

M2.1 visual follow-up: developer supplied side-by-side actual AGC and Nook window screenshots. Observed sidebar nav toolbar overflow (only Back and » instead of Back/Forward/Reload), full URL always editable with separate site settings icon versus compact host/path surface, space heading/dock selected styling. Reviewed Nook URLBarView.swift at `d4cc502`: separate host and faded path, head truncation preserving terminal host, non-default port retained, HTTP insecure mark, hover site settings, click-to-edit. Keep framework desktop 220pt native geometry (reference custom sidebar/theme differ), no fake favorites/folders before actual features. Fixed generic sidebar-owned toolbar reserve: toggle immediately follows system controls, compact internal toolbar padding 0/gap 2 with native 28pt controls; default toolbar unchanged. Added SwiftUI `truncationMode(TruncationMode::head|middle|tail)` for plain single-line Text measured candidates (tail existing unchanged) so long host retains suffix. Product idle address rounded 36pt capsule, semantic neutral fill, host/path separate, non-default port and insecure mark, hover settings button, clicked/Cmd+L restores full URL native FocusState, blank/new-tab paste unchanged; space title muted and current dock item neutral selected surface. 723 framework/148 product checks including simulated 78pt native controls reserve with all 3 nav buttons, head suffix and middle/tail actual painter strings, compact host/path/port/HTTP and click focus, benchmark 30 frames, real packaged Spaces/private lifecycle regressions and signed 367.4 MB. Initial developer screenshot compared; updated physical screenshot needed, no pixel parity claim. Favorites/pinned/folders, hover tab close, address suggestions/command palette and custom Space theme/resizable sidebar remain subsequent reference features.

M2.2a — Saved destinations and empty-space refinement: developer's updated side-by-side screenshot confirms all three navigation buttons fit and selected dock surface shown; remaining blank-state differences were a logical New Tab row, initially focused text field and centered placeholder text versus Nook empty space/idle URL surface/rounded empty page. Reviewed Nook `d4cc502` App/NookCommands.swift (New Tab opens palette, Cmd+D toggle pin from KeyboardShortcut.swift), NookTabsCore Model/TabTree Parent.favorites/pinned(spaceID), TabContextMenu.swift placement labels, PinnedGrid.swift max four columns, 48pt tile/minimum and 8pt gap, Pin original destination behavior. Product New Tab now creates an address draft only (new keyed FocusState even repeated Cmd+T), no tab/renderer until real URL submission, blank startup/switch idle; blur cancels unused draft, existing page stays visible while editing new URL (inline edit first; full command palette later). Native tagged sidebar now also renders Divider and untagged Button actions inside the same scrolled list without choosing a data row. Actual favorites grid above space heading (48pt/radius12, reference adaptive columns at standard 220pt width fits three, three visible rows then scroll to keep tabs reachable), persistent pinned rows above separator/New Tab/ordinary list, private explicit disclosure, regular blank rounded surface with no placeholder text. Real per-space destinations only, no fake tiles; native SF/favicon images, neutral selection, custom theme/width and drag/hover-folder later.

Data additive BrowserSavedRecord in profiles.store stable savedId/spaceId/kind/title/original URL/position/bounded PNG Blob. Pin to Space (Cmd+D toggle) / Add to Favorites in context menu moves actual live tab by savedId, no renderer duplicate; open saved focuses existing or lazy creates correct space/profile; close unloads live page keeps saved record, unpin/remove keeps live ordinary tab, move kinds retain saved identity. Saved original URL/icon not overwritten by live navigation (only exact saved document icon event), per-tab PNG attached to decoded image, persisted icons decoded after first frame, cache scoped profile; deleting space atomically deletes its saved entries but retains Profile. No saved catalog entries in private, no ordinary session restoration yet, folder hierarchy/drag reorder next. Actual packaged `php tests/profile_lifecycle_smoke.php ../myphp saved` passed twice: real two distinct CEF PNG icons, favorite/pinned metadata and exact original URL/icon through same-origin live navigation, Cmd+D handler, close/reopen new page without duplicate, two-process restore stored icon hashes/lazy decoding, Unpin retains live tab, Work saved item opens own context, both shutdown 0/0. Draft changes regressed actual packaged spaces/private/permissions/auth/named profile lifecycle all pass; headless tests verify empty/no renderer, draft paste/blur, actual grid/pinned row, migration/ownership/cascade; 766 framework/157 product checks, benchmark 30 frames and signed 367.4 MB package. Actual revised empty/favorite grid screenshot and physical drag/folder/command palette parity pending. User screenshot confirms top navigation correction only, not pixel parity. No real saved URLs/icons used in tests.

M2.2b — Address panel visual correction: developer's paired screenshots rejected inline editing; reference Nook `d4cc502` CommandPaletteView.swift, TabSuggestionItem.swift and URLBarView.swift show anchored search, 46pt-style action rows, selected accent row, current vs new tab submission and IME candidate priority. AGC now keeps the idle address control and overlays a 350pt panel at (8,40) (measured from the supplied screenshot), with plain focused field, real local live-tab matches, title/favicon/Space label, row highlight, arrows/Return, Escape and outside-click dismissal. Same-profile other-Space tabs are labeled and switch their owner; no other-profile or other-window suggestions and no remote typing requests. New Tab never creates a placeholder; typed submit retains current-vs-new intent. Stable outer overlay preserves page IDs and selection lifecycles. Browser-specific 236pt sidebar fits four 49pt tiles with 8pt gaps, stable columns even when partly filled, space heading without redundant dot; generic HIG width unchanged. App accent stays system-controlled pending Space themes.

Evidence: 172 product checks (panel crosses sidebar, focus/paste, row click, outside/Escape, keyboard selection, same-profile Space and foreign-profile refusal, four-column geometry); signed saved seed/restore real CEF pages and actual menu handler switch existing page, no duplicate, both shutdown 0/0. On the background Mac the normal screenshot automation timed out again; an isolated native GPU window fixture with synthetic live-tab metadata, direct last-frame capture, showed the actual 350pt panel and three rows. Selected fallback icon contrast fixed and re-captured. This capture excludes system traffic lights/physical input and does not prove CEF compositing in a foreground window. Full command palette/history/remote suggestions, Space theme, resizable sidebar, folders/drag and physical screenshots remain pending. Framework Input::textKey now leaves app key handlers to the native IME while marked text exists (both ordinary TextState and custom client); focused regression demonstrates native marked-state candidate priority.

M2.2b typography follow-up — Developer side-by-side at 2× rejected the search glyph and inconsistent text sizes. Checked Nook v1.7.0 `d4cc502` NookDesign.Font/Size, URLBarView, CommandPaletteView and TabSuggestionItem; tagged v1.0.4 MiniCommandPaletteView shows the compact anchored variant and 24pt icon chips, 14pt favicons, 13pt title and 12pt action roles. Current tagged source uses a different palette from the supplied screenshot (wide centered/neutral, no Contact the Team); exact installed version still unknown. Target the supplied image: 350pt panel, 9pt inset, 34pt header + 8pt result gap, 46pt rows/4pt gaps, 13pt medium field/action and semibold titles, 12pt regular magnifyingglass, 13pt semibold arrow. Search-help info button has real explanatory dialog; no fake contact destination. System theme remains unchanged.

Framework root causes: explicit ImageView fonts were multiplied by 1.2 and forced into a square; native explicit symbols now honor the actual point size/weight, aspect and backing scale. Editable text previously flattened Medium to Regular and Semibold to Bold; preserve exact weight in simple shaping style bits while retaining legacy 400/700 cache keys, translate Android JNI weight ABI, Pango/DirectWrite and CoreText. Load AppKit/UIKit before the first CTFont to avoid late-bridging exception (observed in standalone probe); release original when creating trait copy. Measured native 13pt prompt 137.18pt Medium, 152.40pt for former 14pt Bold. Old default 15.6pt magnifier ink 28×34px; 12pt regular native 2× ink 26×23px. Actual direct native GPU capture of synthetic three-tab fixture at 2×: prompt ~274px, glyph ~26px, first row y=102px from panel top (reference ~272,24,103 respectively); no system traffic lights in GPU capture. 567 framework checks (Windows native checks skipped on Mac), 174 product, signed CEF saved regression 0/0, 30-frame benchmark. User foreground acceptance and matching installed Nook version, Space theme/hover/animations still pending. No cross-platform GUI claim.

M2.2b reference correction — Developer clarified the earlier comparison screenshots were Arc, not Nook, and explicitly chose current Nook source as the primary baseline. Re-read Nook v1.7.0 `d4cc502` NookCommands.swift, CommandPalette.swift/View, TabSuggestionItem/GenericSuggestionItem, URLBarView, NookDesign Font/Surface/Radius/Spacing, SidebarWidth, PinnedGrid and SpaceView.newTabButton. Replaced Arc-derived 350pt shared panel with distinct global and clicked-address presentations: Cmd+T/New Tab and Cmd+L/Open Command Bar use centered 765pt width (window width minus 20 below 785), 328pt placement region, radius24, raised semantic surface, heading 17pt semibold, 13pt regular symbol, neutral .08 selected/.045 hover, 46pt rows/5pt gaps, 13pt semibold title and 12pt medium action; typed URL/search row has no tab action. Cmd+L prefill replaces current destination; Cmd+T creates only after submit, leads with matching open-tab prefix as reference. Clicked URL expands 440pt (window minus32), radius15, 50pt header, 12pt medium input, 16pt search symbol, 45pt rows/20pt icon/11pt host, only current Space initial suggestions. Both select initial URL on fresh keyed field (MyPHP TextField::selectAllOnAppear convenience), preserve caret on rebuilt frames, IME priority and no background native duplicate. No fake Arc info/contact row. Browser-specific standard sidebar260 with adaptive four 55×48pt favorites, 8pt gaps/inset, page inset8/radius14, 36pt New Tab/2pt vertical inset and real shortcut hover. Framework default desktop width unchanged.

Evidence: 442 framework checks incl generated API/usage/install, 180 product headless checks (centered/narrow/anchored dimensions, weights, prefill selection, keyboard, cross-space/profile guard), 30-frame benchmark, actual signed saved CEF phases both0/0 with Cmd+L command menu prefill and Cmd+T live reuse. Native GPU 2× synthetic captures of both distinct panels, no system lights/physical input. Current source baseline now resolved; full actual foreground Nook comparison, recent ordering, history/remote search/autocomplete/site search/lookup, theme, resize/drag/folders remain separate. Semantic surfaces and native system control defaults retained; no claim of complete visual parity.

M2.2c1 — Space themes and adjustable sidebar. Reviewed Nook v1.7.0 `d4cc502` SpaceTheme/SpaceThemeEditor/ThemeCanvas (normalized puck, derived analogous/complementary hues, OKLCH intensity/inactive dimming, tile colors, 300pt panel/canvas, dot pitch7, key40/companion28/ring4, grab offset, bottom14pt controls), SidebarWidth/SidebarDrag/SidebarResizeView (standard260/min164/max500/hide82/snap14/leave speed50, 8pt seam handle/inset10, double-click reset, hide retains start width). Independent PHP BrowserTheme uses standard OKLab/sRGB gamut reduction, real 1–3 color puck canvas, nine working swatches, intensity/reset; custom chrome fills sidebar and page gutters, favorite/dock colors follow Space. Draft previews live, persists on gesture end/buttons/editor close, not repeated writes during drag. Additive Space fields, singleton BrowserPreferences regular width outside CEF; private memory defaults/no persistent theme. Pointer resize supports clamp/snap/velocity/hide/reset, native cursor. Framework explicit NavigationSplitView color/gradient spans both columns without default opaque fills; existing native defaults unchanged. View::pointerStyle uses system cursor bridge.

Evidence: 785 framework, 203 product headless (actual press/drag/release/seam/double/snap/max/hide, puck/companion/wheel/swatches/intensity, store reopen/isolation and previous schema migration), benchmark and generated API; signed Spaces two-process distinct themes/340 width and default/named/private isolation, saved CEF regression both 0/0. Native synthetic GPU 2× capture shows wider sidebar and three-color editor/gradient; no physical pointer or foreground CEF screenshot claim. Nook preset pages/tone, per-Space forced appearance (system controls retain native appearance), texture/noise dial and snap haptics still pending; no fake controls. Developer requested agent-owned UI verification, no repeated developer screenshot requests.

M2.2c2 — Theme presets and noise. Reviewed Nook v1.7.0 ThemeSwatches/ThemePresets, NoiseKnob/ScrollCatcher, FilmGrain, SpaceChromeBackground and SpaceTheme: three pages of nine22pt swatches/20pt arrows, grayscale tone distinct from zero saturation, 56pt texture dial with click-to-cycle and ±135° drag, four periodic textures at backing-pixel scale, opacity grain×.4, discard pass when zero; companion gradients diagonal. Product reference pastel/muted palette converted from P3 to sRGB swatches, independent OKLab forward/inverse, tone cleared on puck movement, additive tone/grain/texture fields persisted on drag completion; 27 real colors and gray tone, dial click/drag. BrowserThemeTexture independently generates four wrapped deterministic premultiplied-alpha tiles (256/192/300/128px, grain/local blur/diagonal/twill), cached once; first construction measured7/10/25/2ms, not per-frame. MyPHP ImageView::resizable(resizingMode: ImageResizingMode::tile) repeats bitmap at window backing scale, clips partial tiles via atlas UVs. Stable background wrapper, explicit clear split surface only for custom theme, noise behind controls, no forced system appearance.

Evidence: 812 framework, 218 product (actual paging/gray/texture tap/rotation/zero-pass/4 distinct cached tiles/reopen/legacy migration, tiling9quads/partial edge), benchmark and generated API; signed Spaces two-process restored denim/tweed/gray tone/strength and named/default/private isolation, 0/0. Native 2× GPU fixture capture shows actual dial and denim chrome (not physical input or foreground CEF image). Remaining: exact P3 colors, preset previews, per-Space appearance scope without forcing native controls, noise wheel/adjustable accessibility and snap haptics, foreground comparison; no fake controls. Next tab hover close and saved states.

M2.2d — Tab hover controls and saved lifecycle. Reviewed Nook v1.7.0 `d4cc502` NookUI/Rows/SpaceTab.swift, PinnedTabView.swift, NookDesign.Tab/Size, TabsController.hasLeftHome/resetToHome/unload and TabContextMenu. Source: 36pt row/13pt medium title/16pt icon/radius12, 20pt trailing button/12pt medium SF symbol, hover X ordinary, synced loaded minus unload, unloaded X remove; .55 unloaded content, 20pt favorite icon, 14pt hover return-home corner and neutral/themed hover/selected fills. Independent product uses saved identity keyed apart from selection tag, loaded or pending live logical tab vs durable record, live title/favicon shown while open (no cross-origin saved fallback), origin+normalized path drift (query/fragment and trailing slash ignored; unlike Nook different scheme/port is treated as different home), Reset to Pinned URL navigates same owned CEF page, minus goes through existing close/download/ack ownership, X on unloaded removes metadata, unpin keeps live ordinary tab. Favorites get actual unloaded/loaded shade/reset affordance without selecting tile. Framework tagged Label/Text rows support sidebarTrailing(fn(bool hovered)=>View|...), explicit id separate from tag, row font/height/radius/content opacity; child button consumes click before parent selection. Real GPU screenshot exposed rich single-line weighted text spilling past pill: Layout width-limits rich single-line to one line with ellipsis and Painter clips excess; divider padded face corrected with 1pt frame. No default native row style changes for unmodified apps.

Evidence: 813 framework checks and 230 product (actual pointer hover/click nonselected row, minus retains saved item/selection, stable id after unload, X deletes only unloaded record, drift/reset affordance, overlay button distinct from tile, medium rich ellipsis), generated API and 30-frame bench. Actual signed saved lifecycle: navigate off home, reset same CEF tab without duplicate and original title/PNG/URL unchanged, unload/reopen new page and unloaded removal; saved and Spaces (theme/profile/private) two-process 0/0. Native synthetic 2× GPU capture confirmed loaded/unloaded contrast and corrected title ellipsis/divider; background Mac did not reliably redraw on synthetic hover, physical hover not claimed (headless hit routing verified). No repeated developer screenshot requests. Rename/audio/multiselect/close animation/favorite glow and nested folders/drag remain separate.

M2.3 — Persistent nested folders and drag reordering. Reviewed Nook v1.7.0 `d4cc502` NookTabsCore TabTree/TabTree+Changes (maxFolderDepth 5, cycle/depth validation, folders-first alphabetize, subtree delete), TabFolderView/FolderContextMenu (20pt desktop indent per depth, open/closed folder icon tinted by Space accent, child count, hover ellipsis menu, Rename/Add Tab/New Folder/New Folder Inside/Alphabetize/Collapse All/Expand All/Delete) and SpaceView drag zones. Additive BrowserSavedRecord fields (`parentId`, `open`, `kind='folder'`) persist folder hierarchy and expanded state in `profiles.store`; Favorites remain flat (`parentId=null`). BrowserSavedItems enforces max depth 5, rejects cycles and cross-space parents, flattens the pinned outline in display order, and atomically deletes folder subtrees while BrowserState closes any live CEF tabs inside deleted folders. Sidebar rows support pointer drag reordering across favorites, ordinary tabs, and pinned items/folders (dropping over a folder moves the item inside and expands it). Framework: NavigationSplitView tagged rows now forward leading padding, borders and DragGesture without breaking native selection, and build sidebar content once per frame; Runtime::draggableAround and View::dragGesture preserve full press-origin translation when a DragGesture on a Button wrapper promotes from a child press.

Evidence: 845 framework checks (including nested sidebar row indentation, DragGesture without selecting row, and promoted Button DragGesture keeping full translation without click), 248 product headless checks (5-level nesting, 6th-level and cycle rejection with error reporting, alphabetize folders-first, 20pt indent, click collapse/expand preserving active tab, pointer drag reorder of ordinary tabs and favorites, drag-into-folder, disk reload persistence, subtree delete closing live tabs), 30-frame benchmark, and generated API reference current. Real signed CEF `saved` and `spaces` two-process regressions passed 0/0: nested folders and pinned item survive restart, lazy reopen inside nested folder works, deleting folder closes its live CEF tab cleanly. Native 2× GPU fixture capture verified indented nested folders, theme-tinted icons, child counts, and loaded/unloaded opacity. Live drop-line animation, inline folder rename, multi-selection drag and cross-section drag remain subsequent.

M3.2 — macOS Chromium bundle locale pruning (`chromiumLocales`). Audited the 367.4 MB `AGC Browser.app` bundle: 51 MB of the 89 MB CEF `Resources/` directory consisted of 220 `.lproj` locale packs, whereas `en`, `en_GB`, `zh_CN`, `zh_TW` total 2.3 MB. Added optional `chromiumLocales` (`list<string>`) in `myphp.json` and `CefSdk::pruneLocales()` invoked in `CefSdk::stageBundle()` before codesigning; omitting `chromiumLocales` keeps all locales unchanged, invalid locale codes are rejected, and `en` is always retained as Chromium's fallback. Configured `AGC Browser` with `["en", "en_GB", "zh_CN", "zh_TW"]`.

Evidence: 392 framework checks (`build` 279 + `cef_sdk` 113 including `CefSdk::pruneLocales` retention and invalid-code rejection). Actual macOS arm64 signed `AGC Browser.app` shrank from 367.4 MB to 319.4 MB (-48.0 MB / -13.1%) with `codesign --verify --deep --strict` passing; real signed CEF `spaces` two-process lifecycle smoke built with pruned locales (319.4 MB) passed 0/0. Further binary/resource stripping, delta updates and M4 Windows/Linux Chromium remain subsequent.

M2.7 — Inline tab/folder renaming, cross-section sidebar drag, and horizontal trackpad Space swiping. Reviewed Nook v1.7.0 `d4cc502` SpaceTab.swift, TabFolderView.swift (`SidebarRenameState`, custom tab title overriding live page title + Reset Tab Name, inline TextField commit on Enter/blur and cancel on Escape), SpaceView drag sections, and SidebarSpacePager horizontal swipe. Added `View::onScrollWheel(fn(float $dx, float $dy, bool $precise, bool $momentum): bool)` in MyPHP (forwarding scroll events to `NavigationSplitView`'s sidebar column while leaving vertical scrolling and native tagged selection intact) and allowed inline `TextField`/`Stack` rows in native tagged sidebars. AGC Browser now supports inline renaming of folders, pinned tabs and ordinary tabs (`Rename` / `Rename Folder` / `Reset Tab Name`), cross-section dragging (ordinary tab dragged upward into pinned/folder, pinned dragged upward to Favorites or downward to unpin, favorite dragged downward to Pinned), and axis-locked horizontal trackpad swipe over the sidebar to switch Spaces with a 0.35s cooldown.

Evidence: 320 framework checks (including `onScrollWheel` horizontal wheel delivery on `NavigationSplitView` sidebar), 305 product headless checks (inline folder rename, custom tab name surviving title updates + reset, all four cross-section drag paths, axis-locked horizontal Space swipe + cooldown + vertical scroll passthrough), 30-frame benchmark, generated API reference current, and real signed CEF `spaces` & `saved` two-process regressions 0/0.

CrashReporter first slice: opt-in local/independent upload, locked per-process session markers avoid mislabeling another live instance, PHP exception/fatal structured projection and reserve; next-launch matching macOS two-JSON `.ips` PID, bundle and launch/capture times, faulting thread symbol/image UUID/relative offset only. No raw messages/paths/args/logs/device ID or memory. Unmatched exit explicitly unclean. Private bounded atomic report spool, ACK-id removal, HTTPS-only no redirects in both HTTP transports; actual static macOS bundle metadata carries framework/CEF versions. AGC Browser debug preview locally captures before CEF, upload disabled. AGC Server already has unified crash tables/admin; add default-disabled dedicated token, strict schema/idempotent private route, no webhook/public view/list/groups or legacy impersonation, reuse retention. Tests: 397 framework checks including real child exception exit255, queue/live/normal/unclean/native synthetic/ACK, both HTTP no-redirect; server 4 tests/39 assertions SQLite (including retention), AGC 105 checks and signed build metadata verified. Actual macOS app crash recovery/permission and HTTPS deployed token/consent remain pending; no production token/data, other platform collectors and symbolication future.

CrashReporter share follow-up: developer approved private automatic upload plus explicit public link sharing using AGC Server's existing `/api/crash-report`. Add `shareEndpoint` independent from upload, one retained sanitized latest after private ACK, `canShare/shareLatest`, discard clears retained copy; only explicit UI consent invokes share (HTTPS no redirects). Server strict schema `share:true` creates idempotent separate SharedMyPHP row with unguessable `myphp_share_<id>`, returned view_url/view_path, no webhook, not enumerated publicly; private rows remain admin-authenticated detail only and legacy cannot impersonate reserved types. Client validates ID/path and builds same configured origin, never arbitrary returned host. AGC Help > Share Crash Report with consent, clipboard and link. 406 framework checks, server SQLite 4 tests/52 assertions, 105 product checks/signature. Actual deployed HTTPS share/link and native dialog retest pending; no real report uploaded by this task.

## Microphone sessions in the live translation example

The former framework example is now maintained as the independent [Live Translation app](https://github.com/owner888/live-translation) and uses only PHP app code. The current macOS and Android app uses two reciprocal Gemini Live sessions with explicit microphone buttons and optional automatic speech playback; macOS supports independent device outputs and Android uses its JNI audio bridge. The following notes record the earlier macOS implementation and experiments that informed it.

The original macOS example ran entirely in PHP. `Audio\Capture` requests access via AVFoundation with `ObjC::noopBlock()` because its completion can be on a foreign thread; a fiber polls the authorization status. `Native\AudioQueueInput` uses `AudioQueueNewInput` with `CFRunLoopGetMain()` and common modes, exactly as the existing output queue does. The native callback only copies completed PCM16 buffers and re-enqueues them; the application fiber drains the bounded two-second queue outside the callback. `Audio\PcmStream` pushes PCM16 into a `Source` and the existing `Player`/`Mixer`, without the file decoder's read-ahead; an empty queue returns no samples and no EOF, so silence does not end a live stream.

The native `Plugins\WebSocket\Client` shares `Dialer` and `Conn` with the page plugin without exposing their internal handshake through IPC. Its nonblocking poll is driven by `App::go`/`App::sleep`; cancelling an incomplete handshake destroys the generator and releases its transport in `finally`. After Gemini's `setupComplete`, the example sends 16 kHz PCM in 100 ms chunks, with a two-second outbound bound, and plays the returned 24 kHz PCM with a five-second input bound. Stop closes capture, socket and playback, and invalidates the generation of its fiber, so a late permission or connection never restarts recording. End on backlog, changed audio devices or a closed session rather than silently dropping audio. Capture continues during playback, so headphones are recommended.

Original and translated transcriptions are independent deltas, not paired sentences; PHP retains bounded rows per stream with stable IDs. The target is fixed during setup. Auto detection once misclassified a live Mandarin speaker as Vietnamese; the example defaults to `inputAudioTranscription.languageCodes: ["zh-Hans"]` with target `en`, and allows auto or another source hint. Gemini accepted that configuration and returned `zh` to `en` for synthetic Mandarin; hints are not guarantees. Preserve the service's input/output `languageCode` independently of the configured hint and target; partials can omit it, so the heading shows the last actual value and logs use `-` for a missing code. Debug logs record metadata, with transcript text only on explicit opt-in; a synthetic English sample verified Gemini returned `en` and `zh-Hans`. `GEMINI_LIVE_MODEL` accepts a short model ID with version dots. The standalone app's `tests/ui_test.php` checks its protocol and UI; the framework's `pcm_stream_test.php`, `audio_capture_test.php`, and `websocket_test.php` check playback, microphone bindings (no recording) and native connections. An earlier live smoke check sent a generated synthetic WAV through the PHP client and measured time from the first input packet to source/translated captions, first PCM and first non-quiet PCM (amplitude >= 500/32768), not physical playback. In one English-to-Chinese test with 100 ms packets these were 2.91, 3.11 and 3.16 s (first PCM and non-quiet PCM coincided); a 40 ms packet experiment returned non-quiet PCM after 3.61 s, so keep Google's recommended 100 ms rather than assume smaller packets improve the service latency. In a Chinese-to-English test the first translated caption was 3.31 s and first non-quiet PCM 3.50 s. No Swift runtime helper or extra compiler is required by an example.

Face-to-face mode polls two Live connections in a single app fiber, sharing one capture queue. Each button selects one direction; drain already-completed input buffers before changing the turn. Pass real PCM only to that direction and equal-length silence to the other, keeping both streams aligned and allowing model output to continue after End Turn. An experiment with `audioStreamEnd` did not reliably flush the specialized continuous translation model, so use silence explicitly (it may consume quota). Shared `CaptionPair` preserves separate original/translated streams and diagnostics per direction. An earlier conversation smoke check sent two synthetic turns over concurrent connections, obtaining both Mandarin→English and English→Mandarin results.

`Audio\DevicePcmStream` reuses `PcmSource`'s bounded raw PCM queue, with an independent `AudioQueueNewOutput` on the main run loop. Set and verify `kAudioQueueProperty_CurrentDevice` before enqueuing four 20 ms buffers; never intentionally route a missing UID to the default. This is independent of the existing default mixer and other platform backends. For face-to-face playback the user's headphone stream can play immediately; the partner's loudspeaker stream is held while a speaker turn is active and fed from a bounded 30-second queue after End Turn (trimming the oldest audio rather than aborting the session, and clearing leftover audio when a new turn starts) (keep turns short). There is no acoustic echo cancellation. A silent native test verified the pinned default UID opened without audible audio; actual simultaneous AirPods/speaker playback requires device verification.

## Why ext-ffi and not an extension

- **Android PCM output**: the Android backend used to throw from `media()`, leaving `Audio\Output` running its silent `NullDevice`. `AndroidAudio` now opens AAudio through FFI, requests low latency, verifies the mixer format (48 kHz stereo float) and uses the buffer size actually granted by the OS. It primes the queue before starting, polls frame counters on the PHP loop, writes with a zero timeout and preserves the unwritten suffix on a partial write. No PHP callback runs on a native audio thread. Disconnects use `Output::lost`; the shared output still closes after idle. A release Piano on Android 17 negotiated MMAP; the first cold tune starved the loop while other note samples were synthesized. Piano now prioritizes the selected tune's missing samples before starting its clock and suspends eager synthesis during playback; a cold-launch tune then advanced to 829824 frames read with zero xruns in the OS counters. The piano's compact one-octave view uses the same scaled geometry for painting and hit testing. No video decoder or input capture was added.
- **Phone resources**: Android and iOS used to copy only the `resources/` directory with separate shell filters, ignoring `myphp.json`'s listed resources. Widgets and Files consequently failed to start from a release APK. Both packagers now call `scripts/copy-phone-resources.php` using the desktop `Resources::collect/copy` rules, with Android/iOS recognized platform directories and reserved bundle names. Both examples list `icons` and read them from `App::path(PathName::Resources)` in bundles. Stock source runs use their source directories. Glass uses an explicit color pattern if the Mac desktop photos do not exist; Notes uses a navigation stack on phones and retains the split view elsewhere.
- **Android embedded WebView**: creating the first Java page from `whenReady` aborted ART on Android 17 at `Thread::InitStack`, just as a native power call did on Android 12. `Android\Page` queues creation, loading, evaluation and destruction with `App::later` (Java already posts them to its UI thread), preserving order on the pthread stack. `Android\Window::drawFrame` now presents the runtime's `webPlaces`, mapping them to window points, and `Android\WebView` only queues changed pixel placements. A local test page rendered below a declarative native header and its JavaScript button responded on Android 17. An embedded WebView now receives both the full frame and its visible intersection, with pixel-rounded edges. A clipping FrameLayout contains the full-size browser offset by the intersection's origin; it clips drawing and touch dispatch without reflowing HTML. The main page stays outside this wrapper. Native popover compositing remains unsupported. The Form example formerly used a fixed 320pt input beside a 70pt label, which exceeded a phone's available width after padding. It now measures the available width with GeometryReader, stacks labels and settings under 480pt, and uses the same bindings and message handler with a touch Send button; wider layouts retain keyboard-oriented controls. All activity WebViews receive onPause/onResume (including ones created while paused); Android dispatches hardware keys to a visible focused browser, while a down event on the native surface restores its focus. The main HTML window now queues `Page::showMain` before loading; the Java activity places the system WebView with MATCH_PARENT and system/IME margins, hides the SurfaceView, bypasses the PHP key forwarding, and handles browser history before the app's Back. EGL is initialized only for a native frame callback. Unlike embedded views, the main browser has its native JavaScript interface removed and file/content access disabled before the first load; PHP also rejects its incoming bridge messages. The JIT benchmark's long-running monitor repeats checked workloads after a 30-second delay, retains only the latest report, and logs allocator/GC/OPcache/JIT counters without forcing garbage collection; these measurements are separate from OS process memory and GPU frame timing. The first long run exposed roughly 1 MiB of retained PHP memory per benchmark round, reproduced on desktop without JIT: passing a PHP closure directly to qsort repeatedly generated native callback trampolines. Retaining one FFI instance, buffer and callback in a C struct holder made repeated rounds flat on desktop. The benchmark has a repeated-run heap regression check; old timing and heap series must not be mixed with the corrected callback workload.

Inline HTML and HTTPS navigation, keyboard input and background/resume were verified on Android 17; the HTML sample's button and text input also worked on an Android 12 user build with SELinux Enforcing. Native form keyboard insets and an embedded WebView's rendering and button were rechecked after moving the insets listener to the activity root. Full trusted-origin IPC/preload and scoped local frontend loading remain separate work.
- **Phone photo and file examples**: Photos formerly opened a folder using a desktop-only dialog. It now queues the image-only system picker after the frame, retains exactly the selected copies (not their surrounding directory), handles decoding failures, and provides single-tap viewing and Back. Files formerly displayed a desktop sidebar on the phone; its single-column NavigationStack now keeps independent folder states in the router history, shows app locations and file details instead of invoking Finder or external file URLs. The desktop grid/table remain unchanged.
- **Trap: JNI calls inside a PHP Fiber crash Android ART with `StackOverflowError`**: PHP Fibers switch `SP` to a heap-allocated `make_fcontext` stack outside the pthread stack bounds; Android ART's JNI stack-overflow check aborts (`No pending exception expected: java.lang.StackOverflowError`). Keep `MyPHP\Native\Jni` calls on the main pthread stack (e.g. via `App::after` / `App::later`) and run only pure-PHP async I/O inside `App::go()` fibers.
- **Trap: popovers inside a detent/draggable sheet ignored drag offset**: `Layout::worldTo()` multiplied only `$n->transformAt()` when computing `attachTo` anchor bounds, while `Runtime::record()` applied `draggable()` offsets (`$dragRec->shown()`) to `$n->poseM` only after layout. Popups (such as `Picker` menus inside a medium-detent sheet) therefore appeared at the un-translated layout position. `Layout::worldTo()` now includes active `dragRecs` offsets so anchored popovers align with the visual position.
- **Trap: `Presentation` sheet inherited outer `NavigationStack` env**: `Presentation::render()` passed the outer `$env` (carrying `stack`, `route`, `title`, `toolbar`, `backdrop`) into `sheet`/`fullScreen` content; a `Form()`/`ListView()` inside a sheet registered itself as the underlying `NavigationStack`'s `largeTitle`, fading the background navigation bar title to `opacity = 0`. Sheets now render with a cleared navigation env (`stack`, `route`, `title`, `titleMode`, `toolbar`, `toolbarTaken`, `backdrop` reset).
- **Trap: `Runtime::invalidate()` did not invoke `$this->requestFrame` outside a build**: reactive updates (`Observer::sync()`, `State<T>`, Property Hooks) call `Scope::invalidate()` → `Runtime::invalidate()`, which previously only set `$this->needsFrame = true` without calling `($this->requestFrame)()`. While a window sat idle with no pointer/key events, async fiber, timer, HTTP `$onData` stream, and native `ObjC` callbacks updated state silently until the next user input triggered a frame. `Runtime::invalidate()` now invokes `($this->requestFrame)()` when not building, and streaming `Http` `$onData` plus `Audio\SpeechRecognizer` callbacks call `Observer::sync()`.

the reference implementation calls Cocoa, GTK and Win32 through `purego` (dlopen + typed calls +
callbacks) so that it stays pure Go. `ext-ffi` is the same tool in PHP:
`dlopen`, typed calls through `FFI::cast` to function-pointer types, and PHP
closures as C callbacks (libffi closures). No C of our own to build or ship.

Measured (PHP 8.3, x86_64 container; Apple Silicon is faster):

| call | cost |
|---|---|
| C function, no args | 35 ns |
| C function, struct argument | ~125 ns |
| C → PHP closure, struct argument | ~115 ns |
| 10 000 rects (6 floats each) written into an FFI `float[]` | 0.6 ms |

The FFI boundary is never the frame budget's problem.

## Why immediate mode survives in PHP

the reference implementation rebuilds the element tree, lays it out and paints every frame it needs
(`ui/runtime.go: runFrame`), with a cheaper `repaintFrame` when only
animated drawings moved. The worry for PHP was per-frame object churn.
Measured in `examples/inbox` on an M-series Mac, NSTimer at 60 Hz:

| nodes per frame | build | layout | paint (CoreGraphics, the PoC) | total |
|---|---|---|---|---|
| 2 706 | 1.8 ms | 0.7 ms | 0.4 ms | ~3 ms |
| 9 006 | 2.8 ms | 1.1 ms | 0.2 ms | ~4.2 ms |

60.0 fps at both sizes; memory flat (4 MB and 6 MB). Nodes hold no parent
pointer, so a frame's tree has no cycles and reference counting frees it:
the cycle collector never ran. Headroom to the 16.6 ms budget is about
30 000 nodes per frame, before virtualized lists cut the count further.

## Rules that fell out of the PoC

- One `FFI` instance per OS bridge. Structs from one instance cannot be
  passed to functions of another ("incompatible argument"), so NSRect,
  CGRect and friends live where they are used.
- `objc_msgSend` is never declared variadic. On arm64, variadic arguments
  go to the stack; objc_msgSend wants them in registers. Cast its address
  to an exact function-pointer type per signature instead.
- A PHP closure passed as a C function pointer is backed by a libffi
  closure that dies with its CData. Keep every callback in a struct field
  held for the life of the process (`ObjC::$keep`).
- A pointer returned by a function of another FFI instance does not stay
  valid as a CData: on PHP 8.5.11 `MTLCreateSystemDefaultDevice()`'s result
  read as a `float` (and `var_dump` bus-errored) by the next method call,
  with the instance kept alive in a property. `ObjC::import($p)` rebuilds
  the pointer from its integer address as a fresh CData in the ObjC scope;
  every foreign pointer goes through it before being stored.
- A CData of a type an FFI instance declared needs that instance alive:
  with `FFI::cdef()` kept in a local, a struct of function pointers built
  from it read on Windows its field as an int, then, through a pointer,
  as no struct at all, though Linux called both. Keep the instance in a
  static, as `Com` does, and call a function pointer read from a struct's
  field through a pointer to it (`Com::typed`), as a COM vtable's
  (`Windows\MenuDraw`'s uxtheme functions, which Windows exports by
  ordinal only).
- `FFI::cast` from a pointer CData to a scalar, struct or array type
  dereferences the pointer (that is how `cast('float[n]', $buffer)` writes
  into GPU memory). So `cast('unsigned long', $obj)` reads the object's first
  word, the isa, not its address; `Mem::addr()` goes through a `void*[1]`
  slot instead.
- A pointer-typed CData takes no `->cdata`: `$c->new('void*')->cdata =
  $p` throws "Attempt to assign field 'cdata' of non C struct/union"
  (`cdata` is a scalar's). A slot that must hold a pointer by value, as
  an NSInvocation's argument (`CoreImage::run`, v1.31), is an `unsigned
  long` of `Mem::addr($p)`: the same bytes on arm64.
- There is no pointer arithmetic on CData (`$p + 1` is a TypeError). `Native\Mem`
  works on integer addresses: `addr()` reads a pointer's value through the
  slot trick, `copy()` casts `int` back to `unsigned char*` for `FFI::memcpy`.
- `FFI::new()`, `FFI::cast()` and `FFI::type()` are called on an instance
  (`$ffi->new()`; `FFI::cdef()` with no library for plain C types): their
  static forms are deprecated since PHP 8.3. PHP's default error level
  hides deprecations, so the terminal's first version used them anyway and
  only the developer's PHP showed it (in the terminal, from spawn.php);
  `tests/run.php` now reports every deprecation, warning and notice as a
  failure. `FFI::addr()`, `memcpy()`, `string()`, `sizeof()` and `isNull()`
  stay static.
- `?:` takes `"0"` for false: `mb_chr(0x30) ?: "\u{FFFD}"` drew every zero
  of the terminal as �. A string result that may be `"0"` (a character,
  `substr`, `basename`, `getenv`, a name) is checked with `=== false`,
  `=== ''` or `??` (for null), never `?:`.
- Callbacks run only on the main thread. PHP's engine is not re-entrant
  from another thread: CoreAudio render callbacks, CVDisplayLink and
  dispatch queues must not call into PHP. Use NSTimer / run-loop sources.
- Intel Macs return NSRect through `objc_msgSend_stret`; unsupported for
  now, the bridge refuses to boot there.

## Metal path

`Native\Metal` compiles one MSL library at startup (rect vertex/fragment
pair with a rounded-rect SDF for anti-aliased corners), builds one pipeline
with source-alpha blending, and allocates a ring of four shared
`MTLBuffer`s. `DisplayList` writes 16 floats per quad straight into the
current buffer's `contents` cast to `float[]`; `present` encodes one
instanced triangle-strip draw (4 vertices × n instances) and commits. The
viewport size goes in through `setVertexBytes:` as two floats, in points,
so coordinates are in points on any backing scale. A frame for a new
drawable size presents with the Core Animation transaction, as the reference implementation's
renderer does (`setPresentsWithTransaction:` on the MTKView before it
hands out the drawable, then commit, `waitUntilScheduled`, `present` and
`CATransaction flush`), so the window's new size and the content drawn
for it reach the screen together; other frames present as soon as the
GPU has them. The window draws that frame at once from `windowDidResize:`
(as the reference implementation's `setFrameSize:` asks for it), inside the same step of a live
resize or a zoom's animation, before AppKit commits the step — asked for
later, it would land in the next step's commit and the layer would
stretch the last frame meanwhile.

MTKView never draws by itself (paused, `enableSetNeedsDisplay` off): its
display link and its `setNeedsDisplay:` both draw from the main dispatch
queue, and a frame that waits for a sheet there (`App::wait`, under a
button's click) holds the serial queue the sheet's completion is to run
on. `Metal::requestFrame` instead performs `draw` from the run loop in its
common modes (coalesced): after a pause on its next turn, else at the next
tick of the view's own display link, added to the run loop (v1.30, below);
`windowDidResize:` calls `draw` directly; a frame asked for while one is
drawing (waiting) is drawn after it.

The quad kinds, by `params.y` (less the transform's entry, below): 0 a rounded rect, 1 a glyph, 2 an image,
3 a soft shadow (the rect inset by the blur, feathered over it), 4 a ring
(the band inside the edge), 5 glass, 6 a vertical alpha gradient, 7 a
backdrop blur, 8 the hard scroll edge, 9 a line: a capsule between
opposite corners of its bounding rect, inset by half the thickness,
`u, v` the signs of its direction (`DisplayList::line`), 10 and 11 a
gradient between two colors across or down the quad (the color picker).
`Node::draw`
hands a node's face to a closure given the list, the laid-out node and
the theme, painted over the node's own face and under its children
(the reference implementation's Draw): the search field's magnifying glass is a ring and a line
drawn that way, at the reference implementation's MingCute proportions.

### 3D RenderPass (Metal and D3D11)

Native 3D rendering (`Plugins\Scene`: `Mesh`, `Entity`, `Material`, `Camera3D`, `Scene`) runs through a dedicated 3D pass directly into a `Canvas` target texture without CPU round-trips. Meshes upload their geometry (position, normal, UV, color: 48-byte aligned) into GPU-resident `MTLBuffer`s on initialization, incurring zero transfer overhead per frame. The 3D pass pairs color attachments with a cached 32-bit float depth texture (`MTLPixelFormatDepth32Float`), configured with `MTLCompareFunctionLess`, write-enabled depth states, and backface culling (`MTLCullModeBack`). A single binary block of model-view-projection and Blinn-Phong lighting uniforms (208 bytes) drives the vertex and fragment pipeline per entity. The resulting rendered target is composited by GPU blit into the canvas atlas in the same command buffer, giving full 3D geometry alongside 2D UI with sub-millisecond frame times (~0.25 ms / frame on Apple Silicon).

### Transforms and opacity

A node's visual transform is the reference implementation's transform.go: `Transform` composes
translation, scaling, rotation, skewing and, in 3D, `rotationX`,
`rotationY` and `perspective`, flattened into its parent's plane as an
`Affine` (the reference implementation's `scene.Affine`: an affine map, or a projective one, with
`g` and `h`, in perspective); `Node::transform`, `translate`, `scale`,
`rotate` (an icon's artwork turns, any other node turns as a whole),
`skew`, `rotateX`, `rotateY`, `perspective`, around `transformOrigin`
(the box's center by default), and `backfaceHidden`. `Runtime::record`
works out each node's `world`, its transform after its ancestors', and
keeps those of the transformed nodes: the pointer reaches a node through
the inverse of its world (a singular one, as a scale of zero, takes none,
nor does a face turned away), its input is in its layout's coordinates,
and assistive technology and `inView` see its bounds as it shows.
`Context::layoutBounds`, `bounds`, `localToWindow` and `windowToLocal`
are the reference implementation's.

The GPU draws each quad through a map, from a second buffer of eight
floats an entry (`DisplayList::$xforms`, entry 0 the identity): the quad's
kind carries its entry, as kind + 16 × entry, so a quad drawn as laid out
costs no more floats than before. The vertex shader maps the quad's
corners and puts the projective divisor in `w`, so the rounded rect's
distance field, worked out in the quad's own coordinates, is
perspective-correct; a transformed shape's quad grows by a point, for its
smoothed edge. `Painter` sets the node's world before it paints it
(`DisplayList::setWorld`, an entry written once a frame for each map) and
`DisplayList::transform($t, $ox, $oy, $fn)` draws through more, around a
point, for a draw closure. A clip pushed through
a transform is its bounds, as the reference implementation's, and `visible()` is the clip in the
coordinates of what is drawn. `Node::opacity` makes a node and its
children translucent: each quad's alpha times the opacity in effect
(`DisplayList::setOpacity`); a node that is transparent paints nothing.

## Liquid Glass

**TEST-FORM-01 — Test the resolved role.** A title-only Form button is a push button on desktop and a cell on touch screens. Checking the raw node's role misses the desktop button because the accessibility tree infers its role. In `skill_usage_test`, send `accessOn` before the frame, check `Role::BUTTON` and the disabled state by name in the resulting tree, and check clicks separately in both layouts.

**GL-BLUR-03 — Gaussian pairs and backdrop lifetime.** In Metal, GLSL and HLSL the blur samples symmetric pairs from the outside in. Two neighbouring texels of weights `a, b` cost one linear read at fraction `b/(a+b)` with weight `a+b`. An aligned odd radius splits the centre across the innermost pair; a 2:1 reduction first folds half of each tap into each neighbour because the source coordinate is between centres. Odd source widths have varying phase, so only that reducing pass keeps the direct kernel. Radius nine takes ten reads instead of nineteen. In GL, `GlBackdrop` merges adjacent equal-sigma passes only if the bounding copy costs no more pixels and no intervening quad touches the next source including filter margins. The final texture may be reused only when the blur outputs survive together, the plan, transforms, target and clear state match, and the quad bytes before the last pass compare equal. Reusable FFI buffers hold that prefix and the transforms. Changed glyph/image data or canvas draws invalidate it; custom shader runs bypass caching. Android diagnostics count actual blur passes, not controls.

**GL-BARS-02 — opt-in Android bars.** A global switch on system materials would also charge menus for a backdrop read and miss retained subtrees. `androidBarGlass` travels in `Env` (part of the memo key) to only the tab and navigation bar builders. A solid prominent icon clears the glass material. On a successful EGL swap the optional `WindowOptions::onAndroidFrame` callback reuses the draw and swap timestamps already read for `lastDraw()`. Count intervals between swaps, not view evaluations or nominal refresh ticks. The benchmark discards partial intervals on a mode or pattern change and gaps longer than its one-second sample; GL submission and swap wall times do not establish GPU execution time.

**GL-BACKDROP-01 — local backdrop on Android and Linux.** A small floating control used to copy the whole GL target and shade both half-size textures in full. `Gl::backdropArea` works backwards: intersect the affine quad with its clip and the window, allow the lens to move a sample towards and across the centre by at most 1.6 bezels, then include the bilinear neighbours. The vertical pass needs extra half-size rows from the horizontal pass, which reads extra full-size columns from the snapshot. Keep the textures allocated at target and half sizes and copy to matching offsets: changing the viewport, not the sampling grid (`gl_FragCoord / uDstSize`), avoids reallocations and shifting samples when a pane moves over an odd-sized window. Window and readback rows run opposite ways. A perspective quad or arbitrary shader can still need the whole target. Restore the quad program without uploading the list again. The `gl_backdrop` test's 56 pt bar at 3× on 1440×3200 copies 1368×274; this does not measure tile resolves or device bandwidth. Android's built-in bars remain translucent, without backdrop reads.

A material (`UI\Material`, the reference implementation's) fills a container in place of a
background color: `->material()` takes it, shaped by `->radius()`, and the
tree painter calls its `paintMaterial()` with a `Painter` over the node's
box; a `MaterialBuilder` builds the material it paints as the node is
built (`Node::material` reaches the node's context), as interactive glass
follows the press. `Plugins\Glass` is the reference implementation's `plugins/glass` (itself
measured from macOS 26's NSGlassEffectView): `Glass`, `Blur` and
`ScrollEdge` paint through the painter's `glass()`, `blurLevel()`,
`hardBlur()` and `fillGradient()`, the renderer's effects, whose shaders
are core's. `Painter::glass` emitsThe painter emits a `kind = 5` quad (tint
in the color, style in `u`) and `DisplayList` notes its index and blur
sigma (`min(max(min(w,h)·0.035, 1), 10)` pixels; Clear: 1 pixel).
`Metal::present` then draws in passes: the quads before the glass, a
blit of the drawable into a snapshot texture (`framebufferOnly` is off
for this), two fullscreen passes of a 1-D Gaussian (horizontal into a
half-size texture, vertical into the backdrop; `blur_vertex` is a
fullscreen triangle), and the quads from the glass on, with the backdrop
as texture 2 and the render pass's load action switched to Load. Frames
without glass take the single pass they always did.

The fragment (`glass()` in the shader) is the reference implementation's effect: `t`, the
distance inside the edge; within the bezel (36 points, at most half the
pane) the sample point moves toward the middle by
`refraction·glassLens(t)` along the smoothed edge normal (`glassNormal`,
corners half again as round), mirroring what is just inside the bezel;
the sample is toned by its luminance (`glassTone`: black and white map
to 54 % and 100 % in light mode, 15 % and 51 % in dark, Clear adds an
eighth, saturation kept or raised), tinted by the tint's alpha (× 0.88),
and lit along a one-pixel rim by how much the edge faces up or down;
coverage is the rounded rect's own SDF. Interactive glass grows 1.1 × 0.45
points while pressed, animated over 150 ms (`Context::animate`). The theme's darkness reaches the shader through
`Uniforms.dark`. Nodes overlap through `->at(x, y)`, which takes a node
out of the flow and places it from its parent's top left, painted in
child order.

`Blur` and `ScrollEdge` ride the same backdrop (kinds 7 and 8). A blur
is the reference implementation's levels: varying along its mask (a `LinearGradient`'s alpha,
at any angle), it paints several quads, each blurring what is drawn
before it (the levels before included) by `√(hi² − lo²)` pixels, the
levels' `hi`s halving from the most down to 2 pixels, so that variances
add up to `hi` where a level shows wholly; a level shows by
`clamp((blur − lo) / (hi − lo))`, the blur wanted where the pixel lies
along the mask's line. That is linear in the quad's points, so the
painter hands the shader five numbers (kind 7: `color.xyz` the line's
`t = z + x·px + y·py`, `u + v·t` the weight); on a square box each level
covers only where its blur is wanted (`Blur::wanted`). Each level splits
the draw and blurs the whole drawable again, so a progressive blur costs
a pass a level (about log₂ of its radius in pixels). The hard scroll edge
saturates the sample by 1.25 and lifts it 0.03 in the shader, under the
theme's background toned (0.947 saturation, +0.03) at 82.45 %, with a
half-point hairline along the other edge; the soft one is only the
background's gradient, 85 % to nothing, as measured from macOS 27 by the reference implementation.

## Text path

`Native\CoreText::shape` builds a CFAttributedString with the system UI
font and a CTLine, then reads each run's glyph ids, positions and the font
CoreText actually chose (fallback fonts included, so CJK works without any
font list of ours). `rasterize` draws one glyph with `CTFontDrawGlyphs` into
an alpha-only CGBitmapContext at the backing scale and flips the rows.
`UI\Atlas` shelf-packs those into a 2048² R8 image and remembers the
rows it changed (`dirtyFrom`, `dirtyTo`); `Native\Metal::upload` sends
those rows only (`replaceRegion:` from a row offset into the pixels), so
one new glyph costs a shelf's rows, not the 4 MB image.
`UI\Text` caches a shaped line as a list of glyph quads in points,
snapped to the device-pixel grid; `measure()` feeds `Context::text`, and
`paint()` appends `kind = 1` quads to the display list. The Metal fragment
shader samples the atlas for those and runs the rounded-rect SDF for the
rest, in one pipeline and one draw per frame.

Styles: `UI\Font` bits (BOLD, ITALIC, MONO) reach `CoreText::font`, which
takes the system or fixed-pitch UI font and applies the bold/italic
symbolic traits with `CTFontCreateCopyWithSymbolicTraits` (a font without
the variant keeps the base); fonts and shaped lines are keyed by size and
style.

Rich text has a text system of its own, the reference implementation's internal/text ported as
`MyPHP\Text`: `System::layout(Params)` lays out a text in a `Style`
(family, size, weight, italics, line height, letter spacing, OpenType
features, language) with `Span`s styling runs of it, wrapped at a width,
cut to `maxLines` with an ellipsis, aligned, right-to-left paragraphs
told by their first strong character; the `Layout` it returns has lines
of positioned glyphs and the caret geometry (carets, hit-testing,
selection boxes, visual carets with an affinity at bidi boundaries and
soft breaks, grapheme and word boundaries). Layouts are cached by their
parameters and swept after 240 frames unused. The `Engine` shapes and
breaks paragraphs: `Native\TextEngine` with CoreText's typesetter
(`CTTypesetterSuggestLineBreak`, `CTTypesetterCreateLine`), fonts by
family list (the generic families, named families by descriptor, a
cascade list for the rest), weights through `NSFont
systemFontOfSize:weight:`, a 14° shear where a family has no italic,
tracking and features as attributes; `StubEngine` (half an em a rune) is
the tests'. Glyphs rasterize into the same atlas, keyed by the CTFont
`CoreText::adopt` registers.

Text styles are the reference implementation's: `Node::fontSize`, `fontWeight`/`bold`, `italic`,
`font`, `textColor`, `lineHeight`/`fixedLineHeight`, `textAlign`,
`underline`/`wavyUnderline`, `decorationColor`/`Thickness`,
`textBackground`, `strikethrough`, `letterSpacing`, `fontFeatures`,
`lang`, `selectionColor` set a `UI\TextStyle` the text inside the node
inherits: `Context::inheritedText` folds those of the nodes being built
over the theme's, and `text()` and `richText()` take it as they are built.
`text()` still measures with `TextMetrics::measure` (size, color, Font
bits, an underline); a style that needs more (`TextStyle::needsLayout`),
`maxLines()` or `noWrap()` makes it a rich text of one span
(`Node::toRich`). `Context::richText` lays its spans (`UI\Span`, the reference implementation's: font,
size, weight, italics, color, underline, wavy underline, strikethrough,
decoration color and thickness, background with a radius, letter
spacing, features, language, inline objects) over the node's style;
`Layout::measure` lays it out once a frame (`Node::textLayout`) and the
painter draws the reference implementation's textLayout: line and span backgrounds, glyphs in
their spans' colors, then underlines and strikethroughs where the fonts
place them (`System::decorate`; an underline skips descenders, v1.32).
`Node::children` on a rich text is the reference implementation's Children on one: the text
built inside it (`Context::within` pushes the node while the closure
runs) continues its paragraph, each node's style a span over the paragraph's
(`Node::inlineSpans`); after arranging, `Layout::placeInline` gives each
the boxes of its words (`frags`), which are its area for the pointer
(`Runtime::under`), its focus ring and its bounds to assistive
technology (`accessInline`). A paragraph wraps at `$width`, or at its
container's last-frame room with `wrap: true`; otherwise at the width
layout gives it, as text does (v1.24, below).
The width is the app's to pass (`$c->width` minus
its paddings), or, with `wrap: true`, the room its container had last
frame inside the container's padding (`Runtime::widthOf` of the parent,
the window's width on the first frame): the flex layout measures before
it arranges, so a node cannot know its width while it is built, and the
frame-old width is the immediate-mode answer; `Runtime::record` asks for
another frame when this frame's room differs, so a resize reflows one
frame late. The container's room, not the node's own width, is what to
wrap at: a node's width follows its lines, so wrapping at it never
narrows. A table cell's text wraps at the cell this way; `Node::min(w,
h)` is the reference implementation's MinWidth/MinHeight, and a table row is at least Space(8)
high and as high as its tallest cell. `Node::basis(b)` is the reference implementation's Basis:
along the parent's axis the node counts as $b wide (or high) before the
room left is shared by grow, instead of its content's size — so children
of basis 0 and grow 1 share a row equally whatever they hold, and their
content never widens the parent. Without it the grid view's rows, built
at the window's width the first frame, widened their column for good and
the grid could never narrow (the file manager's grid ran under the
window's right edge).

Buttons follow the reference implementation's styleButton: `button()` is plain — a surface face
with a one-point border (`Node::border()`), the text color, shaded on
hover and press — and `primaryButton()` is the accent without a border,
for the main action; both pad Space(1.5) by Space(3.5).

`toggle(&$on, $label)` is a button kept pressed (`surfacePressed`) while
on, the reference implementation's Toggle; `toolbar($fn)` is the reference implementation's Toolbar: a centered row, gap
and padding Space(1), whose buttons and toggles take no face until
hovered (padding Space(1.5) by Space(2.5), no border). Controls that do
not fit the toolbar's last-frame width go, from the last, into a menu
under a » button at its end (the reference implementation's layoutToolbar: the controls are
built and measured, then dropped from the row); choosing one calls
`Runtime::press($id)`, which makes `clicked()` report it in the next
frame's build, so the control's own code runs.

`Node::focusGroup($orientation, $selects)` is the reference implementation's FocusGroup:
`Runtime::record` notes each focusable's group (groups inside a group
are part of it) and the member that is on; `moveFocus` treats a group
as one stop of Tab at its first member's place and enters it at the
member focused last, else the one on, else the first; inside, the arrows
the orientation names move among the members round, Home and End to the
ends, and with `$selects` the move activates the member, so a segmented
control or a tab list chooses as a radio group does. Toolbars are
horizontal groups; segmented controls and tabs select.

Every control's numbers are the reference implementation's (AGENTS.md rule 9); `Node::padding(y,
x)` is the reference implementation's Padding(y, x) where the two differ (`row()`/`column()`'s
one value is both). Fields pad Space(1.5) by Space(2.5) on the surface
(`Runtime::FIELD_INSET`, `FIELD_INSET_Y`); checkbox and radio are a
Space(4) box or disc with a Space(0.5) check or Space(1.5) dot; a
switch is Space(9) by Space(5) with a Space(0.5) inset knob; tabs pad
Space(2) by Space(3), Space(1) apart, underlined Space(0.5) high and
Space(1.5) in; a select is a plain button at least Space(35) wide with
the reference implementation's chevron (a Space(2.5) box stroked 1.5); a tooltip pads Space(1.25)
by Space(2), radius Space(1.25), in the inverse colors, Space(1.5) above
its anchor (below when there is no room); the focus ring is 2 points
wide a point outside the node, as `Painter.FocusRing`.

`Node::singleLine()` is the reference implementation's SingleLine: the painter cuts what no longer
fits at `indexForX` and ends it in "…"; in a column one is clamped to
the column's width. A row that overflows shrinks its children as CSS
flexbox and the reference implementation's resolveFlexible do (`Layout::shrink`, every child's
shrink factor 1): each gives up width in proportion to its own, none
below its least width — `Node::$minMw`, the min-content width `measure`
works out: a single-line text's minW (0 unless `min()` set one), a
leaf's own size, a row's children's least widths plus gaps, a column's
widest, zero for what scrolls or wraps across — and what the frozen
ones cannot give the others share, round again. A container shrunk
arranges its children in the width left, which shrinks theirs: a table
cell holding a row of an icon and a single-line name truncates the
name (the file manager's long names ran into the next column before).
Sidebar items, collapsible and tree labels are single; apps mark list
titles and table cells.

Controls write straight into the app's variables, by reference:
`checkbox($label, &$bool)`, `radio($label, &$value, $option)`,
`switch($label, &$bool)`, `slider(&$value, $min, $max)`,
`select($options, &$index)`, `stepper(&$value, $min, $max, $step)` (a
press steps once and keeps stepping while held, as AppKit's; `Runtime::stepper`
gives the frame's steps from the hold and the arrow keys),
`segmented($options, &$index)`, `tabs($labels, &$index)`,
`collapsible($label, &$open, $fn)` (the reference implementation's Collapsible: $fn builds the
panel, which grows into view as the arrow turns);
`Context::changed($node)` says whether this frame changed it (the reference implementation's
Changed). The toggles are focusable nodes whose click flips the value;
the slider is set from `Runtime`, which records presses and drags inside
slider rects as a share of their width (`slid`) and Left/Right on a
focused slider as steps (`stepped`); the select opens a popup of its
options in the window, as the reference implementation's (`selectBase`, v1.19).

`link()` is accent text with an underline whose click calls
`Runtime::$openURL` (Shell::openExternal → `NSWorkspace openURL:`); while it is
hovered `Runtime::$cursor` is 'pointer' and `Window::showCursor` sets
`NSCursor pointingHandCursor`. `progress()` fills a share of its width,
or, below zero, sweeps a third of the bar across every 1.5 s, asking for
a frame each time (`Runtime::$animating`). `->tooltip()` on any node:
`Runtime` notes when the pointer last moved, and once it rested on a node
with a tip for `TIP_DELAY` (0.6 s) sets `$tip`, which `Painter::tooltip`
draws last, below-right of the pointer and inside the root; the frame
that will show it is scheduled through `nextWake()`, which also carries
the caret blink.

Any node can take the keyboard focus with `->focusable()`: `Runtime`
lists it with the buttons and fields (Tab order, the innermost under a
press), marks it focused in `record`, and Enter or Space on it counts as
a click, as for a button. The ring shows only while the focus came from
the keyboard (the reference implementation's `focusVisible`: Tab, the arrows, Enter, Space set
it; a press that moves the focus clears it), so a click leaves no ring
but Tabbing to a control shows one; `Node::$focusVisible` is what the
painter rings by, while fields keep their focused look either way.

`Context::modal(&$open, $fn)` is the reference implementation's Modal: an absolute column over
the window, black at 0.4, centering a panel `$fn` fills; it is a
blocking node (`Node::block()`): `Runtime::record` numbers nodes in
order and remembers the number of the last blocker, and `hovered`,
`clicked`, `doubleClicked`, a press, the wheel, a thumb grab, a drag and
Tab reach only nodes numbered from the blocker on — what was built
before it is inert, as the reference implementation's overlays make it, and a focus left behind
is dropped so Tab goes into the modal. Escape or a click on the backdrop
outside the panel sets `$open` false (`changed()`). `Node::shadow()` is a
soft shadow under a colored container, which the panel and toasts use.

`Context::sidebar(&$selected, $fn, $width)` is the reference implementation's Sidebar: a
focusable scrolling surface column (its `ScrollState` and the item ids
it built last frame live in `Runtime::local`, state a composite keeps by
its node's id, as the reference implementation's local state); `sidebarSection($title, &$open,
$fn)` is a muted bold title whose click shows and hides its items, with
the arrow showing under the pointer; `sidebarItem($id, $label, $icon,
$trailing)` is a keyed row, the accent while chosen in a focused sidebar
and `surfacePressed` when chosen without the focus, as AppKit's; a click
chooses it and focuses the sidebar, and Up, Down, Home and End choose
among last frame's items while it has the focus. Not ported: typing the
first letters of an item.

`Context::tree($fn)` and `treeItem($label, &$open, $children, $selected)`
are the reference implementation's Tree: items are focusable rows Space(7) high, indented
Space(1 + 4·depth), with an arrow box Space(4) square whose click opens
or closes a branch (the click is taken there, so `clicked()` on the item
reports a click elsewhere on it); last frame's item ids and parents
live in `Runtime::local`, and the focused item moves the focus with Up
and Down, opens with Right (or goes to its first child), closes with
Left (or goes to its parent). `$selected` paints it the accent.

`meter($value, $lo, $hi, $levels)` is the reference implementation's Meter (`MeterLevels`): a
PROGRESS node Space(2) thick (the painter takes the thickness from the
node's own height now) filled with the success color, or warning and
danger past the levels, low ones bad when critical is below warning.
`numberInput(&$value, $lo, $hi, $step)` is the reference implementation's NumberInput: a
Space(20) field over a `TextState` in `Runtime::local`, − and + beside
it; typing applies once numeric and in range, Up and Down step while it
has the focus (a focused single-line field leaves Up and Down to
`shortcut`, a text area only Escape), and the text shows the value
rounded to the step's decimals once the focus leaves.
`decimalInput(&$value, $lo, $hi, $step)` is the reference implementation's DecimalInput, the
same row for amounts of money: `$value`, `$lo` and `$hi` are strings
written with exactly the step's decimals (`"1234.50"`, `""` for no
limit), held in `DecimalInput` (`Runtime::local`) as integers of units of
the step's last decimal in digit strings, added and compared digit by
digit (the reference implementation's `math/big`; bcmath and gmp are not required), so no
amount is a float. Text with more decimals than the step's (not zeros),
out of range or not a number leaves the value and marks the field
(`Node::$invalid`, its message the description, the border the danger
color), and the enclosing `field()` shows the message below the control
(the reference implementation's fieldError), until the text is corrected; the − and + are
padded Space(1) by Space(2) and disabled at the bounds.

`accordion($fn)` / `accordionItem($title, &$open, $fn)` are the reference implementation's
Accordion: a bordered box, headers padded Space(2.5) by Space(3) with
the disclosure arrow pointing down (up while open), a line above all
but the first, the panel padded Space(3) at the sides and bottom; the
box is a vertical focus group, so Up and Down move between headers.
`rating(&$value, $max)` is the reference implementation's Rating: stars fontSize × 1.25,
Space(0.5) apart, a click sets or clears, the arrows and Home and End
move while it has the focus, the pointer previews at 0.6; the star is
the font's ★/☆ glyph rather than the reference implementation's path, there being no polygon
fill. `rangeSlider(&$low, &$high, $lo, $hi, $step)` is the reference implementation's
RangeSlider: Space(5) high, at least Space(25) wide, padded kw/2, two
focusable knob boxes placed over the drawn knobs (`Node::$ownRing`
keeps the painter's generic ring off them; `Painter::knob` draws them,
shared with the slider), a press on the track or a knob dragging the
knob nearest, the arrows moving the one focused by the step (a
hundredth of the range when 0).

`combobox(&$selected, $options)`, `autocomplete($state, $suggestions)`
and `tokenField(&$tokens, $suggestions)` share the reference implementation's `comboboxBase`
(`Context::comboPopup`): a per-field object in `Runtime::local` holds
open, typed, highlight and the values shown, and the options are a
column built at the root under the field's last-frame rect, at most
Space(70) high and scrolling, items padded Space(1.5) by Space(2.5), the
highlight in the accent; typing opens them filtered (`matching`: prefix
matches first, then containing), Down and Up open or move, Enter with a
highlight chooses (`TextState::$submitted` is left for the caller
otherwise), Escape closes, the focus leaving closes. The combobox and
token field are the reference implementation's `field`: a bordered surface row padded Space(1.5)
by Space(2.5), gap Space(1.5), holding an unframed `Node::INPUT` (no
`bordered`, insets of −FIELD_INSET, the text's own height) and, for the
combobox, a Space(2.5) chevron that toggles the options; the row's
`Node::$borderColor` is the reference implementation's `inputBorder` (accent focused, border
mixed a quarter toward the text under the pointer). A click in the text
opening the options selects the choice, so the next key replaces it; a
chosen option becomes the text, selected; text matching no option goes
back to the choice on blur. The autocomplete is a framed `input` whose
suggestions show only while typed and non-empty, less one equal to the
text. The token field's chips are rows padded Space(0.25), Space(2) at
the start and Space(1) at the end (zero-width columns and the gap make
the asymmetry), surfacePressed, radius, holding the text and a
Space(3.5) box with a 1.25-point cross taking the token out; the field
wraps (`Node::wrap($width)`, below), Enter or a comma adds what was
typed, Backspace in an empty input takes out the last token
(`TextState::$leaveEmptyBackspace` leaves the key to `shortcut`).

`Node::wrap($width)` is the reference implementation's Wrap for a row: `Layout::lines` breaks
the children where one would overflow `$width`, the width the row had
last frame (`Runtime::rectOf`); `measure` sizes the row by its lines and
`arrange` lays each line as a row of its own (growers share the line's
slack, the row's alignment applies per line), the lines stacked by the
gap. A width other than the one wrapped at asks for a frame, as rich
text does.

Overlays: a node placed with `at()` directly under the root (a popover,
a menu, the options above) is recorded in `Runtime::$overlays`, and
`Runtime::under` — the one hit test of `clicked`, `pressed`,
`doubleClicked`, `rightClicked`, `hovered`, `dragged`, the press
focusing and the wheel — says no for a point inside an overlay to any
node built before it, so a click on an option does not reach the field
under the popup.

`dateInput(&$date)`, `calendar(&$date)` and `timeInput(&$time)` take a
`DateTimeImmutable` and port the reference implementation's `date.go` and `timeinput.go`,
writing the user's regional formats where the reference implementation asks its i18n package
(`Context::formats`, below: 1/5/2026 or 05/01/2026, the language's
month and weekday names, weeks from the region's first day, the hour
cycle of the region with the language's names of the halves of the day,
before the hours where the language writes them so — 下午3:04). The date
input is a plain button's face (a bordered surface row padded Space(1.5)
by Space(3.5), at least Space(32.5) wide, focusable, shaded as a button
under the pointer) holding the date and a Space(3.5) calendar-page icon
at its ends; a click opens a `popover` holding `calendarGrid`, which
takes the focus as it opens and gives it back to the
button when a day is chosen. The grid is a focusable column, gap
Space(0.5), ringing itself (`ownRing`, `Painter::focusRing` in its
`draw`): a header row (‹ and › plain buttons padded Space(0.5) by
Space(2.5), the month bold and centered in the room between), the
weekday names in Space(8) boxes at fontSize − 2 muted, and six rows of
Space(8) by Space(7) cells at the theme's radius, the chosen day in the
accent, the cursor's in surfaceHover (as is the one under the pointer),
today bordered in the accent, neighbors' days muted. Its keys are
`shortcut`s while it has the focus (the arrows by a day and a week,
Page Up and Down by a month via `addMonths`, which normalizes as Go's
AddDate, Home and End), Enter or Space `Runtime::activated` — the
keyboard half of `clicked`, so a click on a cell is not also a choice
of the cursor. `calendar` is the grid with the date as its cursor
(every move chooses). The time input is a bordered surface row padded
Space(1.5) by Space(2) whose three segments (hours, minutes, AM/PM) are
focusable boxes padded Space(0.5) at radius Space(1), the focused one in
the accent (`ownRing`, no ring) and the row's border the accent while
any is; `:` sits between the first two padded 1 point, a Space(1) box
before the third. Up and Down step the segment focused (the hours round
their half of the day), Left and Right move the focus (`Runtime::focusOn`
with the ring), and digits typed — `Runtime::typed($id)`, what the text
system inserted while a control that is no field had the focus, taken
once — set it as the reference implementation's rules do: a second digit makes two, or starts
anew past the top, and two digits (or one that can't begin two) move
on to the minutes; A or P at the third segment chooses the half.

`colorPicker(&$rgb, &$alpha)` and `colorWell(&$rgb, &$alpha)` port
the reference implementation's `colorpicker.go` on an int rgb and a float alpha, the color kept
as hue, saturation and value in `Runtime::local` (a gray has no hue of
its own; `toHSV`/`fromHSV`/`hexOf`/`parseHex` are the reference implementation's functions).
The picker is a Space(60)-wide column, gap Space(2.5): a Space(40)-high
focusable square (white→hue across, transparent→black down, the choice
ringed white 2 at Space(3.5) and black 0.3 outside, a crosshair cursor;
a press or drag — `dragged` binds the press — sets saturation and value
from the pointer, the arrows by a hundredth), two `channelSlider`s
(`slider` nodes Space(4) high with a `draw` of their own, which the
painter then uses instead of its slider: a track the closure paints in a
clip, a Space(3) white round knob with a 0.3 shadow of blur 3 that grows
a fifth while held, ringed when focused) for the hue (six gradients
between the pure hues) and the opacity (checkers under a gradient of the
color), a row of the color in a Space(7) bordered box over checkers and
an `input` of its hex (a parsable change sets the color, keeping the
text as typed; blur restores the hex), and twelve swatches in two rows
of six (`row`s with grow, Space(5) high, bordered 2 in the text color
when chosen — `Node::border($color, $width)`). The well is a focusable
bordered surface row padded Space(1) around a Space(9) by Space(5) swatch
at radius Space(1) over checkers, opening a `popover` padded to Space(3)
with the picker. Gradients are quad kinds 10 (across) and 11 (down),
`DisplayList::gradient2`: the quad's color at one end, the other's rgb
packed into u (exact in a float's 24-bit mantissa) and its alpha in v.
`checkers` is rects, Space(1.5) or Space(1.25) squares.

`findBar(&$open, $query, $matches, &$current)` is the reference implementation's FindBar: a
keyed surface row padded Space(1.5) by Space(3), gap Space(2), a 1-point
border below (its `draw`), holding the reference implementation's `field` with a magnifier and an
unframed input grown to at most Space(90) (the bar's width last frame
caps it), a status at least Space(18) wide ("3 of 12", "No matches"),
previous and next (`buttonFace` padded Space(1.5) by Space(2) around a
Space(3) chevron stroked 1.5; at half alpha and not focusable without
matches) and Done. Its local state holds `opening`, true as it opens:
the field takes the focus with the query selected. Enter steps forward,
Shift+Enter back (`Runtime::submitMods`, the modifiers of this frame's
Return), as do Cmd+G and Shift+Cmd+G; Escape in the field or Done close
it. Closed, it builds an empty box out of the flow under the same key
(so its state starts over as it opens) and returns null. `buttonFace`
is the plain button's look as a row — bordered surface, radius, shaded
under the pointer and while pressed, focusable — for buttons holding
more than a label (the date input, these).

`form($fn)`, `field($label, $fn, $description, $error)` and
`fieldset($legend, $fn)` are the reference implementation's form.go: a form is a column, gap
Space(3), whose fields are rows (gap Space(3), aligned at the start) of
a right-justified label box and a column of the control and its texts;
the boxes are made as wide as the widest label as the form ends (labels
are measured as built), and each as high as its control was last frame
(the reference implementation levels the label with the control's first line by baselines; this
centers it on the control). Outside a form a field is a column, gap
Space(1.5), the label bold (the reference implementation's weight 500: bold is the one weight
besides regular). The control is the first focusable or focus group
inside; a click on the label focuses it (`focusIn`: in a group, the
member on, else the first), and presses a check box, switch or radio
(`Runtime::press`, the reference implementation's clickLater). The description shows muted at
fontSize − 1, the error in the danger color, which an input then
borders in. A fieldset is a column, gap Space(3), under a bold legend,
Space(3) below what is above it.

`checkboxGroup($label, $fn)`, `breadcrumbs($items, &$chosen)` and
`alertDialog(&$open, $title, $message, ...$buttons)` are the rest of
the reference implementation's feedback.go. The group is a column, gap Space(2): a check box
head (`Node::$mixed` paints a 2-point bar in place of the check while
some but not all are checked) over the boxes $fn builds, padded
Space(6) at the start; `checkbox()` appends a reference to its value to
`Context::$checks` while a group is being built, and the head's click
sets them all. Breadcrumbs are a row, gap Space(0.5), of items padded
Space(0.5) by Space(1.5) at the radius, at least Space(6) wide, marked
`single` so they shrink together with an ellipsis as room runs short
(`Layout` now stops a single-line shrink at the node's min width),
Space(3) chevrons stroked 1.2 between them; the items but the last are
focusable links, muted, surfaceHover under the pointer; the last is
bold. The alert is a `block`ing backdrop at 0.4
holding a Space(75) panel (the window less Space(10) at most) padded
Space(5), gap Space(3), radius Space(2.5), shadow (10, 30, 0.3): the
title bold at fontSize + 1, the message muted, a Space(2) margin and
the buttons justified to the end, gap Space(2), the last primary and
focused as the alert opens; it returns the button's index the frame it
is clicked, `ALERT_DISMISSED` (−2) the frame Escape closes it, −1
otherwise, and a click outside does nothing.

`gridView($s, $n, $minWidth, $height, $item)` is the reference implementation's GridView on a
`GridState` (a `ListState` of rows, `selects`, `selected`, `label`, the
columns): the columns are as many as fit items at least $minWidth wide
in the list node's width last frame (`Context::nextId` gives the id
before the node is built; the window's width the first frame), Space(2)
apart; the rows go through `list`, so only those in view are built, each
a row padded gap/2 above and below with the cells sharing the width
(grow 1, basis 0, as the reference implementation's Grow(1).Basis(0).MinWidth(0); spacers fill
the last row's empty places so its items are as wide) at $height,
padded 2 for a border that shows only chosen (accent 2 on the accent
mixed to a fifth over the background while the grid has the focus, the
border color on surfacePressed otherwise; surfaceHover under the
pointer). The grid is focusable while it selects: a click chooses and
focuses it; the arrows move by one and by a row (Down from a row above
the shorter last lands on the last item), Home and End, Enter and
Space submit (`rows->submitted()`), and letters typed choose the next
item whose label starts with them — `Runtime::typed`, which adds up
within a second and takes Space as a letter then instead of a press
(the reference implementation's typePause). Columns changing keep the first row in view on the
same items; Cmd and Shift choose several (`GridState::$selection`) and
items drag to reorder (`$reorder`). `examples/photos` is on it: only the
cells built want thumbnails. An `icon()` is a box with no face of its own whose draw paints the SVG's
paths at the node's alpha, so `fade()` dims it with the rest of a dragged
cell; it was built with alpha 0 at first, which painted nothing, the
headless paint check now reads the quad. `examples/files` is the file manager on
the grid and the table at once: both states share one `Selection` keyed
by path (`ListState::$key`, `GridState::$key`), so the choice follows
the entries through a sort, a filter by the find bar and the switch of
view; the folder's entries are read once per change (open, sort, query)
and kept, and the chosen ones are found by the choice's keys through an
index by path, not a pass over the entries each frame.

`Context::grid($cols, $gap, $rows)` / `Node::grid()` is the reference implementation's Grid
(grid.go): `Layout::gridPlace` is the reference implementation's gridPlace, placing the children
as CSS does — those given both a column and a row (`Node::columnStart`,
`rowStart`, from 1) first, then those given a row, then the rest in
order with a cursor going row by row past the cells taken, each
spanning `columnSpan` / `rowSpan` cells (negative: to the last line; a
span past the columns set widens the grid). `Track::fixed`, `fr` and
`fit` size the columns and the rows set (`Layout::sizeTracks`, the reference implementation's
sizeTracks with an item's min and max content the one size our nodes
have: fixed tracks their points, fit tracks what the items spanning one
alone ask, then items spanning several fit tracks and no fr spreading
what they lack over them, fr tracks sharing what is left of the room —
or, when the grid's size is not set, as a grid in a row, the largest
share any item asks — and fit tracks sharing it when there are no fr
ones), the rows beyond fitting their content. A child is stretched
across its area, or placed down it as its `alignSelf` says. The color
picker's swatches are such a grid of six fr columns. `justifyItems()` on
the grid and `justifySelf()` on a child place a child in its cell across
(START, CENTER, END; STRETCH the default) as `alignSelf` does down —
the reference implementation's gridJustify; a text counts as having no size of its own, so it
stretches too. Not ported: automatic margins.

Paths and icons follow the reference implementation's path.go and svg.go: `UI\Path` holds
moveTo/lineTo/quadTo/cubeTo/close (and `circle`, four cubic arcs) in
points; `DisplayList::path($path, $rgb, $alpha, $width)` fills it (non-
zero winding) or strokes it $width wide with round joins and caps, drawn
as one glyph quad from a mask `Text::pathQuad` keeps in the glyph atlas
(one past 4095 pixels a side in tiles of 511, v1.68),
keyed by the shape relative to the pixel grid in quarters of a pixel
(a path looks the same wherever it is) and by the stroke's half width;
`Svg\Mask` rasterizes the mask in PHP with the SVG renderer's
rasterizer and stroker (below), so a path looks the same on every
platform and CoreGraphics is not needed. `UI\SVG` is the reference implementation's SVG over
`Svg\Doc`, a port of the reference implementation's internal/svg in `src/UI/Svg/`: `Elem`
parses the XML (XMLReader, non-strict) and cascades the style sheets
(type, class and id selectors, by specificity, then the style
attribute); `Style` computes each element's properties (fill, stroke,
opacities, rules, widths, caps, joins, dashes, color, display,
visibility, paint-order, clip-path, mask, stops; lengths with units and
percentages; colors by name, hex, rgb(), hsl()); `Compiler` turns the
elements into `Node`s — `Shape`s with their paints resolved (`Gradient`
linear or radial, objectBoundingBox or userSpaceOnUse, spread, href
chains), groups, nested svg (clipped to its viewport), use and symbol
(no self-use), `ClipDef`s and `MaskDef`s; `Path` parses path data (M L
H V C S Q T A Z, arcs as cubics, up to the first error) and the basic
shapes, with bounds and `flatten` (lines within a tenth of a pixel);
`Matrix` the transforms; `Stroker` outlines polylines (miter, round,
bevel joins; butt, round, square caps; dashes) as same-winding
polygons; `Rasterizer` is the reference implementation's vec, font-rs's signed-area
accumulation into coverage (non-zero or even-odd); `Renderer` paints
coverage with colors and gradients (a LUT of 256) into `Layer`s of
premultiplied RGBA ints, groups with opacity, clips and masks through
layers of their own. `Doc::pixels($w, $h, $current, $stretch)` fits the
viewBox as preserveAspectRatio says; `rotated()` turns it in a larger
canvas. Text, embedded images, patterns, markers and filters are not
drawn (convert text to paths). `Context::icon($svg, $size, $color)` is
the reference implementation's Icon, a box as high as the font size keeping the SVG's aspect
ratio, painted as one glyph from the coverage of the whole SVG (its
alpha, whatever its colors) that `Text::iconQuad` keeps in the atlas by
SVG, pixel size and turn — `->rotate($degrees)` turns the artwork
around its center in a mask as large as it then covers, to a sixteenth
of a degree — so the GPU draws it in any color without drawing the
shapes again; `Context::image($svg, $w, $h)` shows it in its own colors
(currentColor the text color) as a picture `Text::svgSlot` draws at the
node's pixel size into an `Image` (`Image::fromPixels`) kept in the
image atlas while frames draw it, and forgotten 30 frames after the
last. On PHP 8.3 the renderer draws a 24-point icon's
mask at 2× in 0.2 ms, at 96 px in 1 ms, a 256-px picture with a
gradient, a clip and a dashed stroke in ~65 ms — once, then cached.
`Node::fit()` is the reference implementation's Fit for images and SVGs alike —
CONTAIN (the default: letterboxed, keeping the aspect ratio), COVER
(cropped to fill), FILL_BOX (stretched), SCALE_DOWN (its own size, or
contain when larger), NATURAL_SIZE (its own size, centered and cropped) —
`Painter::fitIn` giving the rect shown and the fraction of the picture
in it, which the painter samples from the slot (an SVG is drawn at the
fitted size, then cropped); `->grayscale()` draws an image through quad
kind 12, the image kind whose shader takes the BT.709 luminance, and an
icon in the gray of its color's luminance (`Theme::luminance`).
A bitmap shown at least twice smaller than its pixels is drawn from a
halving of it (`Image::smaller`, the reference implementation's levels: each pixel the average
of the 2 × 2 it covers, made once and kept), so it samples smooth
instead of aliasing; the painter picks the level from how far the part
shown shrinks. `avatar($name, $image)` is the reference implementation's Avatar: 2.25 × fontSize round, the
image cropped to it (fit COVER) or the initials (first letters of the first and
last words) at 0.4 × size, bold, white on the hue of the name's FNV-1a
hash at saturation 0.45 and lightness 0.55 (`Context::hsl`).

`WindowOptions::$titleBarStyle` 'hidden' and 'hiddenInset' are the reference implementation's
TitleBarStyle: the window gets NSWindowStyleMaskFullSizeContentView, a
transparent title bar and a hidden title (hiddenInset also an empty
NSToolbar, which lowers the traffic lights as the reference implementation does).
`Window::titleBar()`, handed to the Context each frame
(`Context::titleBar()`), is the reference implementation's: the title bar's height (the frame
less the contentLayoutRect) and the right edge of the zoom button, zero
in other windows and in full screen. `Node::dragWindow()` is the reference implementation's
DragWindow: the runtime records such handles, and a press on one that
lands on no focusable, slider, scrolling container or link inside it
goes to the window instead of the view, as Nook's
WindowFrameInteractionView takes it: once the pointer has gone 3 points
`performWindowDragWithEvent:` with the press, and a double click that did
not drag does on its release what AppleActionOnDoubleClick asks for (Zoom,
Fill, Minimize or None; AppleMiniaturizeOnDoubleClick else Zoom). `WindowOptions::$trafficLightPosition` [x, y]
is the reference implementation's TrafficLightPosition: `Window::layoutTrafficLights` puts the
close button's top-left corner there and the other two after it at
AppKit's own gap, in a title-bar container (the button's
superview's superview) as high as the button plus twice y, so the bar
leaves as much room below the lights as above; AppKit lays the bar out
again on a resize (at each step of a zoom's animation), a title change
and an appearance change, so it runs after each: the window delegate
observes the container's `NSViewFrameDidChangeNotification`, besides
`windowDidResize:`, setTitle and themeChanged, and the method sets the
container's frame only when AppKit moved it. `titleBar()` then reports
height = button + 2y and left = x + the zoom button's right edge. The
view answers `mouseDownCanMoveWindow` with NO and `acceptsFirstMouse:`
with YES, as the reference implementation's surface view: a press in the title bar's region over
a control reaches the control, not AppKit's window move and double-click
zoom. `examples/titlebar [style] [x,y]` draws such a bar.

`UI\Selection` is the reference implementation's Selection for a list, table or grid that lets
the user choose several rows (`ListState::$selection`,
`GridState::$selection`): the keys of the items chosen
(`ListState::$key` / `GridState::$key` give a row its key; the index
without), with the pivot Shift extends from and the span it last
extended, as the reference implementation's macOS rule: Shift chooses from the pivot to the row
in place of those it last chose, Cmd-click adds a row or takes it out
(the pivot moves there), a plain click or the keys choose alone, Cmd+A
all; `$selected` stays the row the keys move from. Mouse events carry
the modifier flags, `Runtime::$clickMods` is the modifiers of the click
`clicked()` last took, and the list's keys read
the AppKit selectors with `AndModifySelection:` for Shift and
`selectAll:` for Cmd+A; the grid takes Shift with the arrows and Cmd+A
as shortcuts. A grid cell the keys moved to without choosing rings
itself inset by 3. `examples/inbox` chooses several rows.

`ListState::$reorder` is the reference implementation's Reorder, done inside `Context::list`
(`reorderRows`) with no drag-and-drop framework: a press on a row bound
by `Runtime::dragged` that goes 4 points drags the
rows chosen when the row is one of them, else that row
(`ListState::draggedRows`), kept in `ListState::$drag`; the rows fade
to 0.4 where they were, a copy of the row pressed (`Context::copy`, new
ids so the originals keep their clicks and hover) rides under the
pointer at 0.75 as an absolute node at the root, with an accent pill of
how many go with it when more than one (fontSize − 2, bold, 10 points
right and 14 above the pointer, as the reference implementation's paintDrag), the drop line — a
2-point accent line with an 8-point dot — shows at the top of the row
the rows would go before (`dropAt`: the first row of last frame whose
middle is below the pointer, or past the last) through
`Node::drawOver`, which paints after the children,
and within 32 points of the list's edges it scrolls, faster nearer to
them (the reference implementation's dragScroll, `Runtime::animate` keeping the frames coming).
The release calls $reorder with the rows and the row they go before,
unless a single row would land where it is, and is no click.

`GridState::$reorder` does the same for a grid (`reorderItems`, the reference implementation's
GridState.reorder and dropAt): the drop goes before the cell under the
pointer, or after it past its middle, the nearest cell in that row when
between cells, past the last item below them; the line is vertical,
2 points wide, inset 4 at the top and bottom of the cell, in the gap
beside it. `dragGhost` and `dragScroll` are shared with the list.

`Context::popover($anchor, &$open, $fn)` is the reference implementation's Popover: a bordered
panel built at the window's root (the stack is swapped for the root
while it builds) and placed below the anchor's last-frame rect, or above
it when the room below is short of the panel's last-frame height; a
press outside it and the anchor (`Runtime::pressed`, from the frame's
mouse-downs) or Escape closes it, and the press goes on to what is under
it — it does not block. `menuButton($label, $items)` drops an `NSMenu`
of closures under a plain button, on a click or Down while focused.
`searchField($state)` is an `input` with `Node::inset()` keeping room at
its ends for a glass and, while it holds text, a clear button, both
absolute texts over it; Escape clears it while it has the focus, which a
field now keeps on Escape (a control lets it go).

`Context::toast($message)` is the reference implementation's Toast, `addToast(Toast)` with an id
and an action: `Runtime` keeps the toasts with the time each showed;
`Window` calls `Context::toasts()` after the view, which closes the spent
(running their `onClose`) and builds the newest three at the bottom of
the window, unless the view built them with `toastViewportBase`;
`nextWake` wakes the window when the next one goes.

`Context::table($state, $columns, $count, $cell)` is the reference implementation's Table: a
header row of `TableColumn`s (title, width or a share of the room, least
and largest width, alignment, sortable, fixed) over a `list()` whose rows
are Space(8) high and hold one padded cell a column, keyed by column id;
a click on a sortable header sets `ListState::$sort` (a `SortOrder`; a
second click reverses it, `sortChanged()` reports it), and with
`$sortBy` a Cmd- or Shift-click sorts by several; the app sorts its rows.
The end edge of a header resizes its column, a double click there fits
it to its cells, a drag on the header moves it; `ListState::$columns` (a
`TableLayout`) keeps the order and the widths. How, below (v1.14).

`Context::split(&$size, $first, $second, $vertical)` is the reference implementation's Split: two
panes and a one-point line between them, with an invisible handle a few
points wide placed absolutely over the line; `Runtime::dragged($id)`
(the reference implementation's Dragged) reports how far the pointer moved since last asked
while the mouse is down from a press on that node, and the split moves
the line by it, clamped Space(10) from either edge; the line is
focusable and the arrows move it. `Node::cursor()` names the pointer
to show over a node (resize arrows here; links and fields set theirs).

`Context::shortcut($key, $mods)` is the reference implementation's window-level Shortcut: the
view pushes every `keyDown:` as a `key` event (characters, key code,
modifiers) before `interpretKeyEvents:` turns it into a `command` or
`insert`; `Runtime` keeps the frame's keys and marks one taken when a
focused control handled what followed it (a field's typing and moves, a
button's Enter and Space, a list's arrows), so `shortcut` reports only
the rest. A shortcut that fires takes its key (one taker, as a click
has) and counts as consumed input, so the frame builds again and what
the key changed shows at once, not on the next event. `Key` holds the codes of the keys without characters and the
modifier masks.

Images ride the same draw: `ImageAtlas` packs them into pages, each an
RGBA `Atlas` the glyph atlas's size (so the shader divides by one size)
and a slice of a `texture2d_array` at texture 1 (`ImageAtlas::MAX`
slices allocated up front; a page's pixels are allocated when it opens
and uploaded with `replaceRegion:…slice:…` while dirty). A `kind = 2`
quad carries its slot origin in `u, v`, the slot's pixel size in the
color's `r, g` and the page in `b` (the vertex shader scales the uv by
the slot size instead of the quad size, so an image stretches to its
node). The fragment un-premultiplies what CG produced, applies the
quad's alpha and the same SDF for rounded corners. `Native\CoreImage`
decodes anything ImageIO reads (PNG, JPEG, HEIC…) off the main thread,
upright and scaled down to fit `$max` pixels on a side (v1.31); `UI\Image`
keeps the pixels until the first paint puts them in a page, then frees
them. An image goes on the first page with room, a new page opens while
there are fewer than MAX (an image up to a page's size has one to
itself), and past that the page drawn from least recently is emptied, so
a grid of thumbnails and a full-size photo stop evicting each other.

The glyph atlas may fill when an app has shown more distinct glyphs
than fit, and the image pages when more images than fit were drawn.
The glyph atlas starts over (`Atlas::reset`) at the first bitmap that
does not fit, an image page is emptied, and either sets `Text::$repaint`; `Window` then clears the display list and paints the
frame again, so the quads painted before the reset, which name slots that
are gone, never reach the GPU. `Image` keeps its pixels for this. A change
of backing scale — a window dragged to another display — arrives as
`windowDidChangeBackingProperties:`; `App::rescale()` picks the largest
scale among the open windows, `Text::rescale` resets the glyph atlas and
the line cache at it, and `Uniforms` carry two scales: `scale`, the drawn
view's pixels per point (clip rects, set per frame from its window), and
`atlasScale`, what the glyphs were rasterized at (uv extents); a window on
a lesser display samples the sharper glyphs down.

CoreText hands each CTLine new CTFont objects for its fallback fonts, so a
font's identity is its `CFHash` (equal fonts hash alike), not its address:
keyed by address, every line of CJK put fresh copies of the same glyphs in
the atlas until it filled, and retained a font per line. The shaped-line
cache is swept every 15 frames of lines unused for 30 frames; a line is a
flat float list (6 values per glyph), since a nested array per glyph made a
line ~6 KB and fast scrolling through a million rows reached 60 MB.

Two things bit on the way: a CGBitmapContext's first row in memory is the
top of the image although its coordinates run y-up, so no flip is needed
when copying into a top-down atlas (flipping the CTM as well rendered every
glyph upside down); and in a PHP double-quoted string `"$i："` swallows the
full-width colon into the variable name, since identifiers may contain
bytes ≥ 0x80 — write `{$i}` before any CJK punctuation.

Measured with text (`examples/inbox 1000`, 9 006 nodes, ~1 200 quads of
which ~1 000 glyphs): 4.9–5.5 ms per frame at 60 fps; one 23 fps second
when a whole screen of new strings is shaped and rasterized at once.

## Input path

`Native\View` subclasses MTKView; `mouseDown:` and friends, `scrollWheel:`
and `keyDown:` are PHP closures that convert the event point into the
flipped view's coordinates, append to `UI\Input` and call
`Metal::requestFrame`, so a frame happens only after an event or an
explicit request.
`UI\Runtime::frame` drains the events, runs the build (again if a click
changed state, at most three times), and records every node's rect by id
for the next frame's hit tests. Wheel deltas go to the smallest scrolling
container under the cursor; `Layout` clamps the offset and shifts children;
paint pushes the container's rect as a clip, which travels with each quad
into the shader (`float4 clip`, discard outside). An NSTrackingArea with
`mouseMoved` keeps hover state current.

A node that takes its input as it comes (`Node::handleInput`, the reference implementation's
HandleInput: the code editor) gets it as it arrives, not at the next
frame: `Input::push` hands each event to `Runtime::deliver` first, which
turns it into an `InputEvent` relative to the node's last-frame rect and
gives it to the node under the pointer, the one a press went to (its
moves and release follow it wherever they are) or the one with the
focus (keys and Edit menu commands); only what the node leaves is queued
for the frame. The order of keys and of the text the input methods
commit through the node's `TextInputClient` (`Node::handleTextInput`)
is so kept: a key the node takes never reaches `interpretKeyEvents`, and
with `Node::inputMethod(false)` a key's characters go to the client as
typed. A press first focuses the innermost focusable node under it, as
the reference implementation's does, unless it lands on a node that keeps the focus
(`Node::keepFocus`: a popup's rows). The runtime's clipboard
(`writeClipboard`, `readClipboard`) is the pasteboard in a window and its
own in tests; `after()` and `animationFrame()` ask for a frame later or
at once from a build or a paint.

`Layout` places children across a container's axis as the reference implementation does: a row
centers them vertically, a column stretches them to its width;
`Node::align()` changes that for a container's children (START, CENTER,
END, STRETCH), `alignSelf()` for one child, `justify()` packs them along
the axis when none grows, and `center()` does both. A child with no size
of its own across (a text area given 0) takes the room.

A `ScrollState` container scrolls on the axes `Node::scroll()` names:
`Layout::measure` gives it 2×pad on a scrolled axis (it takes the room it
is given) and its content's size on the other; `arrange` computes the
content size on both axes (main: the sum plus gaps; cross: the largest
child), sets `maxX`/`maxY` and the viewports, offsets the children, and
lets children keep their own size across a scrolled cross axis (a row
scrolling vertically gives its children the content height). `Runtime`
routes the wheel's dx and dy to the axes the container scrolls, and
thumbs (`Scrollbar::thumb` with `$horizontal`) sit along the right and
bottom edges, each draggable.

## Scrolling into view

`Node::scrollIntoView()` is the reference implementation's ScrollIntoView: the node's id goes in
the Context's `reveal`, and `Layout::layout` (the measure and arrange of
a frame, which the window and the headless runner call) scrolls the
`ScrollState` containers around each node asked for, innermost first, as
little as shows its box (`nearest`: what is larger than the viewport shows
from its start), arranging each container again at its new offset before
looking at the next one out, so a node added in this frame comes into
view in it. The runtime asks the same of the nodes Tab, a focus group's
keys and assistive technology bring the focus to (`Runtime::reveal`, the
ids taken by `takeReveals`), and the ids a pass asked for are kept for
the passes after it in the frame, which may not ask again. The rows of a
`ListState` scroll into view by their place (`ListState::scrollIntoView`),
as do a `GridState`'s items.

## Lists

`Context::list($state, $count, $row)` is the virtualized list. `ListState`
keeps the anchor row and how far the view's top is below the anchor's top,
as the reference implementation's `ListState` does, so a row growing or rows appearing above do not
move what is in view. Building, the list makes rows from the anchor until
their known-or-estimated heights reach 1.5 views (Context carries the
window size for this); laying out, `Layout` records each built row's
measured height in the state and computes the gap, if any, between the
last built row and the view's bottom; a gap sets `Runtime::$needsFrame`
and the next frame, with better estimates, fills it. The wheel moves the
offset and renormalizes it across row boundaries; past the end it pulls
back so the last rows fill the view. the reference implementation instead builds the missing rows
during layout, so it never shows a gap; that is the remaining difference.

Each row is built under a key scope (`/L<list id>/<row>`), so the nodes of
row 7 keep their ids whatever the anchor is: a Reply button clicked while
a glide or momentum scroll moves the rows still lands on its own row.
(Since v1.53 a row's nodes are numbered under its key's id, a node's id
its parent's mixed with its place, as the reference implementation's: see that version.)

With `ListState::$selected` set (−1 for none), a click on a row's first
node chooses it (`choose()` also reveals it), the list joins the focus
order so Up/Down/Page/Home/End move the choice through
`doCommandBySelector:` (`moveUp:` and friends), Enter and a double click
(`clickCount` from the press event) set `submitted()`. The chosen row is
painted with the selection color over its background. Scroll bars draw
only while the container is hovered or its thumb dragged (as the reference implementation); the
thumb is the view's share of the content, estimated for lists from the
average row height, and dragging it scrolls by `range / travel` points per
pointer point. `scrollTo` on either state glides with an exponential ease
(`Glide::TAU` = 80 ms, frame-time based, stops when within half a point or
when the end pulls back); a list more than four views away first jumps to
three views short so a million-row jump does not walk every row. Trackpad
momentum is the system's: AppKit keeps sending `scrollWheel:` events after
the fingers lift, so the list needs no inertia of its own. `followEnd`
(the reference implementation's FollowEnd): Layout notes each frame whether the last row's bottom
is in view (`atEnd`); when it was and the count grew, `Context::list` calls
`end()` before building, so appended rows keep the end in view, and the
user scrolling up (atEnd false) stops that until they return to the end.

## Page path

A window's page, or a web view's, is a `Page`, which owns the
`Native\WebView`, its secret, the context of its document's calls, its
channels and its events. `Native\WebView` builds a WKWebViewConfiguration
with a content controller of its own (also for window.open()'s, whose
configuration WebKit hands over: messages and scripts never leak between
pages), its user scripts (`bridge.js` with the page's config spliced in —
platform, window, version, secret, locale, dir — the preferences as an
event, the title bar's room for a hidden title bar, the preload script,
all at document start, replaced together as they change) and a script
message handler named `myphp`. The page's
`window.myphp.call` posts `{t:"call", id, k, m, a}` as JSON; the handler
closure hands the body to `Ipc::handle`, which checks the secret, finds
"Service.method" among the bound services, calls it with the JSON
arguments and returns `{t:"reply", id, k, ok, v|e}`; `WebView::deliver`
evaluates `window.myphp.__deliver(...)` with it. Events are the same in
the other direction. Unlike the reference implementation, calls run on the main thread one after
another: a slow method stalls the UI, so slow work belongs in a subprocess
or a generator (below). `TypeScript::generate` reflects the services: PHP
types map to TS (int/float → number, class → interface of its public
properties, PHPDoc `Note[]`/`list<T>`/`array<K,V>` for arrays), docblocks
become TSDoc, declared events get typed listeners.

Channels follow the reference implementation's wire format. The page makes `new myphp.Channel()`
and passes it as an argument; `call()` numbers it (`toJSON` gives the
number) and `Ipc::handle` turns the number back into a `Channel` for each
parameter typed `MyPHP\Channel`. `send()` delivers `{t:"chan", c, k, p}`
at once, `close()` `{..., end: true}`, and the page's `chan-close`
(from `close()` or breaking out of `for await`) marks the channel closed
so the next `send()` throws `ChannelClosed`; a new document (the
navigation's commit) or the page going closes them all. Events sent
before the DOM is ready wait for it (`Page::event`, at most 1024). Flow control is the reference implementation's: a channel
counts the bytes of the messages it sent, asks the page to acknowledge
one every half of a 1 MiB window (`"a":1`), and the page posts
`chan-ack` with the value's number once it takes it (from the iterator or
`onmessage`), not when it arrives. `send()` never waits, as the reference implementation's on the
main thread doesn't; a generator does: `Ipc::pump` holds its next yield
while the channel is a window ahead (`Channel::full`) and goes on when an
acknowledgment makes room (`whenRoom`). A generator method without a
`Channel` may only yield `Channel::wait()`, for a method whose reply comes
later, as one of the reference implementation's that blocks on its goroutine.
A method returning a `Generator` is pumped by `Ipc::pump`: one yield per
turn of the run loop through `App::later` (`performSelector:...afterDelay:
0` on a helper object, batching what was queued), each yield sent on the
first channel parameter, a closed channel thrown into the generator at its
yield, the generator's return value as the reply. Between yields the
window handles events, so a long stream does not freeze the UI the way a
plain method does. `TypeScript` writes `Channel<T>` from a
`@param Channel<T>` docblock and types a generator method's result from
`@return` (void without one).

`window.myphp.window` (minimize, maximize, unmaximize, toggleMaximize,
isMaximized, toggleFullScreen, close, setTitle) are calls to
`myphp:window.<Name>` that `Ipc::handle` routes to the window the message
came from, the reference implementation's names; macOS's maximize is `zoom:`.
`PageOptions::$preloadScript` is a later WKUserScript at document start,
after the bridge, so it sees `window.myphp` and the page's scripts see
what it defines.

## Menus and dialogs

`Menu::build` turns MenuItems into NSMenuItems. An item with a role gets
the system selector sent down the responder chain with a nil target
(`copy:`, `performClose:`, `terminate:`...), so Edit works in web views
and the standard windows menu is NSApp's. An item with a click closure
gets the shared `MyPHPMenuTarget` and its uid as the item's tag; the
target's `menuClicked:` looks the item up and calls the closure with the
key window. Accelerators are parsed from the reference implementation's "CmdOrCtrl+Shift+Z" form
into a key equivalent and an NSEvent modifier mask. Menus are built with
`setAutoenablesItems:NO`, so enabled state is what the item says.
Dialogs use NSOpenPanel/NSSavePanel/NSAlert: `runModal` without a parent,
else `beginSheetModalForWindow:completionHandler:` with a block, and
`App::wait` spins the run loop until the block has delivered the
response, so the PHP call stays synchronous either way.

Context menus and menu buttons of the native UI are the reference implementation's (menu.go,
`RuntimeMenu`): `Node::contextMenu($build)` and `Node::menu($build)` hand
their function to `Runtime::buildMenu` as the frame builds them. The
secondary button (or a Control-click, which the view turns into one until
its release, as the reference implementation's ctrlClick) over a node with a context menu, a text
input or selectable text, the menu key or Shift+F10 on the focus, or a
menu button going down (or Enter, Space, Down, assistive technology's
press) asks the next frame for that node's menu: its function runs
collecting the items (`UI\Menu`, `UI\MenuItem`, a `MenuRun`), the runtime
keeps them as `MyPHP\MenuItem`s, and once the frame is done
`Runtime::$popupMenu` shows them; the window's pops an NSMenu at the point
after the frame (`Menu::popupAt` from `App::later`), each item
reporting its place. The choice reaches the function in the next frame,
where `chosen()` finds the item by its place and label, and the frame is
built again. A text input's or selectable text's menu, when no context
menu built one, is its editing commands (`editCommands`: Copy and Select
All, or Cut, Copy, Paste and Select All), which do their command without a
frame's function; a Selectable container's context menu replaces its
text's, and `editItems()` puts those items in it.

## Blocks

An Objective-C block is a struct the caller lays out: `{isa, flags,
reserved, invoke, descriptor}` with a descriptor `{reserved, size,
signature}`. `ObjC::block` fills one with `isa = &_NSConcreteGlobalBlock`
(dlsym from libSystem), `flags = BLOCK_IS_GLOBAL | BLOCK_HAS_SIGNATURE`,
`invoke` = a PHP closure through the usual holder struct (its first
argument is the block, dropped before the PHP closure sees the rest), and
the type encoding built from the signature letters. A global block is
never copied or freed by the runtime, so the CData behind it can simply be
kept; a `once` block is dropped at the next `block()` call after it fired,
never from inside its own invocation. Verified on Linux with a C shim
calling `invoke` directly before use on macOS.

## Selecting text

`Node::selectable()` is the reference implementation's Selectable: on a container, the text built
inside it shares one selection (`TextSelection`, the reference implementation's textSelection),
from a rune of one paragraph to a rune of another in build order; on a
text alone the selection stays in its paragraph. `Context::add` notes
the container a text is in as it is built (`Node::$scope`; a control, an
Unselectable or a disabled node in between keeps it out), and such text
is laid out by the text system to find its runes. `RuntimeSelection`
(the reference implementation's textselection.go) collects the frame's paragraphs in build order
as it records them, presses start a selection on them or in their
container around them (not on a control, nor on Unselectable nodes), a
double or triple click goes by words and lines, a drag near a scrolling
container's edge scrolls it, Shift with the arrows, Home and End extends
it across paragraphs (the keys without Shift are left to scroll), Cmd+A
and Cmd+C or the menus' Select All and Copy (the view's `copy:` and
`selectAll:` with no field focused push `['edit', …]`) select and copy,
the parts joined by newlines, or `copyData()`'s data through
`Runtime::$writeClipboardData` (`Pasteboard::writeData`, the reference implementation's darwin
WriteData: one NSPasteboardItem an item, a provider giving its formats).
`selectedTexts()` gives the parts as `SelectedText`s. Each frame
(`syncTextSelection`) the endpoints must still be in the container's
paragraphs, and the text it holds may only have grown at its end, or the
selection clears; the painter highlights each paragraph's part, over the
backgrounds and under the glyphs, while the window is key (the window
sets `Runtime::$windowFocus`) and the focus is in that container. The
text inside a paragraph shares the paragraph's selection. A press on
nothing focusable takes the focus from selectable text, as the reference implementation's
pointerDown does; elsewhere myphp keeps the focus there was.

## Text input

`Native\View::keyDown:` records the key for apps and hands the event to
`interpretKeyEvents:`. The input context answers through the
NSTextInputClient methods the view implements over `Input::$focus`, the
`TextState` of the field Runtime focused last frame: `insertText:` commits
text (with a replacement range when the input method asks),
`setMarkedText:` holds the composition in `$marked` (shown at the cursor,
underlined, not yet in `$text`), `unmarkText` commits it, and
`doCommandBySelector:` gets the key bindings as selectors
(`moveLeft:`, `deleteBackward:`, `insertNewline:`...), which
`TextState::command` applies; the rest (`insertTab:`, `cancelOperation:`)
go to Runtime for focus. The client's ranges are UTF-16 while TextState
uses bytes; `TextState::utf16Index/byteIndex` convert. Caret geometry
comes from CoreText (`CTRunGetStringIndices` with glyph positions give a
caret x per UTF-16 index), so `firstRectForCharacterRange:` can place the
candidate window, converted view -> window -> screen. The Edit menu's
`copy:`/`cut:`/`paste:`/`selectAll:` reach the view as first responder
and use `Native\Pasteboard`.

Two things the methods alone did not give: AppKit creates a view's
`inputContext` only when the class *declares* the protocol
(`class_addProtocol`, now `defineClass`'s fourth argument), and without
one `interpretKeyEvents:` still routes special keys to
`doCommandBySelector:` but sends characters to NSResponder's one-argument
`insertText:`, so letters vanished while Enter worked; and a function
declared to return `const char*` (`sel_getName`) already arrives as a PHP
string, not a CData. PHP callbacks returning structs by value
(NSRange, NSRect) work through libffi, verified with a C shim first.

### Text areas

`Context::textarea` edits the same `TextState` with `$multiline` set.
With `$minLines` and `$maxLines` it is as high as its text wrapped at
its width, between the two, past which it scrolls (the reference implementation's Lines: a
message field growing with what is typed); the width it grows at is
last frame's when it fills its row. `TextState::$readOnly` is the reference implementation's
ReadOnly: the text is shown, selected and copied, from the keyboard
too, but `insert`, composition, undo and redo change nothing and no
caret is painted. `$onPaste` (fn(text): bool) sees a paste before it
is inserted and may take it; `$onTextKey` (fn(keyCode, chars, mods,
state): bool) sees a key in the view's keyDown before the text system
and the runtime see it, and a key taken reaches neither — Enter that
sends, Tab that accepts a completion (the reference implementation's OnPaste, OnTextKey).
`examples/form` has a message field of one to four lines whose Enter
sends into a read-only log.
`FieldLayout::wrap` breaks `display()` into byte ranges: paragraphs at
`\n` (the newline belongs to the line it ends), then greedy lines found
by binary search over `xForIndex` of the whole paragraph (one shaped
line per paragraph, cached by `Text`), backed off to the last space, or
between characters where there is none, so CJK wraps too. The layout is
cached on the state while text, size and width stay. `TextState::BY_LINE`
lists the commands `TextState::command` declines for a text area
(`moveUp:`, line ends, `insertNewline:`, paging) so they reach
`Runtime::areaCommand`, which answers from the layout: up and down keep
the caret's x and hit-test the neighbouring line. The painter keeps
`scrollY` so the caret's line is in view, paints only the lines that
show, and the selection per line (a stub past a line's end stands for its
newline). `Input::caretAt`, set by Runtime for a focused area, gives the
input method the caret rectangle by line. The wheel over an area moves
`scrollY` (Runtime lists areas with the scroll containers), the painter
clamps it and brings the caret into view only when the caret moved
(`caretSeen`), so scrolling away from the caret sticks; `scrollFraction`
is how far through the text the area is, for a preview that follows it.
A width or height of 0 makes the area grow into its container's room.

Undo lives in `TextState`: `insert()` and `setMarked()` snapshot text and
selection before changing them; consecutive typing (or deleting) within a
second is one step, 200 steps deep; `undo:`/`redo:` arrive from the Edit
menu through the view, like `copy:`. The caret blinks from `Runtime`:
it restarts whenever the focused field's text or selection changes, the
painter asks `caretVisible()`, and `Window` schedules the next toggle
with `View::wake` (`performSelector:withObject:afterDelay:`, cancelling
the previous request) — no timer runs while nothing blinks, and after 30
seconds at rest the caret asks for no more frames, stopping on; in the
frames something else asks for (an animation under it) it blinks on, as in
the reference implementation and on the Mac.

## System integration

`Window` has the reference implementation's methods over `NSWindow`: shown with the keyboard or
without (`show`, `showInactive`, `hide`, `focus`, `blur`), minimized,
zoomed (`maximize`, `unmaximize`, `toggleMaximize`; maximized is zoomed
and not in full screen), in full screen, centered; its bounds and its
content's (`Rectangle`, in points from the top-left corner of the primary
screen, as the reference implementation's: AppKit's frames are flipped by the primary screen's
height), size and position, the least and most it may be resized to;
whether it resizes, moves, minimizes, zooms (the zoom button enabled),
closes (style mask bits), stays on top (the floating level), its opacity,
its shadow, whether it lets the pointer through and keeps out of screen
captures; the file it shows (`setRepresentedFile`, the title bar's proxy
icon) and whether it is edited (the dot in the close button); the Dock
icon's progress (`setProgressBar`, `Native\Dock`: two custom NSBoxes, as
NSProgressIndicator does not draw in a Dock tile), the Dock icon bouncing
for attention (`flashFrame`) and all Spaces (`setVisibleOnAllWorkspaces`).
`close` asks the 'close' listeners, as the close button does, and
`destroy` does not; a child window (`WindowOptions::$parent`) stays above
its parent, as a child window of it, or, `modal`, is its sheet. Its
events are the reference implementation's, 'show', 'hide', 'readyToShow' (once: its page ready,
or native UI drawn), 'maximize' and 'unmaximize' (as a resize changes the
zoomed state) among them. `WindowOptions` is the reference implementation's as far as done: the
size is the window's unless `useContentSize`, the window is frameless or
lacks any of its controls, starts maximized or in full screen, on top,
translucent. A window's content view is a container (as the reference implementation's: WebKit docks the
inspector beside the web view, in its superview, and AppKit draws a
broken title bar if that is the frame view), holding the page or the
Metal view and, behind it, the material of `setVibrancy`
(`NSVisualEffectView`, behind the window, active; the reference implementation's material names).
With a material, or `WindowOptions::$transparent` (the window not opaque,
its background clear), the page draws no background and the Metal layer
is not opaque and clears to transparent: the root of native UI paints the
theme's background, as the reference implementation's does, and a view taking it away
(`$c->root->color = null`, where `Context::vibrancy()` says the material
shows) shows what is behind. `setBackgroundColor` takes the reference implementation's CSS colors
or light-dark() (`Background`), the window's own and the page's under-page
color, the appearance's on a theme change.
`Window::invalidate` asks for a frame and `update($fn)` runs
$fn first; `Window::focused` and `byId`
find windows.

`Window::flyout(FlyoutOptions)` is the reference implementation's NewFlyout: a borderless,
nonactivating `NSPanel` (MyPHPFlyout, the key window only when
`focusable`, never the main one; it stays as the app is deactivated,
transient, out of the window cycle) next to a rectangle of its parent's
content (`anchor`, as `Context::bounds` gives it), or of a tray icon
(`Tray::bounds`, at the menu bar's menu level). `Flyout::place` is
the reference implementation's platform placement, GTK's for popups: on each axis the flyout
flips to the other side of the anchor or its other end where it does not
fit and the flipped one does, then slides back into the work area (an
`NSScreen`'s visible frame, `Native\Screens`, chosen by `workAreaFor`),
then shrinks to it. It is placed again as its parent moves or resizes,
on `setAnchor`, `setSize` and `setContentSize`, and shows as its child
window, which it stops being as it hides, giving the keyboard back. A
focusable flyout closes, as the user closing it ('close' listeners may
keep it), when it resigns the key window (unless to a flyout of its own,
or as its tray icon is pressed, whose click toggles it), on a press
outside the app (a global `NSEvent` monitor: a nonactivating panel would
not resign the key window then), and on a press on its anchor, which a
local monitor eats with its drags and release so that the release does
not open it again. Children close with their parent. A window with
`WindowOptions::$panel` is a MyPHPPanel, nonactivating from its creation
(the window server reads it from the initial style), on all Spaces and
over full screen apps, on top, never minimized, zoomed or in full
screen; showing or focusing it does not activate the app, and its
`cancelOperation:` does nothing, as NSPanel's would close it past
`windowShouldClose:`. A flyout or a panel closes, as the user closing
it, on an Escape its content leaves: one no control or `shortcut` took
in a frame of native UI (`Runtime::$escape`, called after the build), or
one the page's handlers did not `preventDefault` (the bridge posts
`{t: "escape"}`). A flyout with `FlyoutOptions::$popover` shows its
content view in an `NSPopover`, through an
`NSViewController`, from the parent's content view (not flipped: the
anchor's y is turned) or the tray icon's button, on the edge its side
names; AppKit draws the material and the arrow, flips the side where the
screen has no room and animates. The popover makes its window as it
shows: the flyout's NSWindow is that window while it shows and null
otherwise, and the flyout is kept in `$open` by its popover. A focusable
flyout's popover is transient: `popoverShouldClose:` asks the 'close'
listeners (a press on its tray icon leaves it to the icon's click), and
`popoverDidClose:` closes the flyout unless `hide` or `destroy` closed
the popover. Native UI in it sees `Context::vibrancy()`.

`Tray` is an `NSStatusItem`: with a menu, `setMenu:` shows it on click;
without one, the item's button gets a PHP target with `sendActionOn:`
left and right mouse-up, and `NSApp currentEvent` tells which. Icons are
PNG bytes through `NSData dataWithBytes:length:` (a `const char*`
argument takes the PHP string directly) into `NSImage`, template or not.

`GlobalShortcut` goes through Carbon's `RegisterEventHotKey` (its own
`FFI::cdef` against Carbon.framework in `Native\Carbon`), as the reference implementation does:
no accessibility permission, and the handler installed with
`InstallEventHandler` runs on the main thread inside NSApplication's
loop, so a PHP closure can be the handler (held in a struct field, as
`defineClass` holds methods). `EventHotKeyID` is passed by value; the
handler reads it back with `GetEventParameter`. Key names map to ANSI
virtual key codes; "Plus" is Shift+=.

`Notification` uses `UNUserNotificationCenter`, which serves only
processes running from a bundle with an identifier — `supported()`
checks `NSBundle mainBundle bundleIdentifier`, so `myphp dev` and the
exec launcher (whose process is the system php) report false and a built
bundle true. Its completion handlers run on a background queue, where
PHP must not run, so they get `ObjC::noopBlock()`: a global block whose
invoke is `getpid`, a C function that ignores its arguments. The first
`show()` asks for permission; the system drops notifications given
before the user answers. `MyPHPNotificationDelegate` (attached in
`applicationDidFinishLaunching:`, before the click that launched the app
is delivered) shows banners while the app is frontmost and reports clicks
to `App::onNotificationClick`, calling the handed-in completion blocks
with `ObjC::callBlock`. Those delegate methods arrive on the main thread.

File drops: `Native\Drop::methods` are the `NSDraggingDestination`
methods both view classes get (`MyPHPView`, and `MyPHPWebView`, a
WKWebView subclass made for this), `Drop::register` the
`registerForDraggedTypes:` with `public.file-url`. `performDragOperation:`
reads the pasteboard's file URLs (`readObjectsForClasses:options:` with
`NSPasteboardURLReadingFileURLsOnlyKey`), converts the drop point into
the view (flipped for the Metal view, from the bottom for the web view)
and hands `Window` a `FileDropEvent` for its 'fileDrop' listeners. On a
page window the drop goes to PHP, not to the page's own drop events, which
could not see paths anyway.

Window events come from `NSWindowDelegate` (one shared delegate, the
window found by the notification's object): `windowShouldClose:` runs the
'close' listeners with a `CloseEvent` whose `cancel()` keeps the window,
the rest map one to one. `WindowOptions::$stateKey` keeps a `WindowState`
(the reference implementation's: the normal bounds in top-left screen points, maximized, full
screen) in the `WindowStateStore` (`App::setWindowStateStore`, else
`window-state.json` under `App::path(PathName::UserData)`): captured 0.3 s
after the window last moved, resized or changed state, as zooming and
full screen resize it on the way, and as it closes; restored where it
shows on a display (100 by 50 points of a work area at least), else at
its size within the primary's, centered; saved when a window closes and
in `applicationWillTerminate:`.

`Process` runs a child without blocking the UI, which has no threads: a
`proc_open` with non-blocking pipes, polled every 16 ms with
`App::after` (stdin written as the pipe takes it, stdout and stderr read
as they come), and `$done(out, err, code)` once it ends; `kill()` stops
it. Network and other slow work go through it — `examples/http` sends
requests with curl this way and stays live while they are in flight.

## Draggable

`Context::draggable($n, $offset, DraggableOptions)` is the reference implementation's Draggable:
the pointer moves a node from its place in the layout by an offset, [x,
y], which the app holds (or the node keeps, `DragRec::$own`). The runtime
keeps the left press: the node it pressed, the
innermost under it last frame that takes the pointer (clickable,
focusable, draggable, a field, a link or a slider), and its moves
(`DragTrack`: the window's points from the press, `far` once
`Runtime::DRAG_START` away, the velocity of its last 100 ms at the
release, none after 50 ms still); a release is seen for one pass, as
the reference implementation forgets the input a pass handled. The press holds the node where it
shows (catching it moving), then it follows the pointer in its parent's
axes (the inverse of the parent's last-frame world), past its bounds on
`Motion::rubberband` as long as the parent, unless rigid; let go, it goes
to its snap (`Motion::nearest`) of where the throw would carry it
(`Motion::project`, the velocity no faster than `MAX_FLING`), within its
bounds, on a spring starting at the pointer's velocity, or at once with
Reduce Motion. A release that dragged a draggable node is no click. The
offset joins the node's pose (`Node::$poseM`, before its transform), so a
node lifting as it is dragged stays under the pointer. The view stamps
presses, releases and moves with NSEvent's timestamp, so the speed of a
throw is the events', not the frames' that drain them.

Values dragged within a window are the reference implementation's dragdrop: `Context::drag($n,
$value)` makes a source, which a press moving `DRAG_START` points starts
dragging (`Runtime::$valueDrag`); a press on a node inside it that only
takes clicks, as a button, gives the press to the source once it moves
(the reference implementation's pressDragger), while fields, sliders and draggables keep it.
`drop($n, $type, $v)` and `dragOver` make a node take values of a type —
a class or interface (instanceof) or one of PHP's types as
`get_debug_type` names them — the innermost under the pointer taking it;
the release drops it there, which is no click, and Escape gives it up.
`Painter::dragCopy` paints the source's node again under the pointer at
three quarters' opacity, shifting its worlds; near the top or bottom
edge of a scrolling container under the pointer, the content scrolls
(the reference implementation's dragScroll). Lists and grids keep their own reordering.

Drags the system carries are the reference implementation's data_drag and drop. `MyPHP\Transfer`
holds their data: a `Data` of `Item`s, each of `Representation`s by
format (a MIME type), given as bytes or made lazily by a provider, at
most once per snapshot, a failure kept; `materialize` reads the formats
taken alone. `Context::dragData($n, Data, DragOptions)` and
`dragDataFrom($n, fn() => Data)` make a native source: the press moving
`DRAG_START` points calls the runtime's `startDataDrag`, and the drag is
the system's from then on (`$valueDrag['native']`: no copy painted, the
release no click); its end calls `DragOptions::$done` once. A source
also given `drag($n, $value)` offers that value to this process's typed
targets (`drop`, `dragOver`) as it is. With no `preview`, its image is
the source's visible part of the last frame at one pixel a point, at
most 512: `Metal::lastFrame` draws the last list
again off screen, the ring keeping it, and reads it back. Escape, the
source no longer built or the window closing cancel it.

`MyPHP\DataDrag` is the reference implementation's core dataSource: the one drag on, a random
session key that finds its value and data inside this process alone
(`resolve`, for each drag over a window), the start after the input
being handled (`App::later`), its end told once, an effect it did not
allow an error. `Window::startDataDrag` starts one from the window's
gesture. `Native\Drag` is darwin's surface_drag.go: one
`NSPasteboardItem` an item, a provider giving its formats when a
destination asks (`macType`: UTIs, the URI list in `dev.the reference implementation.uri-list`
with `public.url` beside it, a MIME type's `UTType` or
`dev.the reference implementation.mime.<hex>`) and the session's key; Escape posted to AppKit's
tracking loop cancels it. The view's `NSDraggingDestination` methods
offer the pasteboard's types unread; once the content takes formats
over the drop point (`Runtime::dataDragOver`: the innermost enabled node
taking a value of this process's by type, else `dropData`/`dataDragOver`
by format and negotiated effect, the modifier's, else copy before move),
the drop reads those, a Finder reference URL as its path's, and
`dataDrop` materializes them. Files no node takes as data go to a node
taking files (`droppedFiles`, `fileDragOver`), then to the window's
`fileDrop` listeners. The formats the targets take
are told the view at the end of a frame when they changed
(`setDropFormats`).

## Router

`Router` is the reference implementation's: a history of locations (an escaped path and a query,
resolved against the page shown as links in web pages are, as Go's
ResolveReference and path.Clean: `edit`, `../settings/`, `?tab=info`),
the entry shown, at most `MAX_HISTORY`. `view($c, $fn)` builds the page
shown in a column, keyed by the box and a number of the router (an entry
pushed with the same path, or keeping a layout's part of it, shares its
pages), so the nodes inside keep their ids; `Route::match` reads
`{name}` and `{name...}` patterns and `Route::view` builds the pages of
the rest of the path inside a layout, its view's state local to its box.
State goes with its node: `Runtime::local` drops what was not built, as
the reference implementation's engine drops states, unless the router keeps the page it is in —
the `KEPT_PAGES` entries nearest the one shown (`Runtime::keep`, by the
page each node was last built in, `pageOf`), so going back finds a page
as it was. A change during a build asks for another pass, from outside
one a frame (`Runtime::changed`, the window's `requestFrame`). Going to a
page moves the focus into it (the node that had it there, else the page,
a focus target Tab goes past but into) when it was in the page going
away, in an overlay or nowhere; otherwise it stays, and the title is
announced. Pages slide (the upper over the lower, which moves 30% and
dims, both placed with `Node::at` by the box's last-frame width) or fade
over `SLIDE_TIME` and `FADE_TIME` or `$animation`; the page going away is
inert (`Node::$inert`: it takes no pointer, focus or shortcut, and
assistive technology does not see it). Cmd+[ and Cmd+] and a mouse's
buttons 3 and 4 (`Key::BACK`, `FORWARD`, from the view's
`otherMouseDown:`) go back and forward in the innermost router around the
focus, or the window's first. `Context::link` is focusable and goes to
paths through the router whose page it is in; `backButton` and
`forwardButton` are disabled (`Node::$disabled`) at the ends, and list
the pages that way in a context menu (`Router::pagesToward`). the reference implementation's
browser history (its js build) has no place here.

## Locale and formats

the reference implementation's locale model (locale.go) is `Locales`, behind `App::locale()`,
`setLocale()`, `setLanguages()`, `languages()`, `preferredLanguages()`,
`region()`, `onLocaleChanged()` and `onRegionChanged()`: the one
language the app shows, which MyPHP's controls and menus follow, and
the regional formats, a setting of their own. The language is the
user's preferred languages (`Native\SystemLocale`: AppleLanguages of
the global domain, else NSLocale's), or the language the app chose
(`setLocale`, kept as AppleLanguages of the app's own defaults domain
— the process name when php runs unbundled — which System Settings
shows; MYPHP_LOCALE for one run), matched against the languages the
app is written in (`setLanguages`, English alone by default) — `I18n::match`,
ICU's lookup, then the same language in its likely script (zh-TW finds
zh-Hant) — and the app's own where none matches. The formats are the
current locale (its `@rg=` keyword moved into the region: en_US@rg=gbzzzz
is en-GB), the calendar's first weekday and the hour cycle of the
skeleton "j" in the locale's date formats, filled in from CLDR for the
locale where the system says nothing; NSCurrentLocaleDidChangeNotification
reads them again, and a change redraws the windows, relabels the menus
and calls the listeners. Without a running app (the tests) the
language is English, the preferred languages none and the region the
zero one.

`I18n` is the reference implementation's package i18n, over ext-intl for what ICU knows and over
the reference implementation's CLDR tables for what ICU does not give PHP. Tags are normalized
(ICU canonicalizes language, script and region; extensions keep their
BCP 47 form, as ICU would make them `@hours=h23` keywords; old codes
iw, in, ji, jw, mo are the new ones; POSIX modifiers name scripts,
sr_RS@latin is sr-Latn-RS; only two- and three-letter languages are
languages, so that "messages.json" is no catalog) and matched by CLDR's
parents: the same tag, then an ancestor (es-419 for es-MX), then a
sibling under the same parent (en-GB for en-AU), then another region in
the same likely script (nb and no one language), never another script.
A language's likely script is the script ICU writes its name in, in
itself ("српски" is Cyrl), for the few without a name of their own a
table. `parent()` and `chain()` are the reference implementation's parent.go over
`Native\CldrTables` (CLDR 48.2.0, converted from the reference implementation's tables.go by
`bin/cldr-tables`), as are the plural categories: the rules as PHP
switches over `Operands` (the reference implementation's, the last 18 digits plus 10^18 for
longer numbers), checked against CLDR's samples and against ICU's
categories of 250 languages (tests/i18n, the reference implementation's testdata). PHP's intl has
no PluralRules, which is why they are tables.

Dates are `DateFormatter`: the reference implementation's datePattern (a skeleton's hour letter
is an hour cycle, as V8 reads Intl's options; a style's pattern with
another cycle is the best pattern of its skeleton in it) over
IntlDatePatternGenerator and IntlDateFormatter, the narrow no-break
spaces of CLDR's times written as spaces as V8 writes them. Numbers are
`NumberFormatter`: the reference implementation's writing of decimal strings (exact however many
digits, rounding half up or half even, percents shifted, Indian groups,
CLDR's minimumGroupingDigits read from ICU's bundles along the parents,
as ICU's own NumberFormatter ignores it: es writes 1234) with ICU's
patterns, symbols and digits. Formatters are kept by locale and options
and what dates they wrote cached (1024 entries, as the reference implementation's fmtCache),
since the controls write the same dates frame after frame.
`Region::formatLocale($lang)` puts the language and the formats together
as Apple's Locale.current does ("en-GB-u-fw-mon-hc-h23", zh-HK with German
formats zh-Hant-DE; the pseudo locales' formats English);
`Context::formats()` is the reference implementation's: the system's region when it names an hour
cycle, else CLDR's for the language.

`Message` is the reference implementation's message.go and format.go: ICU MessageFormat parsed
(apostrophe quoting, Pattern_Syntax names, plural offsets, exact cases,
32 levels of nesting) into nodes and formatted with the plural rules of
the language the message is in and the numbers and dates of the locale;
the reference implementation's fixtures (tests/i18n/messages.json), which its Go and TypeScript
formatters check, pass. The pseudo locales en-XA and ar-XB transform
the source language's messages (`Native\Pseudo`, Android's
pseudolocalizer), and `Locales` shows them whatever the app is written
in. `Catalog` is the reference implementation's catalog.go: a directory of `<tag>.json` read a
language at a time, the message of a locale along its chain, the best
match of each catalog's languages, then the app's source, then the
library's; a library's catalog (`Catalog::library`) looks first in the
registered catalogs' keys "<namespace>.<key>"; texts formatted without
arguments are kept per registry version. `I18n::register` adds an app's
catalog, whose languages become `App::languages()` where the app sets
none (`Locales::catalogsChanged` shows them at once).

`L10n` is the reference implementation's internal/l10n: MyPHP's own strings — the controls'
(Search, Find, "3 of 12", No matches, Done…), the code editor's and the
menu roles' — in `src/l10n/<tag>.json` (English the source with the
translators' descriptions, zh-Hans and zh-Hant), a library's catalog of
the namespace "myphp": `L10n::in($locale)->get($key, $args)` says one,
and an app changes them or translates them with keys "myphp.<key>" of
its own catalogs. The PHP constant is `L10n::CATALOG_NAMESPACE`, not
`L10n::NAMESPACE`: PHP 8.6 deprecates `NAMESPACE` as a class constant
name. The namespace string and translation keys did not change.
`Menu::ROLES` holds the keys ("menuUndo"), the labels
taken at build in the language the app shows with the app's name ("Quit
Widgets"), and `App::relabelMenus` installs the bar again on a change.
`examples/widgets` switches among English, 简体中文 and 繁體中文.

An app's catalogs are myphp.json's `"i18n": {"dir": "locales", "source":
"en"}`. `Native\I18nGen` is the reference implementation's internal/i18ngen: it reads them with
the lines of their keys (its own scanner of the top-level object, which
json_decode cannot give, nor duplicate keys), checks them (messages that
do not parse, keys, placeholders and their ARB types, the arguments of
translations against the source's, plural cases against the language's
categories, keys "myphp.<key>" against MyPHP's catalog, `myphp.appName`
and `myphp.appDescription` for packaging), and writes the accessors:
`<dir>/<Dir>.php`, a class named after the directory with a static method
per key in the language the app shows (`Locales::filesSelected(3)`) and
`in($locale)` for another, which registers the catalog as the app
requires the file; and, with "bindings", the TypeScript module next to
the client (src/locales.ts), which carries the page formatter
(`src/Native/i18n.ts`, the reference runtime's i18n.ts reading
`window.myphp.locale`) and the messages of every language, so that the
first paint is in the right language. `myphp i18n check`, `myphp
generate`, `myphp dev` (which writes them before each run, and takes
`--lang` as MYPHP_LOCALE) and `myphp build` use it; build gives the
bundle a `<lang>.lproj` per language the app ships (Xcode's names:
zh-Hans, zh-HK, pt-BR), `InfoPlist.strings` naming the app where the
catalog does, and CFBundleDevelopmentRegion and CFBundleLocalizations,
so that AppKit's own texts and System Settings follow the app's
languages. tests/i18ngen_test.php checks the reference implementation's golden catalog, its bad
catalogs and the command line; `bun test src/Native/i18n.test.ts` the
page formatter, the same fixtures, and the module type-checked by tsc.

## Theme

`UI\Theme` carries the reference implementation's palette (background, surface and its hover and
pressed shades, border, text and muted text, accent with shades and its
text, danger/warning/success, translucent selection and focus, radius,
spacing, font size) with `light()` and `dark()` defaults. `App::theme()`
builds it from `Native\Appearance`: dark when NSApp's
`effectiveAppearance` best-matches DarkAqua, the accent from
`NSColor.controlAccentColor` converted to sRGB under that appearance,
with hover/pressed shades derived by scaling. The app delegate observes
`effectiveAppearance` by KVO and every window re-clears to the new
background and redraws. `App::setTheme` fixes one instead.
`NSArray arrayWithObjects:` is variadic and so off limits to the bridge
(stack-passed on arm64); build arrays with `NSMutableArray addObject:`.

## Code editor

the reference implementation's `ui/editor` is in, as `MyPHP\UI\Editor`. The model below the
view: `Rope`, `RopeNode`, `RopeText` and `Summary`
are the reference implementation's `internal/rope`, text as a persistent AVL tree of chunks of up
to 4 KB whose nodes sum bytes, runes, UTF-16 units and newlines, so that
an edit shares the tree with the text before it and a version is a
pointer; `Diff`, `DiffCompact` and `Hunk` are `internal/diff`'s line
diff: git's histogram algorithm, Myers's with xdiff's cost limit where
every line repeats, and the indent heuristic that slides changed blocks.
`Buffer` (with `Edit`, `Change`, `Pos`, `Snapshot`, `Transaction`) is
`buffer.go`: edits as transactions of undo, typing of one editor within
300 ms grouped, a log of the last 256 versions' changes that editors
follow (`changesTo`, `Change::mapOffset`/`mapLine`), and
`changesBetween` by lines for a reader too far behind the log.
`Selection`, `Sel` and `Chars` are `selection.go`: selections merged as
Zed's, words and subwords, graphemes (marks, joiners, flags, CRLF) and
indentation. `Command`, `Binding` and `Keymap` are `keymap.go`: the
commands of code editors and Zed's macOS bindings over `Key`'s virtual
key codes, which `Key` now names for the character keys (kVK_ANSI_*),
the app's bindings first and chords as Cmd+K Cmd+0. Threads being Go's,
the buffer has no mutex and the highlighter will work on the main thread.
Syntax is in too: `Token` (the kinds, and tokens as [end, kind] pairs
joined and relabeled), `Tokenizer` and `Lexer` with `LexString` and
`LexState` are `syntax.go` and `lexer.go`, the general lexer of
identifiers, numbers, strings with escapes and interpolations, comments
and operators whose state packs into 40 bits; `JsonLexer`, `TomlLexer`,
`CssLexer`, `MarkupLexer` (HTML's scripts and styles lexed by their own
tokenizers), `MarkdownLexer` (fenced blocks by their language) and
`DiffTokenizer` are `lexers.go`; `Language`, `BracketPair` and
`Languages` (28 languages, by file name or alias) are `languages.go`,
their indent patterns as PCRE; `Highlighter` with `SyntaxSelector`,
`Folder`, `BracketMatcher`, `Indenter` and `Range`, and
`TokenHighlighter`, are the rest of `syntax.go`: a line at a time from
the state the line before ends in, an edit tokenizing the lines after it
again until one starts as it did, a frame's budget (seconds) at a time;
`Buffer::highlighter()` keeps the buffer's and feeds it the log's
entries.
The view is in: `Theme` (`theme.go`, colors as [rgb, alpha]), `View`,
`LineLayout`, `Heights`, `WrapRows`, `LineGeometry` and `Block` are
`view.go` and `display.go`: lines laid out as they show, tabs expanded
and inlays inserted (segments map the displayed text to the line's),
soft wraps measured by summing cached advances as Zed's LineWrapper,
long rows shaped in pieces of 2 KB, and the heights of rows, folds and
blocks in Fenwick trees, so a million lines scroll as ten. `Editor` is
`editor.go`, its other files a trait each: `EditorEdit` (edit.go),
`EditorCommands`, `EditorLines`, `EditorMulticursor`, `EditorBrackets`,
`EditorFold`, `EditorLsp`, `EditorInput` (input.go: pointer gestures,
scroll bars, the gutter, and the `TextInputClient` methods), `EditorPaint`,
`EditorBuild` and `EditorGitDiff`; `Finder`, `GoToLine`, `Completions`,
`Hover` and `Gesture` are its parts' states, `DiffModel` and `GitDiff`
the changes against `State::$diffBase` (`diffmodel.go`, `gitdiff.go`).
Selections are values in the reference implementation and objects here: what Go copied
(`slices.Clone`) is cloned (`Editor::cloneSels`), and `primary()` gives a
copy. The editor draws itself in a `Node::draw` closure and takes its
input as it comes (Input path above); its find bar and go to line bar are
nodes inside it, its completions and hover nodes over everything
(`Context::overlay`), each built by the app's render function
(`State::$renderFindBar`…) or its own (`FindBar::default`…). `State` is
the API (`state.go`): options as properties, `view($c)` builds the
editor. Before its first frame a state measures with `Editor::$text`, the
app's text engine (a headless test's own). Regular expressions are PCRE,
their replacements' `$1` and `${name}` expanded as Go's Expand does. Not
ported: text in hovers is not selectable. The editor is a text field of
many lines to assistive technology, named by `State::$label`, or as the
side of a diff it shows, with its text and its newest selection
(`accessibility`, the reference implementation's).

The diff viewer is `diffview.go`, `difflayout.go`, `diffside.go`,
`diffparts.go` and `patch.go`: `DiffState` is the API (`view($c)` builds
it), two editors side by side sharing their scroll (`SharedScroll`) or
one with the old text's deleted lines in blocks above where they were.
`DiffModel` compares the texts again only around an edit of the new text,
pairs a hunk's lines by similarity and finds the words or characters that
changed in them (`Diff::words`, `Diff::chars`, `HunkWords`), and reverts
or keeps a hunk. `DiffSideView` is the `Decor` of a side: its colors
(`Theme::diff`, mixed in Oklab as the reference implementation's), its hidden lines and the
blocks that align the sides (fillers, annotations, separators, a patch's
headers), which `Heights` places; the view lays the sides out in a
`draw` closure before they paint, and builds again when that moved what
its nodes stand on. Separators, the actions on a change and the gutter's
button are nodes over the lines, built by the app's render function or
their own (`DiffSeparator::default`, `DiffHunkActions::default`,
`DiffState::defaultGutterButton`). `FilePatch` and `PatchHunk` parse and
apply git's unified diffs; `setPatch` shows one without its files.
Regular expressions are PCRE, which matches nothing in a text with a byte
that is not UTF-8, as an edit splitting a character leaves: the finder
searches a copy with such bytes as \x1a, where Go reads U+FFFD.

## Markdown

`MyPHP\UI\Markdown\Parser` is the reference implementation's ui/markdown/parser: CommonMark
0.31.2, with the extensions `Extensions` names (GitHub's tables, task
lists, strikethrough and autolinks; footnotes; math between `$$`, `\[ \]`
and `\( \)`, and single dollars with `DOLLAR_MATH`). All the spec's
examples and GitHub's extensions' render as cmark-gfm does
(`Document::html`, for the tests). The block parser follows cmark's
blocks.c line by line over flat blocks in document order (a block's
children right after it, up to its `$next`), byte offsets into the
source, a leaf's lines as segs; inlines are parsed when asked for
(`Document::inlines`), by CommonMark's delimiter algorithm with cmark's
guards against quadratic inputs, into a flat list the same way. A
`Document` takes text appended (`append`) or edited (`edit`, `set`)
and parses again only from the outermost block still open, or from the
top-level block before the change until a block starts where one did,
keeping the inlines of the blocks it parses again unchanged; a link
reference defined or undefined parses anew the blocks that looked it up
(`Block::revision`). `setStreaming` heals the end of a reply being
written: the last paragraph's emphasis, code spans, strikethrough and
math close, a link being written is a link (`Inline::$pending`), and a
line that could still turn into something else waits. PHP copies a
substring where Go slices one: a text node merged into keeps only its
offsets until its text is asked for, or long runs would be quadratic.

`Markdown::view` and `Markdown::stream` are the reference implementation's markdown.View and
Stream (`MyPHP\UI\Markdown`): a column whose state (`ViewState`, kept by
the runtime as the column's local) holds the `Document`, set to the text
each frame, the resolved `Theme`, the paragraphs' spans by block
(`Para`, made by `SpanBuilder` and made anew only when a block's range,
revision or base style changed), the code blocks' tokens by chunks of 32
lines (`CodeState`), the tables' column widths and how much of a stream
shows (`RevealState`: a unit at a time at a pace catching up within
`Reveal::$catchUp`, the text revealed fading in by its spans). Blocks
are nodes (paragraphs rich text with links and footnote references as
links inside them, lists rows of a marker and a column, quotes a
column with a bar, code blocks a box with a copy button over a sideways
scrolling row, tables rows of cells as wide as their columns' text),
spaced by margins. The view is a Selectable container: Copy puts text
(paragraphs apart by blank lines, a tight list's items by newlines,
cells by tabs), HTML and Markdown on the clipboard, and Copy as
Markdown, its context menu's or Shift+Cmd+C, the source between the
selection's ends with the syntax cut there completed; each paragraph
notes where its runes come from in the source (`Para::$marks`).

The box model this needed is the reference implementation's: `padding()` takes one to four
sides, `margin()` four with `Node::AUTO` for an automatic margin,
`borderWidth()` and `borderColor()` a border inside the edges, which the
content sits inside of, `background()` a fill with its own opacity,
`shrink()` how much a node gives up in an overflowing row, and a least
width set with `min()` replaces its content's. A node's measured size
includes its margins (`Layout::measure`), and arrange takes them off
again, an automatic margin sharing the room the node does not need
(`inMargins`); along a row or a column, automatic margins take the free
space before justify does, and across, a node with one takes all the
room and places itself in it.

## Rich text

`MyPHP\UI\RichText` is the reference implementation's ui/richtext. A `Text` is a value: a rope
of its runes (the code editor's `Rope`) and a persistent sequence of its
paragraphs (`Seq`, an AVL tree of leaves of 32, as the reference implementation's seq), aligned
with the rope's lines; each paragraph (`RichPara`) has an identity, a
`ParagraphStyle` and runs of `Attributes` as `[runes, attributes]`,
its last run its newline (or the text's end), whose attributes are
those typing gets in it. Every method returns a new text sharing what
did not change, so undo keeps versions. Attributes and styles in a text
never change: what a text hands out, and what a format's closure gets,
is a copy, and runs are joined when their attributes are `equals()`.
`Document` holds the text, the selection, the typing attributes and the
steps of undo (`UndoStep`: the texts before and after, the selections,
the region changed), with a log of changes (`Change`) for the editor to
lay out only what changed; `Edit` changes it as one step, its offsets
following the edit's own changes. The commands of a toolbar or a
Format menu are `DocumentCommands`. The codecs are the reference implementation's: Markdown
written by `MarkdownWriter` (marks as HTML where their delimiters
cannot flank, checked by reading the result back) and read by
`MarkdownReader` over the Markdown parser; HTML written by `HtmlWriter`
and read by `HtmlBuilder` over a small tree builder of its own
(`HtmlNode`); RTF read by `RtfReader`; and JSON, the clipboard's own
format (`Clip`), which pastes the last copy of this process whole.

`RichText::editor` is the reference implementation's richtext.Editor: a focusable column whose
local state, a `View`, follows its document each frame (`sync`, through
the document's log of changes, so that a keystroke lays out again only
its paragraph), lays out only the paragraphs in view (a `ParaView` each,
its `ParaLayout` the text system's layout of its spans, kept until the
paragraph, the composition in it or the look change; their heights in
Fenwick trees, `Heights`, estimated for those not laid out), and paints
them in its draw function: code blocks' and quotes' backgrounds, the
selection, the text (`Painter::paintSpans`, shared with rich text
nodes), attachments, list markers, the composition's underline, the caret
and a scroll bar. It takes keys as they come (`handleInput`) and text
from the input methods as their client (`TextInputClient`), every edit a
step of the document's undo, typing joined into one; the Markdown
shortcuts run after a character is typed. Copy writes the editor's JSON,
HTML and plain text; Paste reads the richest of those, RTF and Markdown
(`Runtime::$readClipboardData`, the pasteboard's `readData`).

## Terminal

`MyPHP\Plugins\Terminal` is the reference implementation's plugins/terminal. The emulator is
libghostty-vt, the very build the reference implementation's release carries
(`myphp-plugin.json`, copied: names, URLs and SHA-256s), found as the reference implementation
finds it (`Plugins\NativeLibrary`: `$MYPHP_GHOSTTY_VT`, the bundle's Resources, next to
`PHP_BINARY`, then `<cache>/myphp/natives/<sha256>/`, downloaded there
once and checked), and bound through one `FFI::cdef` (`Vt\Lib`) whose
layouts are checked against the library's own JSON description of its
types before anything is called; packed cells are read by the bit fields
that JSON gives. Callbacks are PHP closures assigned to the fields of a
struct of function pointers (`MyPHPTerminalCallbacks`), which keeps them
alive while the terminal lives. The pseudo-terminal is libc's
(`posix_openpt`, `grantpt`, `unlockpt`); the child cannot be a fork of a
PHP running AppKit, so `proc_open` starts `Pty/spawn.php` in a PHP of its
own, with the slave as its stdio, which calls `setsid`, makes the slave
its controlling terminal (`TIOCSCTTY`), closes the other descriptors and
`execve`s the program through FFI. PHP has one thread where the reference implementation has a
reader and a writer goroutine: the terminal polls the master, non
blocking, on the run loop (`Terminal::poll`, through `App::after`, every
4 ms while output flows or input waits, backing off to 50 ms when quiet;
at most a megabyte a turn), writing what waits in its `InputQueue` as
far as the program takes it; `Terminal::$after` swaps the timer for the
tests. What the emulator's callbacks ask (a reply to the program, a
paste's reply in pieces with their progress) is queued and written by
the next poll, never inside the library's call. The view (`View`, with
`ViewInput` and `ViewPaint`) sizes the grid from the font's advance and
line height, rebuilds only the rows the render state marks dirty (a
`RowCache` each: backgrounds, runs of glyphs placed in their cells as
one-line layouts for `TextPainter::paintLayout`, lines, characters drawn
by `Box`), and is the client of the input methods: keys that type text
are left to them (`handleInput` returning false), their text comes as
`replaceText`, their composition as `setMarkedText`, and a key while they
compose is theirs. Keys are released as `InputEvent::KEY_UP` (`keyUp:`),
the modifiers held come with every pointer event and `flagsChanged:`
(`Context::modifiers()`), and `Runtime::$clipboardFormats` lists what a
paste could read.

## SQLite

`MyPHP\Plugins\Sqlite` is the reference implementation's plugins/sqlite from PHP: the very
library the reference implementation's release carries (SQLite's amalgamation and the reference implementation's shim,
`native/sqlite.c`), found by `Plugins\NativeLibrary` as the terminal's is
(`$MYPHP_SQLITE_LIBRARY`, the app's Resources, beside the executable, the
cache) and bound by one `FFI::cdef` (`Sqlite\Lib`), which checks the
shim's ABI version and that SQLite is threadsafe. The shim's functions
for doubles as bits are the reference implementation's way around purego's registers; FFI passes
doubles, so `sqlite3_bind_double` and `sqlite3_column_double` are called
as they are. Each call is an operation of the shim (its busy handler,
timed by `OpenOptions::$busyTimeout`, and its authorizer, which denies
transaction control and ATTACH in the user's SQL while `myphp_sqlite_
prepare` compiles it); SQL is compiled whole, the tail after the first
statement too, before anything runs, so "one statement; another" never
runs half. The tail is found by its address: the out pointer is an
`intptr_t` passed as `const char**`, and the buffer's base comes through
a `void*` slot. PHP's strings are bytes, so TEXT is a string that must be
UTF-8 and a BLOB is a `Blob`, in and out. There are no contexts: an
operation runs to its end on the main thread, and nothing cancels it.

Plugins are PHP, as the reference implementation's are Go: `App::use(Plugin)` checks
the name, binds the plugin's service as `plugin:<name>` (`Ipc::usePlugin`)
and runs its setup; the app's generated TypeScript leaves plugin services
out, as each plugin ships its page side as a TypeScript client of its own
over `window.myphp.call` (`client/index.ts`, with its `bun test`). A call
to a plugin not used says so. the reference implementation hands bound methods a
`context.Context` that tells the calling page and is canceled as the page
navigates or its window closes; here a parameter typed `CallContext` gets
the window's context of its page in that place (`Ipc::arguments`, which
the page passes no argument for, as `Channel`s are made from theirs), one
per document: the bridge posts `{"t":"page"}` at document start, before
the page's scripts, which ends the last document's context, and closing
the window ends it too. `afterFunc` is Go's `context.AfterFunc`, which
the SQLite service closes a page's connections with. The service's
methods are lowercase, as PHP's (`plugin:sqlite.open`), and its shutdown,
which `App::onQuit` runs, is private, out of the pages' reach.

A bound method waiting for something, as a response from the network,
cannot block the main thread as the reference implementation's goroutines do: a streaming
generator yields `Channel::wait($seconds)`, which sends nothing and has
`Ipc::pump` go on that much later (`App::after`), the run loop turning
meanwhile. The fetch plugin is such a generator around libcurl, the
system's (`/usr/lib/libcurl.4.dylib`), through FFI (`Native\Curl`): an easy
handle a request on a multi handle of its own, `curl_multi_perform` each
turn, its header and write callbacks (closures in a struct of function
pointers) gathering the head and the body, every 2 ms while data flows,
backing off to 50 ms. A PHP int goes to `curl_easy_setopt`, variadic, as
a 64-bit integer, libcurl's long and curl_off_t; a scalar CData does not
(FFI warns and passes garbage). It sends what Go's client sends: no
`Accept` or `Expect` of curl's own, gzip asked for and undone (its
`Content-Encoding` and `Content-Length` dropped) unless the page names an
encoding, redirects followed to 20 or returned (`manual`) or refused
(`error`), the head of the final response told by its blank line. The
plugins' clients are tested over the real `bridge.js`
(`src/Plugins/fake-myphp.ts`, the reference implementation's fake-go.ts) with `bun test`.

The WebSocket plugin (`Plugins\WebSocket`) has libcurl only connect
(`CONNECT_ONLY`, with TLS for wss and through a proxy by a tunnel) and
keeps the handle in its multi handle, without which `curl_easy_send` and
`curl_easy_recv` fail (CURLE_UNSUPPORTED_PROTOCOL). The opening handshake
is written and read over them by the plugin, as Go's client writes it,
and the frames are the reference implementation's conn.go over a non-blocking `Transport`:
`Conn::readMessage()` returns a message once its frames have all arrived,
and frames written wait in a buffer the transport takes as it can.
`connect` is a generator streaming the events, polling every 1 ms while
data flows, backing off to 25 ms; `send` is a generator without a
channel that waits for its turn (the page numbers its messages, as a Blob
is read asynchronously) and replies once the transport took the frame,
which is when the page's `bufferedAmount` goes down. Received messages
wait in PHP while the page is behind, as the channel's flow control holds
the generator. The tests' server (`tests/testdata/ws_server.php`) is the
same `Conn` as a server over a PHP stream (`StreamTransport`).

## File watches

`App::watchFiles` is the reference implementation's WatchFiles on the main thread. The scan
(`Native\FileWatch\Scan`, the reference implementation's watch_scan.go line for line) keeps what
it saw of the tree, by slash-separated path, and the targets it enrolled
in the backend; a notice only says where something changed, so an update
lists or stats those places again and the events are the differences
(`Scan::diff`, renames paired by identity). There are no goroutines:
`FileWatcher::next()` polls the backend, marks the notices, runs the
debounce against the clock and looks once it has passed, blocking in
the run loop or `poll` for at most the time left when the app isn't running, and
turning the run loop (`App::wait`, 50 ms at a time) while it is. A watch
looks only when `next()` is called, so what changed meanwhile waits in
the system's queue and comes in one batch. The page plugin calls
`next(0)` from its generator and yields `Channel::wait` between, 10 ms
backing off to 100 ms.

The backends (`Native\FileWatch\Backend`) are the system's through FFI,
and watch directories only: a file target is `Unsupported`, and the scan
enrolls no more files, which the watch of their directory names. On macOS
FSEvents (`FsEvents`, the reference implementation's darwin fseWatch): one stream per directory
target, covering the tree beneath it, so a recursive watch is the root's
one subtree target and takes no descriptor per entry; scheduled on the
run loop in a mode of its own, which `poll()` runs, so its callback comes
on the main thread and only then. Its flags map to notices in the pure
`FsEvents::notice()`, which the tests check without a stream. On Linux,
where the tests run, inotify, an instance per watch, read without
blocking, each target checked against the scan's stat so that a
replacement racing the enrollment is not watched. On Windows
ReadDirectoryChangesW (`DirectoryChanges`, the reference implementation's windows watch.go): a
handle per directory target, opened to share deletes and not to follow
reparse points, its I/O completing on one completion port `poll()`
waits on; a recursive watch is the root's one subtree target, as Windows
renames no directory beneath an open handle; a handle's file index must
be the scan's lstat's inode (PHP gives Windows's), and its records parse
in the pure `DirectoryChanges::parse()`, which the tests check on every
system; `close()` waits for the canceled I/O, whose buffers are kept for
good after five seconds. A directory written to is no notice: Windows
tells a directory modified as an entry in it changes (its last write's
time), which inotify and FSEvents do not, and the hints were a level up
(`sub` for a file new in `sub/deep`); the entry's own record comes too. Stats are PHP's `lstat` with its stat cache
cleared first (it keeps the last path's), and when one fails libc's
`lstat` again for its errno (`__error`, `__errno_location`), which PHP
doesn't give, so that not found and permission denied are told apart as
Go's errors are; on Windows the Win32 error of GetFileAttributesW, as the
errno of the same meaning. PHP keeps array keys like "42" as integers, so the scan
reads keys back as strings. The tests send notices through a fake backend
(`Backends::$fake`, the reference implementation's fake.FileWatch), then use the system's.

The watch plugin (`Plugins\Watch`) maps the names pages use to roots
checked at setup (symlinks resolved, every component an ordinary
directory) and again at each watch, walks a page's path component by
component without following symlinks, and counts each watch against its
page (its `CallContext`) until the page goes away.

## Updates

`Updater` is the reference implementation's: `myphp build` with myphp.json's `updates` writes the
manifest's URL and the public key into Info.plist (`MyPHPUpdateFeed`,
`MyPHPUpdateKey`, where the reference implementation's `-ldflags -X` put them), signs a gzip'd tar
of the bundle and writes `update-<target>.json`; the app checks the feed,
downloads the archive or the delta of its version, checks its size and
signature, and renames the new bundle into place (`Native\Update`, the reference implementation's
internal/update line for line, and `Native\Update\Publish` the build's
side, which bin/myphp calls). Nothing needs an extension the static build
lacks: Ed25519 is TweetNaCl's arithmetic in PHP (16 limbs of 16 bits in
64-bit ints, SHA-512 from `hash`), a signature checked in about 20 ms with
the JIT, RFC 8032's vectors in the tests; gzip and raw DEFLATE are the
system's libz through FFI (`Native\Zlib`, a `z_stream` driven chunk by
chunk); tar is read and written in PHP, with PAX headers for long names as
Go writes them, and extracted as it is inflated. The requests are
libcurl's (`Native\Curl`, which the fetch and WebSocket plugins share),
HTTPS only but for the loopback interface. bsdiff's suffix array in PHP
takes about 3 s and 70 MB a MB of the old file, so deltas patch files of
up to 32 MiB and include larger ones whole; applying a
patch streams it.

Waiting is a fiber's, as the reference implementation's is a goroutine's: `App::go($fn)` runs
`$fn` in a `Fiber`, and `Native\Fibers::sleep()` inside one schedules its
resumption with `App::after` and suspends it, so a download in the
background lets the app run; outside a fiber the wait turns the run loop
(`App::wait`), or sleeps when the app doesn't run, and without the run
loop fibers wait in a queue `Fibers::drain()` runs (the tests).
`App::relaunch()` quits and, after the quit's `onQuit`, starts the
bundle's executable again; under `myphp dev` the app exits with 75 and
dev starts it again, as the reference implementation dev does.

The updater plugin (`Plugins\Updater`) is the reference implementation's on top: `Checker` keeps
the user's choices in updater.json and arms the next automatic check with
`App::after` (a generation number cancels a timer, which `App::after`
cannot), again on `Power::onResume` as timers stop while the Mac sleeps; a
check is a `Session` in a fiber (`App::go`), whose waits for the user's
answer and for the network suspend it, the flow of the reference implementation's `run` line for
line. The window is the reference implementation's page.html over the myphp bridge: `watch`
streams the session's views (a generator that polls the session's change
count), `fit` and `respond` answer it, and only the session's window may
call them (its `CallContext`). Links of the release notes open in the
browser through its page's `willNavigate` event, a WKNavigationDelegate
on every page's web view that asks the window about navigations of the
main frame the app did not start (the loads of `WindowOptions`' html and
url pass). The tests drive the fibers with `Fibers::runUntil`; mind that
an arrow function captures by value, so a flag a waiting fiber polls is
read through a `function () use (&$flag)`. The texts are the reference implementation's
translations, converted to sprintf's numbered arguments (`%1$s` for Go's
`%[1]s`).

The same window in native UI (`Plugins\Updater\Native`) builds the
session's view each frame, as the reference implementation's native/window.go: `Session::set`
invalidates the session's window (nothing for a page, which watches the
change count), and the window asks for the size its content needs one
frame after a layout of the same view at the same size, measured with
`Context::bounds`; the rich text of a status wraps at the width its
column had in the frame before, so the size settles over a frame or two.
A window written from right to left reverses its rows (`Node::reverse`,
which mirrors a flex row or column's children inside its content box),
its check box and its progress bar; release notes reverse their lists by
the script of their first letter.

## Games

The game plugin (`Plugins\Game`) is the reference implementation's: `Game::view()` is a focusable
node that takes its input as it comes (`handleInput`) into an `Input`, and
in its draw closure, which the painter runs every frame it shows, makes a
`Painter` over the display list, asks for the next frame
(`animationFrame`) and runs the steps the frame's time owes: whole
`1e9 / rate()` nanoseconds of `Runtime::$now`, at most a quarter of a
second after a pause, so painting twice at one time runs no step twice.
Keys are virtual key codes, which are places on the keyboard already, as
WASD wants. The window losing the keyboard (`Runtime::$windowFocus`) lets
go of what was held, whose releases never come. Pixel art is an `Image`
made `pixelated()`: its quads are kind 13, which the shader samples at
the nearest pixel; `Painter::imageRegion` draws a part of it, mirrored
by a negative slot size, unsnapped under a transform so that it glides.
Gamepads come from GameController.framework through `ObjC::msg` ('f:'
for an input's value), in an autorelease pool of their own; a test
replaces `Gamepad::$scan` with fake devices. Tests mind that a test file
shares its scope with tests/run.php: `$before`, `$file` and `$name` are
the runner's.

## App services

the reference implementation's smaller services, ported one by one. Deep links and files reach
`App::onOpenURL`/`onOpenFile` from the app delegate's
`application:openURLs:` (file URLs are files), and from the command line
of the launch (after the whenReady callbacks, as the reference implementation) and of second
instances; what the app handles is what the bundle's Info.plist declares
(`CFBundleURLTypes`, `CFBundleDocumentTypes`, which `myphp build` writes
from myphp.json's `urlSchemes` and `fileAssociations`), read with a small
property list parser (`Native\Plist`), as `Bundle::info` now is.
`registerURLScheme` calls Launch Services through CoreServices' C API,
which needs no Objective-C, so it works before `App::run`. The single
instance is a Unix socket of the user's (`myphp-<uid>-<hash>.sock`, under
100 bytes) that the first instance listens on, polled on the run loop
every 0.1 s as `Process` is; a later instance writes its arguments and
working directory as JSON, shuts its side, and waits for the first to
close. The Keychain (`Secrets`) goes through Security's SecItem functions
over CoreFoundation dictionaries, also without Objective-C; mind that a
`const char*` return is a PHP string cut at its first NUL, so byte
pointers are declared `const void*`. `Network` keeps one
Network.framework path monitor whose handler runs on the main queue
(`_dispatch_main_q`), which the run loop drains, as PHP runs on the main
thread only; `status()` turns the run loop (`App::wait`) for the first
path, a second at most. The clipboard's providers are the pasteboard's
(`Native\Pasteboard`); `Clipboard::flush()` gives it every
representation, and quitting flushes it. Cookies are the default data
store's `WKHTTPCookieStore`, whose handlers come on the main thread; each
call waits for its handler with `App::wait`. Find in page is
`window.__myphp.find` of bridge.js (the reference implementation's find.ts: the CSS Custom
Highlight API), `printToPDF` an `NSPrintOperation` saving to a temporary
file, as a sheet of the window, its end heard by a delegate of its own;
downloads are `WKDownload`s whose delegate is the navigation delegate.

## Documents

the reference implementation's documents (`Documents`, `Document`, `Native\Docs`), without its
goroutines: everything runs on the main thread, so the content needs no
lock and a write captures it and its change number at once; an edit made
while `write` runs (the app's closure) stays unsaved because the change
number moved. Timers are `App::after` with a number per document: a new
schedule bumps it, and a timer of an older number does nothing, as Go's
`timer.Reset`. A close or a quit that must ask cancels itself and asks on
the next turn of the run loop, then destroys the window or quits again
(`Registry`'s resolved flag lets the second `applicationShouldTerminate:`
through). What documents ask of the app goes through `Native\Docs\Host`
(dialogs, `later`, `after`, the clock, the data directory, quitting) and
windows through a `Frame` (`WindowFrame` of a `Window`), which tests
replace: tests/documents_test.php runs the flows on a test clock without
AppKit. Files are written next to themselves and moved over with
`NSFileManager`'s `replaceItemAtURL:` (`Files::$replace` in tests); a
permission error is `NotWritable`, which makes saving ask for another
file. Recovery sessions are locked with `flock`, which another process's
lock refuses and a crash releases. Watches are `App::watchFiles` looked at
with `next(0)` every 0.25 s; a file watch reports a rename as a remove of
".", whose identity (device, inode) is then searched for in its directory.
Menu roles whose selector is '' are documents': their click is
`Registry::role`, deferred to the next turn so the menu is done tracking;
`fileMenu` expands to DocumentGroup's menu and `openRecent` to the recent
documents each time the menu bar is built, which adding one rebuilds
(`App::relabelMenus`). Mind that the run.php scope is shared: the test
avoids `$file` and `$name`; and that a test running as root can write
read-only files, so the read-only flow runs only for other users.

## Protocol and the frontend

Custom schemes are WKURLSchemeHandlers (`MyPHPSchemeHandler`), set on each
web view's configuration for `Protocol::schemes()` (the handled ones and
`myphp`, the frontend's) as it is made, since WebKit takes them only then.
A request's method, URL, headers and body (HTTPBody, or HTTPBodyStream read
whole) become a `ProtocolRequest`; `Native\Scheme::serve` runs the handler
on the main thread and answers the `WebKitTask`, which retains the
WKURLSchemeTask until it finishes, fails or WebKit stops it, and is never
touched after: a string body goes in 256 KiB `didReceiveData:`s, an
iterable a chunk a turn (`App::later`), its first chunk read first to sniff
the content type. CORS headers go to the origins the window trusts, and a
preflight of theirs is answered without the handler. WebKit can't make a
download of what a scheme handler serves, so the navigation policies cancel
those (an attachment, by the disposition `Scheme` noted for its URL, or a
link with the download attribute) and serve the URL again into the file
`willDownload` chooses. Trust (`Native\Frontend::isTrusted`) is worked out
from the page's URL as each call comes: about:, file:, myphp: and handled
schemes, the dev server (`MYPHP_DEV_URL`, which `myphp dev` sets after
devUrl takes connections), loopback servers in development, and
`trustedOrigins`; WindowOptions' html is about:blank. A URL without a
scheme resolves against the dev server or myphp://localhost/, which serves
`App::setFrontend()`'s directory, `MYPHP_FRONTEND_DIST` under `myphp dev`,
or the bundle's Resources/frontend. tests/protocol_test.php drives
`Scheme::serve` with a task of its own.

## Canvas and charts

A `UI\Canvas` is drawn by a painter of its own (`Painter::forCanvas`) into
a display list it keeps, a pixel a point (`CanvasText` reports a scale of
1), and placed in shelves of two pages of the image atlas's texture array
after the images' (`CanvasAtlas`), which no CPU upload touches. Its bitmap
is an `Image` without pixels whose slot is the canvas's, so painters show
it as any image. Each frame the renderer takes the canvases drawn, or
placed anew after the pages filled up, oldest draw first (inner canvases
before those that show them), renders each list into a texture of the
canvas's size, cleared to transparent, through a pipeline of the quad
shader that writes RGBA with alpha kept premultiplied (source alpha ONE),
as the atlas holds images, then blits it to its place: a pass may not
sample the texture it renders into. Charts (`UI\Chart`) are the reference implementation's: d3's
tick spacing exactly (`Ticks`), bands, time ticks on round times of the
times' zone, marks placed in percentages of the plot's area
(`Node::leftPercent`…, an absolute node against its parent's content box,
its margins moving it), and an axis of labels in slots of no size, spaced
by children that grow by fractions (`Node::grow`, a float now).

## Right to left

A node's `rtl` is set as it is added, from the node on the stack (the
root's from the window's locale, or `MYPHP_DIRECTION`), unless the node
was given a direction of its own (`dirSet`); `Node::setDir` then swaps
the logical edges it holds (bits in `$logical` say which sides were set
as start or end, so `padding()` and the like, physical, clear them) and
passes the direction on to children without one of their own, so a
direction given after the children were added still reaches them.
Layout stays left to right and mirrors positions as it places them: a
row's child at `2·(x + left padding) + view width − cx − child width`, a
column's cross position, a grid's columns and a wrapping row's lines
the same way. A row scrolled sideways keeps its offset counted from the
right: the content is placed from the right edge of the viewport and
moved right by the offset, so the start shows at 0 and the wheel and
the scroll bar's ratio work unchanged except for the thumb's drag.
Controls ask `Context::arrows()` for which of Left and Right go back and
forth along the line; the runtime's slider and group entries keep the
node's `rtl` for the keys and the pointer.

## Inspector

The inspector (`UI\Inspector`) is the runtime's, in a window whose
developer tools are on. It takes events before the view, in
`Runtime::frame`: its keys, and the pointer while it picks, which
`Runtime::contains` tests against the nodes of the last frame, the last
in the tree's order first. The window and the headless harness build
the view in a Context as wide as `contentWidth` leaves it, then the
panel (`InspectorPanel::build`) at the root with `Context::overlay`: an
absolute column at the content's right edge, keyed, left to right, its
own theme (`Node::$theme`, which the painter takes for the node and those
inside it); the root keeps clear of it with padding at its right. After
layout `snapshot` walks the root, the panel left out, into rows the next
frame's tree shows, and describes the node chosen; a hash of what the
panel would show, against the one it was built from (`stale`), asks for
another frame, so that frames settle once nothing changes.
`Context::add` notes the keys it gives, where the node chosen was built
(`Inspector::callSite`, the first frame of `debug_backtrace` outside
`src/UI`), and a key given twice in a pass, which `Runtime::duplicateKey`
throws in the tests and logs once in apps. `InspectorOverlay` paints the
highlight after the tree, through the node's world, clipped to the
content.

## Audio

`MyPHP\Audio` mixes in PHP, as the reference implementation mixes in Go, but on the main thread:
the system's audio thread cannot call into PHP. The Audio Queue
(`Native\AudioQueue`) is made with the main run loop and its common
modes (`AudioQueueNewOutput`'s run loop arguments), so that its callback,
a PHP closure through FFI, runs there, menus and live resizing included;
each callback asks `Output::render` for 1024 frames, which decodes a
little of each stream first (`Stream::fillAll`, what the reference implementation's decoding
goroutines do), mixes (`Mixer`, the voices of the reference implementation's mixer.go: a
Catmull-Rom resampler, gains as a 2×2 matrix ramping over 5 ms) and
packs them as 32-bit floats into the buffer. Four buffers keep about 85
ms ahead, which is what a busy frame of the main thread may take before
the output underruns. Five seconds of silence close the queue, from
`App::later` (not from its own callback); a watchdog reopens one that
stopped calling back for a second. A device that does not open is
stood in for by `NullDevice`, which mixes on the app's timers so that
players still end on time. Sounds keep their samples as 32-bit floats in
a string, which `unpack` reads 256 frames at a time. The Vorbis decoder
is the spec's: codewords assigned as libvorbis's `_make_words`, looked up
10 bits at a time; floors of type 1; residues 0 to 2; the inverse MDCT
through a DCT-IV of N/2 points as an FFT of N/4 (unscaled, as libvorbis's
`mdct_backward`); seeking from the last page whose granule position is a
long block before the frame, the frames decoded held until a page's
granule position places them. It decodes 6 s of 44.1 kHz stereo in
about 360 ms here, and matches libvorbis to within 1e-4.

## Flex layout and element styles

`Layout::arrangeFlex` is CSS flexbox as the reference implementation's `flexLayout`, inside
myphp's measures (`mw`, `mh` and `minMw` hold the margins; the sizes
`arrange` takes do too): each child's basis, least and largest size
along the axis, `flexible()` growing or shrinking them with freezing
(the reference implementation's `resolveFlexible`), automatic margins before `justifyOffsets`'s
spaces, then each child across. A wrapping row lays lines out with
`arrangeRow` and shares the free height by `alignContent`. Absolute
children go last (`arrangeAbsolute`), in the padding box by their
insets, `attach` anchors or `attachTo` a node placed earlier in the
frame (`$laid`); `at()` places from the content box, as before. A
list's `rowWidth` widens the box its rows stretch in before the first
child is measured across, and its offset moves them as a scroll
container's does; `scrollWith` moves a node's children by another's.

What a node paints beyond a color and a radius goes through two quad
kinds that take the slot after them too, its kind -1 so that the vertex
shader draws nothing for it: a box (14: four radii, four border widths
and their color, solid or dashed, filled with a color, a gradient in
sRGB or Oklab along any line, or stripes) and a box shadow (15: outside,
the shape blurred, Evan Wallace's erf along x and four samples along y,
cut out under the box casting it; inside, the padding box less the hole,
blurred), the reference implementation's shader ported to points with coverage in pixels.
`Painter::node` keeps the old one-slot quads where a node has neither,
so the lists the tests read stay as they were. Invisible nodes are
recorded as inert and not shown; a pass-through node is never under the
pointer; a disabled container passes `isDisabled` to what is built in it.

## Widgets and context (v1.08)

Actions (`Node::onClick` and the others) are noted while a pass builds
and run after it, changes and submissions first, as the reference implementation's
`runNoticeActions` and `runActions`: one that runs makes the frame build
again, as a click consumed does. Handles and fields bound to the focus
(`focusBind`) apply after the build too, before the actions: a request
for a control not built waits, and the user's focus otherwise writes the
field, which the runtime holds by reference, told apart by
`ReflectionReference` ids. Toasts live in the runtime with the time each
showed while their time ran (stopped under the pointer, with the focus
in them, or the window in the background); the theme's look or the
app's (`toastViewportBase`) builds them once a pass. A tip of the app's
own (`tooltipBase`) is a tip of empty text: the runtime decides it after
the build as for others, and asks for the frame that builds it, which
the painter's own tips leave. Sliders map the pointer across their
content box, inside their padding, as the reference implementation's: the theme's is padded by
half its knob. The gradient fill and stroke of a path paint its mask
from the glyph atlas as a box quad flagged 8, its gradient in the box's
second slot.

## App, page, menus and web views (v1.09)

The quit is the reference implementation's sequence: `applicationShouldTerminate:` asks
`App::shouldQuit`, which runs the onBeforeQuit listeners, closes each
window as the user would (its 'close' listeners may keep it, and then the
app), then the onWillQuit listeners; while it closes them
`App::quitting()` is true, and documents leave the closing alone, as the
quit took care of them. The last window closing calls
`App::lastWindowClosed`: the onWindowAllClosed listeners, or without any,
a quit (documents' apps register one, as the reference implementation's do).

The page runtime keeps what PHP tells it: the preferences (`Theme`, as
`ThemePreferences` encodes them) in `window.myphp.preferences` and the
`--myphp-accent` and `--myphp-text-scale` variables, the language in
`locale` and `dir`, told again on `dom-ready` (a page that started
loading as the language changed had the one before; the runtime tells
its listeners only of a language it did not have), the room of the window
controls in `--myphp-titlebar-*`, all in a constructed style sheet,
which a Content Security Policy allows. A press on an element whose
`--app-region` (or `-webkit-app-region`) is drag posts `drag`, and the
window moves with the web view's last mouseDown (`Native\WebView::lastDown`,
as the message comes after the event); a double click posts `dblclick`.
`Page::eval` is the reference implementation's: `callAsyncJavaScript` (macOS 11) of the code as an
expression, awaited and JSON-encoded; a SyntaxError means it is no
expression, and it runs as an async function's body, nothing having run
twice. The JavaScript panels (alert, confirm, prompt, a file input) are
sheets of the page's window (`Dialog`), its completion handler called
before the delegate returns, the run loop turning meanwhile.
`window.open()` with a handler makes a window (`Window::opened`) with
WebKit's configuration and returns its WKWebView, which WebKit loads.

A web view in native UI (`Window::newWebView`, `Context::webView`) is a
WKWebView in a flipped clip view under the Metal view, in the window's
content view. Its node paints a hole: `DisplayList::hole` records the box
quad's slots, and Metal draws them with a pipeline whose blending is
(zero, one minus source alpha) for color and alpha, so what is there goes
by the quad's coverage — rounded corners and the opacity fade the page in
— and what paints after it shows over the page; a pass splits its draws
at the holes, changing the vertex buffer's offset. The runtime notes
where each shows (`Runtime::$webPlaces`: frame and visible clip, on whole
pixels), and the window places and stacks the clip views in paint order
after the frame, hides the others, and makes the layer non-opaque while
holes show. The Metal view's `hitTest:` returns nil where
`Runtime::webViewAt` says the pointer is a web view's — its node is what
takes the pointer there, nothing painted over it taking it — and AppKit
hits the web view under it. A web view's node the focus goes to (Tab)
gives its page the keyboard.

`Shell`, `Screen`, `Power` and `Theme` are AppKit's and CoreGraphics'
calls (NSWorkspace, NSScreen with CGDisplayRotation and CGDisplayIsBuiltin,
NSProcessInfo activities, IOPSCopyPowerSourcesInfo,
CGEventSourceSecondsSinceLastEventType, NSApp's appearance), the C ones
through `FFI::cdef` on their framework. A file's icon is drawn into an
sRGB bitmap of the size asked for and encoded as PNG.

## Accessibility

VoiceOver reads native content as the reference implementation's does (`ui/access.go`,
`internal/darwin/access.go`). Once AppKit first asks the window's view for
its children, the view pushes `['accessOn']`, and from then on each frame
describes itself (`RuntimeAccess`, a trait of `Runtime`): an `AccessTree`
of `AccessNode`s, a parent before its children, which `Native\Access`
gives AppKit as `NSAccessibilityElement`s of its own class, kept by node
ID from frame to frame and set again only where they changed. A node's
`Role` is the one its widget sets (`Node::role`), or one found from what
it does: a field is a text field, a text a text, a button or a node that
is focusable and asked whether it was clicked (`Runtime::clicked` notes
it) a button, a scroll container a scroll area, a labeled or focusable
node a group. Controls are named by their text (`Runtime::innerText`),
or `Node::label`; the states and values of the reference implementation's (`checked`, `expanded`,
`range`, `level`, `value`, `activeDescendant`, `nameFrom`, a tooltip as
the description) are `Node`'s fields and methods. What is behind a modal
is inert (not `reachable`). A list's rows are nodes of their own around
the list's children that each row built (`Node::$rowStarts`), as the reference implementation
builds each row in a box: "row 5 of 10,000" from their index and the
count, built or not, chosen by focusing them; a table's rows are `ROW`s
of `CELL`s, a grid's items its list's items. Actions come back as
`['access', id, action, …]` events and act as the pointer and the keys
would: a press is a click (`activated`), an increment the arrow key with
its selector, setting a field's value selects all and inserts, expanding
a tree's item is `Runtime::expanded` for the tree to read. Toasts and
`Context::announce` are read out. Not ported, there being nothing of
them here: web pages inside native content, links inside rich text, the
formats of a rich text editor's runs, disabled controls and menus drawn
in the window.

## Animation

Values that move are the reference implementation's motion.go, as `Context` methods taking the
node they belong to (`ContextMotion`): `animate`, `animateWith`,
`animateTo` (an `Animation`: a curve of `$duration` seconds along an
`Easing`, or a spring, `SpringOptions` by duration and bounce as SwiftUI's
or by mass, stiffness and damping as react spring's; with a `$delay`),
`spring`, `jump` (a drag setting the value, whose velocity a spring then
takes over), `velocity`, `settled`, `arrived` (the one frame it comes to
rest), `animateColor` (mixed with premultiplied alpha), `keyframes`
(`Keyframe`s with `KeyframeOptions`: run, repeat, alternate, delays),
`loop`, `inView` and `disableAnimations`; `Motion::rubberband` and
`Motion::project` compute targets, `Easing::cubicBezier` and
`Easing::bounce` make easings. Each value is a `MotionChannel` (or a
`KeyframeSequence`) in `Runtime`, by node id and key, kept while the node
is built: a curve samples its easing, a spring is solved analytically, so
frames however far apart follow the same trajectory, and a new target
takes over from where the value is, with its velocity. A value moving asks
for the next frame (`Runtime::animate`).

Time is `Runtime::$now`, in nanoseconds, read once a frame from
`Runtime::$clock` (hrtime's when null; tests set it, as the reference implementation's clock);
`Runtime::$frameNumber` counts frames, for `arrived`. While the desktop
asks for less motion (Reduce Motion: `App::reduceMotion`, read from
`NSWorkspace` and again on its display options notification), values go to
their targets at once and sequences finish, but colors still change
smoothly; `disableAnimations` makes even colors jump, for one frame.

A `Timeline` (`Context::timeline($node, $key, TimelineOptions)`, the reference implementation's
timeline.go) plays several `Tween`s along one playhead: each `tween()`
returns the value it shows in this frame, placed after the one before it,
with it, at a time or at a `label()` (`Placement`, as GSAP's position
parameter). Its options run it over, repeat and alternate it, delay it,
pause it, reverse it from where the playhead is, and seek it to a time or
a progress, which hold the playhead; `duration`, `time`, `progress`,
`settled` and `arrived` report it. A `TimelineState` keeps the playhead
from frame to frame (by node and key in `Runtime`, gone with the node):
only time it played moves it, so the frame that lets a pause or a seek go
plays none, and a definition that grows plays on from where it rested.
With less motion it is at once where it would come to rest, but seek,
progress and pause still put and hold it. The options apply in the pass
they are given in (`Runtime::$pass`), so a button that plays it over shows
that in the frame it is clicked in.

`Context::transition($node, ElementTransition)` is the reference implementation's transition.go:
a node moves and resizes from where the last frame showed it to where the
layout puts it (its place in its parent, its size, its background and
border colors, as `position`, `size` and `colors` choose; 200 ms easing
out, or an `Animation`, a spring keeping its velocity, a delay
staggering), comes in from an `enter` and goes to an `exit`
(`TransitionMotion`, the reference implementation's Motion: moved, faded, collapsed along its
parent's direction, scaled and turned), and a node of a `match` comes from
where the node sharing it showed the frame before, laid out at each size
on the way, in its colors. `RuntimeTransition` runs after the frame's
layout and before it is recorded, parents first, with boxes relative to
the parent's, as the reference implementation's: a node moves with what is inside it
(`shiftTree`), resizes by laying its children out at the size it shows
(`Layout::arrange`), collapses by cutting them off (`Node::clip`), fades
by its opacity and turns by its transform. A node gone with an exit leaves
as its node of the frame before, in its parent's `ghosts`: painted under
its siblings, in no record, so it takes neither room, the pointer, the
focus nor assistive technology's notice, until its exit is over; built
again meanwhile, it comes back from where its copy was. Nodes appearing
with a parent that is new too, as a page, appear at once, and changes
that resizing the window makes do not animate; with less motion nothing
moves, colors still change smoothly, and what fades without collapsing
fades in place; `disableAnimations` shows the frame at once.
`Context::transitioning` reports a node on its way. A border of the
theme's own, no `borderColor`, changes at once, as the color it is known
here only when painted.

`Node::animatePose(Pose, Animation)` is the reference implementation's pose.go: a node moved,
scaled, turned and faded after its own transform; `Runtime::record`
heads its five channels for the pose asked and sets where it shows (the
pose's map, `Node::$poseM`, before the transform in `transformAt`, and
its fade, which its opacity is times), so the pointer follows it as it
follows transforms. the reference implementation moves poses in frames that only paint; frames
here always build, so a pose moving asks for the next one as any value
does. With less motion it moves at once and only fades smoothly.
`Node::contentTransition(ContentTransition)` is the reference implementation's content.go: as a
text, an icon or a picture changes, the old fades out as the new fades
in, an icon shrinking away as the new grows in (its old draw closure, in
the node's box), and numeric text on one line rolls the characters that
change between those it shares at its start and end, which stay, the end
sliding to where it goes, each band its own clip (`ContentState`, kept
from paint to paint in `Runtime::contentStep`).

The widgets move as the reference implementation's: a switch's knob over 140 ms, a slider's knob
growing into a lens over 150 ms as it is held (a range slider's and a
color picker's channels too), a collapsible's and an accordion's arrows
turning and their panels growing into view over 200 ms (`Node::clipY`
cuts off the panel), a sidebar section's arrow over 150 ms. `Node::clip`
and `clipY` cut what children draw off at the node's edges, and what is
cut off, or scrolled away, is not in view (`Runtime::record` keeps the
nodes that showed).

## Packaging

A macOS app bundle runs `Contents/MacOS/<Name>` with no arguments, and a
PHP script needs an interpreter and a path, so the executable has to be
one of two things. For development, `myphp build` compiles a 30-line C
launcher (needs the command line tools) that finds the bundle from its
own path with `_NSGetExecutablePath`, chdirs to `Resources/app` and execs
the php that built it with the same flags `dev` uses; the Dock entry is
the app's, but the process image is Homebrew's php, so `NSBundle
mainBundle` is not the bundle and the TSM/IMK log lines stay. For release,
`--launcher micro` packs `Resources/app` (project plus the framework's
`src`) into a phar whose stub requires the entry, which `MachO::embed`
puts in phpmicro, a static PHP with ext-ffi, with `ffi.enable=1` and
`memory_limit` as its INI: one Mach-O, a proper main bundle, signable
and notarizable (the payload inside `__LINKEDIT`, v1.28 below). The micro build carries no opcache: in
the micro SAPI opcache's `zend_get_file_handle_timestamp` takes a
`phar://` path as a pointer (SIGBUS at an ASCII address) and its JIT
segfaults on arm64 even on a plain file, so the static launcher runs the
interpreter without JIT; `dev` and the exec launcher keep the JIT flags
on the Homebrew php. Inside the phar, `boot.php` finds
`./myphp` and the autoloader; `bridge.js` is read through the phar
stream; `dlopen` only touches system frameworks, so nothing needs to be
on disk. `DirectoryIterator` returned nothing on the container's mount
during testing while `scandir` worked, so the CLI walks with `scandir`.

Plugins with native libraries say so as the reference implementation's do, in a
`myphp-plugin.json` next to their sources (`src/Plugins/<Name>/`), the
same file as the reference implementation's: a build per platform, its URL and SHA-256. `myphp
build` puts those of the plugins the app uses at the top of
`Contents/Resources` (`natives()`), downloaded with curl into
`~/Library/Caches/myphp/natives/<sha256>/` once and checked there, the
cache the reference implementation's CLI and the plugins share; a plugin is used when the app's
PHP files name its namespace, where the reference implementation asks `go list -deps`. The
plugins find the library there first (`Plugins\NativeLibrary`: the bundle's
Resources from the framework's path, or from `Phar::running()` in a
static app) and never download it inside an app. A static app's
executable is phpmicro running its stub, whatever arguments it gets, so
the stub runs `Pty/spawn.php` when its first argument is
`--myphp-pty-spawn`, which is how the terminal starts its programs
there (`PHP_SAPI === 'micro'`).

Local state and ids: `Runtime::local` keys a control's state (a
combobox's popup, a picker's HSV, an alert's opening) by its node's id,
and an unkeyed node's id is its place in the build order, so content
that comes and goes before such a control must be keyed (`key()`), or
the control inherits the state another node left under the same id;
`modal`, `alertDialog` and `findBar` key themselves, and the widgets
example keys each tab's content by the tab. A key is the one node's:
`add` consumes it, so a keyed leaf (a range slider's knob) does not
pass its key to the next node built — which once gave the accordion
after a range slider the high knob's id, and Tab skipped the knob.

Focus and overlays: as an overlay opens (a node placed at the root with
`at()`, or one that `block`s) the runtime notes who had the focus, and
when the overlay is gone with the focus inside it, gives the focus back
to that node if it is still built — the reference implementation's openers and restoreFocus: a
calendar closed by Escape leaves the date input focused, so Tab goes on
from there.

A node given a size of its own (`size()`, a `Node` built with a width or
height) keeps it across a container that stretches its children (a
column's width, a row's height), as the reference implementation keeps an explicit Width or
Height; only nodes with no size of their own across are stretched.

Tests: `php tests/run.php` runs the `*_test.php` files in `tests/` with
`Headless` (fake metrics of 7 × 16 a character, a Runtime fed events as
the view would send them — a key event then its selector, the selector
taken by the focused field's TextState first, as the view does — and the
widgets example loaded without its window). `widgets_test` sweeps the
Tab order, what the keys do at each kind of control, the alert's focus
and the cursor; `layout_test` the grid, wrapping and a split;
`controls_test` each control on its own state — combobox, autocomplete,
token field, date, calendar and time inputs, color picker and well,
form and find bar, checkbox group, breadcrumbs, alert, grid view, the
selection of several, rows and items dragged, the title bar's handle,
SVG icons and avatars; `svg_test` the SVG renderer by the pixels it
leaves — shapes, path commands, transforms, the cascade, gradients,
strokes, opacity, clips, masks, use and symbol, path masks; `files_test` the files example on a folder it
makes — opening and going up, the find bar filtering, the table's sort
keeping the choice, Delete… asking. `Headless::example()` loads an
example's file up to its window in a namespace of its own, so each
can declare `view()`.

`Painter` takes a `TextPainter` (`TextMetrics` plus `paint`, `imageSlot`
and `scale`), which `Text` implements and the tests fake, so a frame can
be painted into an FFI buffer without CoreText or Metal. `php
tests/bench.php` times the PHP half of a frame — build, layout, record,
paint — for the examples' views; on PHP 8.3 with the JIT, two cores:

| view | build | layout | record | paint | ms/frame | quads |
|---|---|---|---|---|---|---|
| widgets General | 0.86 | 0.21 | 0.11 | 0.39 | 1.6 | 391 |
| widgets Advanced | 0.85 | 0.18 | 0.08 | 0.15 | 1.3 | 296 |
| files, 2000 entries, icons | 1.53 | 0.51 | 0.26 | 0.48 | 2.8 | 587 |
| files, 2000 entries, table | 1.21 | 0.41 | 0.21 | 0.50 | 2.3 | 644 |
| svg: folder icon, 32 / 96 px | | | | | 0.2 / 1.0 (to draw once) | |
| svg: gradient, clip, dashes, 256 px | | | | | 65 (to draw once) | |
| list, a million rows | 0.14 | 0.04 | 0.03 | 0.10 | 0.3 | 342 |
| list, a million rows, 1440p | 0.26 | 0.08 | 0.06 | 0.20 | 0.6 | 710 |
| table, a million rows × 5 | 0.60 | 0.21 | 0.14 | 0.21 | 1.2 | 626 |
| 2000 texts, not virtualized | 1.86 | 0.92 | 1.36 | 0.89 | 5.0 | 1970 |
| textarea, 2000 lines, typing | | | | | 1.4–1.7 | 3.6k |

A node costs about 4 µs to build (`new Node` 0.4 µs for its 78
properties, a keyed id's xxh64 0.2 µs), 0.5 µs to lay out and 0.7 µs to
record; a frame of the examples is 0.3–2.8 ms (the file manager's grid
of 63 cells, ten builder calls each, is the dearest), which leaves the 16.7 ms
budget to CoreText (shaping is cached by line) and Metal. The display
list is clipped to the window before the paint, so what lies outside
costs nothing. What the benchmark cannot time is the Mac's half:
`MYPHP_STATS=1 myphp run -d macos examples/inbox 1000000` logs a summary once a second. The current summary is JSON through Logger at INFO and accepts a longer interval in seconds (e.g. 30 for soak runs). Draw rate is normalized by actual elapsed time and excludes any claim about physical GPU presentation; PHP heap, GC, OPcache and JIT counters are sampled at the summary boundary.

The Mac's half, measured by the developer (`MYPHP_STATS=1 myphp run -d macos
examples/inbox 1000000`, scrolling): 55–59 frames a second at 1.4–2.5 ms a
frame, rising to 3–4 ms as faster scrolling shows more never-seen
strings a second (CoreText shapes each new line once; the line cache
sweeps by age and stays near 300–2000 lines). What that run also showed
was memory climbing 2 MB a second: `ListState` kept every measured row
height in a PHP array (some 32 bytes a row, a million rows scrolled
through would be 32 MB). It now keeps the first height measured as the
default, a bit per row measured (the reference implementation's blocks keep a float32 a row;
a million rows are 125 KB here) and an entry only for rows of another
height, so a list of rows all one height stores nothing per row;
`forgetHeights()` drops them when the rows change under the list.
The second run, with live memory and the GC in the stats line, showed
the climb was no leak but the line cache itself: live memory followed
"lines cached" at some 9 KB a line (a PHP array of six floats a glyph,
and the carets), 1900 lines at the fastest scrolling. A cached line
now holds its quads as packed float32s (`pack('g6')`, 24 bytes a
glyph), unpacked once into `hot` while the line is painted and dropped
by the sweep once it leaves the view, and its carets only once a field
asked for them: under 2 KB a line. The stats line (`MYPHP_STATS=1`)
prints live and held memory, the glyphs in the atlas, the GC's runs
and the nodes with local state.

## The examples and what they needed (v1.11)

the reference implementation's examples are ported one for one; what they used that myphp lacked
came with them.

- **A tint in the radius slot.** An image quad's 16 floats are all taken
  (place, size in the atlas, page, alpha, radius, kind, uv, clip), so a
  tinted image (`ImageOptions::$tint`) is not rounded and its radius is
  -1 - the packed rgb, exact in a float32 (0xffffff + 1 is 2^24); the
  shader multiplies the premultiplied color by it and the alpha slot
  carries the tint's alpha.
- **A list's pinned header.** With `ListState::$header`, the header of
  the section at the top is the header row built at the anchor, or, when
  it is above the rows built, that row built after them out of the flow
  (absolute). The list notes it (`Node::$pinned`) and the next header
  built (`$pinStop`); Layout places it after the rows, at the top or
  pushed up by the next, and `Node::paintOrder()` paints it last and
  records it last, so it is over the rows for the eye and the pointer.
  The kids stay in row order, which the rows' measures, the dividers and
  the reorder read.
- **Clicks seen without taking them.** A click is taken by the first
  node that asks; an editable text in a row must know of the row's
  click while the list, which asks after the row is built, still takes
  it: `Runtime::clickOver()` and `doubleClickOver()` look without taking.
- **Trimming a path** flattens its curves (a quarter point a line at
  most), keeps the length asked for and replaces the commands, as the
  masks and the atlas keys read the commands; the length kept fades a
  stroke shorter than its width.
- **Glyphs rasterized for the CPU.** `Context::renderGlyphs` asks Core
  Text for each glyph's mask at the scale asked (not the display's) and
  composites them as their quads blend (over), for an app's own effects
  (effort-slider blurs its letters).
- **Integers that overflow.** PHP's integers turn to floats past 2^63, so
  the examples' hashes multiply 32-bit halves (`mul32`) where Go's
  wrapped; `Random\Randomizer` seeds what Go's PCG did.
- **Examples in one process.** `Headless::load()` evaluates an example in
  a namespace of its own with its constants there (two name WINDOW_W);
  the examples' autoloaders require any class name, so nothing in the
  framework may autoload a name that is no class: `TypeScript` reads a
  PHPDoc type's class in the namespace of the code it documents, loaded
  classes first, and `Ipc::arguments` asks whether a parameter's type is
  a backed enum only when it is no builtin type.

## Development and the page packages (v1.13)

- **The development app.** `myphp dev` builds "<name> Dev" in
  `.myphp/dev/darwin-<arch>` as `myphp build` builds an app, but its
  launcher runs the project's entry in the project (an absolute directory
  compiled into it), so no file is copied but the resources. It is built
  again when a poll (every 250 ms) of what it is made of sees a change:
  the PHP files of the project and the framework, the configuration, the
  icon, the entitlements, the resources and the catalogs, not the files
  generated from them (the client, the catalogs' class and module), which
  would build it twice. A build whose fingerprint (the contents of those,
  the resources' names, modes, sizes and times, the icon, the Info.plist)
  is the running one's does not relaunch: "No change". A build that fails
  (`Failure`, which `fail()` throws and main prints) leaves the running app.
- **Stopping the app.** SIGTERM, then SIGKILL after 3 seconds, as the reference implementation's
  dev; the app takes SIGINT and SIGTERM as Quit through `Native\Signals`:
  `sigaction` sets them to SIG_IGN (signals the parent ignored stay so)
  and a `DISPATCH_SOURCE_TYPE_SIGNAL` source on the main queue calls a
  block, PHP on the main thread, as the run loop drains the queue; a
  second signal exits with 128 + its number.
- **The launcher names the bundle.** The process of the exec launcher is
  php, whose path says nothing of the bundle, so the launcher sets
  `MYPHP_BUNDLE`, which `Native\Bundle::path()` reads once and takes out
  of the environment (the processes the app starts are not in the bundle),
  and passes its own arguments on after the entry.
- **myphp.config.ts.** Bun (`bun run -`) or Node.js 22.6+ (types
  stripped) runs a loader read from its standard input, which imports the
  file, calls its default export with the command when it is a function
  and writes JSON to a temporary file; project() then checks it as
  myphp.json's. What the configuration prints goes to stderr.
- **myphp-runtime from its sources.** packages/runtime exports `.ts`
  files: Vite transforms them, tsc with `moduleResolution: bundler`
  checks them, and Bun runs them. In the repository, tsconfig.json's
  `paths` resolve `myphp-runtime` and `myphp-runtime/*` for the plugins'
  clients, `bun test` and `tsc -p .`; `tsc` on one file refuses to run
  next to a tsconfig.json (TS5112), so the test of the generated locales
  module checks the whole project. The tests are excluded from `tsc -p .`:
  their Bun types are no dependency.
- **The web template.** the reference implementation's: Vite, TypeScript, bun, a Greeter with a
  `tick` event, `myphp.config.ts` importing `defineConfig` from
  myphp-cli; `myphp init` runs `bun install` and generates the client.

## Packaging (v1.12)

`bin/myphp build` is the reference implementation's `the reference implementation build` for macOS; the work is in
`src/Native/Build/` (internal classes the CLI calls, tested on any system
by `tests/build_test.php`), the steps that need macOS's tools (cc,
codesign, ditto, hdiutil, xattr, xcrun) run them.

- **One directory a platform.** Each target builds in
  `<out>/.staging-darwin-<arch>-<pid>`, which then replaces
  `<out>/darwin-<arch>` (the old one renamed away first, so a running app
  keeps its files): a failed build leaves the last one, and nothing stale
  stays.
- **The order of signing.** The code among the resources is signed from
  the inside out (Mach-O files, then the bundles holding them), then the
  app with `--deep`; ad hoc signing keeps the signatures that copies have.
  The disk image is made of the signed app with `ditto --noclone` (HFS+
  cannot keep sparse files); notarizing staples the ticket to the image
  and the app, and the update archive is made after, of the stapled app.
- **The disk image's window without Finder.** `DsStore` writes the
  .DS_Store byte for byte as dmgbuild's ds_store package does
  (`tests/testdata/dmg.DS_Store` is its output), and `binaryPlist` the
  window's settings as Python's plistlib; no AppleScript, no automation
  permission, works headless.
- **hdiutil's "Resource busy".** Spotlight or an antivirus holding the
  image: retried after 2, 4, 8 and 16 seconds, as create-dmg does; the
  disk is detached by its device (/dev/diskN), which works after a
  failed eject too.
- **Universal resources.** darwin-arm64 and darwin-amd64 merge into one
  tree; their Mach-O files become universal binaries (`MachO::writeUniversal`,
  16 KiB aligned slices, like lipo); identical files and links ship once;
  anything else is an error naming both files.
- **The icon in PHP.** the reference implementation's resize sums premultiplied colors over
  each output pixel's source area: for 1024 pixels and the eight entries
  (two pairs share their size) that is 1.6 s of PHP; the PNGs are 8-bit
  RGBA rows without filters, deflated by the system's zlib.
- **S3 without an SDK.** Signature Version 4 by hand (`S3::sign`, checked
  against the example of AWS's documentation), the PUT done by curl with
  `Expect:` off (a 100 Continue would come before S3's answer) and `-D -`
  for the status line and `X-Amz-Bucket-Region`.

## Windows out of sight (v1.12)

- **No frames nobody sees.** AppKit keeps calling a covered, minimized or
  other-space window's draws, so an animation went on spending a core.
  As the reference implementation's runtime (`held`), a native window whose `occlusionState` has
  no `Visible` bit asks for no further frame and no wake; it marks itself
  held, and `windowDidChangeOcclusionState:` draws it again once some of
  it shows, its motions going on from where the clock puts them. Events
  still draw the frame they need. A popover's window is AppKit's, whose
  occlusion the delegate does not hear of, so popovers draw as before.

## Widgets, keys and lists (v1.14)

- **Passwords.** `TextState::$password` holds for the frame that asks
  for it (`Context::input` clears it each build): `shown()` is the text
  as bullets, `shownIndex`/`fromShown` map a caret between the two, which
  the painter, the caret's place and the input method's ranges use; Copy
  and Cut take `copyable()`, nothing of a password, and assistive
  technology hears only that it is one.
- **Shortcuts behind a dialog.** `Runtime::$modal` is the last blocking
  overlay recorded; `Context::insideModal()` tells a build outside it,
  whose `shortcut()` and window `onShortcut` take no keys. The dialogs'
  Escape is an `overlayShortcut`, as the reference implementation's.
- **Rows with keys.** `ListState::sync` (before the rows build) finds the
  key of last frame's anchor row near where it was, and moves the place,
  the known heights and the choice with their items; `remember` (after)
  notes them. Rows are scoped by key (`rowScope`), so their state follows
  them.
- **Tables.** `TableLayout::arrange` gives the columns' order: fixed
  columns where they are, the others in the layout's order, then in
  theirs. Header cells are keyed by column id, so the header dragged keeps
  its press while the columns move; `moveColumn` swaps it with a neighbour
  whose middle the pointer passed (by last frame's rects) and takes that
  neighbour's width off the drag, so the header stays under the pointer.
  The end edge (`end(0)`, the left right to left, the drag mirrored) is
  asked for before the header, so a press there resizes rather than
  moves. A double click there sets `TableDrag::$fit`; the cells of that
  column built in the frame are measured by `Node::$colFit`, which
  `Layout::measure` runs before the table is measured. The
  list's rows are `rowWidth()` of the columns' least, and the header
  `scrollWith()` the list. The header menu's closure was typed
  `MyPHP\Menu` (Context imports it) where the runtime passes a
  `UI\Menu`: it never ran; it is typed by its full name now.
- **Keys that scroll.** After the build, a key nothing took
  (`Runtime::$keys[..][3]` unset) scrolls the innermost scroll container
  around the focus that moves, or under the pointer without one
  (`scrollKey`); a frame follows. A list's Page Up and Page Down left the
  choice for this, as AppKit's do.
- **Tooltips.** `Runtime::showTip` decides the tip once a frame, after
  `record()`: the innermost hovered node with one (rested TIP_DELAY, or at
  once within TIP_WARM of another), or the focused one while the focus
  ring shows, whichever came last; a press, a click by the keys
  (`$keyClicked`, kept even when the build asked no `clicked()`) or
  Escape (taken before the window's Escape handler) dismisses it until
  neither the pointer nor the focus is on it. A pointer moving within the
  node no longer hides it.
- **Rows never measured above.** `ListState::scrollBy` stops at the first
  row above whose height is not measured, the offset negative: the view's
  top above the anchor. `Context::list` builds the rows there as far as
  their estimates go, from `$first`; `Layout` measures them and counts the
  place from the first, adding their heights, so a step of the wheel or a
  key moves the rows by exactly the step, and the
  estimate never moves what shows.
- **The physical key.** `Runtime::shortcut` matches a character shortcut
  chorded with Command, Control or Option by the key's place
  (`Key::usChar` of the virtual key code, which is a place on macOS) when
  the layout typed no ASCII there; plain typing never matches by place.
- **A list's state.** `ListState::own` notes the list built with it in a
  pass of a context: `focused`, `focusWithin`, `focus` and `shortcut` ask
  that list and no other, none while it is hidden; a second list of the
  same state in a pass throws.

## Lists, the tests of list_test.go (v1.15)

- **Aligning by what is measured.** `ListState::$aligning` ([row, align])
  is a row to show centered, at the bottom (`scrollTo` with CENTER or
  END, `scrollToEnd`, `scrollIntoView` from above) or under its
  section's pinned header (`scrollTo` START with headers): the place
  goes where the estimates put it, the rows there are built, and Layout,
  having measured them, sets the offset from the first row built, no
  further than the last row's end nor above the first; a wheel or key
  step (`scrollBy` with a move) drops it.
- **The gap between rows** is `ListState::$rowGap`, which Layout sets;
  `step($row)` is a row and its gap, which the walks of the place add up.
- **Short of the view.** When the rows built end short of the view and
  more exist, Layout asks for another pass (`Runtime::changed`), so a
  first frame of rows far smaller than estimated has no gap.
- **Following the end** scrolls to the end in every frame the list is
  at it (`atEnd`, which a step of the user clears until Layout finds it
  there again). With a FollowAnimation, Layout compares where the first
  row showed (`$shownRow`, `$shownTop`) with where the end puts it now and
  adds the difference to the lag, which the next build glides from.
- **The focused row** (`$focusRow`) scrolled out of view is built still,
  `at(0, -1e6)`, so the focus stays and the field takes the keys.
- **Revealing in a list.** Layout's reveal moves a list's offset (counted
  from its first row built) as it moves a ScrollState's, so Tab shows the
  next row's control; a place moved past the rows built asks another pass.
- **The thumb** of a list drags absolutely: as far through the content
  as along the track from where it started (`scrollToOffset`), the end of
  the track the end, as the rows measured on the way change the estimate.
- **Sized by its rows.** In a scrolling container (`Node::$sizedByRows`,
  set as the list is built) or with a largest height, a list measures its
  rows built and the rest as estimated.

## Text fields, input clients and toasts (v1.16)

- **Escape on a control** lets the focus go after the frame is built
  (`Runtime::frame`), no longer as the key comes: what is around the
  focus sees it there (a toast's Escape closes it), the window still gets
  the key, a field keeps the focus.
- **Toasts' time** stops while the pointer rests on one of last frame's
  toasts (`Runtime::$toastRoots`, noted by `toastBase`) or the focus is in
  one, decided before the toasts whose time is over close;
  `setWindowFocus` stops and starts it as the window goes to the
  background and back.
- **Where a field's text starts** (`TextState::$offsetX`) is what the
  painter showed: scrolled to the caret while focused (its start
  unfocused), or put where `textAlign()` says while it fits; a click and
  the input method's caret rectangle go by it. A text area brings the
  caret into view when the caret moves, not when the text changes around
  it.
- **Undo steps** end as the caret moves (`setCursor`,
  `setTextSelection`), as the reference implementation's editor ends them.
- **Text input clients**: the client the focus leaves while composing is
  unmarked (`unmarkText`), as the reference implementation's.

## Primitives, styles and the window (v1.17)

- **Into what blocks.** When the focus is behind a node that now blocks
  (`block()`, a dialog), it goes to the first reachable focusable, inside
  it, rather than to none; Escape's overlay gives it back to the opener.
- **A disabled slider** is not registered for presses (`Runtime` record).
- **onTextKey** is offered by `Input::textKey` before the field sees a
  key, only keys that type no text; the view and `Headless::key` call it.
- **A press holds the hover**: while the mouse is down from a press on a
  node still built, only that node and those around it hover
  (`Runtime::hovered`); once it is gone, what is under the pointer does.
- **Grids** align their cells down by their own `align()` (the reference implementation's
  AlignItems) when the cell sets none; fit tracks take at least their
  cells' least sizes.
- **Text areas** wrap their placeholder; a form's label levels with the
  first line of a text area; a fixed line height comes back to its points
  exactly (the text system rounds the multiple it is given).

## Right to left, indicators, dates and comboboxes (v1.18)

- **Texts stretch across a column** as other leaves do (`Layout::crossWidth`);
  a rich text wider than its lines is laid out across its box
  (`Node::$alignWidth`), so that `textAlign()` and the direction place the
  lines in it.
- **Mirrored right to left**: a range slider (knobs, fill and presses), a
  split (its first pane at the right, its handle and drag), a text input
  (its text, placeholder and caret at the right), a popover (attached at
  its anchor's start, `attachTo`), a menu button's menu (shown at its
  right and laid out right to left, `Menu::popupAt`).
- **Assistive technology's increment** presses Up, which raises a slider
  whichever way it runs.
- **A press on a stepper** steps it as it lands, and a click on a range
  slider moves its nearest knob, though released before the frame is
  built; a held stepper counts by the frame's clock.
- **Combobox popups** highlight under the pointer only when it moves, and
  scroll the highlight into view once; their options are read as chosen
  where the arrows are, named by their text; the input says whether the
  popup shows. A search field's clear button keeps the focus.

## Scopes, transforms, SVGs and web views (v1.19)

- **Select** is the reference implementation's: `selectBase` with a button's look and a popup of
  the options in the window (`stylePanel`), no longer AppKit's menu; Escape
  closes the popup on top, then the dialog. `Node::SELECT` is gone.
- **Popovers in the Tab order** follow their anchors (`Runtime::placePopovers`),
  though built at the window's root.
- **Clips take the pointer too**: a node is under the pointer only inside
  every node clipping it, in that node's own layout, through its
  transforms (`Runtime::withinClips`).
- **Through transforms**: the caret the window gives the input methods
  (`Input::caretRect`), a text input client's rectangles and the index at
  a point (`Input::clientRect`, `clientIndex`, characterIndexForPoint:),
  and a popover's place below its anchor as it shows (`Layout::shownIn`),
  the popover itself not turned.
- **Nodes taking text of their own** (`Node::textCaret`): the input
  methods compose at its caret, which hears COMPOSE and TEXT events
  (`InputEvent`), the view keeping the composition (`Input::$composing`).
- **Icons** take the font size and the text color around them, or their
  own `textColor()`.

## Choosing, tables, widgets and inline text (v1.20)

- **A list's `changed()`** reports a new choice once, whether the keys
  made it before the build or a click in it (`ListState::changedSinceBuilt`).
- **Typing a row's letters** goes as the reference implementation's `typed` (`Context::typedRow`):
  the same letter again to the next row starting with it, letters typed
  quickly adding up, by the frame's clock; lists, grids and sidebars.
- **Shift extends from its item**: the selection's pivot follows its key
  as rows come above (`Selection::pivotAt`).
- **A press shows in its frame**: `pressed()` has the frame it lands in
  build again (`Runtime::holds`).
- **`clickModifiers()`** gives the modifiers of a node's last click, none
  for Enter.
- **Tables**: a section's header row spans the columns, built as column
  0; rows chosen together round as one block (`roundRows`); several rows
  chosen is said to assistive technology.
- **Date inputs and color wells** open a popover of their own width
  (`popoverBase` with `stylePanel`); an editable text alone edits on Enter.

## Bases, forms, feedback, toggles and themes (v1.21)

- **Enter at a toggle** goes to the window's shortcuts first: a check
  box, radio button or switch takes Space, and Enter only when nothing
  took it (`Runtime::$enterToggle`).
- **Escape keeps the focus**, as the reference implementation's: the rule dropping it is gone, so
  an alert that must be answered keeps its button focused.
- **An accordion's headers** are each a stop of Tab; Up, Down, Home and
  End move between them, without going round.
- **A toolbar's overflow** is a menu of the node (`Node::menu`), its
  toggles checked, choosing one pressing it.
- **A fieldset disabled after its build** disables what is in it
  (`record()` passes `disabledIn` down).
- **Themes**: `withAccent` follows the reference implementation's (hover and pressed mixed, the
  selection's and the focus's alpha, dark text on a light accent); a
  spacing of 0 is 4; `parseHex` takes `#rgba`.
- **Segmented controls** name their radio group by their label; a check
  box without a label is a square.
- **The language of text**: each frame gives the text system the app's
  language, which text naming none is shaped in.
- **Headless tooltips** paint last, as the window's.

## Outlines, repaints, scrolling, selections and following (v1.22)

- **`after()` and `nextWake()` go by the frame's clock** (`Runtime::clockNow`,
  the tests' clock or hrtime), as the reference implementation's `After`.
- **A spinner asks for its next spoke** as it paints (`after()`), not for
  every frame; it and a moving progress bar take their phase from the
  frame's time.
- **A container that clips nothing is painted though its box is out of
  the clip**: its children can show elsewhere (absolute, transformed,
  overflowing); one that clips or scrolls is skipped.
- **Fields**: an input's and a text area's text background, selection
  color and text color are their text style's; the composition's
  underline is a point thick over the glyphs; the caret is in the accent,
  as the reference implementation's.
- **A text made rich** (a text background, a Selectable container's)
  keeps its content transition: `paintSpans` takes a `$glyphs` painter,
  and `contentStep` compares a rich text's spans.
- **ScrollState**: an offset is kept within the content at both ends, the
  axis a container does not scroll is at its start, and nothing to scroll
  puts it at the start; `scrollTo($y, Animation)` glides by the frame's
  clock (`Scrollable::glide($dt, $now)`), the default glide for `true`.
- **Following the end**: the list's own height changing (a composer below
  it growing, the window resized) is no glide; rows going while it glides
  show in place at once (`ListState::$went`).

## Pastes, text lines, inline objects and buffers (v1.23)

- **The Edit menu's commands go through the runtime**: the view's
  `copy:`, `cut:`, `paste:`, `undo:`, `redo:`, `delete:` and `selectAll:`
  push `['edit', name]` (`View::command`), which the node taking its input
  gets, else the focused field (`RuntimeMenu::editCommand`, Undo and Redo
  added), else the selectable text: one path, which `onPaste` sees, and
  the headless tests too.
- **Inline objects take their width when the text is shaped**: Core Text
  shapes an object's rune as a no-break space kerned to the object's
  width (`TextEngine::spaceAdvance`), so the text after it and the line
  breaks make room for it; the stub engine gives it the width.
- **TextLines before a layout** place lines `TextLines::LINE_HEIGHT` (18,
  the reference implementation's) apart.
- **Malformed UTF-8 in a TextBuffer**: the summaries count a malformed
  byte as one UTF-16 unit (PCRE matched nothing in it, so a rune past the
  BMP was counted once), and native input reads it as U+FFFD.
- **A list's rows not chosen** (no `$selected`) still reorder by a drag;
  a click is then the row's own.

## Text wrapping at its width (v1.24)

- **the reference implementation's text wraps at the width it is given**; myphp's layout measured
  every node before arranging, so a text knew no width. `Layout::layout`
  now arranges, has `wrapTexts` wrap each text or rich text arranged
  narrower than its lines at the width it got (a text becomes rich text,
  `Node::$autoWrap`; a size given to it stays), and measures and arranges
  once more, the lines' height in the columns and rows around them. It
  goes again only when a text wrapped, so a frame without wrapping lays
  out once.
- **What lets a text be narrower**: a text that may wrap (`Node::wrapsAtWidth`:
  not `singleLine()` or `noWrap()`, not given a width, not inside a
  paragraph, with a space or text past ASCII) shrinks in a row down to its
  widest piece no line breaks in (`Node::minContentWidth`, the text system
  laying it out at no width); in a column it is no wider than the column;
  a container not stretched is as wide as its content within its room,
  down to its content's least (CSS's fit-content).
- Text is laid out anew at each width, in the frame of a resize; a word no
  line breaks in keeps its width and overflows, as in CSS.

## Wide colors (v1.25)

- **the reference implementation's Oklch colors outside sRGB keep their wide twin**, which a
  window on a Display P3 screen shows. myphp's colors are ints:
  `WideColor::of` returns the 0xRRGGBB of a color inside sRGB, and for
  one outside it the nearest sRGB color (CSS Color 4's mapping,
  `Oklch::nearestSRGB`) with, above the low 24 bits, the id of its
  extended sRGB components, kept in fixed point (1/8192, the reference implementation's), so that
  a color mixed with itself is itself. `Theme::mix` mixes wide colors by
  their components (`WideColor::mix`), a mix inside sRGB losing its twin.
- **The display list writes the twin and notes the wide color**
  (`DisplayList::$wide`, the quads' fills, shadows, rings, lines and
  glyphs that show); `showWide($on)` writes either into the quads, so the
  same list draws on a target of either gamut.
- **Metal switches a view's drawables** to RGBA16Float in extended sRGB
  (`useWide`) once a frame has a wide color on a screen that shows
  Display P3 (`canRepresentDisplayGamut:`), for two seconds after the
  last, with the pipelines and the glass's backdrop
  textures of that pixel format, built when first needed; the layer's
  own color space comes back with BGRA8.

## Running the examples beside the reference implementation's (v1.26)

- **Each example ran beside its the reference implementation twin on a Mac** and their windows
  were compared; what differed was fixed:
  - A tinted image drew black: the shader unpacked the tint, packed as
    -1 - rgb in the quad's radius, with `uint(v + 0.5)`, and a float32
    holds no halves past 2^23, so white (16777215) rounded up to 2^24, 0
    in its bytes. `unpackRGB` rounds with `rint` (farm's world, which
    draws its tiles through the day's tint, was black; a box's border and
    a gradient's second color unpack the same way).
  - Color glyphs (Apple Color Emoji) drew as masks in the text color:
    `CoreText::rasterize` draws a font with color glyphs
    (kCTFontTraitColorGlyphs) into premultiplied RGBA in sRGB, as the reference implementation's,
    and `Text` keeps the bitmap as an `Image` in the image atlas, drawn
    as an image at the text's alpha; its quads mark it with a u of -1.
  - A text area wrapped its whole text as it painted, ten seconds and
    half a gigabyte for text-buffer's 100 000 lines: `FieldLayout` now
    wraps a paragraph when asked for its lines, as the reference implementation's area, counting
    the others a line each in a Fenwick tree of the paragraphs' lines; an
    edit's layout takes the lines of the paragraphs it left, where they
    were or as many paragraphs on as it added. Revealing the caret below
    the view wraps the paragraphs above it first.
  - A field ignored its font: `font('monospace')` or `bold()` on an input
    or a text area now sets `TextState::$style`, the Font bits it is
    wrapped, hit and painted in.
  - Tiles zoomed by a camera showed seams: an image's edge was smoothed
    over a point of its own units, six pixels at farm's zoom. It is
    smoothed over a pixel of the screen (`fwidth`), so tiles side by side
    meet.
  - A leaf's least size (`minWidth`, `minHeight`) was kept only by
    containers; a slider of no width growing in a row of fit content had
    none, the reference implementation's keeping `Space(20)`.
  - mayoi's street used a hash of its own: its tiles are where the reference implementation's
    64-bit hash puts them (`mul64`, `shr64`, Go's wrapping arithmetic).
    The art's speckles differ, drawn from PHP's engines.
  - Text and rich leaves were placed without their padding, inputs grew
    along a column, a border without a background was not drawn, nor a
    dashed one, a button did not stretch across its column, a disabled
    leaf did not dim, rich text drew no box of its own, a slider's track
    was inside its padding and a slider of no width had none: each as
    the reference implementation's now (`Node::textOrigin`, `Context::growsAlong`, `$sizedW`).
  - Dates showed UTC with no `date.timezone`: `App::run` sets the
    system's zone (`NSTimeZone localTimeZone`), as Go's local time; a
    php.ini that names a zone keeps it.
  - WebKit's WKDownloadDelegate protocol is not always registered at run
    time: the navigation delegate no longer declares it, as WebKit asks
    its methods by `respondsToSelector:`.
  - `MYPHP_FRAME_STATS` read the layouts made from `Text`, which has
    none: they are the text system's.

## Go's random numbers, and the reference implementation's examples of the same name (v1.27)

- **Dates are in the system's time zone whatever php.ini names**, as
  the developer asked: a desktop app shows the time of the computer it
  runs on, as Go's local time (a php.ini of `date.timezone = UTC` made
  the gallery's clock four hours off).
- **Go's math/rand/v2 in PHP** (`Random\PCG`, `Random\Rand`) drew what
  the reference implementation's seeded examples draw; v1.28 took it out again (below).
- **A border takes room**, as the reference implementation's (its layout's sizes are border
  boxes): `border()` adds its width inside the padding (`Node::padT()`
  and the others), and a plain button, bordered, is a point wider and
  taller each side than a primary one. A button's own style (`bold()`,
  `italic()`, `underline()`, `strikethrough()`, as the notes' B, I, U and
  S) measures and paints its label.
- **Text is drawn with font smoothing**, as AppKit's and the reference implementation's: Core
  Graphics emboldens glyphs the lighter their color, even in a mask, so
  a glyph is rasterized for each of four shades of the text's relative
  luminance (`Text::shadeOf`, the reference implementation's ShadeOf), filled with the shade's
  gray (`shadeGray`), while the user leaves AppleFontSmoothing on; the
  atlas keys a mask by its shade, a shaped line keeps its glyphs and
  makes its quads for each shade it is painted in. A canvas's text
  (`glyphCoverage`) stays unsmoothed. White text on the dark theme was
  visibly thinner than the reference implementation's.
- A text given a width alone (`size(96, 0)`) kept no height and was
  stretched across its row, its glyphs at the top: a text's measured
  height stays, as the reference implementation's `Width()` leaves it.
- **A release whose press was elsewhere clicks nothing**: a mouse-up
  with no mouse-down in the window (the window opened under a pointer
  released then, a press in another window) made a click, so confetti
  fired at its stage's corner; the reference implementation's Clicked asks for both.
- **the reference implementation's native, notes and drag-drop**: ported under their names;
  myphp's own examples of those names are `inbox` and `markdown-notes`
  (its window's state under its own key now, as the notes' is "notes").
  An attachment's drawing takes a `Painter` (the window's theme, text),
  as the reference implementation's `Draw`.

## Clicking through the examples on the Mac (v1.28)

- **A tray stays in the menu bar.** `statusItemWithLength:` hands back
  an autoreleased item the status bar keeps no reference to: the native
  example's icon left the menu bar as the pool drained, without an
  error. The tray retains it and releases it after
  `removeStatusItem:`.
- **A drag's image is the element's colors.** The preview went to an
  `NSBitmapImageRep` as BGRA with the alpha-first, 32-bit little-endian
  format, which the rep read as ARGB: a card's gray showed a saturated
  blue. `Drag::start` gives it RGBA (format 0, premultiplied), as the reference implementation's
  PNG of the preview is.
- **A popover keeps the ids of what is built after it.** An unkeyed
  node's id is its place in the build order, and `popover()` built its
  panel unkeyed, so the notes' editor, built after the toolbar's link
  popover, became a new node as the popover opened: its `autoFocus()`
  took the focus back from the popover's field, and the URL typed went
  into the note. The panel is keyed by its anchor (`popover:<id>`), as
  `popoverBase`'s and the combobox's are.
- **A micro app is signed again.** `spc micro:combine` appends the phar
  after micro.sfx, and codesign refuses an executable with data after
  it ("main executable failed strict validation", macOS 27; a fat
  binary alike), so `myphp build -launcher micro` failed at signing.
  `MachO::embed` takes the signature off, grows `__LINKEDIT` over the
  INI and the phar, which codesign signs then, and writes where they
  start and end in a `__DATA,__micro_sfxsize` section, which phpmicro
  reads instead of the end of `__LINKEDIT`. phpmicro has the reading but
  not the section: `myphp micro` builds micro.sfx with `MICRO_PATCH`
  (`spc build -P`), which adds it, zeros taken as absent so that spc's
  checks of a plain concatenation pass; a micro.sfx without it is built
  again. A micro app signed so ran its phar with its INI on macOS 27.
- **A micro app's phar is copied, not read.** `appPhar` read the phar it
  built into a string, the macOS build joined it to the INI in another,
  and the Linux build joined that to micro.sfx in a third: the app held
  some three times in the build's 512 MB, so a large project (a gigabyte
  in its directory) ran out of memory there. `appPhar` gives the file;
  `MachO::embed` takes the INI (`microHead`) and copies the file after it
  a piece at a time (`MachO::append`), and Linux's launcher is micro.sfx
  copied, the INI and the phar appended so. `build_test` embeds 48 MB in
  less than 8 MB of memory, and checks that none of the three reads the
  phar.
- **A micro app has the extensions the framework calls.** micro.sfx had
  ffi, mbstring, ctype, phar and json, and an app stopped at its start
  (`Locale` not found, in `I18n`): `MICRO_EXTENSIONS` adds intl,
  xmlreader (SVG icons), curl (fetch, updates), sockets (one instance)
  and filter. `microLacks` runs micro.sfx with a script after it, which
  the patch leaves working, for what it has; one short of either is
  built again (`MYPHP_MICRO`'s own is refused).
- **A catalog in a phar.** `Catalog` listed its files with `glob`, which
  finds nothing in a phar, so a micro app stopped at its first menu (no
  en.json in `src/l10n`); it lists them with `scandir`, as the CLI walks
  directories. With these a micro app of the native example ran, its
  notification asking for permission as a signed bundle's does.
- **A pointer's address is `ObjC::addr`.** `AudioQueue` keyed its queues
  by `$c->cast('intptr_t', $q)->cdata`, but FFI's cast of a `void*` to an
  integer type reads what the pointer points to, not the pointer: the
  first 8 bytes of the queue went for its address, and an AudioQueueRef
  that points to nothing readable (macOS 27) crashed the process
  (SIGSEGV in `zend_ffi_cdata_get`) as farm took its first step and its
  first sound opened the queue, mayoi or the piano likewise on their
  first. lldb found the line (`zend_get_executed_filename()`/`_lineno()`
  at the stop). Addresses come from `ObjC::addr`, which reads the
  pointer's own bytes through a slot (AGENTS.md, FFI discipline);
  tests/ffi_addr_test.php shows the cast reading through and fails on any
  `cast('intptr_t'|'uintptr_t'` in src.
- **out inside frontendDist.** The todo example had out's default,
  dist, which is its frontendDist too: the app being made under dist
  copied the frontend, itself among it, into itself until the paths
  were too long (a 128 MB app, PHP warnings). Its myphp.json has
  `"out": "build"`, as the reference implementation's the reference implementation.config.ts; `myphp build` refuses an
  out inside frontendDist. Built so, beside the reference implementation's, the two apps add,
  tick, filter, clear, export and keep their todos alike (both under
  Application Support/Todo, as both are named Todo).
- **No Go generators.** `src/Random` (v1.27) is gone, as the developer
  asked: the farm, mayoi, the piano and the gallery's charts draw from
  PHP's engines again (`Random\Randomizer` with Xoshiro256**, the
  piano's `mt_rand`), alike to the reference implementation's but not draw for draw
  (upstream-deviations.md, the examples).
- **The exec launcher's app has no process in LaunchServices.** Once the
  launcher execs php, `NSRunningApplication` (and so
  `frontmostApplication`, accessibility clients, automation) reports the
  app with pid -1, whatever the php is, even a copy inside the bundle;
  with php itself as the bundle's executable (no exec) the pid is the
  process's. The micro launcher, one executable, has its pid, so it
  stays so: what it leaves out is tools driving a development build.

- **A static app runs from its phar.** In micro `PHP_BINARY` is empty:
  what runs PHP again (the terminal plugin's pty child, a native
  library beside the executable) asks `Bundle::executable()`, the phar's
  path there; `glob` and `realpath` see nothing in `phar://`, so the
  catalogs are listed with `scandir` and `Protocol::fileServer` serves a
  frontend in the phar by its path. `static_app_test` keeps
  `PHP_BINARY` and `glob(` to the files that may use them.
- **The 14 examples beside the reference implementation's, pair by pair.** Each built as an app
  of both (`-launcher micro`, a bundle of the reference implementation's binary), shown side by
  side and compared by eye; what differed was the framework's but for
  two examples:
  - a field's height left out its border (2 points short of the reference implementation's); a
    button given `size(44, 0)` lost its measured height; a select had
    no least width (the reference implementation's `MinWidth(Space(35))`); a web view in a
    bordered box covered the border (its hole now inside the padding
    and border);
  - a bordered face painted its border as a rect under the face, which
    a disabled button's half opacity showed through: the face is
    painted, then its ring, as the reference implementation's;
  - `fontSize()` on a field did nothing (its line is measured again in
    layout), and `changed()` on a field never reported typing: a
    `TextState` counts the user's edits (typing, deleting, pasting,
    undo), which the field built next reports once, as the reference implementation's Changed;
    what the program sets is no edit;
  - a list's rows short of the view went to its end with
    `justify(END)`, and what it shows without rows stays at the top,
    as the reference implementation's;
  - the flyout example was another than the reference implementation's (placements, a hover
    card, a panel, a tray flyout): it is the reference implementation's now (a list of colors,
    a note's editor, an About popover); markdown-chat's list had
    neither the reference implementation's gap nor its `Justify(End)`; documents' footer and
    monospaced editor were the reference implementation's own.

## Releasing (v1.29)

- **myphp-cli from npm found no myphp.** Its `binaryPath` was the
  bin/myphp two directories up, a checkout's, as a `file:` dependency
  installs it; from npm that is the project's directory. It now runs
  `$MYPHP_CLI_BINARY`, the checkout's bin/myphp when it is in one (bin/myphp
  and src/App.php there), else `vendor/owner888/myphp/bin/myphp` in the
  current directory or above it, and says to `composer require
  owner888/myphp` when there is none (`packages/cli/index.test.ts`).
- **One version.** `php scripts/version.php <v>` writes it into bin/myphp's
  `VERSION` and the six npm packages (runtime, CLI, the four plugins' page
  sides and their peer range of the runtime); `--check v<v>` is the first
  step of the release workflow, so a tag the files do not have publishes
  nothing (`tests/version_test.php`).
- **Publishing.** `.github/workflows/release.yml` publishes what npm lacks
  of the six, with `--provenance` and npm's trusted publishing (no token):
  npm trusts the workflow per package, which needs the package to exist,
  so a package's first version is published by hand. Packagist reads the
  tags itself. The Packagist name is `owner888/myphp`: the vendor `myphp`
  was another's.
- **CI.** `.github/workflows/ci.yml` runs `tests/run.php` and the Bun
  tests on Linux: the tests are headless. The runner's PHP (8.5 on
  Ubuntu 26) showed three things a PHP 8.3 without Xdebug did not:
  - Xdebug, which it loads, stops a call 512 deep, as the Markdown
    parser's pathological inputs go: the workflows set `XDEBUG_MODE=off`;
  - PHP 8.5 warns of a NAN made a string: `Operands::of` spells it out;
  - PHP 8.5's CLI opens a library RTLD_GLOBAL without RTLD_DEEPBIND, so
    the reference implementation's SQLite called the functions of PHP's own libsqlite3
    (pdo_sqlite's) for its own and crashed: `NativeLibrary::cdef` opens a
    plugin's library with RTLD_DEEPBIND first on Linux, which FFI's
    dlopen of it then finds (SQLite, libghostty-vt).
  - The runner is not root: the documents test's stand-in for
    NSFileManager gave a new file the mode of none (`fileperms` of a
    missing file), which root reads anyway; it renames a new file into
    place, as `Files::replaceItem` does.

## What wrapping text cost a frame (v1.30)

- **v1.24's text wrapping made layout several times dearer.** Run against
  the snapshots of each version on one machine, the layout of 2000 texts
  went from 2 ms (v1.23) to 14 ms, a million-row list's from 0.07 to
  0.35 ms: each text that may wrap had its min-content width (its widest
  word) laid out by the text system every frame, which made the parameters
  of a layout and their key to find it in the cache, about 6 µs a text.
  A plain text's min-content width now comes from the line that measured
  it (`TextMetrics::minContentWidth`): the Mac's line cache keeps it with
  the line, from its carets and `Text\LineBreaks` (where whole-word
  wrapping breaks), so it costs no layout at all; rich text still asks the
  text system. `wrapsAtWidth` asks its regex once a node. The layout of
  2000 texts is down to 4 ms, the list's to 0.12 ms (`tests/wrap_test.php`).
- **A text's min-content width was one glyph's.** Its layout at no
  width left `noBreakWords` off, which the reference implementation sets: Core Text broke the text
  at every glyph, so a text in a row too narrow for it broke inside its
  words, and each new text on the screen cost a layout of a line a glyph
  (the slow frames of a scrolling inbox: 10–20 ms of layout, most of a
  megabyte held, for a dozen new rows). It breaks between words now
  (`tests/wrap_test.php`).
- **Every frame's tree was a cycle.** `MYPHP_STATS=1 myphp run -d macos examples/inbox
  1000000`, scrolled on the developer's Mac, ran at 54–59 frames a second
  with frames of 4–9 ms, memory going up and down by tens of megabytes and
  PHP's collector running several times a second, freeing some 12 000
  cycles each second: each node's `context` holds the Context, which holds
  the root, so a tree a frame replaced waited for the collector, whose runs
  take long enough to drop a frame. `Runtime::frame` cuts the contexts of
  the tree it replaces (and of a pass's it builds again), and the tree goes
  as its last reference does (`tests/lists_test.php`).
- **Frames drawn as soon as asked.** The slow frames left, with 2–4 ms of
  work, spent 14–31 ms in `present`: `Metal::requestFrame` drew on the next
  turn of the run loop, faster than the display took frames, so the next
  drawable kept one waiting. It paces them as the reference implementation's surface does: after a
  pause a frame draws at once; frames that follow each other draw at the
  ticks of the view's display link (macOS 14), which runs while they come
  and pauses after a tick with none asked for, or, before macOS 14, a
  refresh after the last frame began. `Metal::forget` ends a closed
  window's link. Two traps on the way: the first frame, which a window
  waits for before it shows, must draw at once (a link of a window not on
  screen never ticks); and a link added to the run loop for an NSString
  "kCFRunLoopCommonModes" never ticked, as that is a mode of that name:
  `Metal::commonMode` reads CoreFoundation's `kCFRunLoopCommonModes`
  itself.
- **Timing on a shared machine.** Medians of a frame moved by half between
  runs; the least of 80 frames, run in turn against the snapshot before,
  held within a few percent. Xdebug's profiler inflated function calls so
  much that a closure in `fixedMargins` looked like 12 % of a frame and
  removing it changed nothing measurable.

## Images decoded off the main thread (v1.31)

- **What a decode cost.** Measured on the developer's Mac (a 13.6 MB
  JPEG photo, and the HEIC `sips` made of it): `ImageIO::decode`, which drew the whole image
  into a smaller CGBitmapContext, took 200–250 ms for the HEIC at any
  size asked and 40 ms for the JPEG at 1024 pixels (230 ms at 2048), all
  of it on the main thread. ImageIO's thumbnails, decoded at the size
  asked, took 50–100 ms, and their lazy kind decodes as it is made: no
  ImageIO call leaves the work for later.
- **Off the thread without PHP there.** PHP must not run on another
  thread, and a C function cannot be sent to one with fewer arguments
  than it takes; an Objective-C message can, in an NSInvocation that an
  NSInvocationOperation runs on an NSOperationQueue. `Native\CoreImage`
  sends two: `+[CIImage imageWithData:options:]` (which reads the file:
  9 ms for the HEIC, 33 ms for the JPEG, measured on the main thread),
  upright as its orientation says, then, once the main thread has
  scaled the image with `CILanczosScaleTransform` to whole pixels (a
  tenth of a millisecond), `-[CIContext
  render:toBitmap:rowBytes:bounds:format:colorSpace:]` into the
  `Mem` buffer the image keeps, which decodes it. The main thread spends
  about 0.2 ms an image; the pixels are there 25–30 ms (HEIC) and 50 ms
  (JPEG) later, sooner than the decode took on the main thread. Its
  colors are those CoreGraphics drew within one level of 255 (five, for
  a thumbnail of 128 pixels, Lanczos against CoreGraphics' filter), its
  first row the top.
- **Waiting.** In a fiber (`App::go`) the decoding waits with
  `Fibers::until`, looking every 4 to 16 ms while the app draws; outside
  one it blocks (`waitUntilFinished`), as decoding did, rather than turn
  the run loop under a view being built. Autorelease pools are drained
  before each wait, as a fiber's wait is no scope of the main thread's
  pools; what outlives one is retained (the invocations retain their
  arguments and results). The photos and files examples decode their
  thumbnails and full-size images in fibers, the full-size photo shown
  as its thumbnail until it is there; the Markdown view loads each image
  in a fiber of its own, its description showing until then, as the reference implementation's
  goroutine (`tests/markdown_view_test.php`, `tests/image_test.php`).
- **`ObjC::boot` adds frameworks.** An image decoded before `App::run`
  boots the bridge with CoreImage; `App::run`'s boot then dlopens the
  frameworks the first lacked instead of making a second FFI instance,
  which would have orphaned the classes and selectors found by the first.
- **Trap: HEIC photos showed sideways.** `ImageIO::exifOrientation` read
  the orientation of JPEGs only; a HEIC's (its `irot`) was ignored, so a
  portrait HEIC decoded landscape. CoreImage's
  `kCIImageApplyOrientationProperty` applies either, so the reference implementation's EXIF
  parser and the transform made from it are gone; `tests/image_test.php`
  decodes a JPEG of orientation 6 on macOS. `ImageIO::decode` remains
  for `Build\Icns`: the largest of a PNG's or an ICNS's images, on the
  calling thread.

## Underlines skipping ink (v1.32)

- **As AppKit and the reference implementation draw them.** `System::decorate` cuts an
  underline around the ink of each glyph crossing it, a thickness of the
  line further on either side, and leaves out pieces no longer than three
  quarters of one; Han, Kana and Hangul, and spaces, do
  not cut it (`skipsInk`), nor do inline objects. Where a glyph crosses
  the band of the line comes from its outline (`bandX`), kept by font,
  glyph and band, 4096 at most (`inkInBand`); a strikethrough stays whole,
  and a thickness of the app's (`$thick`) puts every piece on the same
  pixels.
- **Outlines from the engine.** `Engine::outline` gives a glyph's outline
  as line segments, y up from its origin: `Native\CoreText::outline`
  reads `CTFontCreatePathForGlyph` through `CGPathApply`, its curves in 16
  lines each, with one callback made once and
  held in a struct field; the oblique fonts of synthetic italics have
  their slant in the path. the reference implementation keeps the band cache in its CoreText
  engine; here it is the system's, so the stub engine's outlines (a bar
  down through the descender of g, j, p, q and y, a glyph's id now its
  rune) test the cutting on Linux (`tests/text_test.php`), and on macOS
  "gypsy" at 24 points comes in at least three pieces, as the reference implementation's test asks.

## Video, decoded and shown by the system (v1.33)

- **The pipeline.** `Media\DesktopPlayback` reads a file's packets in PHP and
  gives them, encoded, to the system, which decodes and plays them on
  threads of its own: an `AVSampleBufferDisplayLayer` the video (shown by
  the window server, no frame of it through PHP or myphp's renderer), an
  `AVSampleBufferAudioRenderer` the audio, an
  `AVSampleBufferRenderSynchronizer` both on one clock (`Native\Renderers`).
  Nothing calls back: `Native\MediaTicker`, an `NSTimer` in the main run
  loop's common modes (so a live resize or an open menu does not starve
  it), tops the renderers up 20 times a second to two seconds past the
  clock, each renderer from its own queue, so that one full never starves
  the other. PHP never runs off the main thread: VideoToolbox decoding to
  pixels would have called back on its own thread, which ruled it out.
- **Where the packets come from.** `Media\Matroska` reads Matroska and
  WebM in PHP (EBML; Xiph, EBML and fixed lacing; block groups; header
  stripping; segments and the cues after the clusters, found by the seek
  head): AVFoundation reads no Matroska. `Native\AssetReader` reads MP4,
  MOV and M4V with an `AVAssetReader` whose track outputs pass the
  samples through as stored, their sample buffers going to the
  renderers as they are. Both are a `Media\Source`; their tracks name
  their codecs as Matroska does. `Native\CoreMedia` makes a Matroska
  track's format (`CMVideoFormatDescriptionCreate` with its CodecPrivate as
  the `avcC` or `hvcC` atom; an AudioStreamBasicDescription, AAC's
  AudioSpecificConfig its magic cookie) and a packet's sample buffer.
  Codecs: H.264, HEVC; AAC, AC-3, E-AC-3, MP3.
- **What it costs.** Measured on the developer's Mac with a 1080p H.264
  film of two hours (AC-3 and AAC, 5.7 GB): opening it, its header,
  tracks and 7599 cues, 15–20 ms; reading its packets 0.46 ms of PHP a
  second of film; topping the renderers up 2.4 ms a second; the process
  2–3.5 % of a core while it plays.
- **Seeking.** A seek goes to the cue before the time (Matroska; the
  reader starts at the keyframe before it), flushes the renderers, marks
  the video's frames before the time `kCMSampleAttachmentKey_DoNotDisplay`
  (decoded for those after it, not shown), drops the audio before it, and
  starts the clock at the time itself (`setRate:time:`): it lands on the
  time, not the keyframe. Another audio track is a seek to where the
  player is. Matroska leaves out the frames of the cue's cluster before
  the cue, where a cluster holds several.
- **The picture in the UI.** `Context::videoSurface` paints a hole as a web
  view's node does (`Painter::nativeHole`, shared): the window puts the
  player's layer, in a view of its own that clips it, under the native
  view where the frame showed the node (`Window::placeVideos`, without
  Core Animation's implicit animation of the frame), so what is built
  over the node shows over the picture. The picture takes no pointer;
  one player shows in one window at a time, its layer moving to the
  window that showed it last.
- **`ObjC` takes CMTimes.** The letters `T` (CMTime) and `X`
  (CMTimeRange) pass and return them by value, as the synchronizer's
  `currentTime` and `setRate:time:` and the reader's `setTimeRange:` do;
  larger than 16 bytes, libffi passes them by reference as arm64 does.
- **Trap: a float rate passed as a double.** The synchronizer's `rate` is
  a float: sent as `d`, the value lands in the register's other half and
  the clock never ran (rate 0, the window black). `setRate:`,
  `setVolume:` and `rate` go as `f`.
- **Trap: audio stuttered at Matroska's millisecond times.** An AC-3
  packet is 1536 / 44100 s, 34.83 ms; its time, in whole milliseconds,
  left gaps and overlaps the renderer played as breaks. A track's packets
  now follow one another sample for sample from the first one's time
  (`Renderers::$nextAudio`), the file's time taken again where it jumps
  by more than 0.1 s.
- **Trap: a seek stalled for 5 s.** From macOS 11.3 the synchronizer holds
  a rate change until both renderers report enough data for a reliable
  start (`delaysRateChangeUntilHasSufficientMediaData`), which a player
  keeping two seconds ahead of a clock that has not started never gives;
  it is off. (Splitting the renderers' queues, tried first, was not it.)
- **Trap: the controls over the picture lost their clicks and keys.** A
  click goes to the first node built that asks for it where it is: the
  example's picture, which pauses when clicked, asked before the controls
  over it, so a press on the seek bar or the audio tracks' select paused
  the film. The picture asks after them, and the bar after its children
  (the end of a drag of its slider is a click none of them takes). A
  press on a slider or a button focused it, which then took the arrows
  and Space from the window's shortcuts: the bar `keepFocus()`
  (`tests/examples_test.php`).
- **Outside an app.** The gamepad's GameController boots the bridge
  itself (`ObjC::boot` adds frameworks since v1.31), which the farm's
  test, run alone on macOS, had not.

## Subtitles (v1.34)

- **Text subtitles, drawn by the UI.** `Media\Subtitles` reads SubRip,
  ASS and SSA, and WebVTT files (UTF-8, UTF-16 by its mark, else
  GB18030, as Chinese subtitles often are) and the text of Matroska's
  subtitle packets (`S_TEXT/UTF8`, `S_TEXT/ASS` and SSA, whose text is the
  ninth of the fields, `S_TEXT/WEBVTT`) and of MP4's tx3g samples (its
  16-bit length and text, the style boxes after it left out; the asset
  reader has an output of its text tracks too) as plain lines: ASS's
  override tags and SubRip's and WebVTT's markup left out, `\N` and
  `<br>` breaking lines. `Media\Cues` keeps a track's cues by start, the
  same cue read again kept once, one without an end lasting until the
  next, and gives those showing at a time by a binary search.
- **In the player.** Every text track's packets are noted as the film is
  read (two seconds ahead of the clock), so a track chosen later has what
  was read; the files beside the film named after it (`movie.srt`,
  `movie.zh.ass`) load as tracks and the first shows, as IINA does, else
  the first track the file marks default. `subtitles()` is the lines
  showing at the clock less the delay (`setSubtitleDelay`). A seek into a
  part not read yet misses a cue begun before its keyframe.
- **In the example.** The lines show over the picture, white and bold,
  over eight copies in black around them for an outline (myphp draws no
  text outline), above the controls while they show; a subtitle file
  dropped on the window loads over the film.

## A player laid out as IINA's (v1.35)

- **System materials under a hole.** `Node::systemMaterial($name, $dark)`
  puts an `NSVisualEffectView` of one of `Window::MATERIALS`, or an
  `NSGlassEffectView` (`glass`, `clear-glass`; macOS 26) under the node,
  as web views and videos are: the node paints a hole inside its border
  (padding and all: the material is its background), rounded as its
  corners inside the border, and the window places the view there, in
  the appearance asked (`DarkAqua`, `Aqua`, or the window's), at the
  node's opacity, so a material fades with its node. The views stack
  right under the Metal view in the order the frame painted them, over
  the videos' layers they blur.
- **SF Symbols.** `Image::symbol($name, $size, $rgb, $weight)` draws the
  system's symbol at a point size and weight into a bitmap at the
  window's scale, in one color (a template image draws black in its
  alpha: the color, premultiplied by it); a name of no symbol throws.
- **The traffic lights** hide and show with
  `Window::setWindowButtonVisibility`, Electron's name.
- **The window keeps the picture's shape** (`Window::setAspectRatio`,
  NSWindow's `contentAspectRatio`; 0 sets the resize increments back to
  1 by 1, as AppKit undoes it): resized by any side, as IINA's.
- **The example.** `examples/video` is laid out as IINA's window,
  measured on it (960 by 540): the title bar (32 high, the file's name
  after the traffic lights), the control bar (460 by 80 in glass, 10% of
  the height from the foot; the volume, back, play, on and four buttons
  above, the times and the bar of the time below), the message at the
  top left (OSD: IINA's words, a second), the sidebar of quick settings
  (360 wide, glass, its tabs in a pill; video, audio, subtitle cards
  with IINA's lists, segmented controls, sliders and switches); the keys
  are IINA's defaults (`iina-default-input.conf`) the player has the
  means for, a right click plays and pauses. What the player has no
  means for (crop, rotation, aspect, the equalizer, secondary and online
  subtitles, plugins, picture in picture, the playlist, audio delay) is
  shown and held. IINA's icons are its own (GPL): SF Symbols stand in.
  `Player::videoTrack` gives the video track's codec, size and rate for
  the video tab.
- **Trap: forcing the glass's appearance.** The example first set the
  glass to the dark appearance (too dark next to IINA's), then to the
  light one (a flat gray over the picture). IINA uses the system's glass
  as it comes; so does the example now (`systemMaterial('glass')`, the
  window's appearance), and a glass view gets an empty `contentView` as
  AppKit asks. Don't tune a system view's defaults to match a look
  (AGENTS.md rule 11).
- **The picture goes with the window's animations.** A video's view
  across the window (or down it) is width- (height-) sizable, and its
  layer, when it fills the view, sizable with it: a resize stretches the
  picture before the next frame places it exactly. AppKit's full-screen
  animation crossfades a picture of the window from before with one from
  after, and the video showed its old size in the grown window; a window
  showing a video goes in and out of full screen by its own animation
  (`customWindowsToEnterFullScreenForWindow:`,
  `window:startCustomAnimationToEnterFullScreenWithDuration:` and the
  exit's), its frame animated to the screen's and back, as IINA's: each
  step is a resize, drawn at once, the picture growing with the window.
- **Trap: closing the sidebar on a click of the picture.** A slider's
  release is a click where the pointer is let go: a drag of the speed
  begun in the sidebar and let go over the picture clicked the picture,
  and the sidebar closed with nothing clicked. It closes on a press
  outside it (`pressedOutside`), the control bar and the title bar
  excepted while they show, as a press is where the hand went down.

## Playing for less CPU (v1.36)

- **A frame only when what shows changed.** The player told the time 20
  times a second and the example drew a frame at each, the controls hidden
  or not. It draws now when what the frame shows of the time changes
  (`look()`: the second and the bar's point while the controls or a
  message with the time show; the subtitles' lines), so with the controls
  hidden and the subtitles still, it draws none.
- **Four ticks a second.** `MediaTicker` tops the renderers up every
  quarter of a second (they hold two seconds ahead; at a rate over 1 the
  player reads that many times two seconds of the film). A change of the
  subtitles between two ticks wakes the player at it (`Cues::next`,
  `App::after`) and it tells the time then, so a cue shows when it
  starts, not up to a tick late; a wake come before the clock (which
  starts a moment after `play()`) waits again.

## VP9 and AV1 in hardware, Opus (v1.37)

- **The system's decoders, registered.** VP9 and AV1 are supplemental
  decoders of VideoToolbox: a process registers them
  (`VTRegisterSupplementalVideoDecoderIfAvailable`, as `CoreMedia::c()`
  boots) before a display layer or AVFoundation's reader meets them. A
  VP9 or AV1 track plays where the Mac decodes it in hardware
  (`VTIsHardwareDecodeSupported`: VP9 on Apple silicon, AV1 from M3);
  elsewhere the film plays its sound alone, as one of a video codec the
  system has no decoder for.
- **Their formats.** AV1's CodecPrivate in Matroska is its av1C record,
  given as is. VP9 has none in Matroska: its vpcC (version 1 of the VP9
  ISO-BMFF binding) is made from the uncompressed header of the track's
  first packet, a keyframe as playing starts at one: the profile, bit
  depth, chroma subsampling, range and color space (its matrix; BT.709
  and BT.2020 their primaries and transfer too), the level the least
  whose picture size holds the frame. MP4's vp09 and av01 tracks are
  AVFoundation's, their samples passed through.
- **Opus**, as WebM files have it: the system's decoder (`'opus'`), its
  cookie the OpusHead of the CodecPrivate, its packets of as many frames
  as their TOC byte says (RFC 6716 3.1: 2.5 to 60 ms at 48 kHz, one, two
  or as many frames as the count byte holds), each sample buffer's packet
  description telling them, the next packet's time counted on by them.
  The pre-skip (312 frames, 6.5 ms) is decoded and played, not trimmed:
  the sound runs that much ahead of the picture.

## A video player for apps; the picture's aspect, crop and rotation; the sound's delay (v1.38)

- **`AVPlayerViewController::view()`** builds the desktop window of the
  `video` example (`UI\DesktopPlayerWindow`): the picture, title bar, control bar,
  messages, quick settings and keys. The controller keeps what
  lasts across builds (the title, the volume, which a player built next
  takes, whether the subtitles show, the sidebar's tab, what failed) and
  does what the controls do, telling it as IINA's messages do, for an
  app's own menus and keys. Its strings are MyPHP's (`src/l10n`, keys
  `video…`, in English, Simplified and Traditional Chinese), the
  languages of tracks the locale's names of them (ICU, ISO 639-2's
  bibliographic codes as their terminology ones).
- **Trap: a variable before a non-ASCII character in a string.** PHP's
  names take the bytes 0x80 to 0xff: `"$d°"` reads the variable `$d°`
  (undefined, the rotation's labels empty). Brace it: `"{$d}°"`.
- **What it asks of the window.** A view has no window: it asks its
  runtime (`Runtime::askWindow`: whether the traffic lights show, the
  content's aspect to keep, full screen), and the window does it once the
  frame is built, once for each change; a resize or full screen waits for
  the frame to end (`App::later`), as a resize draws the window at once.
  The window tells the runtime whether it is full screen before each
  frame. The state asks for a frame itself as the player plays
  (`Runtime::changed`), when what shows of its time changes.

- **Laid out by the window.** `Player::setAspectRatio`, `setCrop` and
  `setRotation` change where the window puts the picture
  (`Media\Picture::fit`): the picture at its aspect, cut to the crop's
  around its middle, turned, fitted in the node's box and centered. A
  video's host keeps a crop view between its clip view and the picture's
  view: the crop view is the part that shows (masking), the picture's
  view the whole picture in it, its display layer stretched to its bounds
  (`AVLayerVideoGravityResize`), centered and turned by
  `setFrameCenterRotation:` (clockwise, AppKit's counterclockwise). The picture as the file
  has it stays as before: the display layer fits it itself
  (`ResizeAspect`) and stretches with the window as it resizes.
- **The sound's delay** (`Player::setAudioDelay`) shifts the audio
  packets' times as the renderers are given them, and goes again from
  where the player is (a seek, as another audio track does); an earlier
  sound reads the film that much further ahead, and after a seek the
  audio comes from where it plays delayed.

## The wheel, going on from where a film was left (v1.39)

- **The wheel over the picture** (`UI\DesktopPlayerWindow`), as IINA's: taken as
  it comes (`Node::handleInput`, `InputEvent::SCROLL`), up and down the
  volume (200 points all of it), across a seek (a tenth of a second a
  point), the seeks at most one a tenth of a second, what the wheel moved
  between them added up (one reads from a keyframe). Over the open
  sidebar it goes on to the sidebar's scroll.
- **Where films were left** (`Media\PlaybackPositions`, `Player::path`):
  by the file's path in a JSON file (playback-positions.json in the
  app's user data), written through a temporary one, the most recent 500
  kept. The player (`resumeLastPosition`, on by default) goes
  on from where a film was left when it is more than 5 s in and before
  its last 5, telling it; it notes where it is every 10 s of playing, at
  a pause and when another player comes, and forgets a film played to
  its end. A quit loses at most the last 10 s.

## The playlist, picture in picture (v1.40)

- **The state opens films.** `AVPlayerViewController::open($path)` makes the
  player of a film (the controller reuses a preloaded decoder), and
  `$controller->view()` builds over the one it plays:
  going to another film is the player's own (the playlist, the next at
  an end), the app's code a call. A player taken is gone back to where it
  was left at the first build with it, which knows the window settings.
- **The playlist** (`Media\Playlist`): the films of the opened film's
  folder (`Playlist::folder`, their names in Finder's order:
  `strnatcasecmp`, episode 2 before episode 10), the one playing, next
  and previous, adding and taking out; durations read from the files'
  headers as the sidebar asks (`Player::durationOf`), once. Its sidebar
  slides in from the left as IINA's (the tabs, the rows of the films,
  the one playing marked, a double click playing one, the time of them
  all, add, remove, clear); the next film plays at the end of one;
  Cmd+Right and Cmd+Left go to the next and the one before.
- **Picture in picture** (`Native\PictureInPicture`, macOS 12): AVKit's
  controller of the player's display layer
  (`AVPictureInPictureControllerContentSource` of a sample buffer display
  layer), its delegate telling the system's window the film's time range
  (the clock's timeline, from 0) and whether it is paused, and playing,
  pausing and skipping from its buttons (the skip's completion block
  called); the state tells it when it plays, pauses or seeks
  (`invalidatePlaybackState`). It starts once the system says it can (a
  moment after the picture shows). The system's window takes the display
  layer, and shows where it was what says so (the player draws nothing of
  its own there, AGENTS.md rule 11).
- **Trap: a display layer as a sublayer.** Picture in picture maps a
  sample buffer display layer through the view that hosts it: as a
  sublayer of a view's layer it showed a corner of it, at the size it had
  in the window, in a gray box. The video's host is views all the way
  down: a clip view, a crop view (masking), the picture's view, layer
  hosting with the display layer as its layer (`setLayer:` before
  `setWantsLayer:`), laid out by frames and turned by
  `setFrameCenterRotation:`.
- **macOS mirrors the layer unscaled** (FB22411168; Apple's forums,
  thread 821582): the system's window shows a sample buffer display layer
  through a CALayerHost, pixel for pixel, a corner of a large layer and
  black around a small one. As AetherEngine does, with public AppKit: the
  window that comes as it starts (a visible panel, not among the app's
  windows before, of the picture's shape, the only one so, looked for 5 s)
  is found, and the picture's view laid out at its content view's size,
  followed through its frame's notifications and the render size the
  controller tells; the player's window, hidden, shows none of it.
- **Trap: the view by the layer's delegate.** The picture's view was
  first reached as its display layer's `delegate`; for a layer hosting
  view (the layer set before `setWantsLayer:`) that is not the view, and
  laying it out changed nothing, the picture still a corner in black. The
  window keeps the view it made (`Renderers::$view`, set as it places the
  video, cleared as it closes) and the controller lays that out.
- **Trap: taking the layer back.** `placeVideos` put a video's layer back
  in its host whenever it was elsewhere: in picture in picture, every
  frame took it out of the system's window, which then showed a corner of
  it in a gray box. The host leaves it while it is elsewhere
  (`Renderers::$elsewhere`, from the start's beginning, as the system's
  animation sizes it, to the stop's end), as the file has it (fitted,
  upright, sizable with the system's window).
- **The window goes with it.** As IINA's, the player's window hides while
  the film plays in picture in picture and shows again as it stops (and
  when the system asks to restore it, before the picture goes back):
  from the controller's delegate, outside any frame, so through
  `Runtime::$showWindow`, which the window sets (a hidden window draws
  no frame that could show it).
- **Trap: going back faded out.** As it stops, the system's window
  animates into where the layer is in the app's window, if that window
  shows with the picture in its place when the restore's completion is
  called; the picture's view was still at the system's window's size and
  left (`elsewhere`), so the small window faded and the large one came
  after. The restore gives the layer back first (`elsewhere` off, the
  panel let go) and `Runtime::$showWindow(true)` places the videos at
  once, from the last frame's places, before calling the completion: the
  small window grows into the large one, as IINA's.
- **Trap: the close button as IINA's.** IINA's close button (a private
  PIPViewController's `replacementWindow`) grows the small window into
  the large one and pauses. With AVKit, giving the layer back at
  `WillStop` and pausing at a stop with no restore went worse (the
  developer's call): its close button is left as AVKit has it, the
  window and the picture back at `DidStop`, playing on.
- **The playlist's tabs slide.** The playlist and the chapters are two
  pages side by side in a clipped box, both moved by the tab's animated
  place (0.25 s), each built while any of it shows, as IINA's tabs go
  from one to the other.

## Chapters; the playlist looped, shuffled and sorted (v1.41)

- **Chapters** (`Media\Chapter`, `Source::chapters`, `Player::chapters`,
  `Player::chapter`): Matroska's of the default edition (else the
  first), its top-level atoms but the hidden and disabled, as mpv lists
  them, titled by their first display, their start in nanoseconds
  whatever the timestamp scale; read with the other top-level elements,
  through the seek head when they come after the clusters. An MP4's, a
  QuickTime chapter track, as AVFoundation reads it
  (`chapterMetadataGroupsBestMatchingPreferredLanguages:`, the common
  title of each group), once asked for.
- **Trap: an undetermined chapter track.** ffmpeg and HandBrake write
  the chapter track's language undetermined ("und", or 0 read as it),
  which matches no preferred language: the best match gave no chapters
  for a user of English. With none matching, the chapters are read in
  the file's first language (`availableChapterLocales`,
  `chapterMetadataGroupsWithTitleLocale:containingItemsWithCommonKeys:`).
- **Trap: a CMTimeRange returned by value.** The group's `timeRange`
  sent through `ObjC::msg('X:', …)` came back as numbers of nothing (the
  titles right, the starts in millions of seconds, out of order), where
  a CMTime returned (`'T:'`) and a CMTimeRange passed (`setTimeRange:`)
  are right. The chapter's start is read from its items' `time`, a
  CMTime; why the 48-byte return goes wrong is not found yet. The one playing is the last
  started (`chapter()`, -1 before the first).
- **The chapters' tab**, as IINA's `SidebarChaptersPane`: a row of 40 a
  chapter, the one playing marked, the title (or "Chapter n", n from 0
  as IINA counts) over "start → next start", the last's "End"; lines
  between and below; a double click goes to it and plays
  (`AVPlayerViewController::playChapter`, IINA's `playChapter`). IINA writes
  "Chapter" and "End" in English whatever the language; the strings here
  are translated. The progress bar has no chapter marks: IINA's
  `showChapterPos` is off by default. With the sidebar open, which
  chapter plays is part of the look that asks for a frame.
- **The loop** (`AVPlayerViewController::$loop`, `nextLoop`): IINA's button
  goes off, the file (`repeat.1`), the playlist (`repeat`), off, in the
  accent while on. The file's plays the film again at its end; the
  playlist's goes from the last to the first at an end and for Cmd+Right
  (and from the first to the last for Cmd+Left), as mpv's loop-playlist.
- **Shuffle and sort** (`Playlist::shuffle`, `unshuffle`, `shuffled`,
  `sortByName`, `sortByPath`): as mpv's playlist-shuffle and
  playlist-unshuffle, the one playing staying the one playing, the order
  before coming back with what was added since after it; the button in
  the accent while shuffled. The sort button's menu, as IINA's: a header
  and four items, the names or the paths compared by their bytes, up or
  down. IINA's two name items sort by path (both call `sortPath`); here
  they sort by name, which a playlist of one folder cannot tell apart.
- **The display kept awake** (`Native\Awake`, `Player::awake`): while a
  player plays, a ProcessInfo activity of idle display sleep disabled, as
  IINA's SleepPreventer (its default: the screen saver off, sound alone
  too), ended as it pauses, ends or fails, and with the player;
  `pmset -g assertions` lists it as "Playing <file>". `Player::setKeepAwake`
  turns it off, as `preventScreenSaver` (on) asks.
- **Trap: the pointer shown in full screen.** A cursor of `Cursor::None`
  was a transparent NSCursor set once, as the shape changed: in a full
  screen window AppKit set its own back, and the pointer showed over the
  film. It is hidden as IINA hides it besides,
  `setHiddenUntilMouseMoves:` each frame it is none (from macOS 11 a click
  shows it again without a move: IINA's workaround of FB11963121); the
  transparent cursor keeps it unseen between a move and the frame after.
- **Menu headers** (`UI\Menu::header`, `MenuItem::HEADER`,
  `MenuItem::header`): NSMenuItem's `sectionHeaderWithTitle:` (macOS 14),
  chosen by none; before macOS 14 menus have none and the item is left
  out, as IINA leaves it.

## FLAC (v1.42)

- **FLAC in Matroska** (`A_FLAC`, CoreAudio's `flac`): its magic cookie
  is the one AVFoundation makes of an MP4's, read off its format
  description: a whole dfLa box (size 50, "dfLa", version and flags 0)
  holding the STREAMINFO block alone, marked the last, which Matroska's
  CodecPrivate carries after "fLaC". The format's frames a packet are
  STREAMINFO's largest block (4608 as ffmpeg writes), as AVFoundation's;
  each packet's frames, which the sound's timeline adds up, come from its
  frame header (the block size's code, or the byte or two after the
  UTF-8 coded frame number), the last block fewer.
- **FLAC in MP4**: AVFoundation's sample buffers go to the renderer as
  they are; the reader names `flac` A_FLAC, which the system decodes.
- **Vorbis** is not taken: the system decodes it (`vorb` is among
  kAudioFormatProperty_DecodeFormatIDs), but a packet's frames are of its
  mode's block, which only the setup header's modes say (read from its
  end, past the codebooks), and the decoder's magic cookie is not known.

## Image subtitles: PGS and VobSub (v1.43)

- **PGS** (`Media\Pgs`, Matroska's S_HDMV/PGS): a packet is a display
  set, its segments without the "PG" and times of a .sup. The
  composition places objects (bitmaps of indexes in runs, in fragments
  over several segments) on the plane in a palette's colors (Y, Cr, Cb,
  alpha: BT.709 for a plane of 720 lines or more, else BT.601, limited
  range, as ffmpeg's decoder takes them), each maybe cut (its crop).
  Objects and palettes last through an epoch, which later sets reuse, so
  one decoder reads a track's sets in order; a set of no objects clears,
  a cue of no pictures that ends the one before (a set's cue lasts until
  the next). An object of before a seek, in the epoch it began in, is
  left out until a set that has it.
- **VobSub** (`Media\VobSub`, S_VOBSUB): the .idx header is the track's
  CodecPrivate (the plane's size, 16 RGB colors); a packet is a
  subpicture unit: its bitmap of two-bit pixels in runs of nibbles, its
  even and odd lines apart, then control sequences of when it shows and
  stops (in ticks of 1024 of 90 kHz after the packet's time; Matroska's
  block durations from ffmpeg are of no use), the four colors and alphas
  its pixels take, its box, where each field's runs start.
- **Pictures, not pixels, kept** (`Media\SubtitlePicture`): where it is on
  the plane and the plane's size; its premultiplied RGBA decoded from
  the runs as asked for (a film has hundreds, a megabyte or more each
  decoded). The player's window makes the image of the few shown last.
- **Cues of pictures** (`Cues::add` of a text or pictures): a set read
  again after a seek is the same cue; one of none shows nothing.
  `Player::subtitles` gives the texts showing, `subtitlePictures` the
  pictures, `subtitlePlane` where the plane lies in a box: over the whole
  picture as `picture()` lays it out (a crop cuts it with the picture),
  fitted in what shows of a turned picture.
- **The fixtures**: no ffmpeg encodes PGS, nor draws text into image
  subtitles. A .sup of two display sets and their clears was drawn (text
  in Noto Sans CJK, white outlined in black) and encoded for the test,
  checked against ffmpeg's decoder (its overlay), and muxed into
  clip-pgs.mkv (`-copyts`, else ffmpeg starts its times at the first;
  its track marked default, which alone a player shows unasked, as mpv);
  clip-vobsub.mkv is ffmpeg's dvdsub of it (`-fix_sub_duration`, else
  its subpictures stop at the largest delay).

## ASS in its styles (v1.44)

- **The script** (`Media\Ass`): [Script Info]'s PlayResX and PlayResY
  as libass takes them (384 by 288 when neither is given; 1280 wide for
  1024 high alone, else 4:3), WrapStyle (2 breaks only at \N),
  ScaledBorderAndShadow; the styles of [V4+ Styles] or SSA's [V4 Styles]
  (its TertiaryColour the outline, its old alignment on the numpad) by
  their Format line. A Matroska track's header is its CodecPrivate, a
  packet a Dialogue without its times (`Subtitles::assPacket`); a file's
  are read whole (`Subtitles::assFile`). `subtitles()` gives their text
  as before; `Player::subtitleLines()` the lines (`AssLine`) in runs of
  their styles (`AssRun`).
- **Override tags**, scanned as libass scans them (a tag to the next
  backslash, or its closing parenthesis, \t's holding tags of their
  own): \b \i \u \s, \fn \fs \fsp, \c \1c to \4c, \alpha \1a to \4a,
  \bord \shad, \fscx \fscy \frz, \an \a, \pos, \r, \p (a drawing, left
  out). \be, \blur, \fax \fay, \frx \fry, borders and shadows apart in
  x and y, and a drawing's \clip and \iclip are left out.
- **Lines that change as they show** (`AssLine::at`, `changes`): a line
  knows its start and duration; \move goes between its points over its
  times (its whole time without), \fad and \fade set its opacity, \t
  takes what follows it to its tags between its times by its
  acceleration (sizes, spacing, borders, shadows, scales, rotation,
  colors by channel, alphas), \k \K \kf \ko sing its syllables (the
  secondary colour until then; \kf at its start, not swept; \ko its
  outline). `Player::subtitleLines` gives them as they are now; while one
  changes the view asks for a frame at each refresh of the display.
- **Lines laid out alone**: one placed (\pos, \move), turned, scaled or
  clipped is not stacked with others; it is drawn in boxes of the plane
  one in the other: cut to \clip's rectangle, turned by \frz around
  \org (else the point of its alignment, as libass), scaled by \fscx and
  \fscy around that point. A line turns and scales by its first run's.
- **Trap: a wrapped text aligned twice.** A rich text given a width to
  wrap at lays its lines out aligned within it, but is itself as wide as
  its widest line: put in the middle by its column too, a centered line
  went right by half the room left (the test's text engine aligns no
  lines, so only the Mac showed it). A row that wraps is as wide as it
  wraps at, its text stretched in it, the alignment the layout's alone.
- **Trap: a font fallen back on.** Chinese in a style of Arial is drawn
  in a font the system falls back on, whose ascent and descent are not
  Arial's: sized as Arial's, it was a fifth larger than libass draws it.
  A run is laid out at 100 to find the font of each rune, and cut into
  pieces by font, each its em from its own font's ascent and descent,
  as libass sizes every face.
- **Laid out as libass lays it**: over the plane of PlayRes on the
  picture (`subtitlePlane`, x and y scaled apart), a line at \pos the
  point of its alignment there, else within the margins at its
  alignment, those of one alignment and margins stacked (at the bottom
  the later above), wrapped at the margins; lower layers first. Each row
  is a rich text of its runs over its outline (copies around it, 8, or 16
  past a point and a half) and its shadow (those moved), or for
  BorderStyle 3 over a box of the outline's color.
- **Trap: Fontsize is no em.** libass sizes a font so that its ascent and
  descent are Fontsize high (FreeType's real dimensions), not its em:
  Arial's em is 0.9 of it. The em is Fontsize times 100 over the font's
  ascent and descent at 100 (`Context::fontMetrics`), by family, weight
  and italic.
- **The fixtures**: clip-ass-motion.mkv muxes motion.ass (\move,
  \fad, \t, \k, \frz with \org, \fscx, \clip), held to libass at 0.5,
  1 and 1.5 s. clip-ass.mkv muxes tests/testdata/styled.ass (styles
  of an outline and shadow, of a bold top line, a box; \c, \i, \b, \u,
  \N, \pos at 3/4 across); libass's rendering of it (ffmpeg's
  `subtitles` filter) is what the player is held to. An .ass beside a
  film of its name loads as its subtitles: the file is named apart.

## Subtitles under the glass (v1.45)

- **A layer under the materials** (`Node::belowMaterials`): mpv draws
  subtitles into the picture, under IINA's control bar, whose glass blurs
  them; drawn with the content they lay over the glass. A window of
  native content paints such a node, and what is in it, in a view of its
  own: an MTKView of the window's size, clear and not opaque, right over
  the top video and under the materials (`stackUnder`, put back as videos
  come; the materials go right under the window's view). Its place and
  its pointer are the node's as ever; the frame notes it with the
  transform, opacity and clip its painting had there (`Runtime::
  $underPaints`) and paints it in that view instead. A window of no such
  layer (a test's) paints it where it is.
- **In the same turn**: the frame's list and buffers are of a ring the
  frames go round; the view under the materials draws once the window's
  frame is done and the ring has moved on (`Metal::$afterFrame`), in the
  same turn of the run loop, so the two present together, and only when
  a frame has some or had (to clear it). An atlas that starts over as it
  paints, paints it again.
- The player's subtitles (text, ASS, PGS and VobSub) are one node
  belowMaterials(), built before the bars.
- **Outlines of text** (`Node::textOutline`, `textShadow`): a glyph's
  outline is its own mask, the glyph's path filled and stroked twice its
  width (round joins, no font smoothing) by CoreText into the atlas, of
  widths a quarter point apart; a rich text paints its shadow (the
  outlined glyphs moved), its outline, then its glyphs. A color glyph has
  none. Outlined or shadowed text is laid out as rich text.
- **Trap: outlines of copies.** Subtitles were outlined by copies of
  their text around them (8 for a text track's, 16 and 16 more for an ASS
  line's outline and shadow): a screen of moving ASS was over two hundred
  rich texts laid out and painted 30 times a second, 17 % of the CPU on
  solid video against 1.4 % without, the layer under the materials as
  dear as the window's frame. Each row is one text now, painted three
  times.
- **Trap: a moving line juddered.** A line of \move (a danmaku's) was
  asked frames 30 a second by a timer, out of step with the display, and
  laid out again at each place: its glyphs land on whole pixels, so it
  went by uneven steps of them. It is asked a frame at each refresh of the
  display (`animationFrame`), laid out where it starts and moved by a
  transform (`AssLine::$moved`), in fractions of a pixel the atlas's
  linear sampling draws, as a browser moves one.
- **Trap: animationFrame() asked as a frame is built was lost.** It set
  the runtime's needsFrame, which the frame's end clears before it adds
  what this frame asks for: asked from a build (a moving subtitle, a
  Markdown view's reveal, a router's page going, a drag coming to rest),
  no frame came, and what moved went by the player's four ticks a second,
  or stopped. Asked while building it is kept as the frame's own
  (animating, as an opened sheet's), else needsFrame as before.

## The player's events, keyframe seeks, Now Playing, frame steps, screenshots (v1.46)

- **Events as it changes** (`Player::EVENTS`): play and pause (its end
  and an error pause it too), rate, seek (with where it went) and track
  ('audio', 'subtitle'), each once, when it changes: play() playing and
  setRate() at the rate tell nothing. A seek inside the player (a track
  of sound changed, a delay set, play() after the end) goes by go(),
  which tells nothing.
- **Keyframe seeks** (`seek($s, exact: false)`), as mpv's (IINA's arrow
  keys, buttons and wheel, `AVPlayerViewController::seekBy`): the source goes
  to the keyframe at or before the time as ever; behind, that one; ahead,
  the packets are read on to the first keyframe at or after it, kept
  (`$ahead`, which the next packets come from) but for the video before
  it, so it shows at once and nothing is decoded unseen. None ahead (past
  the last): to the time itself, as mpv goes to the end. Exact stays the
  default, the bar's (IINA's slider seeks exactly).
- **Now Playing** (`Native\NowPlaying`, `useMediaKeys`):
  IINA's NowPlayingInfoManager and RemoteCommandController. One for the
  process: the state that showed it last takes the commands (play,
  pause, the two, stop, next, previous, 15 s either way exactly, the
  loop, the rates 0.5 to 2, a place), its handlers static closures given
  it, held weakly, so that a state let go ends it (its destructor). It is
  shown again at each play, pause, rate, seek and chapter, the rate 0
  while paused (else Now Playing's bar runs on); a film opened paused is
  set playing then paused, as IINA does, else Now Playing drops it for
  Music's. Nothing playing after the last film, it ends: the system's own
  takes it back (IINA's issue 4331).
- **Frame steps** (`Player::step`, IINA's `.` `,` and Option+arrows):
  by the frames' grid, the track's frame duration from the time of the
  first frame read; to half a frame past the grid's place, exactly, so
  that the nearest frame shows, and the clock set back to that frame's
  own time (the last read at or before where it went, `$landed`).
  **Trap: rounded times.** Matroska's frames are at whole milliseconds
  (0.042, 0.083 of 1/24 s) and its block durations rounded too (0.041,
  which drifts a frame in a second): the grid is the track's duration,
  the packets' only when it has none, and the frame showing is found a
  quarter of a frame early let pass, else 0.083 reads as the frame
  before 0.0833 and a step stands still.
- **Snapshots** (`Player::snapshot`, `AVPlayerViewController::screenshot`, ⌘S):
  the display layer's video renderer gives the pixel buffer it shows
  (`copyDisplayedPixelBuffer`, macOS 14.4), made a PNG by CoreImage and
  NSBitmapImageRep; no decoder of our own. Only of a layer on screen:
  one in no window (a test's player alone) gives none, null. The film's pixels: no
  subtitles on it, unlike mpv's screenshots of IINA's default. Saved as
  IINA's are, ~/Pictures/Screenshots/movie-0001.png, the first number
  not taken.
- **Trap: a message given the wrong arguments.** `ObjC::msg('v:p', $w,
  'orderFrontRegardless')` passes `php -l` and every test off macOS; the
  FFI of macOS throws only when the line runs. `tests/objc_sig_test.php`
  reads each message of a literal signature and selector, everywhere, and
  fails where the signature's arguments, the selector's colons and the
  arguments given differ, or a letter is none ObjC maps.

## The seek bar's thumbnails (v1.47)

- **A decoder of our own** (`Native\VideoDecoder`, `Player::thumbnail`):
  the display layer gives only the frame it shows on screen (v1.46), so a
  thumbnail is decoded apart from what plays: a second reader of the file
  reads the keyframe at or before the time alone (`Source::keyframe`:
  Matroska's cluster walked by its elements' headers, the other tracks'
  blocks skipped), and a VideoToolbox decompression session decodes it
  synchronously into BGRA of the thumbnail's size, VideoToolbox scaling
  as it decodes; vImage makes it RGBA.
- **Measured** (101 thumbnails of a 1080p H.264 Matroska film, per
  thumbnail): reading its whole cluster 1.5 ms, the keyframe alone a
  fraction of that; decoding 3.7 ms then CoreImage's conversion and
  Lanczos 2.8 ms, against VideoToolbox's own scaled output 4.7 ms and 0.02
  ms after it. About 10 ms a thumbnail first, about 5 now; the first
  of a film 20 ms more, its session made.
- **Trap: VideoToolbox's callback is on a thread of its own**, even for a
  synchronous decode (`pthread_main_np()` 0 in every one of some 1500
  decodes of H.264 and HEVC, 160 by 90 to 1080p, by a probe). PHP
  runs there only because the main thread waits in the decode until the
  callback returns: one thread runs PHP at a time. The callback keeps the
  frame (CVPixelBufferRetain) and nothing more, in an object of its own
  (no cycle to the decoder); it stood 200 calls deep (PHP's stack limit,
  8.5) on that thread. Never decode asynchronously: the callback would
  run PHP beside the main thread.
- **As IINA's** (FFmpegController, TimePreviewView, ThumbnailPeekView):
  101 thumbnails, the keyframe at each hundredth, one kept of each
  keyframe, 240 pixels wide shown at 120 points; made one at a time on
  the main thread after a film opens (some 5 ms each: IINA's thread),
  each right after the window presents a frame (`Runtime::afterFrame`),
  where the next frame has the most time, or 20 ms on when it draws none;
  the state's once all are (`AVPlayerViewController::$thumbnails`,
  `thumbnailAt`: the one before the first at or after the time). Over the
  bar of the time: the time there (its chapter's title above it) in glass
  5 points above the bar, the thumbnail 5 above that, round by 4, ringed
  and shadowed, turned as the picture is.
- **Kept on disk** (`Media\ThumbnailCache`, IINA's ThumbnailCache and
  CacheManager): a file a film, by the md5 of its path, in thumb_cache of
  the app's caches, valid while the film's size and modification time
  are those it was made of; JPEGs of quality 0.75, each made as its
  thumbnail is (a fraction of a millisecond), written at once through a
  temporary file; read back at once when the film opens again, each
  decoded when first shown. Past 500 MiB, the least recently used go
  until half of that is free; a file cut short goes.
- **Trap: a `const char*` return is a PHP string.** FFI turns a function's
  `const char*` result into a string cut at its first NUL (as
  `sel_getName`'s is meant to be): `CFDataGetBytePtr` of a JPEG came back
  four bytes, `\xFF\xD8\xFF\xE0`, no pointer. Bytes are `void*`, read
  with FFI::string and their length.
- **Trap: no cue at 0.** A Matroska film whose first frame (and cue) is
  a moment in (0.023 s, of muxers that start at the audio's) threw "no
  cue at or before 0s" on a seek to the start: the first thumbnail, and
  play() after the end of such a film. A time before the first cue goes
  to it, where decoding starts.

## Boundaries and the A-B loop (v1.48)

- **Boundaries** (`Player::at`, AVPlayer's boundary time observers): told
  when it plays from before a time to it or after, not when a seek lands
  past it (a seek, play() and a step note where it is, `$passedTo`). The
  ticks, four a second, look; a boundary before the next tick gets a
  timer of its own, as a subtitle's change does, so it is told within a
  few milliseconds. One that seeks (a loop back) ends the round: the
  boundaries after it were not played past.
- **The A-B loop** (`AVPlayerViewController::abLoop`, ⌘L, mpv's ab-loop of
  IINA's): A where it plays, then B there (the earlier of the two A, it
  loops at once from A when B is where it plays), then none, each told as
  IINA's OSD tells it. B is a boundary that seeks to A. The points show
  on the bar of the time as IINA's loop knobs (gray 0.65, three by eleven
  points, round by one), and dragged they move (`moveLoopPoint`), told
  with the point's time. Another film clears it.

## Films over HTTP (v1.49)

- **The run loop drives libcurl** (`Native\CurlLoop`): one multi handle,
  its sockets watched by CFFileDescriptors of the main run loop
  (CURLMOPT_SOCKETFUNCTION; their callbacks fire once, armed again after
  each) and its timeouts by timers (CURLMOPT_TIMERFUNCTION), so that a
  transfer runs as its socket is ready: nothing waits on the main thread,
  nothing is polled. Off macOS, with no run loop, `pump()` drives it
  (curl_multi_poll and perform), which the tests of Linux use. A fiber
  waits for what a transfer brings (`waitUntil`), resumed once it came,
  looked at as each socket's data is read; outside one the run loop
  turns meanwhile (App::wait).
- **Bytes** (`Media\Bytes`, `FileBytes`, `HttpBytes`): Matroska reads its
  bytes through them. A film's over HTTP, as mpv's stream and demuxer
  cache: one transfer at a time from where the reader is (a Range
  request, its first from 0 saying the size), into a cache of 256 KiB
  blocks, what came of the block it fills read as it comes; a read of
  what is not near the transfer starts another there; it stops once
  the cache holds 150 MiB ahead (IINA's defaultCacheSize) and goes on as
  it is read, the blocks least recently read going past that. A server
  of no ranges is read from its start, and a read behind what it kept
  fails. `has()` says, without waiting, whether bytes are here, and asks
  for them; `read()` waits.
- **Never waiting in a tick**: `Source::ready()` (Matroska's: the next
  element's head here, and the bytes of the block it reads) is asked before next(),
  which returns null for what is not here yet as for the end; the
  player's feed stops there and goes on as it comes. Opening a film over
  HTTP reads its header and cues, waiting: `AVPlayerViewController::open` does
  it in a fiber of its own (App::go), the window going on, IINA's
  "Opening stream…" in the middle meanwhile.
- **Paused for the cache** (mpv's paused-for-cache, the buffering event):
  once less than 0.1 s is given to the renderers ahead of the clock and
  the next is not here, the clock stops, and goes on once 1 s is (IINA's
  cachePauseWait), or the end; looked at every 50 ms meanwhile, how much
  of the second came the percent (`bufferingPercent`). IINA's
  BufferIndicatorView shows it, with what is cached and how fast it
  comes, as IINA's FloatingPointByteCountFormatter writes them.
- **As IINA's**: no thumbnails of a film over the network, nor subtitle
  files looked for beside it; the playlist of a URL is itself.
- **Trap: a cache past PHP's memory_limit.** The blocks were PHP strings:
  read at a local server's 114 MB/s, the cache passed 128 MiB, PHP's
  default memory_limit, and the process died in the transfer's callback
  (the player stood "Buffering… 0%", nothing coming). They are native
  memory now (Mem::alloc), as mpv's cache is, which memory_limit counts
  none of: a film of 225 MB read through within 128M, the cache held at
  its 150 MiB. Whether the cache is full ahead is looked at as a block is
  kept, not at each piece the callback is given (thousands a second).
- **Trap: a socket's callback tells a change, not a state.** At a local
  server's 44 MB/s the transfer stood still, 128 KiB into a block, at
  0 B/s: curl reads a buffer at a time, and what it left in the socket
  (the server waiting for room to send more) woke the descriptor no more.
  After each act on a socket, poll() says whether it is ready still, and
  it is acted on again, 64 times a turn at most, the next turn going on
  with it (`CurlLoop::drain`).
- **Trap: a CFFileDescriptor invalidated takes the next socket's kevent.**
  curl lets a socket go (CURL_POLL_REMOVE), closes it, and opens the
  next transfer's at once, of the same number: the descriptor of the one
  gone, invalidated, took the kevent of the new one a moment later, and
  that transfer stood still, 64 KiB at a time in, the server waiting to
  send more (a trace: armed, then nothing for 5 s). A descriptor of each
  socket number is kept for the process, its callbacks disabled when
  curl lets the socket go and enabled for the next.
- **Trap: a sample a piece.** The speed was of a list of every piece the
  callback was given in the last second, pruned only when the speed was
  asked: at a local server's 3.3 GB/s, 200,000 a second and none asked
  while it played (the indicator asks only while it waits), so the list
  grew to 512 MiB, the app's memory_limit, and the indicator's prune,
  each frame, starved the main thread: "Buffering… 0%" with the cache
  full. The bytes are summed by tenths of a second, ten kept.
- **Trap: a whole cluster before a frame.** Matroska read a cluster at
  once, so ready() waited for all of it: some megabytes, seconds at a
  slow speed, the percent of the wait standing still until it came and
  went on at once. A cluster is read element by element now, each block
  as its bytes come, as a stream demuxer reads; a cluster of unknown
  size (a live one's) ends at the next top-level element.
- **The reader is where it was asked to be**: a read asked of a block not
  here (has()) puts the reader there, so that the cache reads ahead of,
  and keeps, what it reads next: opening read the cues at the film's end,
  and the transfer from its start counted as behind them.
- **A connection that breaks** (curl's PARTIAL_FILE, RECV_ERROR, a timeout,
  nothing got) is gone on from the block it filled, as ffmpeg's reconnect
  does, 3 times in a row at most (0.5, 1 and 2 s apart, counted again once
  bytes come), before what failed is told.
- **Trap: a film whose cues follow its clusters** (most muxers write them
  last) reads its end before it plays: the cache's transfer goes there
  and back. A film smaller than a block waits for all of it.

## MP4 over HTTP (v1.50)
- **An MP4 or MOV over HTTP is read in PHP** (`Media\Mp4`), as FFmpeg's
  mov demuxer and so mpv and IINA read it: AVFoundation's reader takes
  only a file, and AVPlayer's own loading has neither mpv's cache nor its
  pause for it. `Player` tells the two kinds of film apart by their first
  bytes (EBML's magic, or the type of an ISO box: ftyp, moov, mdat, free,
  skip, wide, pnot); a local MP4 is AVFoundation's still.
- **The movie box is where it is**: at the start (a "fast start" film) or
  after the samples (most cameras and muxers); the top-level boxes are
  walked by their sizes, so a film whose moov is last reads its end
  before it plays, as a Matroska film whose cues are last does.
- **The sample table is packed**: the samples' offsets, sizes, times and
  durations are each one packed string (`P`, `V`, `q`, `V`), built in one
  pass over stsz, stco/co64, stsc, stts and ctts, and the order the
  samples are stored in (all tracks, by offset) another: an hour of film,
  241,441 samples, opens in 0.36 s at an 18.5 MB peak, where a PHP array
  of a sample each took ten times that.
- **Codecs as Matroska names them**: the sample entry's four characters
  map to Matroska's codec ids and its configuration box to what
  CodecPrivate holds (avcC, hvcC, av1C, vpcC whole; esds's
  AudioSpecificConfig, its object types 0x69 and 0x6B MP3; dOps rebuilt
  as an OpusHead; dfLa as `fLaC` and its blocks; tx3g as `S_TEXT/TX3G`),
  so the decoders and the subtitle reader take them as they take
  Matroska's.
- **The edit list shifts the times** (its first entry's media time, as
  FFmpeg applies it): AAC's priming, a B-frame film's composition delay;
  an empty first entry delays the track.
- **Chapters**: a QuickTime chapter track (`tref/chap`, its text samples
  the titles) or Nero's `chpl` in udta, as FFmpeg reads them.
- **Trap: App::later before the runtime.** `App::later` and `after`
  defined their target class through ObjC as if `App::run` had booted
  it; a transfer started before it (`tests/http_bytes_test.php` run
  alone, a tool with no window) called them from curl's timer callback:
  "must not be accessed before initialization", fatal from an FFI
  callback. `App::later` boots Foundation itself, as the natives do.
- Checked packet for packet against ffprobe (time, size, keyframe) on the
  test films and an hour-long one; `clip-subs.mp4` has an empty tx3g
  sample ffprobe drops, which shows nothing.

## MPEG-TS and HLS (v1.51)
- **HLS is read in PHP** (`Media\Hls`, `HlsStream`), as FFmpeg's hls
  demuxer and so mpv and IINA read it; AVPlayer plays HLS but with no
  cache of mpv's, no pause for it and none of the player's own pipeline
  (subtitles, steps, the A-B loop), so the segments go through the
  demuxers the rest does: MPEG-TS (`Media\Ts`), fragmented MP4
  (`Media\Fragment`, of the init segment's `Mp4`) or packed audio
  (`Media\PackedAudio`: ADTS, AC-3, E-AC-3 or MP3 frames after an ID3
  tag whose PRIV frame com.apple.streaming.transportStreamTimestamp is
  the first's PTS; Apple's examples' AC-3 renditions), told apart by a
  segment's first bytes as FFmpeg probes them. `Player` takes a URL
  whose path ends .m3u8 or .m3u (or whose first bytes are #EXTM3U) as HLS.
- **The variant of the highest bandwidth** (mpv's hls-bitrate=max); its
  audio group's renditions with playlists of their own are audio tracks
  (EXT-X-MEDIA's LANGUAGE, NAME, DEFAULT), each probed at the start as
  FFmpeg probes them, only the one played downloaded: `Source::choose`,
  which `Player` calls as it opens and as the audio track changes (a
  file's sources read all their tracks anyway).
- **Segments download one after the other, ahead**: each stream's next
  starts once the one before is done, while what the streams hold ahead
  of where they read is under 90% of IINA's 150 MiB (mpv's demuxer cache);
  `Media\Download` keeps a segment in native memory as `HttpBytes` keeps a
  film, read as it comes (a segment plays as its first bytes come),
  AES-128 decrypted as it comes (CommonCrypto, libcrypto off macOS, by
  FFI: `Native\Aes`), its last block kept back for PKCS#7's padding.
  The IV is the tag's, else the segment's sequence number (RFC 8216).
- **The times are lined up on the playlist's**: each stream's own (a
  TS's PTS, an fMP4's tfdt) less what the earliest frame of the first
  segment read was ahead of the segment's start, for each discontinuity
  sequence (the streams of one share their clock, RFC 8216 3), so that a
  film starts at 0 as FFmpeg's start_time has it. A discontinuity met as
  it plays goes on from where the frames given end: the segments before
  are often longer than their EXTINF (a test's, 31 ms), and from the
  playlist's start the next frames would come before the last.
- **Live**: a playlist of no EXT-X-ENDLIST is read again every target
  duration, half of it when nothing was added (FFmpeg's); it starts 3
  segments from its end (live_start_index -3) at 0, has no duration, and
  a seek goes no further back than where it started.
- **Trap: a segment's frames are not in the order of their times.** A
  video frame of a TS is held until the next one's decode time says its
  duration, and B-frames come in decode order: within a stream the times
  go back and forth, and `Hls::next` orders only between the streams
  (the earliest next frame of each), which is all the renderers need.
- **MPEG-TS in PHP** (`Media\Ts`), a file's too (.ts, .m2ts, .mts,
  which AVFoundation does not read): PAT and PMT (one packet each, as
  muxers write them), PES packets gathered by PID, H.264's and HEVC's
  Annex B made lengths, their SPS, PPS (and VPS) an avcC or hvcC record,
  the size from the SPS (`Media\Elementary`); AAC's ADTS frames a packet
  each, their AudioSpecificConfig of the header; AC-3, E-AC-3 and MP3 a
  frame a packet. A file seeks by a binary search of its PES times, back
  to a random access point (or an IDR), as FFmpeg's generic seek does;
  its duration is its last PTS less its first. Checked packet for packet
  against ffprobe (time, duration, keyframe) on H.264, HEVC, AAC, AC-3,
  E-AC-3 and MP3 streams and the HLS fixtures.
- **Trap: a rendition's URI is the master playlist's.** Resolved from the
  variant's playlist (it was the Download at hand), Apple's examples'
  a1/prog_index.m3u8 became v9/a1/prog_index.m3u8, beside the variant in
  its folder: HTTP 401. The master's renditions are made absolute as it
  is read; the test server serves folders now, as one did not see it.
- **Trap: a PES is no frame.** A video PES was taken as an access unit,
  as FFmpeg's muxer writes them; Apple's segmenter splits a frame of
  1080p over several, the rest of no PTS, and those were dropped (a
  frame cut short) or, of no start code, made empty frames, which
  CoreMedia's CMBlockBufferCreateWithMemoryBlock refuses. The stream's
  bytes are made NAL units and access units by where a picture starts
  (AUD, SPS, PPS, SEI, a picture's first slice) as FFmpeg's h264 and hevc
  parsers do, each timed by the first PES that started in it (a PES's
  4-byte start code's zero counted as its start); one of none goes on
  from the frame before by a frame (wrong for B-frames, as two frames in
  a PES are rare). `tests/ts_test.php` splits and joins clip.ts's PES.
- **The first segments are probed only as far as a frame of each track**
  (a 1080p segment is megabytes); all the streams' first segments start
  downloading before any is probed, and the renditions' playlists with
  the variant's.
- **Trap: an arrow function holds what it captured as it was.** The
  probe's "a frame of each track yet?" was an fn() over $first, which it
  had captured empty: it never held, and the probe read the whole first
  segment (Apple's example: 5.35 s of its 9 s to open, 6 MB). The test
  sends a segment at 8 kB/s and wants it open in under 2 s.
- **Trap: nothing thrown from a transfer's end.** A segment's Download is
  driven by the run loop as HttpBytes is; its end (its finished callback)
  starts the next from the loop's callback, where nothing may throw: what
  fails there is kept and thrown by the next read (`HlsStream::peek`).

## yt-dlp, two sources, AV1 in software (v1.52)
- **A URL that opens as no film is read by yt-dlp** (`Media\YtDlp`), as
  mpv's ytdl_hook does on load failure for IINA: `yt-dlp --no-warnings -J
  --flat-playlist --sub-format ass/srt/vtt/best -- URL`, its default
  format (bestvideo+bestaudio/best), its JSON read: the formats' URLs and
  their http_headers (sent with every request: `HttpBytes`, `Download`,
  `Hls` take headers), the title (`Player::title`, the title bar's), the
  chapters, the subtitles (not the automatic captions; each a track,
  downloaded once it is chosen), a playlist's entries (`Player::playlist`,
  the sidebar's, titled: `Playlist::title`; each entry read by yt-dlp as
  it plays, from the one a watch?v=…&list=… URL names). The program is
  `YtDlp::$path`, else the first yt-dlp (or youtube-dl) in PATH,
  /opt/homebrew/bin or /usr/local/bin: an app the Finder opens has only
  the system's PATH. What the direct open said and what yt-dlp said are
  told together when both fail.
- **Trap: YouTube sends a whole film's request at the speed it plays.**
  A request from a place to the end (Range: N-) came at the film's rate,
  a 4K AV1's 8 MB in 3 s and then a stall; a seek waited on it for ever.
  yt-dlp reads YouTube in requests of 10 MB (its formats'
  downloader_options.http_chunk_size), which come as fast as the network
  goes: `HttpBytes` takes that size (whole blocks), one request after the
  other as the cache reads ahead. A transfer under a byte a second for
  20 s now ends (curl's low speed limit) and goes on from where it was.
- **Two sources as one** (`Media\Merged`): yt-dlp's video and audio
  formats are two films (DASH's MP4 and M4A, WebM, or HLS), each read and
  cached apart, their tracks together (the second's numbered from 1000),
  their frames given in the order of their times, a seek of both, as mpv
  plays a video with an audio-file.
- **Fragmented MP4 files** (DASH's, YouTube's): `Mp4` reads the movie
  fragments after the movie box (`Fragment` from a place of the file),
  seeks by the segment index (sidx), or, of none, by the fragments walked
  (their video's tfdt), and takes the duration from mehd, the index, or
  the last fragment's end.
- **Trap: a sidx's SAP is no keyframe.** FFmpeg marks every subsegment
  as starting with a SAP, those its -frag_duration cut between keyframes
  too: a seek to 1.9 s of clip-dash.mp4 landed on 1.583's P frame. The
  candidate's own first video sample flags (trun's, tfhd's, trex's) are
  looked at, and the one before taken where it is no sync sample.
- **AV1 in software** (`Native\Dav1d`, `Native\SoftVideo`), as mpv
  decodes what the system does not: libdav1d by FFI where VideoToolbox
  has no AV1 (before M3), or where `Player::$hardwareDecoding` is off
  (IINA's "Enable hardware decoder", read as a film opens). Each picture
  is made an NV12 CVPixelBuffer of IOSurfaces from a pool (luma copied a
  plane or a row at a time, chroma interleaved by vImage), its colors the
  sequence header's (H.273's matrix, primaries, transfer; 709 where it
  says none), its range '420v' or '420f', and a sample buffer at the
  picture's time the display layer shows; snapshots are
  the layer's as ever. Thumbnails decode by a dav1d of their own, scaled
  by vImage. `bin/myphp build` copies Homebrew's libdav1d.7.dylib into
  Contents/Resources of an app that plays video (as the plugins'
  libraries); the app finds it there, else in Homebrew's lib. Only 8-bit
  4:2:0 decodes yet (10-bit throws, said).
- **Trap: dav1d drains when asked twice.** `dav1d_get_picture` with
  nothing sent since the last call drains (waits on its frame threads, as
  at the end); mid-stream, a packet still queued in it (EAGAIN), that wait
  never ends. As FFmpeg's libdav1d.c: a picture is taken once a packet
  sent, and a refused packet is sent again before each take (a send, even
  refused, ends the drain); the loop that drains is only the end's
  (`Renderers::pump`).
- **Trap: a paused player has no tick.** The decoder full, its pictures
  were taken on the player's ticks; paused after a seek, there were none,
  and the layer showed the frame of before for every seek (the same
  snapshot at 0.5, 1 and 1.5 s, a mean error of 28 against the
  hardware's). `Renderers::ready` takes them then and there
  (`SoftVideo::unclog`), the main thread waiting on dav1d as on
  VideoToolbox. `tests/dav1d_test.php` checks every frame bit for bit
  against FFmpeg's libdav1d (framemd5).
- **The hardware's AV1, paused, sometimes shows a frame on the way.** A
  seek to 1 s of clip-av1.mkv on M3's decoder showed 0.375 s's frame now
  and then (one run in three; the frames before the target are enqueued
  marked DoNotDisplay), where the software's showed 1 s's every time. The
  test compares the software's frames with themselves (the same at 1 s
  from anywhere, another at 1.5 s) and the thumbnails with the
  hardware's; why the display layer shows a hidden frame of VideoToolbox's
  AV1 is open (H.264 and HEVC show none).
- **Fibers' waits are looked at every 50 ms** (`CurlLoop::waitUntil`):
  they were only as transfers moved, and a wait for a child process's end
  (yt-dlp's) would never have been. A condition that throws resumes the
  fiber, which throws it itself, not the loop's callback.
- **A fragmented MP4's seek never waits** (`Mp4::seek` keeps the time,
  `sought()` finds its fragment as `ready()`/`next()` go on, each read
  `has()`-gated, `Fragment::first` false while its moof is not here). It
  read the moofs it looked at, waiting: on the main thread outside a fiber
  that wait ran the run loop, which drew the window again, whose seek bar,
  dragged, sought again inside it, nested a level a frame: the UI froze
  dragging YouTube's seek bar. Only the opening waits (the duration, the
  fragments walked).
- **A web page's formats open together** (`Player::together`): its
  video's and audio's formats open together, each in a fiber
  of its own whose waits are the run loop's (a fiber started in the app's
  fiber suspends to it; the loop resumes it): one after the other, each
  first response and its index read took 18 s. The wait for them all is
  a closure taking `$done` by reference: an arrow function's copy of it,
  empty, never filled, and the film never opened (the CLI, its jobs run
  to their end in turn, never saw it). yt-dlp's own run (39 s
  of a slow network, its requests to the site) and the 4K the default
  format picks are as IINA's.
- **A film of two readers has one cache** (`Media\CacheBudget`, which
  Merged makes its readers share): yt-dlp's video and audio, each an
  HttpBytes (or an Hls), had 150 MiB each, 300 MiB in all, where IINA's
  is the whole film's (mpv's demuxer cache, of all its streams). What
  they hold ahead is counted together (each reads ahead while all of it
  is under half, stops at 90%), past it the least recently read of all
  go (one clock of reads), and a read of one resumes the others, whose
  transfer may have stopped for want of room.
- **The buffering indicator counts from the keyframe a seek decodes
  from** (`Player::bufferingPercent`): it counted the seconds given past
  the clock, which waits at the target, and a seek reads from the keyframe
  before it (seconds of 4K AV1 over the network): 0% all the while, then
  done. It counts what was read since the seek's first packet (or since
  the clock began waiting, a stall as it plays) of what reaches
  CACHE_WAIT past the clock, as mpv's cache-buffering-state counts what is
  cached past what its decoders read.
- `MYPHP_VIDEO_LOG=1 myphp run -d macos examples/video` logs the player to the terminal
  (examples/video): what opened, its events, a frame drawn inside
  another, a frame over 0.1 s; with pcntl, every 3 s, where PHP is in a
  frame held up 3 s, and while a film opens, where each fiber waiting
  waits. No sampling by a flood of signals (SIGUSR1 every 10 ms): the
  app hung in its first seek with it (likely: a signal lands on any thread,
  dav1d's too, whose PHP handler there is not safe).
- **A seek while it plays holds the main thread some 45 ms** (measured,
  4K AV1 over the network): `AVSampleBufferAudioRenderer`'s flush waits
  for the audio it is rendering (the display layer's and dav1d's take no
  time). Stopping the synchronizer first only moves the wait there (30 ms
  of `setRate:0`, then 12 of the flush). Paused, it is nothing. Left as
  it is: once a seek, as the picture goes elsewhere anyway. (Off the main
  thread as of v1.63, its section.)
- **An arrow function copies what it reads as it is made** (AGENTS.md
  rule 12): `Player::together`'s wait read its `$done` empty for ever.
  Looked for across the code (each arrow function reading a variable
  its scope writes later): the widgets example's list key kept the steps
  as they were before a drag reordered them, the glass example's toolbar
  the checkboxes' state before their click; both take `$s` by reference
  now. The others read `$this`, objects, or values meant as they were.
  Windows's cookie calls broke it again (`App::wait(fn() => $done || …)`,
  each waiting out its 15 s; the test ran out of time and looked hung,
  which several rounds of CI went after the message loop for):
  `tests/arrow_capture_test.php` now reads every function's tokens and
  fails on an `App::wait` arrow function reading a variable a closure of
  the same function takes by reference.


## yt-dlp's order, YouTube's ads, secondary subtitles (v1.53)
- **YouTube's and Twitch's pages go to yt-dlp first** (`YtDlp::first`,
  mpv's ytdl_hook `include`, its on_load hook), others to it once they
  fail to open as a film (on_load_fail): opened as a film first, the
  page's response alone took 8 s over a slow network. v1.52 started
  yt-dlp beside every direct open instead (a process for every film over
  HTTP); mpv's order is back.
- **A video's formats are read once its ad is over** (`YtDlp::wait`,
  yt-dlp's `available_at`): YouTube's TV clients' URLs answer HTTP 403
  until the seconds of the ad before the video went by (its URL marked
  `epbp=1`); 206 twenty seconds later, for curl too. yt-dlp's downloader
  sleeps till then, mpv's ytdl_hook defers the load (`get_stream_delay`);
  the player waits so before it opens them (the indicator shows opening).
- **Secondary subtitles are mpv's** (`Player::setSecondarySubtitleTrack`,
  secondary-sid): a text track's lines as plain text (secondary-sub-ass-
  override strip), at the top as far from it as the first are from the
  foot (mpv's toptitle), their own delay and visibility (the sidebar's
  switch, quietly, and the Primary/Secondary segments over the delay).
  A track shows once: the first's refused as the secondary and the other
  way round, as mpv's "already selected"; image tracks are no secondary
  ones here (mpv draws them where they are, over the first). The wake for
  a cue's change takes the sooner of the two tracks', each by its delay.
- **A node's id is the reference implementation's: its parent's mixed with its place there**
  (`Context::add`, `mix`, `place`): with its kind for an unkeyed node, its
  key's hash for a keyed one (a key is its parent's, as the reference implementation's); the
  root's view and the overlays numbered apart, a
  list's row under its item's key. An unkeyed node's id was its place in
  the frame's build order (in a keyed container, its place in that): what
  came and went renumbered every node built after it, wherever it was.
  The subtitles' lines coming with each cue moved the sidebar's scroll
  (it jumped as the picture played), an open collapsible, a field's
  error or a search field's clear button renumbered what followed
  (`tests/ids_test.php`), and widgets keyed their own container to keep
  their keys apart (gone: the keys are their parent's). the reference implementation mixes by
  multiplying (splitmix64); PHP's integers turn to floats past 64 bits
  and a hash call a node cost some 4 ms a frame of 9 000, so `mix` takes
  shifts and exclusive ors (xorshift64 twice), the benchmark's build
  times as they were. `nextId` says the kind of the node it foresees
  (a buffer's input or text area). The token field keys its input
  `input`, as the reference implementation's: its chips before it, keyed, no longer took no
  place. The subtitles' overlays and the sidebars stay keyed, and
  `AVPlayerViewController::view()` keys its player by its state.


## The ad's countdown (v1.54)
- **The indicator counts the ad down** (`Player::__construct`'s
  `$waiting`, `AVPlayerViewController::$adOver`): opening a web page's video
  after an ad (`YtDlp::wait`), "Skipping ad… 13s", a frame each second,
  then IINA's "Opening stream…". IINA shows only that (mpv logs "Waiting
  N seconds for the stream to become available"): a wait of seconds
  with no word of why looked like a hang, the developer's ask.


## Vorbis, external audio and the equalizer in the video player (v1.55)
- **Vorbis is decoded by the app's own codec** (`Native\SoftAudio`,
  `Audio\Vorbis\Codec`): CoreAudio has none; mpv decodes it with
  FFmpeg's. The Ogg decoder of the sound API (the reference implementation's, jfreymuth's
  oggvorbis) was split: `Codec`, the three headers and each packet's
  frames (its blocks overlapped), and `Decoder`, Ogg's pages around it.
  A Matroska track's headers come Xiph-laced in CodecPrivate
  (`Codec::fromXiph`). Its frames go to the audio renderer as 32-bit float
  PCM, interleaved, in WAVE's order with a channel bitmap layout
  (`CoreMedia::pcmFormat`, `pcmSample`; Vorbis's order, section 4.3.9,
  put so: a 5.1's center is its second, WAVE's third), each packet at its
  time (a Matroska Vorbis block's time is that of the first frame it
  completes), the first after a start or a seek completing none. In PHP
  it decodes 12 times as fast as it plays (28 with the JIT) of 48 kHz
  stereo here: libvorbis (and libogg, bundled with their load paths
  rewritten) was weighed and left, the developer's choice. The frames
  match the Ogg decoder's of the same stream (`tests/soft_audio_test.php`).
- **An external audio file plays beside the film** (`Player::loadAudio`,
  IINA's Load External Audio, mpv's audio-add): the film's source is
  wrapped in a `Merged` (alone, its tracks the very objects the player
  chose, the cues' keys theirs), the file's audio tracks added to it
  (`Merged::add`, numbered k thousand on, named after the file where
  they have no name), the first chosen and played from where the film
  is (`setAudioTrack`'s seek, which seeks every source). A URL's reader
  joins the film's cache; a local film then waits for the network too.
- **The equalizer is on only while a band has a gain**
  (`Player::setEqualizer`, `Native\Equalizer`, `Native\AudioDecoder`):
  Flat, the audio goes to the renderer as it always did, the system
  decoding it; otherwise each packet is decoded here, the system's
  codecs by AudioConverter (a Matroska track's format description, or
  the sample buffers' of AVFoundation's reader, their packet
  descriptions with them; Vorbis by SoftAudio), filtered and given as
  float PCM in the order the converter's output layout says. The filter
  is IINA's for mpv, FFmpeg's `equalizer=f=…:t=h:width=f/1.224744871:g=…`
  a band (af_biquads.c's peaking biquad: A = 10^(g/40), alpha = sin(w0) /
  2Q), the bands of a gain in a cascade by vDSP_biquad over each channel
  strided through the interleaved frames, its delay lines kept from one
  buffer to the next and cleared at a seek; a band past half the rate is
  none (FFmpeg bypasses it). Turning it on, off or changing a gain feeds
  the sound again from where it is (`go`), so a slider sets its gain as
  it is let go (the arrows at once). The converter's input callback is
  held in a struct (an FFI callback passed per call would be made anew
  each). IINA's presets and its Manual are in the pop-up; its saved
  profiles (save, rename, remove) are not yet. A file's AAC priming
  (AVFoundation's trim attachments) is not cut while it is on.
- **AudioConverter takes an AAC's cookie as an ES descriptor**: a
  Matroska track's CodecPrivate is the bare AudioSpecificConfig, which
  the format description (and the audio renderer) take, but the
  converter refused ('!dat'); `AudioDecoder::esds` wraps it as FFmpeg's
  audiotoolboxdec does (AVFoundation's readers' cookies are one already).
  vDSP_biquad's state is in floats: its cascade is 2e-4 from the same in
  doubles over ten bands of a few dB (as FFmpeg's float filter is).
- **Left for later (IINA's)**: the equalizer's saved profiles; online
  subtitles, which need a provider and its API key (IINA's OpenSubtitles
  key is IINA's).

## The equalizer's profiles, the tracing JIT, the video log's watchdog (v1.56)
- **The equalizer's profiles are IINA's** (`Media\EqualizerProfiles`,
  SidebarAudioPane's pop-up): saving is Manual's alone (disabled
  otherwise), renaming and removing show only while a profile of the
  user's is chosen, the profiles after the presets past a separator; a
  slider moved makes it Manual. A name is asked by `Dialog::prompt` with
  IINA's check as it is typed: none, or a preset's or a profile's name,
  disables OK, the reason under the field (an NSControlTextDidChange
  observer, its block one for the process). Removing asks nothing and
  leaves the gains, Manual. A file that is not ten gains a name shows as
  the error, the pop-up of no profile.
- **The tracing JIT and `?->`**: under `myphp run`'s `opcache.jit=1255`,
  `Layout`'s `$n->followX?->scroll` once warned "Attempt to read property
  \"scroll\" on null" (a video opening, 12 s in, the frames hot), which
  `?->` cannot. It is a plain null check there now; the suite under the
  same JIT never showed it. A `?->` in a hot path that warns so is the
  JIT's, not the code's.
- **The video log's watchdog walks no stack of its own** (examples/video,
  `MYPHP_VIDEO_LOG`): it took `(new Exception)->getTraceAsString()` in
  its SIGALRM handler for a frame held up 3 s, and the app hung there
  (`sample`: MTKView draw, JIT code, pcntl_signal_dispatch,
  zend_fetch_debug_backtrace spinning), the equalizer's name prompt open
  over 3 s inside its frame, OK'd. It logs only that a frame is held up
  now; a hang's place is `sample`'s. The waiting fibers' traces stay
  (ReflectionFiber, of suspended fibers, never hung). Only `myphp run -d macos
  examples/video` had it; a dialog shown from a frame holds the frame, as
  `Dialog::open` from the audio tab always did.

## 10-bit AV1 in software, HDR colors, a menu button's focus (v1.57)
- **10-bit AV1 decodes in software** (`Native\SoftVideo::x420`): dav1d
  gives 16-bit samples, the 10 in the low bits; the display layer takes
  x420 ('x420', 'xf20' of the full range: VideoToolbox's own of HEVC
  Main 10), the 10 in the high bits, the chroma interleaved. As WebKit's
  libvpx frames go (libyuv's CopyPlane_16 and MergeUVPlane_16 by 64),
  each plane is made floats 64 times as large (vImageConvert_16UToF),
  the chroma's interleaved (PlanarToChunkyF), and 16 bits again
  (FTo16U, of no scale): six vImage calls a picture, the floats kept for
  the next of its size. The colors are the sequence header's as of 8
  bits (BT.2020, PQ and HLG attached as they are said). Thumbnails take a
  quarter of each sample in 8 bits (`eightBits`) and the 8-bit way.
  Tests: each frame of clip-av1-10.mkv bit for bit as FFmpeg's libdav1d,
  and on macOS the pixel buffers bit for bit (NV12's too); its frame on
  screen and thumbnail as its 8-bit twin's (clip-av1-10-twin8.mkv, the
  same testsrc2 encoded at 8 bits). HDR on an HDR screen is the
  developer's to look at; an HDR film's thumbnails are not tone-mapped.
  `MYPHP_VIDEO_SOFTWARE=1 myphp run -d macos examples/video …` turns hardware decoding off
  in examples/video (`Player::$hardwareDecoding`), for a Mac of AV1's
  own decoder (M3 on) to decode it by libdav1d.
- **The format of a hardware-decoded film says the container's colors**
  (`Track::$colors`, internal: Matroska's Colour, an MP4's colr nclx;
  `CoreMedia::format`'s ColorPrimaries, TransferFunction, YCbCrMatrix,
  FullRangeVideo extensions, as AVFoundation's format of a colr says
  them). Without them an HDR Matroska AV1 (YouTube's, merged by yt-dlp)
  showed washed out on the M5's hardware decoder, PQ and BT.2020 taken
  for BT.709, while libdav1d's pixel buffers, the sequence header's
  colors attached, were right. A code of 2 (none said) is left to the
  decoder; a VP9's vpcC, made of its keyframe (which says no transfer),
  takes the container's codes too (YouTube's VP9.2 HDR). One mapping of
  H.273's codes to the constants' names serves both
  (`CoreMedia::colorNames`). The mastering display and content light
  levels (Matroska's MasteringMetadata, MaxCLL) are not passed yet.
- **Trap: the layer takes a fifth of a second of decoded pictures.**
  libdav1d's 1080p60 HDR (YouTube's) dropped frames all along in
  software, while dav1d decodes it at 994 frames a second and the x420
  pixel buffers take 1.2 ms a frame (a bench of the developer's M5): the
  display layer stops taking pixel buffers after a dozen or so (it takes
  seconds of compressed frames), and the player's tick, which tops it
  up, comes every quarter of a second. A tick of 0.02 s played it
  smoothly (an experiment, reverted). Now, while the layer takes no
  more of a software decoder's pictures, it is asked to say when it will
  (`requestMediaDataWhenReadyOnQueue:usingBlock:` on the main queue,
  AVFoundation's way to feed a renderer), and is given the video queued
  then (`Renderers::$videoWanted`, the player's `give('video')`); taking
  more with nothing queued, it stops asking until a tick reads more.
  One block for the process serves every player's renderers (a block
  made each time would live for the process); a flush or the
  renderers' end stops it.
- **A software decoder is not waited for.** A seek (each step of a
  slider dragged) held the main thread 0.12 to 0.5 s in software, against
  nothing with VideoToolbox: `SoftVideo::unclog` spun on
  `dav1d_get_picture` until dav1d's threads had decoded the frames from
  the keyframe to the target (hundreds of a 60-frame film, YouTube's
  keyframes seconds apart). It takes what is decoded now and says
  whether dav1d takes another packet; while it does not, the renderers
  look again every 4 ms (an NSTimer in the common modes, one for the
  process, stopping once no decoder is full), as mpv's decoder thread
  goes on while its window does. The end's drain still waits. The
  layer's readiness is asked once a look: asked twice (before taking
  dav1d's pictures and after), it turned ready between, on the layer's
  thread, and a packet went to a full dav1d (which throws).
- **dav1d's send waits too, so the software decoder gets slices.** Not
  waiting in `unclog` left 258 ms a seek of the main thread (a bench of
  the developer's: VideoToolbox's 73, reading the packets 1 to 10):
  `dav1d_send_data` submits the frame, and with its frame threads all at
  work, waits for the oldest. PHP has no thread to send from, so the
  packets go to a software decoder for 10 ms at a time
  (`Renderers::SLICE`, from `Player::give`'s `slice()`), then on at the
  next POLL, the window drawn between; the frames from the keyframe take
  as long as ever on the whole.
- **A menu button's press moves the focus as any press does** (the reference implementation's
  pointerDown): it took the focus itself, past `keepFocus`, so the
  player's equalizer pop-up, clicked, kept Space (its menu again) from
  the window's play and pause. The press goes through `pressAt` now,
  which leaves the focus inside what keeps it, then opens the menu.

## A slider dragged: the video in slices, seeks kept while one lands (v1.58)
- **All the video is given in slices** (`Renderers::SLICE`, v1.57's of
  the software decoder's): after a seek a hardware-decoded film took
  74 ms of the main thread as well (a bench of the developer's), most of
  it the sample buffers made here of the frames from the keyframe on and
  the audio renderer's flush (some 45 ms while it plays, as of v1.53).
  The video goes 10 ms at a time, the rest at the next poll; while the
  layer takes no more video, of either decoder, it is asked to say when
  it will (a paused player has no tick to give it the rest).
- **An exact seek while the last one lands is kept, the last of them
  made once it landed** (`Player::$pending`), as mpv's seeks while one
  decodes: a slider dragged asked one a frame of the window, each a
  flush and the frames from a keyframe again, none of which showed. A
  seek lands once the frames before its time were given to the video's
  renderer (`catchingUp`); the seek event and `time()` say the time
  kept at once. A keyframe seek (the arrow keys') and any other going
  elsewhere (a step, a track) go at once, dropping the one kept.
- **A slider's change is one of its value, as the reference implementation's**: the log showed
  each step of a drag seeking two or three times at once, the same time:
  `Context::slide` reported a change at each move of the pointer pressed
  on it, and at an arrow at an end, its value as it was. the reference implementation's
  sliderInput marks it changed only when its set() gives another value;
  `slide` now compares the value before and after its input (a test in
  primitives_test). Every other control already reported only a value
  of its own, or a click.

## An HDR film's mastering display and light levels (v1.59)
- **The system's tone mapping is told the film's HDR metadata**, as
  AVFoundation's formats of an MP4's mdcv and clli tell it, and mpv's
  frames carry it: the mastering display (SMPTE ST 2086's primaries,
  white point, largest and least luminance) and the light levels
  (MaxCLL, MaxFALL). `Track::$colors` (internal) holds a container's:
  Matroska's MasteringMetadata (floats, cd/m²) and MaxCLL, MaxFALL; an
  MP4's mdcv (green, blue, red in 0.00002, luminance in 0.0001 cd/m²)
  and clli. `CoreMedia::format` puts them in MasteringDisplayColorVolume
  and ContentLightLevelInfo (HEVC's SEI bytes, big-endian:
  `CoreMedia::masteringDisplay`, `contentLight`). In software, each
  pixel buffer is given its picture's own (AV1's metadata OBUs, dav1d's
  `mastering_display` and `content_light`, 0.16, 24.8 and 18.14 fixed
  point: `Dav1d::hdr`), else the container's, as CoreVideo's attachments
  of those keys, their CFData made once a film. Tests: SVT-AV1's
  metadata OBUs (clip-av1-hdr.mp4), a Matroska Colour and an MP4's
  boxes made in the test, the format's extensions on macOS.

## The quick settings' hardware decoding, online subtitles (v1.60)
- **Hardware decoding switches as it plays**, as IINA's quick setting
  (mpv's hwdec set while playing): `Player::setHardwareDecoding`
  (internal, the video tab's) tells the renderers (`setHardware`: the
  software decoders dropped, the next packet decoded the other way), the
  thumbnails' decoder goes, and the film seeks exactly to where it is,
  its frames from the keyframe decoded again. The choice is the player
  state's, of this film and the next (`AVPlayerViewController::$hardwareDecoding`,
  applied in `installPreparedItem` as the volume and the equalizer are). The switch
  says how the film decodes (`hardwareDecoding()`: H.264 and HEVC only
  on the system's here, AV1 without its decoder only in software) and
  moves only where both ways do (`decodingSwitchable`: AV1, libdav1d
  and the system's decoder, an M3 on); elsewhere it is fixed, "not
  supported yet" (IINA decodes all in software too, by FFmpeg). The
  sidebar's switches are switches to assistive technology now, labeled.

- **Online subtitles are IINA's of OpenSubtitles** (`Media\OpenSubtitles`,
  its REST API as IINA's OpenSubClient and OpenSub.Fetcher use it): the
  subtitles tab's Search Online (`AVPlayerViewController::searchOnlineSubtitles`,
  in a fiber, the requests on CurlLoop) says "Finding online subtitles…"
  until it ends, logs in with the settings' account first (once a
  process, its password the Keychain's; none stored, none), asks for the
  languages it has once a process (infos/languages), searches in the
  settings' preferred languages, else the system's, those it has
  (`languagesOf`: zh-cn of the simplified script, zh-tw of the
  traditional, pt-br, pt-pt; English where none, as IINA's), by the
  file's hash (`hash`: its size and the 64-bit words of its first and
  last 64 KB; none of a stream or of a file of 128 KB or less) and its
  name (a stream's title), the parameters in the order of their names.
  None found, "No subtitles found"; one, it downloads at once; more, IINA's
  list over where the message is (a row each, a click choosing, Command
  more, a double click downloading it; CANCEL, DOWNLOAD). Downloading is
  the download method's link, then its bytes, saved as "[index]name" in
  the temporary folder and loaded (`loadSubtitles`), "Subtitle
  downloaded" and their names told; the downloads spent (406, remaining
  -1) say IINA's limit and when to try again.
- **The film is looked up on TMDB first, as agc_player does it** (the
  developer's player): the file's name is read as agc_player's MetaVideo
  reads it (`Media\MetaVideo`, its Flutter client's parser, MoviePilot's
  before it: the name up to the year, resolution, source or codec, the
  Chinese one before the English, a show's season and episode, a
  `{tmdb-123}` in the name or its folder's; a name of only a number, or
  of 第3集, is the folder's, its 第二季 the season). TMDB's first result
  of the name (the Chinese, then the English) and year (`Media\Tmdb`,
  search/movie or search/tv; a show of none that year asked of any) is
  the id OpenSubtitles is asked by (`searchTmdb`: tmdb_id of a film,
  parent_tmdb_id, season_number and episode_number of a show's episode).
  No id, or no subtitles of it, and the search is IINA's, by hash and
  name. What fails on TMDB is told as OpenSubtitles' failures are. The
  parser's slips are fixed where they gave a wrong answer: the episode of
  `01.mkv` and of `Name - 12` was always 1 (the whole match of a file's
  name read as its number), the "1" of DDP5.1 before the extension made
  a film a show's episode 1, and the words it strips were of one case
  only where MoviePilot's are of none (the "Season" of
  Game.of.Thrones.Season.8 stayed in the name). The requests of both go
  through `Media\Https` (the User-Agent "MyPHP", HTTPS only).
- **The key is myphp's, in its source, reversed, as IINA's**
  (`OpenSubtitles::KEY`, the developer's): an app built has it, where
  anyone can read it out of the bundle, as of any client (IINA keeps its
  own reversed in OpenSubClient); reversed, a search of the source for
  keys does not find it. `AVPlayerViewController::$openSubtitlesKey` gives an
  app's own (null: myphp's; '': none, the button disabled). The
  User-Agent is "MyPHP" (IINA's "IINA v<version>"). TMDB's key is the
  developer's too, kept so (`Tmdb::KEY`).
- **The settings are IINA's Subtitles pane's the player has**
  (`Context::mediaPlayerSettings`, the app's settings window's;
  `Media\SubtitleSettings`, subtitle-settings.json in the user data):
  Online Subtitles' OpenSubtitles account ("Not logged in" or "Logged in
  as", Login asking a name and password, `Dialog::login`, IINA's
  quickUsernamePasswordPanel, the account tried then kept, its password
  in the Keychain by Secrets; a failure IINA's alert; Logout forgets it,
  the password too, and ends the session), and Other's preferred
  languages, a token each (IINA's ISO 639-2 token field; here the codes
  `languagesOf` takes, as zh-Hans or en), the system's where none.
  examples/video opens them from Settings… (Cmd+,).
- **The wheel over the list of subtitles found scrolls it.** The
  picture takes the wheel for the volume (its handleInput, given the
  events before the frame's hit test), so a list over it lets the wheel
  through as a sidebar does: the list's box of the last frame
  (`DesktopPlayerWindow::over`) is where the picture leaves the wheel alone.
- **Trap: the size of a file PHP looked at before is its stat cache's.**
  `OpenSubtitles::hash` read a file rewritten in the test at its old
  size; it clears the cache of the path first (a film still being
  written, too).

## The player's settings window, its General page, the welcome and history windows (v1.61)
- **The settings window is IINA's new one** (SettingsWindow and its
  SettingsPage*, `UI\MediaPlayerSettings` drawing what
  `UI\MediaPlayerSettingsPages` describes): a sidebar of the pages under a
  capsule search field, the page chosen in the accent while the window
  has the focus, its sections under it with IINA's line and dot; the
  page's sections of cards, a row a setting (its symbol, label,
  description, its control centered on its first line), the rows under a
  switch enabled while it is on, those under a disclosure shown at a
  click. The search finds a row whose words hold every word typed, a row
  under another with it, by page; a click goes to the row and rings it.
  The strings are IINA's (settings.* to settings…, its other keys to
  iina…, for en, zh-Hans and zh-Hant), added by a script from its
  .strings, its VerbatimStrings and two of its xibs' (the welcome's
  buttons, the screenshot preview's).
- **The settings are IINA's preferences** (`Media\PlayerSettings`, by
  IINA's keys and raw values, of their types; settings.json in the user
  data, written through a temporary file, `onChange` told). General's
  apply where the player is: pause or full screen as a film opens, the
  pauses when minimized, inactive, entering or leaving full screen and
  as the Mac sleeps (`Runtime::$windowListeners`, `Power::onSuspend`),
  keep the window open at the end (else it closes, IINA's), legacy full
  screen (a borderless frame over the screen, the Dock and menu bar
  hidden) and black out the other screens, the screen saver kept off as
  it plays (the display awake, `Awake::setDisplay`; for audio, where
  asked, only the system's sleep held off, IINA's SleepPreventer), resume
  where a film was left, the history and Open Recent, the folder's
  films added to the playlist, the next played, the repeat of a film
  opened by hand, the screenshots' folder, format (those of IINA's
  ImageIO writes here, `Media\Screenshot`), clipboard
  and preview (IINA's, with DELETE, EDIT and REVEAL). The app-wide ones
  are the app's: examples/video opens a window a film or the one in
  front, as IINA's PlayerCore.openURLs, gathers the Finder's files for
  0.2 s, shows the welcome window or the open panel at launch, quits
  after the last window only where asked, and has File > Open Recent
  and Playback History.
- **The welcome and playback history windows are IINA's**
  (`Context::mediaPlayerWelcome`, `Context::mediaPlayerHistory`,
  `Media\PlaybackHistory`: history.json in the user data, a film once,
  the latest first): the welcome's film to resume over the recent
  documents (Up, Down, Return); the history's groups by day or folder
  (a URL's by its host), Expand All and Collapse All, Clear, a search in
  the names or paths, multiple choice, Return and Command-Return, Delete,
  IINA's menu and alerts.
- **A settings page's title bar frosts the page under it, as macOS 26's
  hard scroll edge** (Plugins\Glass\ScrollEdge): a system material
  (`systemMaterial`) shows what the window draws under it but punches a
  hole through myphp's own content, so the page's rows under the bar did
  not show at all.
- **Trap: the section a click in the index scrolls to was not the one
  marked.** IINA's rule (the first section crossing a band a third of the
  way down, 40 high) marked the one before: its end was still in the
  band. The section marked is the last begun by the band's bottom, and
  the one clicked stays marked until the page is scrolled again (a page
  that ends before the section reaches the band marked its last).
- **Trap: window asks made between frames were lost.** The runtime's
  asks start empty with each frame; `AVPlayerViewController` keeps those of an
  event (a film opened by the Finder, its end) and asks them as it
  attaches in the next frame.
- **Trap: a test's arrow function holds a copy.** `fn(Context $c) =>
  …(function () use (&$opened) …)` binds the inner reference to the
  arrow function's copy of `$opened`: the test saw nothing opened. The
  view is a `function () use (&$opened)`, as for any closure run later.
- **Trap: a node of a border and a color painted it opaque**; a row of a
  fill's alpha borders itself with `borderWidth` and `borderColor`.
- The tests' user data is a temporary folder (tests/run.php), not the
  user's: the player's settings, history and positions start from none.
- Fixed: the playlist's Add Files and the settings' folder button named
  options OpenDialogOptions has not (multiSelections, properties).

## The player's settings pages, music mode, the log, key bindings, Live Text (v1.62)
- **The settings window's pages are IINA's whole**: UI (the theme, the
  OSC's layouts with their own figures, the toolbar's sheet of dragged
  buttons, the window's initial size and place as mpv's geometry, its
  resizing, the OSD, thumbnails, picture in picture, animations), Video
  (decoding threads, hardware decoding, Live Text, HDR), Audio (the
  output device, initial and maximum volume, ReplayGain, gapless audio,
  the preferred languages), Subtitles (auto load, ASS's override level,
  text subtitles' style and place, online subtitles, languages,
  encoding), Network (the cache, its throbbers, User-Agent, proxy,
  yt-dlp), Control (pinch, Force Touch, the clicks, the wheel, the seek
  type and sensitivities), Key Bindings, Advanced (the log) and
  Utilities. Each applies where the player is: most as it plays, those
  of opening a film (Player's statics, CacheBudget's, HttpBytes', YtDlp's,
  Subtitles' encoding) as the next opens.
- **Music mode** (`UI\MediaPlayerMusic`, IINA's mini player in the same
  window, its compact size asked of the window): the album art, the
  tags (Matroska's Tags, AVAsset's common metadata), the controls, the
  playlist under it; automatic for audio as the settings say.
- **The volume past 100% and ReplayGain are a gain in PHP**
  (`Renderers::setGain`, vDSP's vsmul on the float PCM): the sound given
  again from where it plays when the gain changes, as the equalizer.
  ReplayGain's tags are Matroska's (track's, then segment's) and
  AVAsset's (ID3's TXXX, iTunes's), mpv's sums (preamp, peak clipping,
  fallback).
- **Text subtitles are ASS lines of the settings' style**
  (`UI\MediaPlayerSubtitleStyle`: a Default style on a plane 720 high,
  mpv's scaled pixels), so SRT and VTT are drawn by v1.44's ASS renderer;
  ASS tracks forced to it (force), stripped to text (strip) or scaled by
  sub-scale (scale). The margins go into the black bars where asked
  (sub-use-margins): the box from the window's edges, the scale the
  picture's. sub-pos moves the bottom lines by its part of the height.
- **Subtitle files are found as IINA's AutoFileMatcher finds them**
  (`Media\SubtitleMatcher`: FileGroup's series by common beginnings, a
  series' subtitle of the same number, those containing the film's name,
  priority words, search paths, the unmatched by edit distance); a file
  that does not read is passed over (IINA's suppressError).
- **The app's log is `MyPHP\Logger`** (the developer's choice over a log
  of the player's own): verbose to error, subsystems ("app", the
  player's "player0", "fmatcher", "ytdl", "keybindings", "livetext"),
  kept for `Context::logViewer` (IINA's Log Viewer: follow, level,
  subsystems, save, filter, copy), to a file of the session where
  `logToFile`. Its level and printing by default as the app's kind
  (`App::isDev`): a development app (`php app.php`, `myphp dev`, `myphp
  build -debug`) from debug on, printed to the standard error; a
  `myphp build` one warnings and errors only, printed nowhere (kept for
  the viewer, and the file where it is on). The player's Advanced
  settings set its level only while they are on, as theirs hold it, and
  its file. The framework's own reports went over to it from
  `error_log` (documents, windows' states, the clipboard, the scheme's
  failures, audio, updates, duplicate keys, MYPHP_FRAME_STATS); the
  test runner turns printing off. Not a log, and so not the Logger's:
  what the pseudo-terminal's child (Plugins/Terminal/Pty/spawn.php) says
  on the terminal before it becomes the program, the user's to read
  there.
- **Key bindings are IINA's input.conf sets** (`UI\MediaPlayerKeys`:
  IINA's five in src/UI/keybindings, the user's in input_conf of the user
  data; a key pressed named as mpv names it from charactersIgnoringModifiers,
  Runtime's takeKeys after the shortcuts) carried out by
  `UI\MediaPlayerCommands` (mpv's seek, set, add, cycle, cycle-values,
  multiply of the properties the player has, IINA's commands). The page
  edits the user's sets; its key mapping alert records a key and builds
  an action as IINA's NSRuleEditor does (`UI\MediaPlayerKeyRecord`).
- **The mouse and trackpad as IINA's**: the middle button, a pinch
  (magnifyWithEvent:) and a Force Touch (pressureChangeWithEvent:'s
  stage 2) reach `Context::middleClicked`, `magnified` and `forceClicked`
  (internal); a single click waits the system's double-click interval
  where a double click does something; acceptsFirstMouse: is the view's
  as the settings say (Window's firstMouse ask).
- **Live Text reads the frame off the main thread** (`Native\TextRecognizer`:
  VNRecognizeTextRequest performed by an NSInvocationOperation on its
  own queue, no PHP on that thread; polled each tenth of a second); its
  words, their boxes of the picture, chosen by a drag
  (`UI\MediaPlayerLiveText`, through the picture's input), copied.
- **Trap: `setAudioOutputDeviceUniqueID:` takes no nil**: it throws
  NSInvalidArgumentException and PHP aborts. A renderer never set is left
  to follow the default; set back to the default, it is given the
  default output's UID (`AudioDevices::defaultOutput`).
- **Trap: CALayer's dynamic ranges have no k**: `CADynamicRangeAutomatic`
  and `CADynamicRangeStandard` (macOS 15); FFI's cdef of a symbol the
  library lacks throws at the cdef.
- **Trap: ICU reads "'{''{'" as {'{**: '' inside a quote is an
  apostrophe, so the strings generator quotes a run of braces whole
  ("'{{'"), as IINA's Mustache templates of key bindings have.
- **Trap: "glob(" in any source, a comment's too, fails static_app's
  test**; a static app's phar has no glob, so folders are listed.
- **Trap: in testdata, IINA's matching gives clip.mkv every "clip…"
  subtitle** (the first film, by name, takes those containing its name):
  the player's tests turn Player::$autoLoad off, and test it in a folder
  of their own.
- Fixed: a player whose window closed itself in its own frame drew on
  (Window's frame stops once destroyed; Metal forgets the view's draws).

## A seek as it plays, off the main thread (v1.63)

- **The audio renderer's flush goes on a serial queue while the clock
  runs** (`Native\Renderers`): `AVSampleBufferAudioRenderer`'s flush
  waits some 45 ms for what it is rendering (v1.52), stopping the
  synchronizer first only moving the wait there. As mpv's play thread
  flushes its audio output, the flush and the synchronizer's
  `setRate:time:` after it go to an `NSOperationQueue` of one at a time,
  as NSInvocationOperations (no PHP on that thread; their arguments
  copied in by `setArgument:atIndex:`). Until the last is done no packet
  goes to either renderer (`ready()` false, the poll timer giving them
  after, the player's `videoWanted` giving the audio too), and the
  clock reads as the time it goes to. A change of the clock made
  meanwhile (a pause, buffering) goes on the queue too, in order. Paused,
  the flush takes no time and is made at once, as before. The renderers
  gone, what waits on the queue is done first. Measured (the developer's
  4K HDR AV1, .compare/seekbench.php, as it plays): a seek's main thread
  12 ms on the mean with the hardware decoder (74 before), 6 with
  libdav1d; a slider's 30 seeks 16 ms apart 8 ms in all, landing where
  the last went.

## ASS's drawings, 3D turns, shears, blurs and \kf (v1.64)

- **A drawing (\p) is a glyph of its box** (libass's OUTLINE_DRAWING):
  as wide and high as its points span (control points too), its
  contours at their own coordinates from the box's top left, not moved
  to it (a mask of the screen is `\an7\pos(0,0)` and its corners). Its
  masks are Core Graphics' (`Native\VectorMask`: filled non-zero, or
  filled and stroked twice the border wide for its outline and shadow),
  at the display's pixels, made white and tinted as drawn, so a color
  animated draws no mask again; an image, not the glyph atlas, as a
  4K screen's mask is larger than the atlas and an image's quad is
  scaled (a mask past 2040 pixels is made smaller and drawn larger).
  The B-spline (s, p, c) is uniform cubic, its segments Beziers.
- **\frx is the other way round from CSS's rotateX**: libass turns the
  top toward the viewer for a positive angle, CSS away; \fry is CSS's
  rotateY. libass applies \frz, \frx, \fry, then a perspective of
  20000 of the plane's units (`20000 * blur_scale_y`), around \org.
- **\fax is applied under \fscx and \fscy** (the row sheared, the
  line scaled around it): libass shears the scaled glyph by
  fax * scale_x / scale_y, which comes to the same; a row is sheared
  from its top left, as libass shears each line from its top.
- **\blur blurs the outline, not the glyphs, where there is one**
  (libass's ass_synth_blur over bm_o; the shadow a copy of it): the fill
  stays sharp. Its sigma is the tag's value of the plane's units times
  2 / sqrt(ln 256); \be's passes of [1 2 1] across and down are half a
  pixel's variance each, of the display's pixels, added to it. Glyph
  masks of a blur are the atlas's by an eighth of a point
  (`Native\Gaussian`, Accelerate's vImageConvolve_Planar8, three
  sigmas each way; the bitmap grown to hold it).
- **\t of no end time runs over the whole line** (libass: t2 of 0 is
  the event's duration): read as instant before.
- **\kf and \K sweep**: the syllable is drawn in the secondary color
  and the same text over it, of that syllable alone in the primary,
  cut at how far the time has swept across its glyphs (their leftmost
  to their rightmost, line after line, from the text laid out as the
  node lays it, `shapeRichText`).
- **A mask is part of a transform entry** (`DisplayList::setMask`,
  `Node::clipMask`): an entry is 16 floats now, its map and then where
  the mask lies in the window (its width below 0 inverted) and its
  image's slot (u plus 4096 times the page; no slot: the rect itself,
  its edges a pixel soft); the fragment shader multiplies what a quad
  paints by the mask's alpha where the fragment is (quad_paint under
  quad_fragment). Entries are keyed by the map and the mask, so a
  transform inside a mask gets an entry of both. One mask at a time (a
  mask inside another throws); the window's under-layer replays keep
  the mask they were noted under. Tests reading the transforms must use
  FLOATS_PER_TRANSFORM, not 8.
- **Runs apart are drawn as copies of the whole text, the others
  ghosts** (`Span::$ghost`: laid out, nothing of it painted): runs
  turned, scaled or sheared apart (assAlone, a pass each, as libass
  turns each glyph around \org), of outlines, shadows or blurs apart
  (assText, a node each over the first), \kf's primary, and with \fay
  each glyph (libass shears by the glyph's own x: glyphs slant, the
  line does not), each over a text laid out once. Ghosts paint no quad;
  a glyph of no alpha draws none either.
- **libass cuts the fill out of the outline** (ass_fix_outline) unless
  the fill and the secondary are opaque and the line not fading
  (FILL_IN_BORDER), and out of the shadow unless the fill shows
  (FILL_IN_SHADOW); a shadow of no outline shows only of a fill that
  shows (`MediaPlayerAssDrawing::rules`). A glyph's cut outline is a
  mask of its own (`Node::textCutOut`, CoreText drawing the glyph over
  the grown and blurred one in kCGBlendModeDestinationOut), a
  drawing's the same by VectorMask.
- **BorderStyle 3's box is per line of the runs' glyphs**, not the
  row's box (which was the wrap's width for a line that wraps), and
  blurs as a soft rect (`DisplayList::shadow`, its feather 1.64 sigmas).
- **\t of a \clip rectangle moves it** from the line's (the plane's
  without one), as libass; a drawing's clip does not move (libass's
  neither).
- **A run restyled keeps what it has** (`MediaPlayerSubtitleStyle::with`,
  by its fields' names): forcing the settings' style (sub-ass-override)
  and sub-scale had built runs anew of their first twenty fields, which
  would have dropped a drawing, its turns and its blur. The settings'
  Blur (sub-blur) is the style's Blur of text subtitles now.

## The atlases evict bitmap by bitmap (v1.64)

- **`UI\Atlas` keeps its free room** (shelves of heights in steps of
  four, each with the gaps its bitmaps left, gaps side by side joined; a
  bitmap goes into the lowest shelf of a gap wide enough no more than a
  quarter higher than it, else a new shelf below, else an empty shelf
  split to it; a shelf emptied joins the empty shelves beside it, the
  last gives its rows back). `add` returns null without room now, not an
  exception.
- **What a frame draws from is never evicted** (`Atlas::$frame`, set by
  its owner each frame; `get` and `mark` note a slot's frame): its quads
  may be in the frame's display list already. `evict` frees the bitmaps
  of the oldest frames, one at a time from the least recent (`$used` is
  kept in that order: a slot asked for again goes last), looking at the
  shelf each left, at most 64; else it empties the run of shelves high
  enough together whose newest bitmap is the oldest (a tall bitmap needs
  a shelf, which scattered gaps never make). Under pressure a bitmap
  takes a gap of any higher shelf before the atlas starts over. A
  bitmap freed has its pixels cleared, as its neighbors' edges sample
  them through their pixel apart. Measured (.compare/atlasbench.php,
  Linux, JIT): glyphs all held 0.04 ms a frame; text scrolling by, 30
  glyphs new a frame, 0.6 ms; 200 new a frame, 4.4 ms (less than
  CoreText takes to rasterize them); a working set of 8 to 160 pixels
  two thirds of the atlas still starts over now and then (no shelves
  pack it).
- **The text painter's lines keep their glyphs' places** (their packed
  quads' u and v): a line marks the slots it draws from once a frame
  (`Text::quads`), and an eviction drops the packed quads (not the
  shaping) of the lines that drew from a slot gone (`Text::$users`, by
  slot; swept with the lines), made again from the slots left. The atlas starts over only when one frame draws more than it
  holds (`Text::place`; the frame paints again, as before).
- **The image atlas evicts images, not pages**: past its MAX pages the
  pages are tried from the one drawn from least recently, each evicting
  its least recently drawn images; a page is emptied whole only when
  the frame draws from all of it.

## Memos: subtrees kept from frame to frame, the frame's hot spots (v1.65)

- **Where a frame's time goes** (`.compare/uibench.php`, the reference implementation's
  BenchmarkStressFrame scenes and three of a settings page of 40 cards
  still but for a clock, a field typed in or a hover; the headless
  window's fixed metrics, Linux, JIT; excimer's profile): building,
  laying out, committing (`Runtime::record`) and painting each take a
  quarter, all by the node, 2 to 6 µs each. the reference implementation's incremental layout
  compares a node's properties with last frame's to keep its measure: in
  PHP that is 2.2 µs a node (69 properties by hand; `get_object_vars`
  9 to 17 µs) against 2.5 µs of laying it out, and it keeps only the
  layout. So the work is skipped where the app says what a part is built
  from (`Context::memo`, below; `upstream-deviations.md`).
- **The hot spots made cheaper**: `Affine::bounds` of an affine map
  without its projective path (a translated column's every node);
  `Node::transformAt` returns at once without a pose or transform;
  `Runtime::record` asks `hovered` once a node, and only of what shows
  a cursor; `Layout::fixedMargins` made a closure each call. A
  translated column of 1000 rows, 44 → 37 ms.
- **`+=` on a typed property's array copies the array** (PHP's
  `zend_binary_assign_op_typed_prop` works the result apart, then
  assigns it): `$this->rects += $more` is O(all the rects), not O(more).
  Add entries one by one (`$this->$prop[$k] = $v`), or `array_push` to a
  list. Found as a memo's record given back cost a millisecond.
- **`Context::memo($key, $deps, $build)`**: $build builds one node,
  keyed by $key; a memo of the same $deps (`===`) built in the same
  context (the direction, disabled, the text style around it, the
  theme, scale, window size, a toolbar, form, list row…) is placed
  again, its nodes as they were (`Node::$memo` 2), unless something
  reaches it this frame (`RuntimeMemo::memoHit`):
  - the pointer: where it rests, where it was last frame, and every
    press, release, drag, wheel, pinch, within the room its nodes showed
    in last frame (2 points around);
  - keys, a command, text or an access action, when it holds the focus
    or its build read keys (`Runtime::shortcut`, `takeKeys`,
    `submitMods` note it);
  - the state its build reads outside its nodes changing anywhere (the
    focus, the ring, a press, a slider, a drag, a tip, a menu, a modal,
    the window's focus, full screen, the text selection…): every memo is
    built again that frame;
  - a scrolling or list state, or a field's or area's text, inside it
    moved (noted as it is recorded);
  - a pass after the first (an action changed state): built again, and
    not kept until a first pass builds it.
  A build that asked for frames (`animationFrame`, `after`) is built
  every frame. What a build changed in the runtime and the context is
  told from their properties before and after it (`memoAdds`): entries
  added are given back each time it is placed again (the clicks its
  toggle takes, steppers, local state); a build that changed a value or
  an entry it had is not kept.
- **Laid out as it was**: `Layout::measure` keeps a placed memo's
  measures; `arrange` at its size moves it (`Layout::move`, frags too);
  at another size it is forgotten and built again in another pass (its
  texts wrap at the new width).
- **Recorded as it was** (`memoRecordEnd`, `memoReplay`): what recording
  it added to the runtime's arrays is kept with its arguments (its place
  and size, the clip, the parent's world, page, inert, the focus); placed
  and recorded with the same, those entries are given back, the frame's
  order and paragraphs' indexes counted on from where it comes. A pose,
  a drag, a dialog, ghosts or a focus group inside (`$recordTaint`), or
  recording that changed a value, is recorded every frame.
- **Painted as it was** (`Painter::paint`, `memoPaintEnd`, `memoRepaint`):
  its quads are copied out of the display list (`DisplayList::copyOut`,
  `copyIn`) with what they drew from the atlases (`TextPainter::drawnSince`:
  a line's quads by their make, glyph and image slots by their place),
  kept when it is drawn upright, unmasked, without glass, holes, wide
  colors, native places, frames asked or a repaint; painted again at the
  same place, clip, opacity and theme while each of those is where it
  was (`drawnAgain`, which marks them drawn this frame).
- **Its nodes' context**: a memo's nodes are moved into a context of no
  tree (`RuntimeMemo::memoKeeper`), which holds the runtime: kept in the
  context of the frame they were built in, they held that frame's whole
  tree. `Runtime::detach` passes over a memo placed in the tree that
  replaces the one it lets go (`Node::$placed`).
- Measured (uibench, medians, a noisy machine): the settings page, about
  6 ms a frame built anew, as memos 1.3 ms (a hover), 1.6 ms (a clock
  ticking), 2.2 ms (a field typed in); build, layout, commit and paint
  each 3 to 10 times less.

## Metal draws only what changed (v1.66)

- **A frame the same as the last draws nothing** (`Native\FrameDamage`,
  the reference implementation's scene.Differ): `Metal::present` copies the frame's quads and
  transforms out of the display list as bytes and compares them with the
  last frame's from both ends (by halves, as bytes: 0.05 ms for 500
  quads); the same, with the same size, scale, clear color, glass and
  holes, it takes no drawable and presents nothing: the drawable shows
  the frame already.
- **Otherwise what changed is drawn into what the drawable holds**: the
  boxes of the quads that differ between the shared start and end (in
  pixels, within their clips, two around for their smoothed edges;
  where they drew and where they draw now; a box's second slot stands
  for its box), in at most eight rectangles apart from each other
  (`FrameDamage::add`, the reference implementation's addRect). A CAMetalLayer hands its
  drawables out in turn, so each is tracked by its texture's address
  (held while tracked, as the reference implementation's), with what changed since it was drawn
  (`take`, the reference implementation's gpu.Ages); a drawable new to the window is drawn whole.
  The pass loads it, each rectangle is cleared to the frame's color by
  an unblended quad of it (`$clearPipeline`, a point past it each way),
  and every draw is made once in each rectangle, scissored to it
  (`setScissorRects:count:`, by pointer). Past half the frame together
  it is drawn whole.
- **Drawn whole**: a frame with glass (it reads what is below it), with
  a canvas rendered or an image page uploaded (pixels the quads do not
  tell of), with a quad drawn through a transform or a mask changed
  (the entry it names), with other transforms, a new size (the
  drawables let go, `Metal::letGo`), or more than 768 quads changed
  between the shared ends; `MYPHP_PARTIAL=0` draws every frame whole.
  Glyph slots need nothing: a quad unchanged names a slot this frame
  draws from, which the atlas never evicts (v1.64).
- `MYPHP_FRAME_STATS` tells how each frame was drawn: `Metal, drew whole`,
  `drew 2 rectangles`, `drew nothing`.
- The test draws a frame whole into one texture and, into another
  holding the frame before, in part, and compares them pixel for pixel
  (`tests/damage_test.php`, on macOS).
- **An input method asks for half a character**: the system counts in
  UTF-16, and a range may end inside an emoji's surrogate pair. The
  text-input example's client cut it into bytes that are not UTF-8,
  NSString made nil of them and NSAttributedString threw from inside
  the callback, which aborts the app. The example cuts at whole
  characters now; `View` logs text that is not UTF-8 as an error and
  answers nil (no text), which the text system takes. The example's
  `boundsForRange` gave the shape before `TextInputClient`'s, a
  rectangle without its range.

## the reference implementation's fixes, a first batch (v1.67)

- **Clicks counted per node** (`Runtime::countPress`, the reference implementation's #347): the
  system's count of quick presses starts over on a press of another node
  than the last's, the innermost of the press's target and the node
  taking its input, so a click and then one on its neighbor, or on what
  the first click put under the pointer, is no double click. `deliver`,
  which `Input::push` calls first for every event, takes the event by
  reference and rewrites its count, so the frame's record sees the same;
  a release carries its press's count, by button. A press of another
  button that no node takes leaves the press a node holds. Tests that
  double-click press once first, as a user does.
- **A document follows its file renamed** however quickly: the watch
  tells what a watched file it found gone was as it last saw it
  (`FileWatcher::gone`, from `Scan::removedFile`), not a stat after the
  batch, which may come after the next rename; and a document's stamp
  holds the identity of the file it last read (`Files::stamp`'s third
  item, which `Files::sameStamp` and recovery ignore), for a file another
  app replaced and renamed before the watch looked again. Identities
  hold the file's type: ext4 gives a freed inode to the next file made
  (`Fs::same`).
- **Renames paired by identity**: `Scan::diff` counts the entries before
  and after by device, inode and type, so pairing is a lookup; comparing
  every removed entry with every other made a directory of n files
  renamed n² comparisons (20,000 files: 0.2 s now).
- **A row's percentage maximum binds**: the content's least width is
  measured where a percentage of the row does not resolve; the row clamps
  it by the maximum, unless the node set its own least width.
- **A diff fitting its content** folds its unchanged lines as it is
  built (`DiffState::fit`), not only as it is drawn, so one below a
  scroll container's view is as high as it shows; and it keeps no room
  for a scroll bar it does not show (`Editor::trackWidth`).
- **The updater** checks soon after every launch, and each window keeps
  the language the app showed as its check began (`Session::$t`);
  `Checker::text()` is made once per language.
- **A drag's end** says whether it was given up (`Result::$escaped`:
  Escape, `cancelDataDrag`, the window closing) and where it ended
  (`$point`). AppKit's tracking loop takes Escape itself: the event that
  ended the session tells it (key down, key code 53).
- **Pitfalls**: `ObjC::msg('p:q', …, 'numberWithLong:', 42)` passes an
  NSPoint (`q`), not a long (`l`), and FFI throws; an arrow function
  captures by value, so a closure inside it that takes a variable by
  reference takes the arrow's copy (`function () use (&$x)` instead); a
  first-class callable keeps a parameter by reference
  (`$input->direct = $this->deliver(...)`).

## Layout and text as CSS and the reference implementation have them (v1.68)

- **Flexbox as Chrome**: a box is never smaller than
  its padding and border (`Node::padSums`, kept as `padW`/`padH` by
  `measure`, which also keeps the fixed margins as `marW`/`marH`: the
  calls a child were hot spots); a flex base size is the measured size
  before the least and largest (`natW`/`natH`), which only the
  hypothetical size is clamped by; items shrink by their bases less
  their padding, border and margins; items clamped the way the total
  moved are frozen, so a least height over a largest one wins without
  moving its siblings; a row sized by its content counts an item that
  cannot grow at most its basis and one that cannot shrink at least
  (§9.9.1). myphp's columns still keep their children's heights, except
  those that set a least height, which shrink to it (a split's pane).
  Layout of 2800 nodes is as fast as before (within noise).
- **Baselines** (`Node::BASELINE`, the reference implementation's 4dc371f): the children of a
  line lined up by their baselines are laid out at the origin first
  (`lineUp`), their baselines found from what they laid out
  (`boxBaseline`: a text's first line, a button's label, a field's line,
  a container's first child's), then moved into place, not laid out
  again. A row measures as high as the highest ascent and the deepest
  descent take, from baselines found as measured (`measuredBaseline`); a
  grid's rows ask for the room above their items too. Containers that
  ask for none skip it all (`asksBaseline`).
- **Hidden** (`Node::hidden`, the reference implementation's 9b0de23): out of the flow, the
  layout gives it and what is inside it no room (`Layout::gone`, which
  marks them), they record as invisible nodes do, what is attached to
  them hides, and their transitions stop.
- **Splits give way**: `split` keeps both panes in a smaller window, the
  first down to Space(10), and drags and keys move the divider from
  where it shows; `splitPercent` takes a share of the room. The handle
  is placed on the divider where this frame lays it out
  (`Node::$placeOn`).
- **Words in Chinese and Japanese** (`Text\Boundaries::standsAlone`,
  `wordBoundary`, the reference implementation's 5a134b4): each ideograph and kana is a word,
  in text fields (whose words were runs between spaces until now, and
  are letters, digits and underscores as the reference implementation's), the code editor, rich
  text and Markdown's reveal by words.
- **A grid child's percentages** are of its area, with their least and
  largest sizes and insets.
- **Paths past the atlas** draw in tiles of their mask, each the whole
  path's cut to the tile, those that do not show not made, those the
  path covers whole sharing one (`Text::PATH_TILE`, the reference implementation's b0d5f43);
  `DisplayList::$pathQuad` gives a list of quads now. A gradient spans
  the path's bounds across its tiles.
- **Pitfall**: a closure made in `arrangeFlex` a call, and called a
  child, cost a layout a few percent: the sizes stay inline, and the
  closure is made only for lines that line up baselines.

## The feel of the wheel, gestures and drag regions (v1.69)

- **A mouse wheel glides** (`Runtime::wheelScroll`, `glideWheels`,
  the reference implementation's 2549f24): a notch (`['scroll', …, precise false]`, which
  `View` tells by `hasPreciseScrollingDeltas`) goes over 0.15 s along an
  ease out, by two `MotionChannel`s from 0 to as far as all the notches
  scroll, the container moved each frame by what they went since the
  last, so that a list measuring its rows meanwhile does not throw it
  off. Notches add up; past the end they stop; the app scrolling the
  container (a ScrollState's offset set, a `scrollTo`, a `ListState`'s
  `scrolled`, the reference implementation's 9fd99c0), the thumb pressed or a touchpad's scroll
  take over; with less motion a notch scrolls at once. A touchpad
  follows the fingers at once, as before.
- **The wheel chains**: the innermost scroll container under the pointer
  that it moves takes it, those around it what it cannot (at its end), as
  browsers do.
- **Gestures**: a pinch reaches the node under the pointer taking input
  as `InputEvent::ZOOM` (`$scale`, the reference implementation's 2be9252), what none takes going
  on to `Context::magnified` as before; a swipe (`swipeWithEvent:`, a
  touchpad set to swipe between pages, the side buttons of mice whose
  software sends swipes) is Back or Forward, as the side buttons are
; a scroll's momentum is told (`$momentum`), which the
  terminal's Command zoom ignores, a touchpad gesture keeping what it
  began as. Pages swipe through their history and zoom
  with a pinch only when asked (`PageOptions::$swipeNavigation`,
  `$pinchZoom`, the reference implementation's 32188db).
- **Drag regions move the window as Nook's WindowFrameInteractionView
  does** (`Native\WindowDrag`): a local event monitor follows the left
  button's press; once the region has asked and the pointer has gone 3
  points, the window server moves the window with the press, once
  (`performWindowDragWithEvent:`, none in full screen); myphp never moves
  it itself, which fought the window server and shook the window. A
  double click acts on its release, not its second press, so a press
  counted as a second click that drags only moves the window. The press's
  drags are the window's once the region asked, not the content's.
- **A native drag held at a scroll container's edge scrolls it**, its
  target following the rows that come under the still pointer (the reference implementation's
  8049993).
- **Pitfall**: an event pushed by tests without its precise flag scrolls
  as a touchpad (`$e[5] ?? true`), as all of them did before the glide;
  `Headless::wheel` sends a notch.

## Drawing vocabulary: strokes, radial gradients, zoom, paragraphs (v1.70)

- **Paths stroke with caps, joins and dashes** (`Path::cap`, `join`,
  `miterLimit`, `dash`, the reference implementation's d9d45f4): `Svg\Mask::of` hands the path's
  style to the SVG renderer's `Stroker`, whose butt and square caps,
  miter and bevel joins and dashes SVG already drew; dashes are cut from
  the flattened center line (`Stroker::dash`), each subpath from where
  `trim()` cut it on the subpath it came from (`Path::$phases`), so that
  a path drawing itself in keeps its dashes in place, and a dash through
  the start of a closed subpath is one, turning there (as Skia's); past
  65536 dashes the rest is stroked whole. `Text::pathQuad` keys masks by
  the style, the dash phases snapped to a quarter pixel within one
  pattern, and reaches past half the width as far as square caps and
  miters do (`Path::reach`). Butt caps keep a stroke trimmed short from
  fading. Unstyled paths stroke as before, to the pixel.
- **Radial gradients** (`RadialGradient`, `Node::radialGradient`,
  `Painter::fillRadialGradient`, the reference implementation's 977740f): from a center in
  fractions of the box to a radius in points, or the farthest corner, in
  sRGB or Oklab, in the Metal shader (`paintAt`). Two colors, as myphp's
  linear gradients; since v1.72 they paint through stops (paints 8 and
  9) and the flags moved again (see v1.72).
- **Zoom** (`Context::setZoom`, `zoom()`, the reference implementation's 91d105a): the runtime
  keeps the zoom asked (`$zoom`) and the one the frame was laid out at
  (`$frameZoom`, set before each pass, so that a pass that zooms builds
  again at the new size, or the next frame when it was the last). The
  window lays the content out at its size over the zoom, gives the
  title bar's room over it, and draws with `DisplayList::$zoom`: Metal's
  viewport is the content's, its scale the backing scale times the zoom
  (`Metal::viewUniforms`, readbacks too), and `App::rescale` rasterizes
  glyphs at the largest backing scale times zoom of the windows.
  `Input::$zoom` divides what comes in (pointer, a touchpad's scroll,
  pinches, Force Touch) and multiplies the input methods' rectangles;
  context menus, drags and their previews, accessibility's boxes and hit
  tests, drops, web views, videos and materials are mapped at their
  boundaries (`Runtime::windowRect`). Tests keep the window's points
  (`Headless::rect`).
- **Text**: inline objects reach below the baseline (`Span::$objectDescent`)
  and draw after the glyphs (`Node::drawObjects`, the reference implementation's 610df69), which
  Markdown's `Options::$inlineMath` uses for math within text, copied as
  its source; streaming, math a single dollar opens heals as math, its
  `_` and `*` TeX. The shared layout (`Text\System`, the reference implementation's a8f25ed)
  indents a paragraph's first line (`Params::$indent`), justifies lines
  (`$justify`, `System::justifyLine`), shows soft hyphens as hyphens where
  lines break at them and as nothing elsewhere (`Text\Hyphens`), breaking
  a line again where its hyphen does not fit, and shifts spans off the
  baseline (`Span::$baselineShift`), decorations and backgrounds with them;
  engines break at one width, so the system breaks the indented line and
  lines that end at a soft hyphen apart. `TextLayout::lines()` gives a
  layout's lines.
- **Rich text paragraphs**: `Theme::$firstLineIndent`
  (a layout's indent, so no character the caret steps over) and
  `$paragraphSpacing` set body paragraphs apart; `ParagraphStyle::$id`
  follows a paragraph's text through `Text::replace`, undo and JSON,
  never through the clipboard, and `Document::identifyParagraphs` names
  those edits make; `Document::visibleParagraphs` gives the paragraphs in
  view where the editor paints them, and a paint that moves them from
  where the app read them asks for another frame (`View::moved`).

## Menus drawn in the window, menu icons, browsing a calendar (v1.71)

- **Drawn menus** (`Node::popoverMenu`, `popoverMenuButton`,
  `Context::popoverMenuButton`, the reference implementation's 34c735c, d728256 and 85fd4bb):
  the same machinery as context menus and menu buttons opens them
  (`RuntimeMenu::buildMenu` with `$drawn`, the press, the menu key,
  Shift+F10, Enter, Space, Down, assistive technology), but rather than
  handing the window a native menu it keeps a `DrawnMenu`: where it
  opened, from the node's whole box, its levels (the menu and the
  submenus open, each with the item highlighted), the frame it opened in
  and the one that last built it. While it shows, each pass runs the
  menu's function to collect its items and builds a panel for each level
  in an overlay, attached to a point of the node (`attachTo` flips it at
  the window's edges) or below the button, a submenu after its item; the
  panel takes the focus (the overlay gives it back as it goes) and
  highlights its items as its active descendant. The keys move among
  the items that can be chosen, type-ahead goes to an item's first
  letters, Right and Left open and close submenus (mirrored right to
  left), Enter and Space choose (Space comes as the panel's activation),
  Escape closes the submenu on top; Tab while a panel has the focus
  closes the menu (`Runtime::tabOutOfMenu`, before Tab moves the focus);
  a press outside closes it, not the one opening it. A choice reaches
  the function as a native menu's does (`menuChoice`), an editing item
  does its command (`menuCommand`). The menu goes once the frame's last
  pass did not build its node (`resolveMenu`). `UI\MenuItem::radio`
  marks radio items, in native menus too. The menu key opens a context
  menu at the node's right right to left.
- **Menu icons** (`MenuIcon::of`, `MenuItem::$icon`, `setIcon`, the reference implementation's
  6a95d8f): a PNG made once into an NSImage fit to 16 points, a template
  one tinted as the menu's text, shared by items showing the same image
  (a weak map by its hash) and released with the icon.
- **Calendars**: `Node::browse()` gives a calendar a
  cursor of its own, which its buttons and keys move without choosing,
  following the build before, as input reaches the calendar as it is
  built; the month buttons draw their chevrons in their middle (the reference implementation's
  e554723).

## Gradient stops, conic gradients, element blur (v1.72)

- **Stops** (`GradientStop`, `LinearGradient::$stops`,
  `RadialGradient::$stops`, the reference implementation's 3cb5ea6): a gradient of stops paints
  a box through `DisplayList::box` with a paint of stops (linear 4 and
  5, conic 6 and 7, radial 8 and 9, each in sRGB or Oklab, the reference implementation's
  numbering); the box's quad holds how many stops in `u`, and each stop
  takes a slot of kind -1 after the box's second: its color, straight,
  at the list's opacity, its place (at the one before's or after, as
  CSS orders them) and its color in Oklab, worked out once in PHP
  (`DisplayList::oklab`). The vertex shader passes the instance's index
  on, the fragment shader reads the stops from the quads' buffer, which
  the pass binds to the fragment stage at the offset it draws from
  (`setFragmentBufferOffset`), and `stopsAt` mixes the two around `t`
  as the reference implementation's does. Stops travelling with their box, frame damage sees
  them change as it sees the box's colors, and a canvas's list carries
  its own. A radial gradient always paints through stops, its two
  colors as two; a linear one of two colors keeps paints 1 and 2. At
  most 32 stops (`DisplayList::MAX_STOPS`).
- **Flags**: a box's slot holds its paint plus 16 when dashed, 32 for a
  path's mask, 64 when the gradient paints the border; Metal's `box()`
  takes them off from the largest.
- **Conic gradients** (`ConicGradient`, `Node::conicGradient`,
  `Painter::fillConicGradient`, `fillPathConicGradient`,
  `strokePathConicGradient`): `g` is the center, from the box's top left,
  and the start angle in radians; `t` is the angle of the point from
  upwards, clockwise, less the start, in turns. A path's tiles move the
  center alone (`DisplayList::pathGradient` takes the paint).
- **Border gradients** (`Node::borderLinearGradient`,
  `borderConicGradient`): the background paints as ever, then a box of
  the border's widths, its inside transparent, flagged 64: the shader
  paints the border with the gradient times the border's color, opaque
  white at the node's alpha, whose stops then take no opacity of their
  own. A linear one of two colors becomes two stops at its start and end
  (`Painter::gradientPaint` with `$asStops`).
- **Element blur** (`Node::blur`, `Painter::paintBlurred`): a blurred
  node paints its subtree into a `Canvas` kept for it by its id
  (`Runtime::$blurLayers`, dropped with the node) covering its box and 3
  sigma around, in the window's pixels, or in a half, a quarter or an
  eighth of them for a wide blur, as the reference implementation computes a large blur at a
  fraction of the size, the blur left at 2 pixels at least; what the
  averaging takes of the variance comes off the sigma. The canvas's list
  draws through a base map (`DisplayList::setBase`): the node's map
  inverted, then the canvas's pixels, which every map `setWorld` is
  given goes through, so the subtree paints as it is laid out, with its
  transforms and clips; `world()` returns the map given. `Canvas::$blur`
  has `renderCanvas` blur the rendered canvas along rows into a texture
  of its size and back along columns (`blur_clear_fragment`, sampling
  `clamp_to_zero`: transparent beyond it, as CSS's), before it is copied
  to its page. The window then shows the bitmap over the area it was
  drawn from, through the node's map, at the opacity around it. A
  canvas larger than `Canvas::MAX` paints the node as it is; one out of
  the clip paints nothing. Hit testing, focus and accessibility take
  the node as laid out.
- **Inspector**: conic backgrounds and gradients of stops show as
  `conic-gradient(from …, n stops)`, a border's gradient as
  `border-image: gradient`, a blur as `filter: blur(…)`.

## Choosing by dragging over rows, blocks of cells (v1.73)

- **Drag-select** (`ListState::$dragSelect`, the reference implementation's 87d400a): in a list
  with a selection, `Context::list` hands each row to `pressRow`. A
  left press this frame on the row's first node itself
  (`Runtime::pressOn`: the press's target, no control inside the row
  taking it) chooses the row then, as `clickAt` with the press's
  modifiers (`Runtime::$pressMods`), unless it is chosen; either way
  the row's press is noted in `ListState::$rowPresses` (where, and
  whether it chose), which its click then reads: a press that chose
  makes the click do nothing more, one that did not has the click
  choose where it pressed. Notes are by row, so a release of one row and
  a press of another in one frame do not cross. Past 4 points of
  `dragged()` the drag starts (`$dragSel`): the row alone, or with Cmd
  from it besides those chosen (the pivot moved there), or with Shift
  as the Shift-press extended. While the button is held,
  `dragSelectRows` extends the choice to the row under the pointer, as
  the rows showed last frame through any transform (`toLocal`), the
  first or last built past them, and scrolls the list near its edges;
  clicks on the rows while a drag is on are its release, no click. The
  press's notes go once the button is up. A list cannot both drag-select
  and reorder (`LogicException`).
- **Cells** (`ListState::$cellSelect`, `$cells`, a `ColumnRange`,
  `TableColumn::$rowHeader`; the `ListStateCells` trait): a table
  choosing cells fills `ListState::$tableCols` with its columns in the
  order shown and their headers' ids before it builds its rows; the
  column at a point is the nearest header as it showed last frame. A
  click on a cell sets the block's columns as the reference implementation's `clickCell` does,
  a row header's chooses every column; drags extend the columns too
  and scroll sideways near the left and right edges. `Runtime::command`
  gives Left and Right (mirrored right to left) to `cellKeys`, and the
  keys moving the rows leave one column unless with Shift; Cmd+A
  chooses every column. The block's cells are `selected` (the rows are
  not), the painter's selection over them as over a chosen row, and the
  cursor's cell in the row the keys move from has a 1-point accent ring
  while the table has the focus; a cell holding the focus shows as it
  is. A click on a row header column's header chooses everything and
  focuses the table; a row header column does not sort
  (`TableColumn::sorts`). `cellSelected`, `selectedColumns` and
  `selectColumns` read and set it.
- **Right-click** (`Runtime::chooseRowAt`, from `menuPress` once a menu
  is to open): the first nodes of the rows of lists with a selection are
  noted as the frame records them (`$listRows`); the innermost under the
  pointer is chosen as a click with no modifiers would, unless chosen
  (in a table choosing cells, unless the cell is in the block) or the
  list's `$menuKeepsSelection` is set. The next build reports the change.
- **Cells' menus and double clicks**: `ListState::$cellMenu` gives each
  cell's box a context menu told its row and column;
  `Context::rowDoubleClicked` tells a node built in a list's row that a
  double click this frame landed on it (`Runtime::doubleClickOver`),
  without taking it from the row.

## Occlusion culling (v1.74)

- **What goes** (`DisplayList::cull`, the reference implementation's 9e5bdc3 `planCull`): as
  `rect()` and `box()` write an opaque fill (alpha 1 at the list's
  opacity, plain color, through no map or mask) of at least 40,000
  square points, a panel's, a sheet's or a popover's, the list notes the
  part it certainly covers whole: its box less half a point of smoothed
  edge, 0.3 of its largest corner radius (a corner's curve stays outside
  the box in by 0.29 of its radius), and a box's border, within its clip.
  `Metal::present`, once the frame's damage is taken from the list and
  before it draws it, has `cull()` go back from the last fill noted,
  keeping the eight largest seen, as the reference implementation does: a quad drawn through no
  map whose box, a point more each way, within its clip, lies inside one
  gets the kind -1, which the vertex stage draws nothing for, as a box's
  slots after it. Glass, a backdrop blur's level and the hard scroll
  edge read what is under them: they stop the look. The pixels are those
  of drawing everything; the frame's statistics count the quads left out.
- **Cost**: the look reads the quads from the buffer, about 0.2 ms a
  frame for the gallery's 495 quads in the Linux container the tests
  run in, against its 0.9 ms of painting; smaller fills would be looked
  under for less than they save the GPU, so they are not noted. Lists
  without a fill that large cost nothing.

## The terminal and the clipboard (v1.75)

- **Reading the clipboard** (`Options::$clipboardRead`, a
  `ClipboardAccess`, and `$onClipboardRequest`, the reference implementation's 123d8a9): what a
  paste offered a program is answered as before; a read carrying a paste
  event's password this terminal cannot grant stays silent, for the
  terminal that pasted; with `ClipboardDeny`, the default, the effect
  returns an empty reply, which the library encodes as its refusal (an
  empty OSC 52 reply, EPERM for OSC 5522). Otherwise the effect returns a
  reply carrying a `Vt\DeferredClipboardRead` and queues a
  `ClipboardRequest` on the terminal; the binding takes the refusal the
  library writes as the callback returns into it (`setRefusal`: OSC 52's
  prefix and terminator, the Kitty read's id, location and terminator)
  rather than sending it. As the view builds, it takes the queued reads
  and answers them in order (`View::answerReads`): allowed ones from the
  clipboard read then, the text always among them, as OSC 52 asks for it
  alone; asked ones through the hook, once, whose `allow()` or `deny()`
  asks for a frame, or through the terminal's own `alertDialog`, one a
  pass and one at a time, with the text as one line of 200 characters at
  most, Allow its default. `Vt\Terminal::answerClipboard` writes the
  answer encoded as the library encodes one (`DeferredClipboardRead::answer`),
  or the refusal held back. A read of the types available alone is
  served without asking.
- **Pastes**: with no text but other formats, as only an image, a program
  that asks for bracketed pastes gets an empty one, as VS Code's terminal
  sends; Select All copies with `$copyOnSelect`, which
  `Terminal::setCopyOnSelect` changes in a running terminal (4bda750).

## Distribution: provisioning profiles, localized Info.plist strings, senders (v1.76)

- **Provisioning profiles** (`macos.provisioningProfile`, the reference implementation's f691dd8):
  `embedProfile` in `bin/myphp` copies it to the bundle's
  `Contents/embedded.provisionprofile` before `Codesign::sign`, in `build`
  and `dev`, so the signed app, its disk image and its update archive hold
  it. Ad-hoc signing cannot use one: `build` stops before it builds
  anything, `dev` without `-sign` says to leave the profile out of
  development builds (with a computed configuration, myphp.config.ts),
  whose identifier, `<identifier>.dev`, the app's profile does not
  authorize. The profile is among what `dev` watches.
- **The app's InfoPlist.strings**: `writeLocalizations`
  reads the one the resources copied into a language's `.lproj`
  (`Native\Build\Strings`: Xcode's text format, in UTF-8 or UTF-16 with a
  byte order mark, its comments and escapes, a surrogate pair's two `\U`s
  as one character, or a property list in XML), keeps its strings, adds
  the name the catalog gives (myphp.appName) where it gives none, and
  writes them as XML, in place of the link the copy of the resources may
  have left; one it cannot read stops the build, naming it.
- **Senders** (`NotificationOptions::$sender`, a `NotificationSender`,
  the reference implementation's dc7d966): an incoming direct message's sender, copied with the
  options, named by the title without a name. `show()` asks once whether
  Intents has `INSendMessageIntent` and the content
  `contentByUpdatingWithProvider:error:`, and whether the app is signed with
  `com.apple.developer.usernotifications.communication`
  (`SecTaskCopyValueForEntitlement`); then it makes an `INPerson` of the
  sender's id (a handle of unknown type, no contact detail), name and
  avatar, an incoming `INSendMessageIntent` with the subtitle above the
  body and the group (else the id) as its conversation, donates its
  interaction, and shows the content updated from the intent. Without the
  capability, with no id or an avatar that is no image, or when the update
  fails, the ordinary notification shows.

## Hints-only watches, FSEvents (v1.77)

- **FSEvents** replaces kqueue on macOS: see "File
  watches". `maxEntries` defaults to 65536 there, as a watch's cost is no
  longer a descriptor per entry, and 8192 elsewhere.
- **Directories only**: backends refuse file targets,
  the scan then enrolls none (`$noFiles`), and the first scan keeps
  nothing as it was before (`$before` null), its contents being no
  events.
- **`FileWatchOptions::$hintsOnly`** (`Native\FileWatch\Hints`, the reference implementation's
  fileWatchHints): no snapshot, no file stat'ed. It enrolls the root (one
  subtree target where the backend takes one) or, on Linux, every
  directory, found by `Fs::subdirs` from readdir's `d_type`, lstat'ing only
  entries of unknown type. A notice hints at the directory it names; when
  recursive without a subtree, the child it names is enrolled if it is a
  new directory and its targets dropped if it moved; after an overflow
  the tree is enrolled again and the hint is ".". Hints under another one
  are left out (`Hints::hintEvents`). The watch drives either through
  `Looker`, which `Scan` implements too. On a 20,000-file tree here the
  first look takes 17 ms and 0.2 MB, against 160 ms and 9 MB.

## Live chart lines, a selection's caret (v1.78)

- **`Painter::strokePolyline`**: an opaque line is a
  capsule a segment (`DisplayList::line`, the quad that draws a line with
  round ends), drawn as other quads are, with no mask of the whole line to
  rasterize on the CPU; where the line or the painter is translucent it
  goes through `DisplayList::path` as `strokePath` does, so that overlaps
  do not show darker. A NaN or infinite point breaks it.
- **`Chart::minMax`**: the lowest and highest point of each pixel column
  of a run, in their order, with the ends of the run and at most one point
  past either edge, found by halving; its loop does without `runs()`'s
  closures, 2.2 ms for 15,000 points here. **`Chart::lineInto`** and
  `Path::reset()` refill a kept path; a linear line goes to the path
  straight, without the points a curve needs. `examples/chart-streaming`
  scrolls three waveforms of 15,000 samples, 1,000 a second each, drawn
  three ways (`polyline`, `path`, `raw`).
- **A selection's caret** (`TextState::textAnchorCaret`, the reference implementation's 0eae690):
  the selection in runes from its anchor to its caret, beside
  `textSelection`, in order, so that an app extends one made backwards
  from its anchor; the bytes stay `$anchor` and `$cursor`.
- **FSEvents' start**: `kFSEventStreamEventIdSinceNow` is UINT64_MAX,
  which PHP writes as -1: as `0xFFFFFFFFFFFFFFFF` it is a float, which
  the `uint64_t` parameter took as nothing usable, and v1.77's streams
  reported no change.

## Markdown in linear time (v1.79)

- **Source maps** (`Parser\SourceMap`, the reference implementation's bb363d6): a block's content
  joined from lines keeps where each line starts in it, or in a table cell
  where each `\|` was, and a source offset is looked up by halving; one
  map serves every inline of the block, and the definitions at its start.
  `srcOffset` walked the lines for each offset, quadratic in a paragraph
  of many lines: 5,000 lines of `*a*` took more than 100 s, now 0.16 s.
- **Brackets a link closes**: links do not nest, so a link closing makes
  the brackets open before it, but images, open none. That is now one
  count (`InlineParser::$linked`), below which a bracket is spent, rather
  than a walk marking each one: 5,000 brackets then 5,000 links took 1.8
  s, now 0.07 s. The linear-time checks of the parser's test include
  both, with lines indented, quoted, and escaped pipes in a cell.

## Shaders in Go's syntax (v1.80)

the reference implementation's ui/shader, with the compiler it forks from Ebitengine's Kage
(Apache 2.0: src/UI/Shader/LICENSE, the notice kept in each file ported
from it), in PHP:

- **Syntax** (`UI\Shader\Syntax`): Go has go/parser; PHP has none, so a
  scanner and a parser of Go's syntax make a tree of go/ast's nodes and
  fields (lowerCamel), all of Go but generics; what a shader cannot have
  (pointers, maps, closures, switch, go...) parses into `Unsupported`
  nodes the compiler reports. It stops at the first error, which Go's
  parser words the same in most cases.
- **The compiler** (`UI\Shader\Compiler`, the reference implementation's internal/shader) checks
  the tree and makes the program of `UI\Shader\Ir` (internal/shaderir);
  `Ir\Constant` is go/constant's part it uses, floats kept as exact
  fractions while they fit 64 bits, as go/constant keeps them (0.13*4.5 is
  0.585, which wind.kage folds). `compileFragment` adds the bridge (the
  uniforms renderers set, image0At... layerAt, backdropAt) as bridge.go.
- **MSL** (`UI\Shader\Msl`, shaderir/msl): the program as Metal's.
- **Tests against the reference implementation's compiler**: Go 1.24 builds internal/shader and
  shaderir as they are, so their output for every source the reference implementation's own
  tests compile (3640, and the 22 shaders of its examples and ui/shader
  tests) is in tests/testdata/shader: whether go/parser takes each, the
  compiler's error, its program and its MSL. The port's errors match
  word for word (but for five that print Go pointers), its programs and
  its MSL byte for byte.
- **Drawing** (`UI\Shader\Shader`): a draw is a quad of kind 16
  (`DisplayList::shader`), a fill turns the glyphs' and paths' masks fn
  painted into kind 17 (`shaderGlyphs`), each with its draw among
  `$list->shaders` (the code, the uniforms' bytes in their lanes, those
  of a wide gamut, the images) and in a run of `$list->shaderRuns`;
  `KIND_STRIDE` is 32 to make room. Metal draws a run with the shader's
  pipeline (`Shader\Code`'s library: the shader's MSL and a tail of its
  own vertex and fragment stages, which place quads as quad_vertex does
  and scale the shader's color by the quad's coverage, clip, mask and
  opacity), built when first drawn; the uniforms are buffer 3, the images
  textures 5 to 8, each an image's pixels or a canvas's copied from its
  page. A shader reading its backdrop is a glass entry: the pass splits,
  the frame so far is copied (and blurred at half size for a blur), and
  Metal sets where its texels lie. An effect (`Node::effect`) renders the
  node into a canvas, as a blur does, which the shader draws over as its
  image3. A frame with a shader is drawn whole: its uniforms change what
  the quads do not tell.
- **the reference implementation's examples drawing with shaders** (examples/wind, blackhole,
  chat-glow, run headless by examples_test.php) load their .kage files
  next to main.php. A frame costs ~1 ms of PHP in the headless runs
  (wind ~1.0–1.4, blackhole ~0.4, chat-glow 0.7 at rest to 2–2.7 while it
  writes, with JIT and without), a shader draw's uniforms ~0.15 ms of it.
  Chat-glow found two things in lists following their end, both fixed as
  the reference implementation has them: a frame without a FollowAnimation, as when much came at
  once, kept the lag of a glide on its way, which the next frame went on
  gliding from (the reference implementation's glideToEnd drops it: `Context::list` now jumps it
  to 0); and the row a list aligns (`ListState::$aligning`, its end as a
  reply grows) was aligned in the first arrange only, so when texts then
  wrapped and the reply grew past the list's bottom, the list was no
  longer at its end and stopped following (`Layout::layout` now aligns
  it again, from where it showed, in the arrange after the wrap).
## Large canvases, inputs as the app styles them, cheaper shaders (v1.81)

- **Canvases larger than a page** (`Canvas::loose`): a canvas is up to
  8192 pixels a side (the reference implementation's maxEffectLayer, what every GPU's textures
  allow), so that blackhole's scene is the window's pixels. One larger
  than a page of their atlas (2048) has no place there: Metal renders it
  into a texture of its own, kept with it (`Native\Owned`, released as it
  goes, as the textures shaders read images and canvases from now are),
  which shaders read as it is; drawn as an image (`picture`,
  `imageRegion`, a blur's layer), a shader of the painter's samples it
  (`Painter::LOOSE`, a quad of kind 16), as the quads' images do, gray,
  pixelated or tinted. Its MSL is the reference implementation's compiler's, byte for byte.
- **What a draw and a compile cost**: `Code::bytes` lays the uniforms'
  words out in runs worked out once (the words whose lanes follow each
  other packed together, `pack('V*')`), where it wrote word by word
  (wind's 451 words: 106 → 7 µs); a draw's uniforms set from a list pack
  their floats at once; Metal copies a draw's bytes from one buffer it
  keeps (into a buffer of their own past setFragmentBytes's 4096). The
  entry point (Fragment or an effect's) is found in the source, its
  comments and literals left out, where a parse of its own found it: a
  quarter of a compile (wind.kage ~43 → ~32 ms here, the checking the rest).
- **Inputs styled by the app**: `input()` takes the padding, corners,
  background, border and shadows its setters give it, as the reference implementation's
  TextInput, its height its text's line and its padding, so wind's
  composer and chat-glow's field are inputs as the reference implementation's are.


## A field's text clipped at its border (v1.82)

`Painter::paintField` clipped a field's text 2 points inside its box on
either side, whatever its padding: a field with none (chat-glow's, padded
only above and below) lost the first pixels of its first letter. It clips
inside its border now, as the reference implementation's paintInput does: at the box's edges for a
field without a border, a point in for the theme's, where the padding
keeps the text clear of it as before (tests/textarea_test.php).

## A terminal's pointer as Ghostty's, avatars as PNGs (v1.83)

- **The terminal's pointer**: `View::pointerShape` picks
  it each frame as Ghostty does: the I-beam over a shell, the arrow while
  the program takes the mouse, the I-beam again while Shift is held (Shift
  selects then), and the shape the program asks for with OSC 22
  (`Vt\Terminal::mouseShape`, a GhosttyMouseShape, mapped to the nearest
  `UI\Cursor` by `cursorOf`) until it takes or leaves the mouse again;
  the hand over a link with Command stays first.
- **A sender's avatar**: `Notification::communicationAvatar`
  hands Intents the avatar redrawn as a PNG (NSImage, then
  NSBitmapImageRep), as NSImage reads SVG, which the Intents image
  service refuses; what NSImage can't read keeps the plain notification.

## A terminal's clears, copies, links, drops and colors for apps (v1.84)

the reference implementation 633b369, ea23ad2, e15e462, ff9e8ff, 2dd788b, 0faf347, c238c0c,
135d776, 82a9154, dc20c14, in plugins/Terminal:

- **Clears**: `Terminal::clearScreen` (what ActionClearScreen's keys do,
  left out on a full-screen program's screen) and `clearScrollback` are
  public; `Options::$onClear` sees the user's clear first (`Clear`), and
  one it takes clears nothing here, so that a terminal showing a server's
  has the server's terminal clear. The context menu's last item is Clear,
  which clears as Command-K does (disabled on the alternate screen), where
  it was Clear Scrollback, which changed nothing on the screen.
- **Copies**: `Options::$onCopy` hears each text the terminal writes to
  the clipboard and what copied it (`CopySource`: the user, a selection
  copied, a program's OSC 52), all through `View::writeClipboard`.
- **Links**: `Links::urlAt` and `pathAt` give the columns a link spans;
  the link Command hovers is a span of cells (`View::$hover`, a
  hyperlink's the cells around with its URL), underlined in its text's
  color, and `Terminal::hoveredLink()` tells an app what it opens, whether
  it is a path, and where its cells are, for a preview over the view.
- **Dropped files** paste their paths (`dropFiles`), each quoted for the
  program's shell (`ShellQuote`: backslashes, `$'…'` for control
  characters, PowerShell's single quotes for pwsh), bracketed for a
  program that asks, and offered as a file list to one that reads the
  clipboard itself; the shells in the tests read each quoted path back.
- **A snapshot** keeps the blank rows at the end of the screen, which
  Ghostty's formatter leaves out (`Vt\Terminal::padRows`): replayed, the
  scrollback is as long, and the line above the cursor is not written
  over.
- **Colors without a view**: `Terminal::useTheme` gives a terminal no
  view shows its colors, `Options::$theme` from the start, which programs'
  color questions get; a program that asked (mode 2031) is told when the
  colors turn light or dark, by `useTheme` or a view's theme.

## A terminal's padding and minimum contrast (v1.85)

the reference implementation 12b177c, d5bcfdb, 344c353, and of 3473193 what is not the mirror's:

- **Padding**: `Options::$padding` (`Padding`, points across and down; 6
  and 4 when zero) and `$paddingColor` (`PaddingColor`, Ghostty's
  window-padding-color): the background, or the backgrounds of the cells
  nearest to it extended into it (`ViewPaint::extendPadding`), beside each
  row and above and below the top and bottom rows, out to the corners.
  PaddingExtend takes only rows whose every cell has a background of its
  own (`RowCache::$filled`), as Ghostty's extend, so that a shell's
  highlights, a program's tabs and its boxes keep to their cells;
  PaddingExtendAlways every row. A lone character in inverse video, as a
  program draws its own cursor, keeps its background in its cell (the
  fourth field of a row's backgrounds).
- **Minimum contrast**: `Options::$minimumContrast` (and
  `Terminal::setMinimumContrast`), a WCAG ratio, as Ghostty's
  minimum-contrast: a cell's text with less contrast with its background
  is mixed toward black or white, whichever contrasts more, as little as
  reaches it (`Contrast`, eight halvings); shapes (box drawing, blocks,
  the legacy computing symbols, Powerline's: `Box::noMinContrast`) keep
  their colors. A change draws every row again.

## Painting skips what shows nowhere (v1.86)

the reference implementation d41f1ee. `Runtime::record`, which finds every node where it shows
in the window each frame, sets its ink (`Node::$ink`, `setInk`): its box
grown by its shadows' reach and 4 points, through its transform, and the
union of its children's. The window's painting (`DisplayList::$cull`, set
around `Painter::paint` of the root) skips a node whose ink lies outside
the clip, its subtree with it (`Painter::paintNode`); before, only a node
whose box was clipped and that held nothing, or clipped what it held, was
skipped, so that a long column moved out of view by a translation or a
scroll walked every row down to its leaves. Nodes that paint beyond their
ink, or do more than paint, are `$noCull`, and those around them: words
in a paragraph and rich text, effects and blurs, dividers, the debug
overlay, exit transitions' copies, and drawings of the app's own (draw,
drawOver, drawObjects). Canvases, blurs' and effects' layers, the layer
under materials, a dragged copy and tooltips paint everything, as they
paint nodes elsewhere than record found them. 1000 rows translated out of
view: a paint 13.5 → 0.7 ms (headless); `setInk` costs nothing measurable
of a frame. tests/paintcull_test.php counts the rows a scrolled column
skips, and checks that trees styled to paint past their boxes, moved in
and out of view, paint the same quads that show with the skipping and
without (`Headless::$noCull`).

the reference implementation 4139cef (text measured once per element; a grid measuring only the
items its tracks read) is not ported: myphp's text measurements are kept
in the text engine's table by their text, size and style, found again by
a hash lookup each frame, which is what the reference implementation's commit saves; its measuring
pass sizes every node before arranging, which the grid's part would split.

## A terminal tells of commands that finished (v1.87)

Ghostty 1.3's notify-on-command-finish, which the reference implementation has not (the developer
asked for it): the library reports the steps of a command the shell marks
with OSC 133 (`GHOSTTY_TERMINAL_OPT_SEMANTIC_PROMPT`, in the libghostty-vt
the reference implementation pins), which `Vt\Terminal` hands to `Effects::$semanticPrompt`. The
terminal notes when output starts (C) and, at the end (D), how long the
command ran and its exit code; after the output it was written in,
`Terminal::commandFinished` tells the user as `Options` say:
`$notifyOnCommandFinish` (`NotifyOnCommandFinish`: Never, the default,
Unfocused, while the view has not the focus, or Always),
`$notifyOnCommandFinishAction` (`CommandFinishAction`: the bell, as BEL
through `$onBell`, by default, and a desktop notification through
`$onNotify`) and `$notifyOnCommandFinishAfter` (5 seconds). The
notification is Ghostty's: "Command Succeeded", "Command Failed" or
"Command Finished" (no exit code), "Command took 1m 5s 230ms and exited
with code 1." (l10n, in Chinese too). Shells mark their commands
themselves (fish, Nushell) or through an integration (zsh and bash,
which Ghostty injects; the terminal injects none).

## A shell integration for zsh and bash (v1.88)

zsh and bash mark no commands of themselves, so v1.87's notifications
told of none in them; Ghostty injects its own shell integration, and so
does the terminal now (`ShellIntegration`, the developer's choice: written
for myphp, not Ghostty's scripts, whose bash one is GPLv3, Kitty's). Its
two scripts are written once into the system's temporary directory, by
their contents' hash. A zsh or bash started alone, as the user's shell
is (`Options::$shellIntegration`, on by default), starts with them:

- **zsh**: `ZDOTDIR` points at the integration's directory, the user's
  kept in `MYPHP_ZDOTDIR`; its `.zshenv` puts `ZDOTDIR` back (or unsets
  it), reads the user's `.zshenv`, and in an interactive shell adds a
  precmd hook (OSC 133 D and the exit code after a command, A before each
  prompt) and a preexec one (C as a command runs); zsh then reads the
  user's other startup files from their own place.
- **bash** starts with `--posix` and `ENV` the integration's script (the
  user's `ENV` kept in `MYPHP_BASH_ENV`), which an interactive shell in
  POSIX mode reads and nothing else: it leaves POSIX mode, reads the
  startup files bash would (a login shell's /etc/profile and the first of
  ~/.bash_profile, ~/.bash_login, ~/.profile; else ~/.bashrc), puts its
  prompt hook first in `PROMPT_COMMAND` (D, A) and marks a command's start
  with a DEBUG trap (C), unless the user set a trap of their own.
- **macOS's own `/bin/bash`** (3.2) takes none, as in Ghostty: Apple's
  build reads the usual startup files in POSIX mode too and never `ENV`
  (v1.91.1: before, it ran with no marks, and the test waited for
  them); a bash installed apart, as Homebrew's, takes it.

tests/terminal_test.php runs bash and zsh in a terminal with a startup
file of their own: it is read, a command that fails and one that
succeeds are told of, an empty line is none.

## Bare file names, rounded caps, short lists, Japanese (v1.89)

- **Bare file names**: `Links::PATH` takes a file name
  with an extension, a `:line` or not (`notes.md`, `write(notes.md)`), and
  `pathAt` leaves dotted numbers (version 1.2.3) no link; Command-hover
  underlines the cells Command-click opens.
- **Powerline's rounded caps** (150f5bb): U+E0B4 to U+E0B7 are drawn by
  the terminal (`Box::draw`), half an ellipse spanning the cell, filled or
  stroked, as its triangles are: the font's fell short of tall cells.
- **Drag choosing rows in a short list** (db2e1b8): the edges near which
  the list scrolls (`Context::dragSpeed`) take 32 points each, or half of
  a list shorter than both; a list 50 tall scrolled up whatever the drag.
- **Japanese** (165bc98): src/l10n/ja.json, the reference implementation's translations of its
  own strings, and of the terminal's command notifications.

## The code editor: imports folded, text tinted, scrolled in points (v1.90)

- **A run of imports folds as one**: `Language::$imports`,
  a pattern of a line that imports, for 17 languages as the reference implementation's; a run of
  more than one (`EditorFold::importsEnd`), with the lines in brackets of
  each and the blank lines between, folds as one, as VS Code folds them;
  one alone, as Go's `import (`, by its brackets; lines in strings and
  comments are none. `State::foldImports()` folds the first, as an
  editor can on opening a file; the gutter marks the run's first line.
- **Text backgrounds** (38c9fa7): `State::$textBackgrounds`
  (`TextBackground`: bytes, [rgb, alpha]) fill ranges of the text under
  it and over line backgrounds, as the words a merge changed, with
  `fillRange` as a diff's words: across wrapped rows, tabs and wide
  characters, cut to the text and to characters' edges.
- **The scroll in points**: `State::scrollY()`, `setScrollY()` and
  `lineTop()`, so that editors side by side scroll together and an app
  draws the bands joining their lines.
- **Focus shows a client's caret**: a node with an app's text input client
  (a code editor) is revealed by its caret's box, not its whole box
  (`Layout::clientCaret`): an editor as high as its lines in a scroll
  view jumped to its first line. Such an editor takes its height as its
  view's before it paints (`EditorBuild`), so that one out of view, which
  painting skips, still gives its caret's bounds.

## The terminal's scroll bar drags, and hides as macOS's (v1.91)

- the reference implementation 7a8d3a3: the scroll bar shows for a second after the viewport
  last moves (a wheel, a key, output at the bottom does not move it) and
  then fades out over 300 ms (`ViewPaint::BAR_LINGER`, `BAR_FADE`),
  waking the loop with `after()` and then `animationFrame()`; at the
  bottom it no longer stays hidden while hovered.
- The pointer over the 12-point strip at the right edge
  (`View::SCROLLBAR_STRIP`), while there is a scrollback, shows the bar
  wider (8 points) and is the arrow; there Command+hover finds no link.
- A press on the thumb holds it where it is pressed, one on the rest of
  the track by its middle, which comes to the pointer; the drag scrolls
  the scrollback (`Vt\Terminal::scrollBy`) until the release, off the
  strip too, and selects nothing. A full-screen program's screen has no
  scrollback, and no bar.

## Audio: a player's position is where it is heard (v1.92)

- the reference implementation 3d452cb: `Player::position()` is where a voice is heard, not
  mixed. The mixer counts the frames it mixed (`Mixer::$mixed`) and, of
  the latest, those the device holds (`$unheard`): as many as it was
  written, up to what it holds (`Device::held()`, the Audio Queue's
  buffers, none for the null device), from when it opened
  (`Mixer::setHeld`). Each voice marks the output's frame and its own
  source frame where each mix starts and ends, and forgets the marks the
  output played; `position()` interpolates them at the frame heard
  (`Voice::heardAt`), which carries speed changes, a stream waiting for
  its decoder, and a pause playing out. A seek or a stop drops them, so
  the position is the target at once and stands there until the output
  plays what it mixed since.

## Now Playing and the media keys (v1.93)

- the reference implementation 138c63b: `MyPHP\NowPlaying` shows what the app plays in Control
  Center and the menu bar, and reports the media keys and those controls
  as commands (`onCommand`) while it shows something: `set()`,
  `setPlayback()`, `clear()`, `info()`; `NowPlayingInfo`, `PlaybackState`,
  `MediaCommand`'s bits. The play/pause key is PAUSE while playing, else
  PLAY; only the commands offered reach `onCommand` (0 offers play, pause
  and stop); a seek is clamped to the track, the other commands get where
  playback is, which advances at the rate while playing.
- `control()` lets commands play, pause, stop and seek either an
  `Audio\Player` or `AVPlayer`, offering these actions on top
  of the info's (seek when it knows its duration), and shows its state;
  `sync()` after the app moves it, and its end (`Player::onEnd`, new,
  called after the mix the player ended in) syncs it.
- What it shows is applied once the app is ready, each time from the
  latest (`NowPlaying::$show`, a test's backend in tests/nowplaying_test.php).
  `Native\NowPlaying::media` sets MPNowPlayingInfoCenter's info and
  state, and enables MPRemoteCommandCenter's commands as offered (the
  toggle with play or pause, seeking with a duration); the video
  player's Now Playing (`show`) and it share the system's one, the last to
  show it having the commands. The artwork is not shown on macOS
  (docs/upstream-deviations.md).

## An image lets its pixels go once shown (v1.94)

- the reference implementation c1b67c8: `Image::releasePixels()` lets go of the pixels of an image
  `fromBytes()` made, and of its smaller levels; it keeps the bytes, which
  cost a fraction of them, and decodes them again (`Image::decoded`'s
  closure) when something needs them: the image atlas adding it again
  after it evicted it or started over, a level for drawing it smaller, a
  shader's texture, `pixels()`. What takes them says so (`address()`,
  then `uploaded()`), and a released image lets them go again. An image
  `fromPixels()` made, a canvas's, a symbol, or one `update()` changed has
  nothing else to make its pixels from, and keeps them; `update()` on a
  released one keeps the new pixels.
- What it saves: the image's own copy. The atlas's pages keep theirs on
  the CPU, as they always did, for the pages to be uploaded from; the reference implementation's
  GPU renderers hold the pixels in textures alone. Decoding again happens
  as the frame paints, on the main thread, where `CoreImage::decode`
  blocks until it is done.

## Content rules block what pages load (v1.95)

- the reference implementation d89af4a: `ContentRules::compile($id, $rules)` compiles rules in
  WebKit's content blocker format in the default `WKContentRuleListStore`
  (`Native\ContentRuleStore`), which keeps compiled lists in the app's
  container under the id and the first 16 hexadecimal digits of the
  rules' SHA-256 (`ContentRules::identifier`): it looks that up first,
  compiles only what it does not find, and then removes the id's lists of
  other rules (`ContentRules::stale`). It waits with `App::wait`, as
  Cookies do; the store's reason for a failure is in its error's
  `NSHelpAnchorErrorKey`.
- `PageOptions::$contentRules` and `Page::setContentRules()` put the lists
  on the page's `WKUserContentController` (`removeAllContentRuleLists`,
  `addContentRuleList:`), which WebKit applies to the loads from then on;
  a web view's page takes them as a window's does.
- tests/content_rules_test.php covers the ids, the identifier and the
  stale lists; compiling and applying need the running app.

## The code editor paints bold and italic tokens in their faces (v1.96)

- the reference implementation d1a2caf: a theme's bold and italic token styles (Markdown's
  headings, strong and emphasis by default) reached only the theme; every
  row was measured and painted in the editor's one style. `View::setTheme`
  now keeps the faces of the kinds of tokens (Font::BOLD, Font::ITALIC
  bits) and lays the lines out anew when they change; a line keeps the
  faces of its tokens by displayed bytes (`LineLayout::$faces`, inlays
  regular), checked again when confirmed tokens replace guessed ones.
- `View::runsIn` splits a row's pieces into runs of one face each, which
  `xOf`, `dispAt` and `paintRow` measure, hit and paint in the editor's
  style with the face's bits, run after run; `rangeWidth` sums the
  advances of characters in their faces for rows, pieces and wraps, as
  the reference implementation's `runsWidth`. the reference implementation shapes each piece once with the faces as text
  spans; myphp's text painter takes one style a call, so a piece is
  measured and painted a run at a time, with no kerning across a change
  of face.

## Glass panes as large as sidebars are clearer, with clarity (v1.97)

- the reference implementation 4047d03: `Glass::$clarity`, from 0 to 1, makes panes as large as
  sidebars and inspectors clearer: 0, the default, is macOS's material,
  unchanged; 0.5 blurs up to 5 points rather than 10, maps black to 35%
  in light mode and white to 60% in dark mode, lights the rim more (0.5)
  and curves the last 48 points; 1 blurs up to 2 points and maps black to
  20% in light mode, black to 10% and white to 85% in dark mode, each
  half of the range a straight step. Panes up to 100 points keep their
  material whatever the clarity, which eases in (smoothstep) up to 200.
  On clear glass it only lights the rim and curves the bezel.
- `Glass::paneMaterial` works the material out in PHP, as the reference implementation's; the
  shader, which had the bezel, the rim and the tones fixed, reads them
  from a slot of kind -1 after the glass's quad (`DisplayList::glass`'s
  `$tone`, `GLASS_TONE` the measured one): the bezel in points, the rim's
  light, black's tone in light mode, black's and white's in dark mode,
  the renderer choosing light or dark as before.

## The terminal: Shift-click extends a selection, the scroll multiplier (v1.98)

- the reference implementation 3407c87: a Shift-click moves the end of the selection there is to
  the cell, keeping its anchor, also of one made backwards, by words or
  lines (`Vt\Terminal::extendSelection`: the selection read with
  `GHOSTTY_TERMINAL_DATA_SELECTION`, its end set); dragged on, it follows
  the pointer, scrolling past the top or the bottom (`View::$extending`,
  `ViewInput::extendScroll`). With no selection, as after a plain click
  cleared it, the click selects as ever; Shift over a program taking the
  mouse selects too, as before.
- the reference implementation cbee0b2: `Options::$scrollMultiplier` (`ScrollMultiplier`:
  `$discrete`, the rows a notch scrolls, 3 by default; `$precision`, a
  touchpad's distance scaled, 1 by default), as Ghostty's
  mouse-scroll-multiplier; `Terminal::setScrollMultiplier()` changes it.

## Pages: a gesture's windows, autoplay, throttling, frames, session state, the process (v1.99)

- 07ebe19: `WindowOpenRequest::$userInitiated`, from WebKit's private
  `-[WKNavigationAction _isUserInitiated]` (a click whose handler calls
  window.open() included), else a link's or a form's navigation type;
  the navigations' own `user` flag comes of it too.
- 03ac070: `PageOptions::$autoplay` (`Autoplay::Allow`): the
  configuration's `mediaTypesRequiringUserActionForPlayback` none; a
  window.open() window that does not ask gets WebKit's default back on
  the copy of its opener's.
- 510c23b: `PageOptions::$backgroundThrottling` (`BackgroundThrottling::Off`):
  `inactiveSchedulingPolicy` none and the private hidden-page timer
  throttling, CSS animation suspension and process suppression off, on a
  copy of the preferences when window.open() handed over the opener's,
  and `_setWindowOcclusionDetectionEnabled:` off; private ones looked up
  with respondsToSelector:.
- 3d9d668: `PageOptions::$preloadAllFrames`: the preload script a
  `WKUserScript` not for the main frame only (`WebView::setUserScripts`
  takes [source, all frames] pairs).
- f55d12c: `Page::sessionState()` and `PageOptions::$sessionState`:
  WKWebView's `interactionState` behind the reference implementation's header (its magic, version
  1, the system and the URL each ended by a NUL), so that a state of
  the reference implementation's reads too; `Page::loadFirst` restores it, else loads the URL it
  saved, else the window's or web view's. A window may be made of a
  session state alone.
- 15cb4a3: `Page::processID()`, WebKit's private `_webProcessIdentifier`.

## Diff stripes keep to the content; macos.icon may be an .icns (v1.100)

- the reference implementation ac4e0ff: a deletion bar's stripes, 2 points every 4, are phased
  from the content's top (`Editor::barStripes`), not the bar's: those of
  consecutive lines make one pattern, which scrolls with them.
- the reference implementation fed2cc2: a split diff's filler draws only the stripes crossing
  what shows of it (`DiffSideView::fillerStripes`), each from its bottom
  to its top at -45°, phased from its bottom-left corner: a filler across
  a whole file added is millions of points high, whose stripes the loop
  went through every frame.
- the reference implementation 8820ebb, b553a90: `macos.icon` may be an `.icns` of the app's own,
  bundled as it is in place of the one rendered from `icon`, for an icon
  drawn per size; it is no asset catalog (`hasCatalog`), and one not
  starting with "icns" is refused. `myphp dev` still shows `icon`'s.

## Pages: the theme color, sound and capture (v1.101)

- the reference implementation 9bf2ce4: `Page::themeColor()` ([0xRRGGBB, alpha] or null) and the
  `themeColorChanged` event. The runtime (bridge.js) watches the head's
  `<meta name="theme-color">`s with a MutationObserver and their media
  with matchMedia, parses the content with a canvas as the engine does,
  and tells `{"t":"theme-color","v":"#rrggbbaa"}` (or "" for none) as it
  changes; before the DOM is ready only a color, so that going between
  pages of one color changes nothing. A page without the runtime (an
  image) has none once it loaded or failed (`themeColorPending`, from the
  commit). tests: `src/Native/theme-color.test.ts` (bun), and the parse.
  Chromium pages have none; `Page::topColor()` / `topColorChanged` (UI-38)
  is the color along the drawn page's top edge instead, as Arc's split panes
  take it: the host takes the top row of Chromium's screencast frames
  (`Page.startScreencast`, at most 400 by 400, PNG) and tells the color most
  of it has; each frame is acknowledged a second on, so at most one a second
  comes, and only as the page draws. A clip capture (`Page.captureScreenshot`
  with `clip`) changes the page's viewport for the time of it, which flashed
  the page once a second.
- the reference implementation 37f56f6: `Page::isAudible()` (WebKit's private `_isPlayingAudio`,
  key-value observed: `audibleChanged`), `setAudioMuted()` and
  `isAudioMuted()` (`_mediaMutedState`'s audio bit, `_setPageMuted:`), as
  Safari mutes a tab.
- the reference implementation 95de2cd: `Page::captureState(CaptureKind)`, `setCaptureState()`
  and `captureStateChanged`: WKWebView's `cameraCaptureState`,
  `microphoneCaptureState` and the private `_displayCaptureState`,
  observed, and their setters; a mute set while nothing is captured does
  nothing, as WebKit would keep it. The page's mute mutes the camera and
  the microphone together: while only one of them is muted, the other is
  made live again after it.

## Clips: videos in native UI, animated GIFs first (v1.103)

- the reference implementation 41ec785: `Context::video(VideoPlayer)` shows a clip as `image()`
  shows an image, through an `Image` its player updates as each frame
  comes due (`Image::update`, the frame's slot of the atlas). The player
  (`VideoPlayer::advance`, once a frame) moves the playhead by the time
  the clip showed since the frame that last built it — since the frame
  before, which built it playing too, and since some of the window last
  showed again (`Runtime::$shownAt`, which `windowDidChangeOcclusionState:`
  sets) — decodes the frames due, of which the last shows, and asks for
  the next with `after()`: the window draws one frame a frame of the clip.
  Out of the view, or in a window out of sight (`Runtime::$occluded`, set
  before each build), it stands; with less motion it shows its first frame.
- `VideoDecoder` (`next()`, null after the last; `rewind()`), `VideoFrame`
  (premultiplied RGBA and a duration, 100 ms for none); `GifDecoder`
  through ImageIO (`ImageIO::openFrames`, `frame`: the frame composed,
  its unclamped delay, 10 ms or less shown for 100 ms).

## myphp's requests follow the system's proxy (v1.103)

- the reference implementation d20c33a: `Native\NetProxy::apply` sets each curl handle's proxy
  (CURLOPT_PROXY) as browsers pick it: a loopback host direct (""); when
  any proxy variable of the environment is set, nothing, curl reading it;
  else the system's for the URL, kept 5 seconds a scheme and host
  (WebSockets as their HTTP). `Native\SystemProxy` asks CFNetwork
  (`CFNetworkCopySystemProxySettings`, `CFNetworkCopyProxiesForURL`) and
  runs a setup script (PAC, by URL or text) on the main thread's run loop
  in a mode of its own, for at most 5 seconds; `NetProxy::first` takes the
  first proxy curl can use (HTTP, HTTPS, SOCKS5; SOCKS4 skipped;
  `direct://` first is none). The updater, the fetch and WebSocket
  plugins and a film's requests (`Media\HttpBytes`, `Https`, `Download`)
  go through it.

## Pages: HTTP sign-in and certificate errors (v1.104)

- the reference implementation d9d1ef6: the navigation delegate's
  `webView:didReceiveAuthenticationChallenge:completionHandler:`.
  `Page::setAuthHandler` answers HTTP sign-in (Basic, Digest, NTLM,
  Negotiate; the server's or a proxy's) with an `AuthResponse`: a session
  `NSURLCredential`, or with neither name nor password a rejection of the
  protection space, the server's refusal; without a handler, and for
  other methods (client certificates), WebKit's handling.
- `Page::setCertificateErrorHandler`: while one is set, a server trust
  challenge is checked with `SecTrustEvaluateAsyncWithError` on the main
  queue (WebKit's completion handler copied until then), and one that does
  not verify asks it with the origin, the host, the error and the leaf
  certificate's DER (`SecTrustCopyCertificateChain`, `SecCertificateCopyData`);
  a yes answers with `credentialForTrust:`, a no gets WebKit's handling,
  which fails the load.
- A failed load's URL is its error's string, else its `NSURLErrorFailingURL`
  (all WebKit keeps of a certificate error), else the URL of the
  navigation started last (`didStartProvisionalNavigation`).

## The updater: prereleases, and the window of a background check (v1.105)

- the reference implementation 74f2eed: `Updater::setPrereleases(true)` makes `check()` offer
  prereleases (1.3.0-beta.1) to users who chose an app's beta. With
  updates on GitHub, `Feed::resolvePrerelease` reads the releases through
  the GitHub API, newest first, and takes the highest version
  (`Format::compare`) that is not a draft among those tagged the feed's
  prefix ("v" for the latest release's feed); it stops at the page holding
  the newest release that is no prerelease, so a check stays one request.
  `check()` never offers a version older than the running one, so turning
  it off waits for the release after the prerelease. Feeds of
  `updates.url` are the server's manifest either way. It is off at launch.
- `myphp build --upload` creates the draft release of a version with a
  pre-release part (before any `+`) with `--prerelease`, so publishing it
  does not make it the latest release every installed app updates to.
- the reference implementation be16483: the update window of a background check shows as
  Sparkle's alert does (`Session::present`): in front, with the keyboard,
  when the user asked or the app is active (it used to show behind the
  app's window); while another app is in front it waits for
  `App::onDidBecomeActive` (or its closing), and an app without a Dock icon
  (`App::activationPolicy()` not Regular), which may never become active
  by itself, comes to the front with it (`App::focus`). `App::isActive()`
  is `NSApp.isActive`.

## Drawings at a lower frame rate (v1.106)

- the reference implementation 174a1ca: `Painter::animationFrameRate($fps)` (and
  `Runtime::animationFrameRate` for `Node::draw` callbacks) is
  `animationFrame()` for a drawing that looks as smooth at fewer frames a
  second: a record turning, a slow wave, a level meter. After a frame,
  `Runtime::pace($hz)` gives the refreshes the next frame comes after: 1
  while anything asks for a frame at the display's rate (`needsFrame`:
  `animationFrame()`, a pose, input), else the most refreshes that still
  give the frames a second asked for, so that they come evenly (60, 40 or
  30 of a 120 Hz display's, 60 or 30 of a 60 Hz one's).
- `Metal::requestFrame($view, $every)` sets the display link's
  `preferredFrameRateRange` to the display's rate over `$every` (0, the
  display's, for 1), which has a ProMotion display refresh as often while
  nothing else on it asks for more; a tick before the frame is due
  (`Runtime::due`, half a refresh early at most) draws nothing. A request
  at the display's rate, as an event's, takes the next refresh. Before
  macOS 14, without a view's display link, the timer waits `$every`
  refreshes.
- A paced frame only paints again, as the reference implementation's, since v1.113 (frames that
  only paint again).

## A still subtree kept in a bitmap (v1.107)

- the reference implementation e9796b7: `Node::cache()` keeps what a node paints, with its
  children, in a canvas (`Painter::paintCached`), as Flutter's
  `RepaintBoundary` and SwiftUI's `drawingGroup()`. The canvas covers the
  layer's area on the window's pixel grid (`Painter::layerArea`, the reference implementation's
  `keptLayer.area`): the box grown by its ink's margin
  (`Node::inkMargin`, the shadows' reach and 4 points), and, unless it
  clips, the nodes inside it, through their maps, clipped by those that
  clip; it is kept with the layers of blurs and effects
  (`Runtime::$blurLayers`).
- Each paint still paints the subtree, into the other of the canvas's two
  lists (`Painter::keep`, the reference implementation's `layerCache`), and compares the quads,
  the transforms and the versions of the images painted (`CanvasText`
  records them) with the last: only a drawing that differs, or one with a
  shader, glass, a web view's hole or a canvas drawn inside it, renders
  (`Canvas::rendered`, `CanvasAtlas::drawn`). A canvas not rendered is
  none of the frame's canvases, so the window's `FrameDamage` still draws
  only what changed around it, where any canvas rendered draws the frame
  whole.
- With `blur()` or `effect()`, their layer is the one kept
  (`Painter::layer`). `DisplayList::setBase` takes the node's map to start
  from, so that no map of the window's is written into the layer's list,
  which would differ as the node moves.

## The slug an app's files are named by (v1.108)

- the reference implementation 304f1c5: `slug` in myphp.json (lower-case letters, digits and
  single hyphens, `Native\Build\Slug::PATTERN`) names the update archives
  and deltas (`Publish::write`); the dev app's is its own with `-dev`.
  Without one it is the name's, `Slug::of`, which
  `myphp init` also gives a web project's package: Chinese characters take
  their most common Mandarin reading, each a word (yun-yin-le of 云音乐,
  kanji too), kana their Hepburn romanization (ramen of ラーメン, kitte of
  きって), Hangul syllables their Revised Romanization (hangugeo of 한국어);
  a name of none of them is "app". Names in Chinese had an empty slug
  before, and archives named `-1.0.0-…`.
- The readings are `src/Native/Build/pinyin.bin`, the reference implementation's: the toneless
  readings on its first line, then a big-endian uint16 a code point of
  U+4E00 to U+9FFF, its reading's position from 1, 0 for none.
  `scripts/gen-pinyin.php` writes it from the kMandarin field of Unicode
  16's Unihan (ext-zip, ext-intl), the first reading without its marks.

## Windows that take their page's content's size (v1.109)

- the reference implementation 2311f8c: `FlyoutOptions::$fitContent` (with `$minWidth`,
  `$minHeight`, `$maxWidth`, `$maxHeight`) and `WindowOptions::$fitContent`
  (within the window's own limits) size the window to its page's content,
  as browsers size their extensions' popups; native UI does not fit. The
  bridge's configuration has `fit`, the limits in the page's CSS pixels
  (`Native\FitContent::limits`), and the bridge adds
  `:where(:root){width:max-content;min-width;max-width;min-height}` to
  MyPHP's style sheet, without specificity so that a page's own size for
  `html` wins, a vertical scrollbar's room left out of the widths while the
  content is taller than the maximum height. At DOMContentLoaded, before
  `dom-ready` (so a window shown on `readyToShow` shows at its size), then
  from a `ResizeObserver` on the root and `resize` events, it posts
  `{"t":"content-size","w","h","sw","sh"}`, the root's border box and the
  scrollbars' room, as it changes. The same in every engine: WebKit's
  private `_setSizeToContentAutoSizeMaximumSize:` is not used.
- `Window::fitContentSize` turns it into points at the page's zoom (a
  fraction of a pixel takes one; `FitContent::fit`) and clamps it; the
  vertical scrollbar's room counts only where the content is taller than
  the window may be. A flyout is placed again at it, as `setSize` does. A
  window keeps in its display's work area and changes only in the
  dimension that changed, so a user's resize holds until the content
  changes, and not while maximized or in full screen; a size equal to the
  last it took does nothing.
- `Page::setZoomFactor` (and the zoom menu roles) sends the page its limits
  in its new CSS pixels (`myphp:fit-content`), replaces the scripts of the
  next pages, and fits the last content again.

## The code editor: Dart, GraphQL, R and Scala (v1.110)

- the reference implementation b8a5225: `Languages::named` and `Languages::for` find the four by
  name, extension and file name, each with a `Lexer` as the others':
  Dart (.dart: single, double and triple-quoted strings with `$name` and
  `${}`, raw `r''` strings, nested comments, annotations); Scala (.scala,
  .sc, .sbt: `s`, `f` and `raw` interpolated strings, single and
  triple-quoted, backquoted names, nested comments, annotations); R (.r,
  .R, .Rprofile: strings over lines, raw `r"(...)"` strings, `%op%`
  operators, dotted names); GraphQL (.graphql, .gql, .graphqls: block
  strings, `$variables`, `@directives`, spreads, keys).
- A `LexString` without a close ends where it starts (GraphQL's spread,
  `...`, so that the name after it is no property), as the reference implementation's lexer has
  it: `Lexer::startsWith` takes no empty prefix, so `inString` ends one at
  once.

## Updates from a source the app supplies (v1.111)

- the reference implementation e8cf607: `Updater::setSource(?UpdateSource)` makes `check()` read
  the manifest from the app's `UpdateSource` (`manifest($prereleases,
  $canceled)`, the JSON `myphp build` writes, at most 1 MiB), and the
  `Update` it returns download the archive or a delta through it
  (`open($url, $canceled)`, a readable stream of the file the manifest
  names, by whatever URL or id the source understands); null restores the
  feed of myphp.json. An update service of the app's own, an endpoint that
  needs the user's credentials, a channel chosen while the app runs.
- The manifest's parsing and limits, the sizes, the signatures against the
  build's public key, the staging and the swap are the feed's: an update
  not signed with the key is refused and the app left as it was. Builds
  still need updates in myphp.json (`enabled()`), which give the key.
  `Http::download` and `Http::downloadStream` (a source's stream, read in
  64 KiB pieces, the fiber waiting while it has nothing yet) share one sink
  (`Http::save`): the size, the SHA-256, the progress.

## Untrusted pages (v1.112)

- the reference implementation a9b1c1a: `PageOptions::$untrusted` makes a page someone else's
  whatever its URL, for a plugin's UI or a preview of user HTML served from
  a scheme: `Page::isTrusted` and `trusts` are false (so `trustedOrigins`
  no longer count, and permissions and the schemes' CORS treat it as any
  foreign page). `Page::message` drops its messages above 4 KiB before
  decoding; `Ipc::handle` rejects its calls, `myphp:window` ones too; its
  drag regions do nothing; `Event::emit` and `Event::broadcast` leave it
  out (`Event::emitPage` reaches it). Without the app's handlers it opens
  no window nor the browser, downloads nothing (scheme downloads too), and
  navigates its main frame no further than the origin of its committed
  page (`Page::origin`, a blob:'s its maker's).
- `ProtocolRequest::$page` is the page that made a scheme's request
  (the reference implementation's `CallerPage` of the request's context), the channel of untrusted
  pages to the app.

## Pages' videos in picture in picture (v1.112)

- the reference implementation 10c5033: `PageOptions::$pictureInPicture` sets WebKit's private
  `_setAllowsPictureInPictureMediaPlayback:` (set either way where WebKit
  answers it, as window.open() hands over the opener's configuration):
  the button of a video's controls, its context menu's item and
  `requestPictureInPicture()`. `Page::togglePictureInPicture` calls
  `-[WKWebView _togglePictureInPicture]` when `_canTogglePictureInPicture`
  says it can (a Mac with a Touch Bar), else evaluates the script that
  moves the video playing, else the largest, of the document, as a user's
  gesture (or `exitPictureInPicture()` for one out).
- `Page::isPictureInPictureActive` is `_isPictureInPictureActive` (its
  media controls' alone) or what the bridge last told (`cfg.pip`:
  `{"t":"pip","v"}` at `pageshow` and as a video goes in or out), where
  the reference implementation asks the page's `document.pictureInPictureElement` at once: the same
  answer, without an asynchronous call.
- A main-frame navigation the page lets go turns WebKit's back/forward
  cache off (`_setUsesPageCache:`) while the page leaves with a video out,
  as WebKit restores such a page believing its video still out
  (`NativeWebView::leavingPage`), and on again once one leaves without.

## Sessions: website data stores chosen per page (v1.112)

- the reference implementation 2c51534: `PageOptions::$session` puts a page in a `Session`'s
  WKWebsiteDataStore (`setWebsiteDataStore:` on its configuration; a
  window window.open opens keeps its opener's configuration, and store).
  `Session::newSession($name)` is the persistent session of a name,
  `+dataStoreForIdentifier:` of a version 8 UUID made of the name
  (`Session::id`, the first 16 bytes of SHA-256 of "myphp session
  <name>") on macOS 14, else `+nonPersistentDataStore` kept until the app
  quits, with a warning; `Session::newEphemeralSession()` is
  `+nonPersistentDataStore`, released with the last page using it
  (`attach`, `detach` from `Page::destroy`). `Session::defaultSession()`
  is the default store, whose cookies stay `Cookies`'.
- `Session::$cookies` is a `CookiesModule` (`list`, `set`, `delete`,
  `clear`) on the session's store; the static `Cookies` calls the default
  session's. `Session::clearData($types)` is `removeDataOfTypes:` of the
  `SiteData` bits' WKWebsiteDataTypes this WebKit has (looked up with
  dlsym), `allWebsiteDataTypes` for `SiteData::ALL`.

## A page's context menu (v1.112)

- the reference implementation 2443e26: a page's `contextMenu` listeners (`Page::on`, the reference implementation's
  `OnContextMenu`) hear a `ContextMenuEvent` as WebKit's menu is about to
  open: `MyPHPWebView`'s `willOpenMenu:withEvent:` (after super) hands the
  NSMenu, when it is WebKit's (an item does `forwardContextMenuAction:` or
  bears a `WKMenuItemIdentifier`), to `Native\ContextMenus::show`. It
  describes the items as `MenuItem`s, each retained and numbered
  (`MenuItem::$webKit`), named by `ContextMenus::name`: the shared names of
  `ContextMenuEvent`'s constants for WebKit's identifiers, else the
  identifier, else WebKit's tag or AppKit's action.
- What was clicked is the page's: the bridge's capturing `contextmenu`
  listener posts `{"t":"context-menu",x,y,l,lt,i,m,s,e}` just before the
  menu opens, which counts when it lies where the pointer opened the menu,
  at the page's zoom (`ContextMenus::recordOf`).
- A menu the listeners left as it was (`ContextMenus::same`) is WebKit's;
  otherwise the NSMenu is emptied and filled again: WebKit's items, each
  once (`onceEach`), renamed, enabled, checked as the listeners set them,
  a submenu filled again only when changed (keeping Services as AppKit
  fills it), and the app's items built as its other menus'
  (`Menu::buildItem`); separators tidied. Prevented, or a null menu, leaves
  it empty, and an empty menu's tracking is cancelled on the next turn, as
  WebKit pops up no other until it closes. A `Menu` made for the event is
  `transient`: changing it re-installs no menus. `Menu::remove` (the reference implementation's
  `Remove`) removes items by id, from submenus too.

## Frames that only paint again (v1.113)

- the reference implementation's repaintFrame, which myphp had left out (every frame built the
  view): while nothing but drawings move, a frame paints the last frame's
  nodes again at the time of this one, without building or laying out the
  view, and so costs only its painting (in `tests/bench.php`'s views, a
  fifth to an eighth of a frame's PHP time).
- What paints asks for frames of its own: `Runtime::$painting`, set while
  the window (and `Headless`) paints, makes `animationFrame()` a frame at
  the display's rate that only paints again (`repaintFull`), and `after()`
  one when it is due (`repaintAt`); `animationFrameRate` was already
  paint's. An indeterminate progress bar asks as it paints, the spinner
  for its next spoke, a content transition, a caret painted from the time
  too. The build's own asks (`Context::animationFrame`, `Context::after`,
  `needsFrame`, a tip, a toast, a caret's blink) build.
- `Runtime::pace` decides, after the paint, whether the next frame may
  only paint again: no build ask. The window asks for it
  so (`Metal::requestFrame($view, $every, true)`, `View::wake($view, $s,
  true)` for `wakeRepaints()`); any other ask since, an event's or the
  app's, makes the frame build (`Metal::repaintAsked`, false for a frame
  no ask asked for, as a resize's). The draw callback then paints again
  only when `Runtime::mayRepaint`: no event pushed since (`Input::$pushed`),
  none queued, the window at the size, scale and zoom the view was built
  at, nothing opened, no inspector open (`beginRepaint`: the frame's clock,
  what paint asks cleared, the build's timers kept). It neither answers
  the window's asks nor sets the cursor again, as nothing built them.
- Memos keep a drawing's paint asks: `memoPaintEnd` keeps quads only when
  `repaintAt` did not change either, so a memo's drawing that asks again
  is painted, not replayed.
- the reference implementation e39bd36, the drawings that asked alone: the window's paint notes,
  for each `draw` or `drawOver` callback that asked to be painted again
  (`Painter::callDraw`: an ask of `Runtime::paintAsked` while it ran), its
  quads and the list's state as it began (`DisplayList::state`: the map,
  the mask, the opacity, the clips), and keeps the list as painted
  (`Painter::endParts`, `DisplayList::snapshot`: its quads and
  transforms). A frame that only paints again then calls those callbacks
  alone, each from its state, after the last frame's transforms
  (`loadTransforms`), and puts their quads in the place of those they
  painted (`Painter::repaintParts`). An ask from anything else (a progress
  bar, a spinner, a content transition, a drawing in a layer or a canvas
  of a blur, an effect or a cache), a drag, the inspector, or a list with
  glass, holes, shaders or wide colors paints the window whole, and so
  does an atlas that starts over as the parts paint.

## Rings and shadows drawn in bands (v1.115)

- the reference implementation 780796c (and the cut around a core before it, which myphp had
  not): a ring (`DisplayList::ring`), a border-only box (`box` of a
  transparent color with borders: focus rings, outlines, card borders,
  circles) and an outer box shadow with the box casting it (`boxShadow`)
  write nothing inside their holes, the ring's or border's inside and the
  caster, nor a ring outside its outer edge; yet the shaders evaluate the
  shape in every pixel of the quad. `UI\Bands::plan` cuts such a shape,
  upright, through no map nor mask, into bands of rows, each holding only
  the columns between where the outer edge may reach and where the inner
  one certainly covers (2 points from either edge), with as many bands
  across the corners as pay for their pieces (a piece costs 1024 square
  points, the reference implementation's 4096 pixels at a scale of 2), or none when drawing whole
  costs less. `DisplayList::inBands` draws the quad once a piece, a copy
  with its clip cut to the piece (its slots too, for a box), rather than
  a draw call with a scissor each.
- The vertex shader draws an upright SDF quad only within its clip
  (`quad_vertex`, its `local` from the quad's center wherever the corner
  is): the fragments outside it, which it discarded, are not shaded, for
  the pieces as for anything a scroll view or a clip cuts.
- In `tests/bands_test.php`'s cases a circle a point wide shades 25k
  square points rather than 90k, a card's border alone 7k rather than
  150k, a circle's shadow 45k rather than 62k; the pieces never overlap
  and hold every point where the shader may draw, a point nearer.

## Automation from another process (v1.116)

- the reference implementation fe62eb8: `Plugins\Automation\Automation::plugin()`, added with
  `App::use` in the runs an app is driven in, listens on the Unix socket
  `MYPHP_AUTOMATION` names (mode 0600, made under umask 0177; a stale
  socket replaced, a live one or another file left alone) and answers
  newline-delimited JSON requests: `windows`, `tree`, `act`, `input`,
  `menu`, `capture`, `eval` and `idle` (`docs/automation.md`).
- `Protocol` is the protocol without the app: it decodes a line (big
  numbers as strings), checks params as the reference implementation's `DisallowUnknownFields`
  and types do, and answers with an array, or with a function that gives
  the answer once ready, which `idle` is: the run loop has one thread, so
  a waiting request is polled, not slept on. `Server` polls the socket on
  the run loop every 5 ms (`App::after`, as `SingleInstance` polls its
  own), answering each connection's requests in order up to one waiting;
  `AppDriver` is the app's side.
- The runtime's side: `Context::key` records its key on the node
  (`Node::$key`); `Runtime::automationTree()` describes the last frame as
  for VoiceOver, whether or not it reads the window, with those keys, and
  `act` pushes the `['access', …]` event VoiceOver's actions push.
  `Metal::framePending()` is the reference implementation's `frameAsked`: an ask whose frame has
  not been drawn.
- Input goes to the content as its view's events: pointer and wheel
  events into `Input`, a move while a button is down as a drag; keys as
  AppKit key events through `View::automatedKey`, the keyboard's path but
  typing nothing (only keys that type no character, or with Command or
  Control, reach the text system, which makes their commands), as the reference implementation's
  key events whose text comes in text events; `text` events as
  `insertText:`. `menu` performs the main menu's item by its titles
  (`performActionForItemAtIndex:`), as the reference implementation's darwin test hook does.
- IDs go as the unsigned decimal digits of the node's 64 bits, and come
  back through two 32-bit halves, as PHP's ints are signed.

## Nodes ignoring input, sextants, diskutil (v1.117)

- the reference implementation d40aa87: `Node::ignoreInput(bool)` keeps a node and those inside
  it (`ignoringIn`, set as `record` goes down, as `disabledIn` is) out of
  the pointer (`$passing`, which `under` and so hovering, clicks, the
  wheel and the cursor go by), the focus order, and text selection, and
  takes the focus from it as it is recorded; it still paints and stays in
  the access tree with its role, name and press, but not focusable nor
  stepped (`accessDetails`, `accessAction`'s FOCUS, INCREMENT and
  DECREMENT, `accessFocus`). A button a row shows on hover stays built
  and described at rest without taking the row's press. The inspector
  shows it as `pointer-events: none`, not keyboard-focusable.
- the reference implementation 003c212: the terminal draws the sextants of the legacy computing
  symbols (U+1FB00 to U+1FB3B) across the cell, two columns by three
  rows sharing their edges (`Box::sextant`), as the quadrants are: a QR
  code of them, as Expo prints, is solid where fonts left gaps.
- the reference implementation 58c3edc: `Dmg::convertArgs` converts the writable image with
  `diskutil image create from --format ULMO` where diskutil has the verb
  (macOS 27, whose `hdiutil convert` fails with "Resource temporarily
  unavailable"), else with `hdiutil convert` as before.
- the reference implementation 0cb6d05 (macOS's half): a view's first frame, long after any last
  one, draws at once from the run loop (`Metal::requestFrame`'s
  `drawLater`), not at the display link's tick, which a hidden window
  never has; but a window of native UI made hidden asked for none until
  it showed, so it never became ready to show: v1.120 asks for it. the reference implementation
  2b66322 has nothing to port: its waking observer called into Go;
  myphp's run loop has no observer.

## the reference implementation's names for videos (v1.118)

- The videos of native UI take the reference implementation's names: `Context::video`,
  `UI\VideoPlayer`, `UI\VideoDecoder` and `UI\VideoFrame` (v1.103's
  `Context::clip`, `ClipPlayer`, `ClipDecoder` and `ClipFrame`), as
  the reference implementation's `ui.Video`, `VideoPlayer`, `VideoDecoder` and `VideoFrame`; the
  method no longer reads as `Node::clip`, which clips a node's children.
- What held those names moved aside: a `Media\DesktopPlayback`'s film shows with
  `Context::videoSurface` (its node's `$movie`), and the player laid out as
  the full desktop app's is `UI\DesktopPlayerWindow`, built by
  `AVPlayerViewController::view()`, `mediaPlayerSettings`, `mediaPlayerWelcome` and
  `mediaPlayerHistory`; its tests are
  `tests/mediaplayer*_test.php` and `tests/media_*_test.php`. What they
  store (settings, history, positions) is named as it was. The sections
  above and below speak of them by their present names.

## A smoke test on the Mac, grid margins (v1.119)

- `examples/automation` is an app the automation plugin drives (a
  counter, a field, a row whose Delete ignores input at rest, a ring, a
  border and a shadow drawn in bands, a window made hidden that shows
  once drawn, a page), and `scripts/smoke-automation.php` drives it on a
  Mac through the socket, a check a line: the plugin against real
  windows, `ignoreInput` under a real pointer, `readyToShow` of a hidden
  window, and the capture saved as `smoke-automation.png` to look at.
  `tests/examples_test.php` builds its view headless.
- A grid child's automatic margins take the room it leaves in its area,
  which it is then not stretched over, whatever `justifySelf` and
  `alignSelf` say; right to left, physical margins
  keep their side.
- The open items below keep only what falls short; what was done there
  went to its section.

## What the smoke test found (v1.120)

- A window of native UI made hidden (`WindowOptions::$hidden`) asks for
  its first frame as it is made, which draws while it is hidden and makes
  it ready to show: `on('readyToShow', fn() => $w->show())`
  never showed one before.
- `Page::eval` of statements crashed the app: it tries the code as an
  expression, and on WebKit's SyntaxError asks again as a function's
  body from the completion handler. A block made then let go of the spent
  ones, the handler running among them, which WebKit released once it
  returned. A once block (`ObjC::block`) is spent once its closure
  returned, not as it is called.

## A part of the window in another theme (v1.121)

- the reference implementation afdd70d: `Context::themed(?Theme $t, $pad, $gap, $grow)` opens a
  column whose children build with `$t`: it sets
  `$c->theme`, which `end()` gives back (`$outerThemes`, by the column's
  object), and gives the column `$t`'s background, text color and size,
  as the root has the window's. A node built in the scope paints with
  its theme (`Node::$theme`, which the painter already took in place of
  the window's, for the inspector's panel): focus rings, selections,
  scroll bars, fields and draw callbacks follow it. A node an overlay
  builds at the root while the scope is open (popovers, menus, tooltips,
  dialogs) takes the theme and its text color and size as its own. A
  scroll container keeps its theme's bar width (`$scrollAxes`), which
  the pointer takes its bars by. The text style under what nodes set is
  the window's theme's, whatever theme builds first.

## What the deviations' review aligned (v1.122)

- Markdown: a paragraph of images sizes each with `maxWidthPercent(100)`
  and `aspectRatio`, as the reference implementation's, not by the width its row had last frame;
  code blocks read left to right in a right-to-left interface.
- A wrapping row's lines: their children's widths (`Layout::lineMain`)
  bound the content's least width by the largest, as `arrangeFlex`
  does, and a child of an aspect ratio is as high as its width there
  makes it (`lineHeight`), in measuring and arranging alike; `reverse()`
  lays each line from the far side.
- `ListState::visible()` and `atEnd()` (the reference implementation's `Visible`, `AtEnd`): the
  rows of the last frame some of which showed; a frame that changes them
  for a view that read them builds again. `GridState::scrollTo` takes an
  alignment.
- The window losing the keyboard while a press is held (the reference implementation's
  `SurfaceBlur`): a node taking its input gets the release that will not
  come, the press ends clicking nothing, a selection stops being dragged.
- The pasteboard lists a TIFF as `image/png`, which `readData` converts,
  as the reference implementation's.
- A web view in native UI has a node of its page in the access tree
  (`AccessNode::$webView`), inside which VoiceOver finds the page's own
  elements and the automation plugin marks `webView`.
- Assistive technology selects a rich text editor's text: `SELECT_TEXT`
  on a node taking its input as it comes is an `InputEvent::SELECT`
.

## the reference implementation's setter names and draw signature, visual arrow keys (v1.123)

- The box setters take the reference implementation's names: `alignItems()` (was `align()`),
  `radius()` (`round()` gone; one radius, or four corners),
  `minWidth()`/`minHeight()` (was `min($w, $h)`), and
  `border($width = 1, $color = null)` (the arguments in the reference implementation's order,
  the border within the node's size). Apps calling the old names need the
  same rename.
- `Node::draw()` and `drawOver()` call `$fn(Painter $p, array $r)`, the reference implementation's
  `Draw(func(p *Painter, r Rect))`: the node's box and a painter over the
  display list with the theme it paints with (`$p->theme()`). Framework
  code that paints what the painter has no method for reaches the list
  through the `@internal` `displayList()` and `textPainter()`.
- Left and Right in selectable text move by visual graphemes, the reference implementation's
  `visualNext`: the caret moves with the layout's `moveCaret` and keeps
  its affinity (`TextSelection::$affinity`), crossing to the text before
  or after in reading order at either end.

## the reference implementation's October 31 changes on macOS (v1.124)

- Message dialogs: `MessageOptions::$destructiveButtons`
  sets apart the buttons that delete or can't be undone
  (`setHasDestructiveAction:`, macOS 11 and later); a `$defaultButton` of
  -1 leaves Return to no button. Escape and Cmd+. activate the cancel
  button also when it is the default, through a local monitor of the keys
  (`Dialog::runAlert`), as a button has one key equivalent, Return's then;
  a key the input method composes with in a prompt's field stays its. A
  `$cancelButton` of -1 is the first button labeled Cancel or No. Prompts
  and logins cancel the same way.
- A tray's bounds are those of the copy of its icon the user last
  clicked: macOS 26 shows a menu bar item on each display
  from one window; the click's place in the window, taken from the
  pointer's on screen, finds the copy, kept while the window keeps its
  frame. A flyout goes on the display clicked, and a press on that copy
  is the icon's.
- `decimalInput`, described with `numberInput`; a
  `field()` shows the error an input inside it reports first, and joins
  its own description to the input's.
- Delta updates: the suffix search compares at most 64 KiB of a match
, so a long one at a shifted alignment, which diff steps
  through byte by byte, no longer takes time quadratic in its length.
- The wheel over a diff's separators already scrolled it, the scroll
  going from the innermost node out to the editor; a
  test keeps it.

## numberInput as the reference implementation's (v1.125)

- `numberInput` caught up with the reference implementation's `NumberInput`, as `decimalInput`
  was made: its − and + padded Space(1) by Space(2) (`stepButton`, which
  both share), disabled at the bounds, the text showing the value they
  stepped to; its field telling assistive technology its range, value and
  step; the row not shrinking.

## The editor's scroll bars, web views scrolling the UI around them, buttons' padding (v1.126)

- The code editor's scroll bars (the reference implementation's 6b172e2, 5e6b296): their thumbs
  and the carets' marks show while the pointer is over the editor, or
  drags a thumb, as a scroll container's do; the marks of changes,
  matches and diagnostics always. No track is drawn under the thumb.
- `WebViewOptions::$scrollToContainer` (the reference implementation's 2f67b1c, macOS's part):
  the web view's `scrollWheel:` hands the event to the window's content
  view (`View::scrollWheel`, which its own wheel goes through), by lines
  for a mouse's wheel and by pixels for a touchpad, momentum included;
  the page never scrolls with them and still takes presses, keys,
  selection and a pinch.
- A button's `padding()` sizes it, as the reference implementation's Padding: `makeButton` notes
  the padding and size it made (`Node::$madePad`), and layout makes the
  button as much bigger or smaller as the padding set is
  (`Layout::repad`), on each side not given a size. The − and + of
  `numberInput` and `decimalInput` take the reference implementation's `padding(Space(1),
  Space(2))`.

## The code editor's hover where it shows (v1.127)

- The editor's hover and completions attach to boxes at the text hovered
  and at the caret, laid out in the frame
  they show in: the hover no longer showed over its line for a frame,
  placed by the height its panel had the frame before, and then jumped
  above it. It goes below the line where there is no room above, as an
  attached box does; the default hover's room under it is its margin.
- The hover is asked for once the pointer rested 300 ms (`Hover::DELAY`)
  and fades in over 100 ms as it first shows (`Hover::FADE_IN`, its
  `shownAt`), as VS Code's, unless the desktop asks for less motion
  (upstream-deviations.md).
- examples/code-editor opens a PHP file first (`Greeter.php`, the Go
  server's counterpart), and completes the keywords of a file's language,
  PHP's or Go's, rather than Go's in all.

## PHP in the code editor, the gallery's files (v1.128)

- PHP's tokenizer is `PhpLexer` around the lexer of C-like languages:
  heredocs and nowdocs go on to their closing label, indented or not,
  a heredoc's `$name`, `{$expression}` and escapes standing out in it;
  `#` starts a comment but `#[` an attribute; `<?php`, `<?=` and `?>` are
  tags; a name after `->` or `?->` is a property. It finds what is its
  own in the lexer's tokens, outside strings and comments, lexes the line
  up to it with the lexer, and goes on after it. Inside a heredoc its
  state is the mode (0xf0, 0xf1 a nowdoc) and the label's number, within
  the 40 bits Markdown holds for its code blocks. `enum`, `exit` and `die`
  are keywords, the scalar types and `self` and `parent` types.
- examples/code-editor's PHP file shows an enum, an attribute and a
  heredoc; the gallery's file list and tree are a PHP project's.

## Texts and rows wrapping where they are laid out (v1.129)

- A text given a `maxWidth()` narrower than its lines wraps there
  (`Layout::wrapTexts` compares its width with its natural one, `natW`,
  which the largest width does not cut), as one its container narrows:
  the gallery's line under "Live data" ran past its card.
- A wrapping row arranged at another width than it was measured at, as
  one given none (`wrap(0)`, which the gallery's rows are) or last
  frame's, is measured again at that width in the same frame
  (`wrapTexts`' second pass), as high as its lines: the rich text
  toolbar's second line went under the editor, and a frame was asked
  for after each. Its lines break at its children's flex base sizes,
  their `basis()` or their content's within their least and largest
  (`Layout::lineSizes`, the reference implementation's hypothetical sizes): the Charts page's
  cards of basis 320 went four to a line, squeezing Live data.
- The scroll containers' offsets are those the frame began with in that
  second pass (`Layout::$scrolled`): the first, measuring the rows on one
  line, had kept them within a shorter content, and the Charts page did
  not scroll, nor Styling and Motion to their ends.
- `alertDialog()` and `modal()` build in an overlay (the reference implementation's Overlay and
  DialogBase), over the whole window and centered in it wherever they
  are built: built in a page beside a sidebar, they were placed from the
  page's corner; a modal's panel is no larger than the window less
  Space(10).

## Interactive glass lit by the pointer (v1.129)

- `Glass` with `interactive` follows the pointer over its node as it
  follows its press: `buildMaterial` animates `$lit` to 1 while the node
  is hovered, within 150 ms (at once with Reduce Motion, as `animate()`
  is), and `paintMaterial` lays a veil over the glass by it, white at 10%
  in a dark theme and black at 5% in a light one (upstream-deviations.md).
- `DisplayList::rect`, `ring`, `gradient` and `glass` keep a radius to
  half the shorter side, as CSS's radii are: past it the shader's corners
  came to points, as a capsule's glass and its veil did (the gallery's
  Done, radius 20 on 38 points).
- While a press is held, the nodes under the pointer as it began keep
  their hover as long as the pointer is over them, the topmost and those
  around it (`Runtime::hitChain`, kept with the press; the reference implementation's Hovered),
  as well as the node pressed and those around it: a press on a page
  inside a part that takes presses around it, as the gallery's router,
  had left only that part hovering, and the page's scroll bars hid until
  the release.

## A diff's horizontal scroll bar, the gallery at a narrow window (v1.130)

- The code editor's horizontal scroll bar: it shows for
  an editor as high as its content and for the old side of a split
  diff, which no longer turn off both bars, only the vertical one; it
  goes at the bottom of the part of the editor the window shows
  (`Editor::$hbarY`, from the painter's visible rect), and its track
  (`hTrack`) leaves room for the vertical one only where that takes room.
- The gallery, checked page by page at 980 × 690 and 700 × 560, left to
  right and right to left, light and dark: the chat's bubbles took
  `maxWidthPercent(0.72)`, under 1%, and squeezed their text (72); the
  rows of buttons of Overlays and of Motion's list and counters wrap at
  a narrow window. A chart's axis labels, centered on their ticks, reach
  past the plot on purpose; the Styling grid's fr columns, as the reference implementation's, take
  no less than their share, so its labels pass them at the narrowest
  window.

## The gallery at the narrowest window (v1.131)

- At the narrowest window, 640 points, the grids of cards (`cards()`) go
  one to a row below a window of 880, where two would be narrower than
  300 and their tiles, lists and flip card ran past them; the List page's
  tree and table wrap, the table no narrower than 360, its notes no
  longer past its edge; the Languages page's rows of locales wrap, the
  date under the number, as an Arabic date has no break narrower than
  the room left (and a Persian one ran past the card); the Drawing page's
  bars and wave fit the box's width, the wave no longer drawn past it.
  The Markdown page's six reveal units stay wider than the page there,
  and scroll with it.

## The gallery against the reference implementation's, pixel by pixel (v1.132)

- The gallery and the reference implementation's, built as apps side by side on the Mac, their
  windows captured and compared pixel by pixel, page by page. What did
  not match, and why:
- Text: a glyph goes where Core Graphics puts it, at one of up to five
  positions within a pixel left of its pen (`CoreText::positions`, the
  bitmaps rasterized at that offset and cached by it, a line's quads by
  where in its pixel it starts), on the whole pixel at or below its
  baseline (`CoreText::baseline`); the pens were rounded to whole pixels
  and the baselines to the nearest, half a pixel up and a little right,
  and a line's quads landed between pixels, sampled soft. Weights 500
  and 600 are those weights (a text with a weight of its own lays out in
  the text system, in the size it was given, `Node::textLayout`), not
  bold; `Font::MONO` is the system's monospaced font, SF Mono, not the
  user's fixed-pitch one, Menlo; tabular digits where the reference implementation asks for them
  (calendar, date and time inputs, the find bar's count); a cut line
  keeps the characters that fit whole, the spaces before its ellipsis
  left out; a line that reads right to left starts at the right of its
  box; text wrapped at the width it was given is as wide as that.
- Fills: their edges on whole device pixels (`DisplayList::$pixels`, the
  window's backing scale), borders and rings whole pixels wide, one at
  least, as the reference implementation's `snap` and `borders`; the shader's coverage over a
  pixel, not a point (`cover`), as the reference implementation's: edges were two pixels soft.
- Controls: a field's text and a search field's glass inside its border
  (`Runtime::FIELD_INSET` 11, `FIELD_INSET_Y` 7: the border takes room);
  absolute children placed in the padding box, inside the border
  `border()` draws; an automatic margin takes what the node's largest
  leaves (a chat's bubble at 72%). The stepper, the rating's stars, the
  range slider's ticks, the segmented track, the color well, a check
  box's border and a bordered face with an alpha of its own are the reference implementation's.
- A window out of sight draws nothing: its frames wait for the display
  link, which ticks once some of it shows (`Metal::requestFrame`, the reference implementation's
  `RequestFrame`), as the reference implementation's live chart stops while covered.

## Continuous corners and upstream's scroll bars (v1.133)

- Corners: continuous, as macOS draws its own and the reference implementation's shader does on
  darwin (`contCorner`, `contDist`, `contValue`, `contCoverage`, ported
  into the shader as `shapeCover`): fills, boxes and their borders,
  rings and sharp shadows; square corners covered by the pixel's area.
  A blurred shadow's corner is the continuous one (`contInset` along
  each row, the reference implementation's `shadowX`), and an image's (`imageValue`, softened
  over a pixel of the screen as before).
- Clips with rounded corners: a node that clips
  both ways, or scrolls, cuts what it holds by the box inside its
  border, each corner's radius less the wider border beside it, through
  the list's mask (`DisplayList::roundedMask`: no image, the radii where
  the slot would be), covered as `contCoverage` covers; `Painter::clip`
  takes a radius. One at a time: inside another, or through a
  transform, a clip cuts by its rectangle, and a `clipMask` inside one
  takes its place. An image under a mask is still snapped to pixels.
- Scroll bars: `Scrollbar` is a value, as the reference implementation's `ui.Scrollbar` (box,
  direction, view, content, offset: `scrolls()`, `thumb()`,
  `offsetAt()`), painted by `Painter::scrollbar` with a
  `ScrollbarState` (dragging widens the thumb); the editor, rich text
  and the terminal use it, their bars showing while the pointer is over
  them. A web view takes the click that brings its window forward
  (`acceptsFirstMouse:`).
- The view tracks the pointer while its app is active, as the reference implementation's
  surface does (`View::TRACKING`), not always: an app behind another
  keeps the hover the last event left.
- The gallery: the radial bar is the reference implementation's, from the right, mixed in Oklab;
  Overlays' row of buttons no longer wraps, its card shrinking and its
  label wrapping, as the reference implementation's.

## Upstream's October 31 and November 1, and the Wavelength example (v1.134)

- Text: `Node::dottedUnderline()` and `Span::$dottedUnderline` (the reference implementation's
  DottedUnderline), square dots as thick as the underline every three
  points, or two dots' widths apart (`Painter::dots`), in the decoration's
  color and thickness; the inspector says `underline dotted`.
- Inputs: `placeholderColor($rgb, $alpha)` colors a text input's or a
  text area's placeholder for the frames that ask, an alpha of 0 hiding
  it; `caretWidth($w)` paints the caret that wide on whole pixels, one
  at least, 0 none (`Painter::caretWidthOf`), the layout and the input
  method's place as they were.
- `Node::scrollbars(false)`: a scroll container or a
  list that shows no bars, which take no press (`Runtime::$barsShown`
  leaves it out); a thumb dragged as they hide lets go.
- `Context::instant()`: whether this frame settles what
  animates (`disableAnimations`).
- Markdown: `Options::$anchor` and `$anchorVersion` scroll the view to a
  heading's slug when the document first shows, when another replaces
  it, and when either changes; `onLink` still gets `#a-heading` links,
  and sets the anchor to route them. `Theme::$linkWeight` is the least
  weight of link text, code in a link too, which keeps the code's face.
- The Edit menu: a menu holding an editing role's item,
  or a speech one, enables its items as the first responder answers
  (`setAutoenablesItems:`); the view answers for the editing roles
  through `Input::$commandEnabled`, `Runtime::commandEnabled`, which
  routes as the `edit` event does: a node taking its input takes all of
  them, a text input or selectable text as `editCommandOn` says (its
  context menu's items go by it too), else whether a shortcut of the
  command's key that the last frame asked for would take it
  (`Runtime::$askedKeys`); the speech items are disabled, as native UI
  does not speak. The menu target answers for the app's items as the app
  set them; a role's item the app disabled targets it, which lacks the
  action (`Menu::applyEnabled`). Paste and Match Style reaches the view
  (`pasteAsPlainText:`) and pastes into a field; a disabled field or
  paragraph takes no command.
- Assistive technology sets the value of a node with a text client of
  its own and no editor (`handleTextInput`), its whole text, and inserts
  text in place of its selection, focusing it; disabled, neither
  (`RuntimeAccess::clientOnly`).
- The updater's `availableVersion()`: the
  version the last check found, cleared by a failed or up-to-date check
  and by Skip This Version, kept by Remind Me Later and by an update
  installed until the relaunch; `onChange` tells it.
- A message's Escape, as the reference implementation's `CancelButton`: a `cancelButton` of 0,
  the default, is the first button labeled Cancel or No, else the first,
  even a destructive one (`Dialog::cancelFor`); -1 is none, Escape then
  doing nothing; myphp's -1 was the label search and 0 the first button
  until v1.134.
- `examples/wavelength` is the reference implementation's examples/video: a GIF looping behind
  the window's content, paused and played by a button.
- `Native\VideoDecoder`, which decodes a film's keyframes into
  thumbnails, is `Native\ThumbnailDecoder`, apart from `UI\VideoDecoder`,
  the reference implementation's interface of videos' frames.

## IINA's menus of the player (v1.135)

- `UI\MediaPlayerMenus` builds IINA's Playback, Video, Audio and
  Subtitles menus (MenuController and MainMenu.xib, item for item, in
  the app's locale: the titles are IINA's strings), File's Show Current
  File in Finder, Delete Current File and Save Current Playlist…, and
  Window's Log Viewer, of the player in front. `key($s)` names what they
  are built of, the player and its key bindings; examples/video builds
  its menu bar again when it changes, as a player's window frames,
  gains or loses the focus, or closes.
- Keys: each item IINA binds (`BOUND`, updateKeyEquivalentsFrom's table)
  takes the key of the first binding that does what it does
  (`sameAction`, IINA's sameKeyAction: a seek's `relative` aside and its
  `exact` kept, a step's number within the item's range); the binding's
  number is the item's step and its title ("Step Forward 10s").
  `accelerator()` turns mpv's key into a menu's (Meta as Cmd, a capital
  as Shift and its letter, mpv's names as AppKit's keys).
- As a menu opens (`MenuItem::$onOpen`, the submenu's NSMenuDelegate
  `menuWillOpen:`), it is built again and its items take the titles,
  checks and states of the fresh ones (Pause or Resume, the panels'
  Show or Hide, Speed:, Volume:, the delays, the loops, Float on Top,
  Mute); the lists (Playlist, Chapters, the tracks, Aspect Ratio, Crop,
  Rotation, Encoding) are made anew (`MenuItem::setSubmenu`, which
  `Menu::refill`s the NSMenu, forgetting the old items' clicks).
- `MenuItem::$alternate`: the item shows in place of the one before it
  while Option is held (Next Frame under Step Forward, the slight
  steps); an alternate of no key takes Option's mask alone.
- Clicks act on the player directly, or through `AVPlayerViewController::perform`
  for what the window's frame does (the panels, full screen, the window's
  size), which `DesktopPlayerWindow::performed` carries out as the next frame
  builds.
- A key without Command or Control reaches the focused field, the text
  client or a node taking text before the menus' key equivalents
  (`performKeyEquivalent:` of the view first responder): IINA's menus
  take Space and the arrows.
- New with them: `AVPlayerViewController::jumpTo` (Jump to…, IINA's VideoTime
  read by `videoTime`), `openScreenshotFolder`, `setAspectRatio` and
  `setCropRatio` of IINA's ratios, `setSubEncoding` (the subtitle files
  read again, `Player::reloadSubtitles`, as mpv's sub-codepage and
  sub-reload), `saveDownloadedSubtitle` (a subtitle downloaded, its file
  `Player::subtitlePath` in the temporary folder, copied where the user
  says), `fullScreen()`; the window sizes take the settings'
  `usePhysicalResolution`.

## The picture's adjustments (v1.136)

- IINA's video equalizer (SidebarVideoPane's EqualizerView): a row an
  option of mpv's brightness, contrast, saturation, gamma and hue, its
  small slider -100 to 100 filled from 0, a button back to 0. Set by
  `AVPlayerViewController::setVideoEqualizer`, told as IINA's OSD with a bar of
  it (`say(…, 'eq:brightness')`), by key bindings' set, add, cycle and
  cycle-values of the five properties too, and kept from film to film,
  as mpv keeps its options.
- `Player::setVideoEqualizer` gives `Renderers::setPictureFilters` the
  five, which sets the display layer's `filters`: CIColorControls
  (brightness / 100, 1 + contrast / 100, 1 + saturation / 100),
  CIGammaAdjust (power 8^(-gamma / 100): mpv's gamma 8^(gamma / 100), the
  colors raised to its inverse), CIHueAdjust (hue / 100 × π); none when
  all are 0, so the picture, HDR too, is as it was. The view hosting the
  layer says `layerUsesCoreImageFilters`, which AppKit asks of a view
  whose layer has filters.
- Flip and mirror (Video > Flip, IINA's flip and mirror commands): the
  window's crop view, which holds the picture's view, reverses it with
  its layer's sublayer transform (`Window::reverse`), about the middle of
  its bounds from the anchor point AppKit gave it (a CATransform3D,
  `ObjC::MAP`'s `M`). mpv flips before it rotates, so a quarter turn
  swaps the two (`Player::reversed`); a reversed picture is not plain,
  so the window lays it out.
- The HDR switch under hardware decoding, as IINA's: shown for an HDR
  film (`Player::hdr`: PQ or HLG in BT.2020's or P3's primaries, as the
  container says) on a screen of extended dynamic range (NSScreen's
  `maximumPotentialExtendedDynamicRangeColorComponentValue`), the
  settings' HDR mode as each film opens, switched for the film playing.
- Fit to Screen (and the settings' fit screen as a film opens) makes the
  window as large as the screen's visible frame takes, larger as well as
  smaller, as IINA's `shrink(toSize:)` fits; until v1.136 it only shrank.

## IINA's Inspector and the audio device (v1.137)

- `UI\MediaPlayerInspector` is IINA's Inspector, Window > Inspector
  (Cmd+I): a window of the HUD's material (`vibrancy: 'hud'`, its
  content `themed(Theme::dark())`) of 456 by 481 under a compact bar of
  its title and the tabs General, Tracks, File and Status, each laid out
  at the xib's places (labels 11 bold, values 11, N/A in the disabled
  text's color where nothing is known, IINA's setLabelColor). It shows
  the player whose window was last in front (examples/video's
  `$lastActive`, IINA's PlayerCore.lastActive, the first player's before
  one came in front), built again each second (`Context::after(1)`,
  IINA's timer). In front, it leaves the menus the player's
  (`MediaPlayerInspector::window()`), as IINA's utility panel leaves the
  player the main window.
- What it shows is laid out as IINA's, but named by what MyPHP plays
  with, not mpv (which it does not use): the decoders VideoToolbox (the
  display layer's), libdav1d (AV1 in software), AudioToolbox (the audio
  renderer's), MyPHP's Vorbis and subtitles (`Player::videoDecoder`,
  `audioDecoder`); the outputs AVSampleBufferDisplayLayer and
  AVSampleBufferAudioRenderer (`Player::VIDEO_OUTPUT`, `AUDIO_OUTPUT`);
  the container by MyPHP's reader of it, Matroska, MP4, MPEG-TS, HLS,
  else AVFoundation's (`fileFormat`). The codecs by their short and full
  names, the primaries and transfer by their standards' short names (the
  container's H.273 codes, guessed by the picture's size where it says
  none), channel layouts by name; `Player::bitrate` (the packets read in
  the last 1.5 s of the film) and `fileSize`; the display's frame rate
  the screen's `maximumFramesPerSecond`.
- The watch table: the settings' `watchProperties`, added by name (IINA's
  prompt) and removed when one is chosen; a value is
  `MediaPlayerCommands::propertyValue`: the properties the player gives,
  by mpv's names, which the key bindings use too, written as mpv writes
  them (yes/no, numbers of six decimals), of MyPHP's own values where
  they name what plays (`current-vo`, `hwdec-current`, `file-format`);
  Error of the rest.
- Audio > Audio Device: "[Autoselect device] auto" and each output as IINA
  titles mpv's devices, the player's checked; a choice is the player's
  (`AVPlayerViewController::$audioDevice`, mpv's audio-device), the settings'
  preferred device until then.

## The loading plugin (v1.138)

- `Plugins\Loading\Loading` is the reference implementation's plugins/loading: loading.dev's 29
  indicators (`Loading::all()`, by name in loading.dev's order; a static
  function each, `arc` to `wave`, `loading` for Loading), each a column
  of Options::$size (20 unless set) by as much times its aspect (1.15 for
  Bouncing dots, 0.9375 for Linear dots), a progress indicator of unknown
  length to assistive technology, drawn by a draw callback.
- What it draws is the reference implementation's draw.go: a `Drawing` over the painter, its
  `Matrix` (Go's affine, applied as the painter's `Transform`) and a
  `Shape` (the `Path` it builds, kept from frame to frame in the node's
  `Timer`); rounded rects, hoops and capsules as the painter's rounded
  fills and rings, arcs as paths, Comet's tail as a conic gradient. The
  keyframes (`Drawing::frames`) and CSS's timing functions
  (`Drawing::bezier`, `easeInOut`, `easeOut`, Cascade's `overshoot`) are
  the reference implementation's numbers.
- Time: the node's `Timer` (`Runtime::local`) holds when it started, by
  the frames' clock (`Context::now`, `Painter::now`, nanoseconds); a
  frame draws `cycles` = the time run over the cycle and asks for the
  next (`animationFrame`), unless paused (the time run held, going on from
  there) or still (`Preferences::$reduceMotion`: loading.dev's pose for
  reduced motion, no frames).
- `examples/loading` is the reference implementation's: the 29 in cards of 132 by 116 under a bar
  of their size (16, 24, 32, 48), color, easing, cap and Paused.
- `tests/loading_test.php` is the reference implementation's loading_test.go headless: where a
  quad lies in the window is its outline (a path's curves, a rounded
  rect's corners) through its transform, as Headless has no rasterizer.
- A fix it found: a frame painting only the draw callbacks that asked
  (`Painter::repaintParts`) kept the transforms they wrote in the list it
  paints the next from, so a callback drawing through transforms each
  frame (the gallery's 29 indicators, some 100 a frame) filled the list's
  16384 in seconds and the window stopped. The next frame now starts
  from the whole paint's transforms, the parts writing theirs anew.

## assrt.net and shooter.cn (v1.139)

- IINA's three sources of subtitles online (OnlineSubtitle.Providers):
  `AVPlayerViewController::PROVIDERS`, ':opensubtitles', ':assrt' and
  ':shooter' by their names opensubtitles.com, assrt.net and shooter.cn;
  the settings' `onlineSubProvider` the one searched (opensubtitles.com
  at first, and of an id unknown, as IINA's). `searchOnlineSubtitles`
  takes one (the menus' Find Online Subtitles from), else searches the
  settings'; it says "from" the source under "Finding online subtitles…"
  and "Downloading n subtitles", as IINA's OSD. `canSearchOnline` is
  whether one may: a film open, no search going, and of opensubtitles.com
  a key (`AVPlayerViewController::$openSubtitlesKey`); assrt.net and
  shooter.cn need none.
- assrt.net (`Media\Assrt`, as IINA's Assrt.Fetcher): sub/search of the
  file's name (`is_file`, `no_muxer`), a row each of its native name, its
  kind and language and when it was uploaded (`results`: none of
  `sub: {subs: {}}`). Its search answers in either of two shapes, the
  same query now one, now the other: the API's documented fields IINA
  reads (id, native_name, subtype, lang, upload_time), or its site's
  (fileid, video_chinese_name, m_subtype, m_lang, uploadtime), on which
  IINA's reading fails; `results` reads each row by the fields it has,
  HTML's entities undone. Its files are served over HTTP alone
  (HTTPS answers 492), fetched so (`Https::request`'s `$plain`). One found is downloaded at once, more listed as
  OpenSubtitles' are; a subtitle chosen is sub/detail's files (its
  archive's, else its own, `filesOf`), each fetched and loaded as
  "[index]name". The token is the settings' `assrtToken` (32 characters,
  `Assrt::valid`), else IINA's own, kept reversed as OpenSubtitles' key:
  without the user's, IINA's alert first offers to register (assrt.net's
  page opened, the token asked for, `Dialog::prompt`, and kept; one not
  of 32 characters told) or to try; canceled, "Canceled". assrt.net's
  error statuses throw by IINA's names (invalidToken, exceedLimit…).
- shooter.cn (`Media\Shooter`, as IINA's Shooter.Fetcher): the file's
  hash (`hash`: the MD5s of 4 KB at 4096, two thirds, a third and 8 KB
  before its end, joined by ";"; none of a file under 12 KB), posted with
  its path; every subtitle found (`results`: none where the answer is no
  JSON) downloaded at once, its first file, named as the server says
  (Content-Disposition, `fileName`) else as its link, and loaded, IINA
  listing none to choose from. A stream, or a file too small, is "Error
  reading file".
- `Https::request` gives the response's headers too, by lower-case name,
  and fetches HTTP too where `$plain` (assrt.net's files).
- The settings' Subtitle source: the pop-up of the three; under it,
  opensubtitles.com's account as before, assrt.net's API token field and
  IINA's help button (its wiki's page), nothing of shooter.cn's (IINA's
  SubtitleSourceView).

## Video and audio filters (v1.140)

- IINA's Video Filters and Audio Filters windows (`UI\MediaPlayerFilters`,
  Video > Video Filters…, Shift+Cmd+F; Audio > Audio Filters…,
  Shift+Cmd+G): 640 by 382 as IINA's xib, the filters on (#, the string,
  edited by a double click, Save) over a bar of + and −, the saved filters
  under them (a checkbox on while the filter is, name, string, key, edit
  and delete). Their sheets are native sheets (child windows, modal):
  New Filter (IINA's presets, `Media\FilterPresets`, each its parameters
  as a field, a slider or a pop-up), Save Filter (a name and a key
  recorded, IINA's KeyRecordView through `Context::takeKeys`), Edit
  Filter. They show the player last in front (`MediaPlayerMenus::menus`'
  `$lastActive`) and leave it the menus, as the Inspector.
- A filter is mpv's string (`Media\Filter`, IINA's MPVFilter: a label,
  a name, parameters by place or by name, a lavfi's graph; the same
  whatever its parameters' order). The player's lists
  (`AVPlayerViewController::filters`, `setFilters`, `addFilter`, `removeFilter`,
  `toggleFilter`, `filterOn`) stay as films change, as mpv's vf and af;
  the key bindings' `vf` and `af` (set, add, pre, remove, toggle, clr) set
  them. Saved filters are the settings' `savedVideoFilters` and
  `savedAudioFilters`, IINA's dictionaries; each is an item of Saved Video
  Filters or Saved Audio Filters, its key the one saved, checked while it
  is on.
- MyPHP has no mpv nor FFmpeg: `Media\VideoFilters` does the video's of
  IINA's presets, by mpv's and FFmpeg's names. crop and expand (pad) give
  the part of the decoded picture shown (`$part`), which `Picture::fit`
  lays the layer out by (the decoded picture about what shows, turned
  with it) and `Player::filteredSize` sizes the window by; vflip and
  hflip reverse it with Video > Flip's; unsharp, lutrgb of negval
  (negate), lut3d of a .cube (`Media\Lut3d`) and delogo are Core Image's
  filters of the layer after the video equalizer's
  (`Renderers::setPictureFilters`: CIUnsharpMask, CIColorInvert,
  CIColorCube, CIMaskedVariableBlur of the logo's rectangle), in the
  layer's points (`Player::layerShown`). `Media\AudioFilters` does the
  audio's: volume, equalizer, bass and treble, highpass and lowpass
  (af_biquads.c's biquads, `Native\Biquads`, which IINA's equalizer runs
  on now), pan; `Native\AudioChain` runs them over the PCM after the
  equalizer and the gain, as the equalizer's audio is decoded. A filter
  of another name or of an expression throws; the window shows IINA's
  "Error occurred when setting filters", the list left as it was.

## Deinterlace (v1.141)

- Video > Deinterlace (IINA's, mpv's deinterlace option; the key
  bindings' `deinterlace` property): `AVPlayerViewController::setDeinterlace`,
  of this player and the next, told "Deinterlace: On"; `Player::
  setDeinterlace` gives the picture again from where it is.
- On, the video the display layer would decode is decoded here
  (`Native\Deinterlacer`): a VideoToolbox session of NV12 output, each
  frame decoded synchronously (the callback on VideoToolbox's thread only
  keeps the frame, as the thumbnails' decoder), its planes blended down
  their lines by vImage ([1 2 1] / 4, the chroma's interleaved bytes a
  plane of twice the width), into a pixel buffer of a pool with the
  frame's attachments, given to the layer at its time. Four frames are
  held and given by their time, the order they show in (the decoder
  gives them in the order they decode); a seek drops them, the end gives
  them all. Frames decoded only for those after them are not shown. AV1,
  decoded in software, has no interlacing and stays as it is.

## The interactive mode (v1.142)

- Video > Crop > Custom… and Video > Delogo enter IINA's interactive
  mode (`AVPlayerViewController::enterInteractive`, IINA's
  InteractiveModeController): the film paused (played again on leaving
  unless it was paused before), the sidebars and Live Text gone, the
  state's `interactive` holding the selection in the video's pixels
  from its top left. Without a video track, IINA's alert. Delogo while
  one is on removes it instead (`toggleDelogo`).
- `DesktopPlayerWindow::build` gives the window to `MediaPlayerInteractive`
  then: the window's background color, no title bar, bars, subtitles or
  traffic lights; the picture 20 from the top, as large as leaves 40
  across and 108 down (NSSize.shrink), shadowed; the box over it in the
  accent with IINA's gray fill. A press on an edge (4 points across it,
  the resizing pointers over it) drags that edge, elsewhere it chooses
  anew from where it went down; the pointer is kept on the picture, an
  edge within 4 pixels of the picture's goes to it, and an edge dragged
  past the other one becomes it. The bar 20 above the foot: the
  selection "(x, y) (w×h)", IINA's six ratios (the largest box of one,
  centered), Cancel and Done.
- The window keeps its size meanwhile (the `fixedSize` ask: its frame
  its minimum and maximum, the limits given back before an aspect
  asked resizes it); going full screen or out of it leaves the mode, as
  IINA's; the playlist's next and previous and the sidebars' commands do
  nothing in it.
- Done: a crop of the selection, labeled `iina_crop` among the video
  filters, the crop ratio cleared, told "Crop: (x, y) (w×h)"; all of the
  picture removes it. A delogo, labeled `iina_delogo`, in place of the
  one there was; one it cannot do (nothing chosen) is IINA's alert.
  Crop's ratios remove `iina_crop`; none of them is checked while it is
  on; Delogo is checked while `iina_delogo` is.

## IINA's plugins, of PHP (v1.143)

The developer chose plugins of PHP, not IINA's JavaScript: the package,
the folders, Info.json, the permissions and the APIs are IINA's, the code
PHP. IINA's own JavaScript plugins (its OpenSubtitles one among them) do
not run. This is the first of three parts: loading and managing them,
and the APIs other than the views'. Overlays, sidebars, standalone
windows, the plugin's settings and help pages (web views) are the
second; GitHub, the plugin store, updates, websockets, input and the
developer tool the third.

- `PlayerPlugins\Plugins` keeps the plugins of the app's "plugins"
  folder (its user data's): "<id>.iinaplugin" folders, and
  "<name>.iinaplugin-dev" links to a folder being written (DEV in the
  list). Which are on and their order are the player's settings
  (`pluginsEnabled`, `pluginOrder`, IINA's PluginEnabled.<id> and
  PluginOrder). The app turns plugins on with `Plugins::configure()`;
  until then none load (tests and other apps are left alone), and
  `Plugins::stop()` unloads them all again.
- `Plugin` reads Info.json as IINA does (name, author, identifier of
  reverse domain, version, entry, globalEntry, localized, permissions,
  allowedDomains, subtitleProviders, preferencesPage, helpPage, ghRepo,
  ghVersion, preferenceDefaults); a file of it outside its folder is
  none. Its preferences are kept in ".preferences/<id>.json" (IINA's
  plist), its data in ".data/<id>" (@data), its temporary files in
  the system's temporary folder (@tmp).
- A plugin's own messages, not IINA's (whose plugins have Info.json's
  localized alone): catalogs as an app's, `locales/<tag>.json` (Info.json's
  `i18n` {dir, source}, as myphp.json's), said in the language the app
  shows. Its code says them with `$iina->strings->get('Opening media…')`,
  ICU's placeholders and plurals included; its pages (overlays,
  sidebars, standalone windows, settings and help) with
  `iina.strings.get(key, args)`, the messages of the app's language
  given them as they load, and their elements of `data-l10n` (text),
  `data-l10n-html` (markup), `data-l10n-placeholder` and
  `data-l10n-title` said in it. A key the catalogs lack is said as it
  is. The official plugins are in English, Simplified and Traditional
  Chinese and Japanese, as MyPHP's own strings.
- An entry is a PHP file returning a function of an `Iina`:

      <?php
      use MyPHP\PlayerPlugins\Iina;
      return function (Iina $iina) {
          $iina->menu->addItem($iina->menu->item('Say Hello', fn() => $iina->core->osd('Hello')));
      };

  An `Instance` runs it for each player (`AVPlayerViewController::loadPlugins`,
  as IINA's PlayerCore) and the globalEntry once for the app. What the
  plugin calls back (events, menu items, timers) runs in a fiber of its
  own where the app runs, so that what IINA's promises give
  (http, exec) is returned, the app going on; what IINA rejects is
  thrown (`PluginError`, `HttpError`). What a plugin throws is logged
  under its subsystem ("player0 - Name", "global - Name"). An instance
  unloaded takes its timers, listeners, menu items and the players its
  global instance made with it.
- The APIs (`Iina`'s): console, preferences, menu (`PluginMenuItem`),
  utils (exec, ask, prompt, chooseFile, the Keychain, open), file and
  its handles, http (and XML-RPC), and of a player's instance core (and
  its window, status, audio, subtitle and video objects), mpv, event,
  playlist, subtitle; global (`GlobalApi` of the global instance,
  `GlobalChildApi` of a player's); setTimeout, setInterval and their
  clearing. IINA's paths (@tmp, @data, @current, ~, @sub/<id>) and its
  permissions are checked as IINA checks them.
- mpv's properties are those `MediaPlayerCommands::propertyValue` gives;
  `set` and `command` are carried out as a key binding's at the next
  frame, beyond IINA's safe options and commands of the file system's
  permission. Its events are the player's (`PlayerPlugins\Events` of
  `AVPlayerViewController::events()`): mpv.start-file, mpv.file-loaded,
  mpv.end-file, mpv.seek, mpv.playback-restart; iina.file-started,
  iina.file-loaded, iina.window-loaded, iina.window-resized,
  iina.window-moved, iina.window-fs.changed, iina.window-main.changed,
  iina.window-miniaturized, iina.window-deminiaturized,
  iina.window-will-close, iina.pip.changed, iina.music-mode.changed,
  iina.thumbnails-ready; and mpv.<property>.changed of the properties
  observed, compared as the film plays and the player changes (mpv's
  observe_property, the first value told at once).
- The Plugin menu (`MediaPlayerMenus::plugin`): Manage Plugins… (the
  settings at Plugins, `MediaPlayerMenus::$showSettings`), each plugin's
  items under its name (the first five, the rest under More…), a key a
  binding of the player has left off and listed under Conflicting key
  shortcuts…, Reload All Plugins. It is built anew as it opens; the menu
  bar is built again as plugins or their items change
  (`Plugins::$revision`, `Plugins::onChange`).
- Settings > Plugins (`MediaPlayerPluginsPage`): how to install one,
  Install Local Package… (unpacked, its permissions agreed to, one of
  its identifier replaced where the user says so, moved to
  "<id>.iinaplugin" and turned on; IINA's errors told); each plugin's
  row of 60 (its switch, name, version, DEV, its menu of Uninstall and
  Show in Finder, its description, its info button opening its About
  sheet), dragged into another order.
- Subtitle providers: those of the plugins on are sources after a line
  in Find Online Subtitles From and in the settings' source
  ("name — plugin", `AVPlayerViewController::pluginProviders`); their search
  and download are the plugin's (`SubtitleApi`), the subtitles found
  listed to choose from as its desc says, the files it gives loaded.
- `Window` tells the view's listeners it closed ('closed'), and keeps
  itself in `Runtime::$window` (core.window's frame, screens,
  miniaturized). `Playlist::insert` and `move` are a plugin's
  playlist.add and move. `Https` sends PUT, PATCH and DELETE with a body
  as those verbs.

## The plugins' views (v1.144)

The second of the plugins' three parts: the web views a plugin shows, and
the pages of its settings and help.

- `PlayerPlugins\WebPane` is such a view: a `WebView` whose page has
  IINA's bridge (`window.iina`: onMessage, postMessage, and simple
  mode's style and content), a file of the plugin's folder loaded in it
  (its folder the page's to read), or IINA's simple mode's page. What
  the page posts goes to the plugin's listeners (a `MessageHub`,
  cleared as another page loads), what the plugin posts to the page's.
  A link to one of the plugin's allowedDomains is not followed, another
  is (IINA's decidePolicyFor, as it is).
  The page's messages to the app are a new kind of `Page`'s: a page
  posting `{"t":"post","n":name,"d":data}` gives its 'message' event.
- `iina.overlay` (`OverlayApi`, the video-overlay permission): a page
  over the whole player window, over the picture and under the
  controls (`DesktopPlayerWindow::pluginOverlays`), shown, hidden, faded
  (`WebView::setAlpha`). It takes no clicks unless setClickable(true),
  and then only on its elements of `data-clickable`, whose rectangles
  its page reports as they change (`Node::hitAreas`: a node takes the
  pointer only there). iina.plugin-overlay-loaded is told as a page
  loads.
- `iina.sidebar` (`SidebarApi`): a page in the player's plugins panel,
  the Info.json's sidebarTab its name. The panel
  (`DesktopPlayerWindow::pluginsSidebar`, the toolbar's puzzle button, Plugin >
  Show/Hide Plugins Panel) shows the tab chosen in its pop-up of the
  plugins' tabs, else IINA's placeholder; `sidebar.show()` chooses the
  plugin's.
- `iina.standaloneWindow` (`StandaloneWindowApi`): a window of its own,
  600 by 400, "Window — <plugin>", its page a file or simple mode's;
  closed, it is hidden, its page kept — but not while the app quits
  (`App::quitting`): its close listener cancelling made `App::shouldQuit`
  give up, so Cmd+Q and the Dock's Quit did nothing once a plugin had
  made one (User Scripts does at launch). setProperty sets its title,
  resizing, full-size content (`Window::setFullSizeContentView`) and
  hidden title bar (`Window::setTitleBarHidden`); setFrame its frame.
- The plugin's details sheet (Settings > Plugins, its info button) has
  IINA's tabs: Settings, its preferencesPage with IINA's preferences
  bridge and its sync of the inputs of `data-pref-key` (a page of the
  plugin's folder alone; an https link opens in the browser), else
  IINA's message; About; Help, its helpPage (a file of its folder, or
  a web page).
- `Window` stacks the materials and the web views in the order the
  frame painted them (`Runtime`'s places noting it, seq): a sidebar's
  page over the sidebar's material, the material over the overlay's
  page under it.

## The plugins' last part (v1.145)

The third of the plugins' parts: input, websockets, the playlist's menu,
GitHub, the store, updates, the developer tool, mpv's hooks of a film
opening; and myphp's official plugins of PHP.

- `iina.input` (`PlayerPlugins\InputApi`): a player's keys (mpv's names,
  normalized) and the mouse's buttons (MOUSE, RIGHT_MOUSE, OTHER_MOUSE)
  as they go down, up, or drag; one listener of an instance for each.
  `InputApi::handle` is IINA's PluginInputManager.handle: the listeners
  of PRIORITY_HIGH or more before the player's handling (a key binding),
  the others after, one returning true stopping it. `DesktopPlayerWindow::keys`
  and the picture's clicks go through it. The framework gives what that
  needs: `Context::keysReleased` (the keys let go, whoever has the
  focus), `Context::buttonPressed` (where a button went down on a node,
  once a frame), the repeat of a key held to `takeKeys`.
- `iina.ws` (`WsApi`, `WebSocketServer`): a WebSocket server of the
  plugin's on a TCP port of all the machine's addresses (no TLS, IINA's);
  its handshake, frames (masked, fragmented, pings answered, closes) of
  myphp's own; its state, connections (a UUID each) and messages told;
  text sent as a binary message (IINA's). Its sockets are looked at
  every 20 ms while it listens.
- The playlist's menu (`DesktopPlayerWindow::playlistMenu`, IINA's
  SidebarPlaylistPane.buildMenu): an entry's title, Play Next, Play in
  New Window (`MediaPlayerMenus::$playInNewWindow`, the app's), Remove; a
  URL's Open in Browser and Copy URL, a file's Move to Trash and Show in
  Finder; the items of the plugins' `playlist.registerMenuItemBuilder`
  under Plugin; Add File…, Add URL…, Clear Playlist.
- GitHub (`Plugins::fromGitHub`, `newVersion`, `downloadUpdate`,
  `replace`): a repository's plugin downloaded (its latest release's
  .iinaplgz, else its main branch's source); a plugin's newer version
  (its repository's Info.json's ghVersion), downloaded and put in its
  place, more permissions or other hosts agreed to first.
  `MediaPlayerPluginsPage` checks the plugins for updates as the list
  shows (IINA's PluginUpdateView above it), each found an orange button
  on its row (IINA's PluginManager.update: asked, downloaded, agreed).
- The store (`MediaPlayerPluginStore`, Get Plugins…, IINA's
  PluginStorePanel): a repository's "owner/repo" or URL installed; the
  official plugins (`Plugins::official()`, built in: installed from the
  app's copy, no network) and the community's (myphp's
  repository's plugins.json, `Plugins::COMMUNITY_LIST`) to choose from;
  the one chosen's details and its repository as GitHub tells it.
- The developer tool (`PlayerPlugins\DevTool`, `MediaPlayerDevTool`;
  Plugin > Developer Tool, an item of each instance, " (Global)" after a
  global one's): PHP run in the instance, `$iina` its Iina, the
  variables kept; an expression's value or the statements' return
  shown, what is thrown and what the instance logs among them
  (`Instance::$logHandler`, `$exceptionHandler`).
- mpv's hooks of a film opening (`mpv.addHook`: on_load, on_load_fail,
  on_preloaded; `AVPlayerViewController::runHooks`): while one runs, what it
  gets and sets of the film is a `Media\Opening`'s (stream-open-filename,
  force-media-title, user-agent, http-header-fields, chapter-list,
  audio-add, sub-add); `Player` opens what they made of it in its place,
  "memory://" an M3U of the playlist's entries. The Online Media plugin
  on, the player's own yt-dlp is not (IINA's hasYTDL). `iina.menu-update`
  is told as the Plugin menu opens.
- Reload All Plugins tells the plugins loaded again what was told
  before (`AVPlayerViewController::replayPluginEvents`, IINA's): the window's
  loading, and a film's starting and loading where one plays.
- myphp's official plugins (plugins/), IINA's ported to PHP, their pages
  without a framework: Online Media (`io.myphp.ytdl`: pages read by
  yt-dlp through the hooks, its formats in the Plugin menu, yt-dlp and
  Deno downloaded, videos downloaded), User Scripts
  (`io.myphp.user-script`: scripts of PHP run with `$iina`, their window
  and editor), OpenSubtitles (`io.myphp.opensub`: its sidebar searching
  opensubtitles.com, logging in, downloading; the provider). They are
  built in (`Plugins::BUILT_IN`, IINA's downloaded from their repositories):
  `myphp build` ships plugins/ beside src/, the store installs one from
  there, and as the plugins are read one installed is replaced by the
  app's copy where that is a newer version (Info.json's version), its
  preferences and data kept. Only the community's plugins come from GitHub;
  their list is the repository's plugins.json (IINA's format: name, url, id,
  desc of each).

## Platform layer (v1.147)

Before Linux, the core stopped calling Cocoa itself: it reaches the system
only through `App::backend()`, a `Platform\Backend` picked by
`PHP_OS_FAMILY` (the reference implementation's `backend()`), and the interfaces of src/Platform
follow the reference implementation's internal/platform: `Backend` (run loop, timers, menus,
windows, pages, services), `Window`, `Page`, `WebView`, `Dialogs`, `Tray`,
`Clipboard`, `Shell`, `Screen`, `Theme`, `Power`, `Network`,
`NowPlaying`, `Secrets` and `Fonts`. src/Platform/Darwin is the reference implementation's
internal/darwin: it holds the NSWindow, the MTKView and its Metal device
(`Darwin\Backend::metal()`, its atlases App::text()'s), the WKWebView's
clip view, the delegates, and sends their events to the core's objects
(`Window::nativeEvent`, `shouldClose`, `closed`, ...); src/Native stays
the bridges they use. Everything else does not move: the frame function,
layout, painting, the state stores, flyouts' placement, IPC.

- **Menus are snapshots**, as the reference implementation's: the core expands roles
  (`Menu::snapshot`), the backend builds native menus from them and
  answers a click by the item's uid (`Menu::clicked`), items registered as
  weak references (`Menu::lookup`); `MenuItem::update` sends one item
  again.
- **The handler is given at construction** (`new Darwin\Backend(new
  AppHandler)`): Secrets and dialogs turn the run loop before `App::run`,
  and their callbacks need it.
- **Text**: `UI\Text` takes a `Platform\Fonts` (Core Text's
  `Native\CoreText`), whose `engine()` is the `Text\Engine` the text
  system lays out with; positions and baselines are the fonts', as they
  are each engine's in the reference implementation. `App::rescale` reads each window's
  `backingScale()` and tells the backend (`rescaled`), which sets the
  Metal atlas's scale; the dark uniform is set by the Darwin view before
  each frame.
- **Not behind it yet**: what pages need of WebKit beyond loading and
  messages (context menus, the scheme handler's tasks, Session's data
  stores), the video player's screen queries, the automation plugin's
  frame requests, and the services step 2 brings (deep links, single
  instance, recent documents, login items, the bundle, the system
  locale): their interfaces are drawn once WebKitGTK and GTK's are there
  to draw them from, two sides rather than one.

## Linux backend: native UI (v1.147)

src/Platform/Linux is the reference implementation's internal/linux over FFI: GTK 3, GDK, GLib
and GObject from one FFI instance (`Linux\Gtk`), whose signal handlers
and sources are PHP closures. Native UI draws in a GtkGLArea filling a
GtkWindow, with `Native\Gl`, and text comes from Pango (`Native\Pango`,
`Native\PangoEngine`). It runs, and is tested, under Xvfb with Mesa's
llvmpipe (GL 4.5 core).

- **The renderer is Metal's, in GLSL 3.30** (`Native\GlShader`): the
  quads' instances and their slots after them are read from a buffer
  texture (RGBA32F, four texels a quad), the transforms from another; the
  glyph atlas is R8, the image atlas a texture array. gl_FragCoord counts
  rows from the bottom, so the pixel Metal's shader gets is
  `uTargetH - y` in a window's framebuffer; a target read back as a
  texture (a canvas's, `readBack`) is drawn upside down (`uFlip` -1), so
  its first row is the top one, as the atlases' are. A backdrop copied
  from a window's framebuffer has its rows bottom up: the glass samples
  it flipped.
- **A renderer a window**: each GtkGLArea has a context of its own, which
  shares nothing with another's, so each window has its renderer and its
  textures of the atlases. The atlases tell one dirty range of rows, which
  the first renderer to upload clears: it keeps what it took for the
  others (`Gl::$pending`).
- **Frames are built outside the render signal**: `requestFrame` asks an
  idle to build the frame and draw it into the area's framebuffer
  (`gtk_gl_area_attach_buffers`), which GTK shows as it paints next. Built
  in the render signal, a menu or a dialog the build ran (a click's) never
  showed: GTK paints nothing while the window's frame clock paints, and
  their nested main loops ran inside it. What a frame asks for meanwhile
  (an animation) is built at the frame clock's next tick, from an idle the
  tick callback adds; the render signal, which GTK sends as it made the
  framebuffer anew (realized, resized), draws the last list again and
  builds nothing. A closure would leak a thunk a source, so every source
  made from PHP goes through one C function, its data the key of its
  closure (`Gtk::idle`, `Gtk::timeout`).
- **A window closed by its own frame** (a choice in a flyout): GtkGLArea
  goes on drawing that frame after its render signal, from buffers its
  unrealize frees, so the window is destroyed from an idle once the frame
  is done (it crashed in gdk_cairo_draw_from_gl). The GtkWindow and its
  area are held past their destroy, which the core hears of and still asks
  things of (its state), and let go from an idle after `release()`.
- **Keys as macOS's view gives them**: the core's input speaks macOS's key
  codes and AppKit's selectors, so `Linux\Keys` maps the X key code (or,
  for keys that type nothing, the keyval) to the macOS code, gives the
  function keys AppKit's private-use characters, and binds the keys that
  type nothing to the text system's selectors as GTK's entries do.
  Control is the shortcut modifier, reported as Command, and Super as
  Control. Control and X, C, V, A, Z (Y) are the content's editing
  commands, as the Edit menu's items would be. Typing goes through a GtkIMContext (commit,
  preedit-changed), whose caret is placed after each frame. GDK counts no
  clicks of its own the core can use: they are counted from the presses
  and GTK's double-click time.
- **Shaders in GLSL**: off macOS a shader's `Code` is
  `UI\Shader\Glsl`'s library (the reference implementation's glsl.Fragment, its output the same
  as Go's for the 434 programs of the oracle), its uniforms a std140
  block, where a bool takes a word; the renderer puts its tail around it
  (`GlShader::SHADER_*`, Code's MSL tail as GLSL) and builds a program a
  shader. The backdrop it reads is copied from a window's framebuffer,
  whose rows go up: its texel reads flip them (`myphpFlipRows`), and
  `uFlip` negates dFdy where GL's y counts up.
- **Flyouts are popups** (GTK_WINDOW_POPUP, as GTK's menus): they get the
  keyboard only by grabbing the seat, which a focusable one does as it
  shows, and a press outside it dismisses it, as GtkMenu (X11; Wayland's
  xdg_popup positioning is still to do).
- **Menus are GTK's** (`Linux\Menus`, the reference implementation's menu.go): each window but a
  flyout or a panel has a menu bar of the application menu above its
  content, in a vertical box, with the items' shortcuts in its accel group;
  the content's bounds leave it out. Off macOS the core's roles take
  the reference implementation's defaults (Ctrl+Q Quit, F11 full screen, the shorter Edit and
  Window menus, the macOS-only roles hidden) and there is no default menu
  bar but for an app with documents. One C handler serves every item's
  activate, its data the item's id: a closure an item would leave a thunk
  behind each time a menu is rebuilt. An editing role's item goes to its
  window's content (`Window::command`); the editing roles' shortcuts reach
  the content first (`gtk_window_propagate_key_event`), so a terminal gets
  its Control+C. A context menu runs a nested main loop until it closes.
- **Dialogs are GTK's** (`Linux\Dialogs`, the reference implementation's dialog.go): the file
  chooser is a GtkFileChooserNative (the desktop portal's where there is
  one), the messages GtkMessageDialogs modal to their parent, each run in
  a nested main loop until it closes; IINA's prompt and login are message
  dialogs with entries, a prompt's check shown under its field as it is
  typed, OK insensitive meanwhile.
- **The clipboard offers the app's data by format** (`Linux\Clipboard`,
  the reference implementation's clipboard.go): `gtk_clipboard_set_with_data` with a target a
  format (text as UTF8_STRING too, files as a URI list), read only as an
  app pastes; another app's data is read by target, an image of any type
  as PNG, and a read gives up if the clipboard changes owner meanwhile.
  `flush` hands a clipboard manager the bytes, and warns where there is
  none (Xvfb, a bare X server): the data then goes with the app.
- **Shell is GIO's** (`Linux\Shell`): URIs open in their default
  application, files go to the trash, the file manager shows a file by
  D-Bus (FileManager1, its folder opened otherwise), icons are the icon
  theme's, applications the desktop entries a launcher shows.
- **Power, Network and Secrets** (`Linux\Power`, `Network`, `Secrets`,
  `DBus`): logind's PrepareForSleep and the screen savers' ActiveChanged
  are the power events; the desktop portal's Inhibit, else the screen
  saver's, keeps the system awake (a warning where neither answers); the
  batteries are /sys/class/power_supply's; GNetworkMonitor is the network.
  D-Bus calls take their parameters in GVariant's text format
  (`g_variant_parse`), so no variadic GVariant builder is called. Secrets
  are libsecret's with keytar's schema, through its variadic calls (the
  attributes service and account); no session bus, or no Secret Service
  on it, is `Unsupported`.
- **Notifications, global shortcuts, Now Playing** (`Linux\Notifications`,
  `Hotkeys`, `NowPlaying`): notifications go to the freedesktop
  notification server, their default action the click, an ID shown again
  replacing its notification. Global shortcuts grab their keys on X11's
  root window (with Caps Lock and Num Lock either way), the presses
  arriving through a GDK event filter. Without an X server (Wayland) the
  desktop binds them through the portal's GlobalShortcuts
  (`Linux\PortalShortcuts`, `Portal`, the reference implementation's hotkey_portal.go and
  portal.go): a session binds its shortcuts once, so a change closes it
  and binds them all in a new one (CreateSession, then BindShortcuts, each
  answered by its Request's Response); a change while one is on its way
  marks it stale and rebinds after it. Each shortcut's id is its canonical
  accelerator, its preferred trigger the XDG one (`Accelerator::xdgTrigger`,
  "CTRL+SHIFT+space"); Activated of the current session calls
  `hotkeyPressed`, with its activation token set on a Wayland display
  meanwhile. Every portal call registers the app first
  (`org.freedesktop.host.portal.Registry`, its desktop entry's name), which
  the portal takes only before any other call, so `Power`'s Inhibit goes
  through `Portal::call` too. A Response is routed by the request object's
  path, which `DBus::subscribe` hands its handler as a third argument. In
  GVariant's text format an empty a{sv} needs its type (`@a{sv} {}`).
  `Hotkeys::testUsePortalShortcuts(true)`
  takes the portal on X11 too; tested against a fake portal on a private
  session bus (dbus-run-session, Python's Gio).
  What plays is an MPRIS player exported on the session bus, its bus name
  owned only while something shows; its values go out as GVariant text.
- **The tray is AppIndicator's** (`Linux\Tray`): a StatusNotifierItem
  whose menu libdbusmenu exports, the panel drawing it; an item's icon is
  its exported "icon-data" PNG (`Menus::exportIcons`), the icon a file of a
  new name in a folder of the app's, which makes the host load it again.
  Without libayatana-appindicator3 a tray is `Unsupported`.
- **Drags are GTK's** (in `Linux\Window`, the reference implementation's surface_drop.go): the
  content is a drag destination of the formats the core asks for (files
  from the start), offered by targets without reading them; a drop asks
  GTK for the formats the content took and goes to it once all arrived,
  the app's own data at once. A drag out starts from the last press, its
  formats targets given as asked, its preview (premultiplied BGRA, cairo's
  ARGB32) the icon.
- **Where the system keeps the app's language**: nowhere on Linux, so the
  core keeps it in the file `locale` of `App::path(UserData)`, which is
  XDG's (`~/.config/<name>`), as the reference implementation's; the languages and the formats are
  the environment's (LANGUAGE, LC_MESSAGES, LC_TIME).
- **Not there yet** (each throws `Platform\Unsupported`, or logs): video;
  of web pages, picture in picture.

## Linux backend: web pages (v1.148)

A window whose content is a page shows a WebKitWebView (WebKitGTK 4.1,
`Linux\WebView`, the reference implementation's createWebView and scheme.go) in the window's box,
under the menu bar. The page talks to PHP as on macOS: WebKitGTK has the
same `window.webkit.messageHandlers.<name>`, so bridge.js is unchanged.
Tested under Xvfb as root: WebKitGTK 2.52 runs there without turning its
sandbox off; its "Overriding existing handler for signal 10" (JSC's
garbage collector takes SIGUSR1) and Mesa's DRI3 warnings are harmless.

- **An FFI instance of WebKit's own** (`Linux\WebKit`): dlsym searches a
  library and its dependencies, so GTK's instance cannot reach WebKit;
  WebKit's can reach GLib's, GIO's and libc's, which it needs too.
  Pointers pass between the two as void*. PHP closes an FFI's library as
  it shuts down, and WebKit's threads, still running as the process
  exits, crashed one exit in five in code unmapped under them: the
  library is opened once more with RTLD_NODELETE first, so it stays.
- **One C function a signal**: every view's load-changed, load-failed,
  decide-policy, notify::title, create, close, web-process-terminated and
  script message go to one closure each, the view told by its id in the
  signal's data, as a closure a view would leave its thunks behind.
- **The bridge**: the scripts at document start are WebKitUserScripts of
  a content manager a view, its handler "myphp" giving the posted JSON
  (jsc_value_to_string); replies and events go back by
  webkit_web_view_evaluate_javascript, eval by
  call_async_javascript_function, whose value is the string the core's
  wrapper returns ('' for undefined and null, as macOS's). A syntax error
  comes back as "SyntaxError: …", which the core's fallback to a body
  needs.
- **Failed loads are handled**: load-failed returns TRUE, so WebKit loads
  no error page of its own, which would tell a navigation and a load of
  it after the failure; a failed load's last load-changed (finished) is
  not told either. That is what macOS's view does. Cancelled loads (302)
  and navigations a policy stopped (102) are no failures.
- **Navigations** are the reference implementation's: the app's own loads (`programmatic`), back
  and forward and reloads are the core's unasked ones; a frame's (a frame
  name) are WebKit's to decide; autoplay is a website policy of the main
  frame's decision.
- **window.open()**: WebKitGTK would make the new view share the opener's
  content manager, sending its messages to the opener, so `create`
  returns no view: the core's window opened gets the navigation
  action as its configuration, and its own view loads the action's URL.
- **Scheme responses through a pipe** (`Linux\SchemeTask`): WebKit reads
  a GUnixInputStream of the read end. the reference implementation writes from a goroutine that
  blocks while the pipe is full; PHP writes on the main loop WebKit reads
  on, so the write end is non-blocking, what it does not take waits in
  the task, and a GLib watch of the fd writes it as the pipe takes more.
  A write the page no longer reads fails with EPIPE (PHP's CLI ignores
  SIGPIPE): the task stopped. WebKitGTK tells no stop of a request, and
  goes on reading a body after its page went: an endless generator runs
  until its view goes.

## Linux backend: web pages, part two (v1.149)

What macOS's page does by its delegates comes on Linux from WebKitWebView's
signals, each one C function for every view (`Linux\WebView`), to the same
hooks of the core's Page.

- **Downloads**: the default web context's
  download-started tells each; its decide-destination asks onDownload,
  "failed" comes before "finished". decide-policy's response decisions
  make attachments and what WebKit cannot show downloads, one of a scheme
  PHP serves served again into one (`Native\Scheme::download`), as macOS's.
- **Sign-ins and certificates**: authenticate asks onAuth;
  load-failed-with-tls-errors asks onCertificate with the certificate's
  DER (the GTlsCertificate's "certificate", read by the variadic
  g_object_get, which takes a pointer, never an FFI array), allows it for
  its host and loads the URL again from an idle. WebKit finishes the
  failed load after the signal: that finish is no page's load, so it is
  not told (didFinishLoad would name the page before).
- **JavaScript panels and file inputs** go to onPanel, the app's GTK
  dialogs, from script-dialog and run-file-chooser, as macOS's sheets
  (the reference implementation leaves WebKitGTK's own). A script that asks the page something
  while a panel shows (eval) waits until the panel closes: the page's
  JavaScript waits on it.
- **Context menus**: context-menu hands
  the WebKitContextMenu over, which `Linux\ContextMenus` describes as
  MenuItems (WebKit's numbered, named by their stock action) and fills
  again as the listeners left it, with `Native\ContextMenus`'s shared
  steps (same, onceEach, tidy). The app's items are GSimpleActions whose
  one activate handler, its data the item's id, clicks them; WebKitGTK
  renames none of its items, so a renamed one is a new item of the same
  stock action. The core reaches it through `Platform\Page::showContextMenu`.
- **The rest of a page's API**: the inspector shows in a window of its
  own; capture is webkit_web_view_get_snapshot written as a PNG by cairo;
  printToPDF prints to GTK's "Print to File" printer; session state is
  WebKitGTK's serialized one, which the core marks "linux" (GOOS, as
  the reference implementation's), so a state saved on macOS opens its URL here.
- **Web views in native UI** (the reference implementation's linux webview.go, `SurfaceWebView`):
  the first one moves the GtkGLArea into a GtkOverlay over a GtkLayout
  holding the WebKitWebViews, the area with an alpha channel, so its
  frames' holes show the pages. GTK realizes the area again, with a new GL
  context, which frees the renderer and its lists: a web view made while
  a frame is built (in the view function) is layered from an idle once
  that frame is done (it failed with "Use after free" in DisplayList).
  The overlay's window gets an input shape: the web views' clips but what
  the content painted over them and takes the pointer, which
  `Runtime::webViewCovers` gives, as GTK cannot ask the
  content point by point as AppKit's hitTest does. WebKitGTK focuses no
  element as its view takes the keyboard, so the Tab that moved the
  content's focus onto the web view's node is sent on to the view; its
  focus signal gives the keyboard back as Tab leaves the page. The wheel
  of a view with scrollToContainer goes to the content, moved to the
  area's coordinates.

## Sessions, cookies and content rules behind the platform (v1.150)

The core's `Session`, `CookiesModule`, `ContentRules` and
`App::clearBrowsingData` reach the engine only through
`Platform\AppController` (the reference implementation's NewDataStore, ClearBrowsingData,
ListCookies, SetCookie, DeleteCookie, ClearCookies, CompileContentRules)
and a `Platform\DataStore` (close()), the default store being null. They
return once the engine is done, the run loop turning (App::wait), where
the reference implementation's take a function they call then. macOS's code moved as it was into
`Darwin\App`, over `Native\CookieStore` and `ContentRuleStore`, a
session's WKWebsiteDataStore in `Darwin\DataStore`. On Linux
(`Linux\WebsiteData`, the reference implementation's linux session.go, cookies.go and
content_rules.go) a session is a WebKitWebContext with a
WebKitWebsiteDataManager of its own, in `App::path(UserData)/Sessions/<id>`
and the cache's (the core gives the directories on Linux alone, as the reference implementation's);
its views are made by g_object_new with "web-context", its schemes and
downloads set up on it as on the default one. WebKitGTK keeps cookies in
memory unless told where: the default context's go in cookies.sqlite of
the user data directory, a session's in its directory; cookies without an
expiry are a session's alone and go with the app, as in a browser. Cookies
are the cookie manager's SoupCookies; a GAsyncResult lives only in its
callback, so each call finishes there (`WebsiteData::await`). Content
rules are WebKitUserContentFilters a WebKitUserContentFilterStore keeps in
`App::path(UserData)/content-rules`.

On macOS reading cookies crashed (a segfault in the first `list()`, from
before this move): `getAllCookies:` hands its block an NSArray that WebKit
releases as the block returns, and `CookieStore` kept the bare pointer
and read it after. Its `await` now retains what the block gets, as
`ContentRuleStore`'s did, and the caller releases it once read (for a
delete, after the matching cookie was deleted, the array holding it).

## Linux packages (v1.151)

`myphp build -platform linux/amd64` (or arm64; the default is this
machine's) makes `<out>/linux-<arch>` as the reference implementation's build.go, deb.go and
pkgbuild.go do, in `Native\Build\Linux`, `Deb`, `Pkgbuild` and `Png`: the
app as installed (the launcher `<slug>`, `app/` with the app's PHP and
`app/myphp/src`, `frontend/`, `info.json`, `<slug>.desktop`, `<slug>.png`,
`<slug>.xml` and the resources next to it), `<slug>-<version>-linux-<arch>.tar.gz`
of it (`Update\Archive`), `<slug>_<debversion>_<arch>.deb` written by hand
(an ar of debian-binary, control.tar.gz and data.tar.gz, entries under
"./" owned by root, `Archive::header` making the tar headers) with the app
in /opt/<slug>, a /usr/bin link per `linux.command`, the desktop entry
running /opt/<slug>/<slug>, the icons in the hicolor theme at 256 and 512
pixels and the MIME package, and a PKGBUILD with the icons as its sources.

The runtime finds a Linux app as it finds a bundle: the launcher names its
directory in MYPHP_BUNDLE (phpmicro's phar is the launcher), and
`Native\Bundle` reads `info.json` where macOS reads Info.plist, by the same
keys (MyPHPProduction, CFBundleIdentifier, CFBundleExecutable…), so
`App::isDev`, `isPackaged`, `version`, single instance and secrets work
unchanged; `Bundle::resources()` is the bundle's Contents/Resources on
macOS and the app's directory on Linux, which the frontend, `Page`'s files,
plugins' libraries, the updater's icon and `App::path(Resources)` use.

The exec launcher is the macOS one for Linux (`Linux::launcherSource`): its
directory from /proc/self/exe, which follows the /usr/bin link, then execv
of the php that built the app (`realpath(PHP_BINARY)`, or $MYPHP_PHP) with
`PHP_FLAGS` on `app/<entry>` in `app/`; cc compiles it, `<triple>-gcc` for
the other architecture. A launcher that runs a php by its path is what the
package must declare, so the Debian package depends on
`php<major.minor>-cli`, `-intl`, `-mbstring`, `-xml` and `-curl` (FFI is in
php-common), and the build warns when the php is not Debian's
/usr/bin/php<major.minor>. The libraries the backend dlopens are declared
too: GTK and libsecret always, WebKitGTK when the app shows pages
(`linux.webview`, else a frontend or a page in its PHP), the app indicator
when it has a tray icon (`Linux::usesPages`, `usesTray`). `-launcher micro`
on Linux appends the INI and the phar to micro.sfx, as phpmicro reads them
on ELF (macOS's goes inside __LINKEDIT for codesign); spc must build it
against glibc (v2 `SPC_LIBC=glibc`, v3 `SPC_TARGET=native-native-gnu.2.17`), as a PHP linked statically with musl
cannot dlopen GTK, which `microLacks` checks with an FFI call.

A built app carries its PHP by default (after v1.200.2). `-launcher exec`
had been the default, and its macOS launcher holds the path of the php that
built the app: the .app and its .dmg ran on the building machine alone,
though `build` is for machines without PHP (`run` is for this one). Now a
target's launcher, when `-launcher` names none, is micro on macOS and Linux
and exec on Windows, whose app holds its PHP already (`build`'s `$with`, a
target's third element); phones keep their runtime. `ensureMicro($php, $os,
$arch)` gives the micro.sfx of each target: this machine's as before
(prebuilt, else built by spc, which is now fetched only when there is
something to build); another's only prebuilt (`foreignMicro`, kept as
`~/.myphp/micro-<os>-<arch>-php-<v>.sfx`), since it can be neither built nor
run here, so it is checked by what can be read of it (ELF's magic, the
Mach-O section) and a platform with none published stops the build rather
than falling back to exec. `darwin/universal` has no micro (the payload
goes inside one thin binary's __LINKEDIT) and stops too. At the time of
these measurements, static PHP ran without OPcache and JIT.

What that costs, measured with `tests/bench.php` on the developer's Mac
(Apple Silicon, v1.200) with the plain interpreter and with the flags
`myphp run` gives (`PHP_FLAGS`): a frame takes 1.1 to 1.6 times as long
without the JIT. Widgets General 1.29 against 1.13 ms, Advanced 1.74
against 1.22, a million rows' list 0.54 against 0.35, their table of five
columns 1.98 against 1.26, 2000 texts not virtualized 6.16 against 4.19,
the declarative 10×25 rebuilt in full 4.44 against 2.76 and with Computed
0.26 against 0.24; the SVG rasterizer is the same either way. The heaviest
frame without it is 6.2 ms of the 16.7 a frame has at 60 a second, so the
UI does not need the JIT; an app's own computing each frame is not in
these numbers.

Whether a static PHP 8.5 would take OPcache, which is part of PHP there,
was tried on the same Mac (`myphp micro -php 8.5` from source: 8.5.12, the
patch for the signature applying as it is; the empty project's .app 34.1 MB
against 31.8). Without OPcache the app runs. With `opcache.enable=1` and
`opcache.enable_cli=1` in its INI, timestamps validated or not, it dies of
a bus error before the first line of app.php, the JIT on or off. It is not
the phar: micro.sfx with that INI and a one-line script after it, no phar,
dies too (a segmentation fault), and the same file without the two lines
prints its version. So OPcache in the micro SAPI on arm64 macOS is what
fails, in 8.4 and 8.5 alike, and a static app stays on the interpreter;
an app that needed the JIT would have to carry a PHP of its own beside it,
as Windows' does.

StaticPHP 3.0.0 migration: `ensureSpc` now downloads the versioned release
archive into its own cache rather than using nightly or an arbitrary
`spc` on PATH. The v2 `-P` hook is no longer executed; `patchMicro` edits
the extracted macOS micro source before `build:php-micro`. Linux uses the
v3 Zig toolchain with `SPC_TARGET=native-native-gnu.2.17`. An ARM64 Linux
build in a Debian 12 container produced an ELF requiring only GLIBC_2.17
and loaded GTK 3 via FFI; the previous runtime required GLIBC_2.38. The
macOS ARM64 source build passed the SPC smoke tests and ran a signed PHAR
with the payload in __LINKEDIT. `scripts/probe-opcache.php` reports actual
OPcache/JIT status, a hot integer loop, Fiber and FFI; PHP 8.5.13 micro on
both ARM64 platforms still crashes with OPcache alone, function JIT or
tracing JIT (plain script and PHAR), while the interpreter works. Ordinary
CLI on macOS, Linux and Windows passes with either JIT mode. Direct macOS-to-Linux x86_64
cross compilation with an explicitly selected v3 Zig toolchain was tried
separately: libffi configure failed (exit 77) with conflicting Darwin and
Linux target/linker flags. Keep native Linux builds (including a Linux
container on macOS) and prebuilt foreign runtimes rather than advertising
that cross-host source build as supported.

Desktop micro follow-up: PHP 8.5.12 on macOS and Linux ARM64 crashes before the first PHP line with OPcache enabled and JIT disabled, with both a plain payload and a PHAR. The macOS backtrace reaches `zend_get_file_handle_timestamp`: micro's `micro_hook_file_handle` sets `ZEND_HANDLE_STREAM` but stores a `FILE*`, where OPcache's timestamp code expects a `php_stream*`. In a diagnostic run, disabling both timestamp validation and its file-update protection avoided that lookup and let the PHAR probe run with OPcache alone and with tracing JIT (the hot loop, Fiber and FFI checks passed and JIT buffer use increased). That bypass did not fix the stream mismatch. The source build now initializes the entry as a Zend filename so PHP's regular opener returns a real `php_stream` through micro's existing offset-aware wrapper. Linux then exposed a separate issue: a reproducible PHAR made by Debian's PHP 8.4 records zero member mtimes, which makes OPcache skip those scripts even though the stub is cached. Only for zero mtimes in the embedded PHAR, use the executable's real mtime; leave external PHARs and nonzero member times alone. The publication workflow requires the native runtime to pass both timestamp checks with plain PHP, PHAR and zero-mtime PHAR payloads, each with neither feature, OPcache alone and tracing JIT. Desktop packages now enable OPcache and tracing JIT. Cache/download selection requires a marker compiled only under `HAVE_JIT`, so older runtimes cannot slip through before the bundle is written; `MYPHP_MICRO_JIT=0` deliberately accepts them and embeds the interpreter INI. Release builds may launch within the normal file-update protection window, so the immutable bundle sets protection to zero while timestamp validation stays on. On macOS an ad-hoc executable signed with `--options runtime` was killed with `CODESIGNING / Invalid Page` even with `allow-jit`: upstream put JIT code in the shared OPcache mapping without `MAP_JIT`. The macOS micro source build now separates the JIT mapping from the non-executable cache data, uses `MAP_JIT` and uses per-thread write protection where available. Only the app's main executable receives the narrow `allow-jit` entitlement. The runtime publication gate tests Hardened Runtime on macOS, including FFI callback execution. Android and iOS use PHP Embed, not micro: Android ARM64 tracing JIT remains the default and iOS still builds OPcache without JIT.

The first macOS Intel publication and its debug rerun (49025921095) both stopped in StaticPHP's curl dependency build, before the runtime smoke gate. Actions debug did not capture StaticPHP's own shell output. The Runtime workflow accepts `targets=darwin-amd64` to retry only that job and retains the StaticPHP console and shell logs as a seven-day artifact on build failure, with the build token removed. The upload gate is unchanged. The collected Intel log showed Clang including `/usr/local/include/openssl/engine.h` while CMake linked StaticPHP's OpenSSL 4.1.1 archive, which does not export the legacy `ENGINE_*` symbols referenced by curl. The Intel CI build now temporarily moves just that host header directory out of Clang's search path and restores it when the build step exits; neither dependency versions nor the JIT policy change.

Android PHP JIT experiment: `MYPHP_ANDROID_JIT=1` selects a separate
`android-jit` build and package staging directory, forces a source build,
checks `HAVE_JIT`, and sets tracing JIT with a 64 MiB buffer in Embed's
INI defaults before initialization. Stable PHP and PCRE JIT settings are
unchanged; both variants retain the existing debug signing identity and
private cache directory for the OPcache lock. The experimental launcher
reports the actual JIT status and calculation result in the log; compile
success alone is not evidence of JIT compatibility on a stock device.
Four independent launches on a developer's Android device returned
OPcache=true, tracing JIT enabled/on, and the correct sum, but no buffer
change during the eval loop. `examples/jit-benchmark/Benchmark.php` now
runs eight checked workloads from a normal PHP file, twice warm-up and
five measured rounds, and records script caching and buffer space before
and after. The two APKs use the same code and OPcache; only JIT differs.
The startup diagnostic concatenates the JSON before echo so Android logs
it on one line.

Android Embed starts a single long-lived request immediately after APK asset extraction. OPcache's default two-second `file_update_protection` compares file mtime against the request start, so fresh scripts never enter the cache during that session. Set it to zero in both Android variants, leaving timestamp validation on. A permissive Android ARM64 device then reported `script_cached=true` in both builds; tracing JIT consumed another 149,500 bytes during the benchmark, and the sum of eight median timings fell from 83.73 to 36.89 ms. This was followed by a stock Android 12 ARM64 (`user`, `release-keys`, SELinux Enforcing) test. The asset manifest and install marker formerly called `InputStream.readAllBytes()` (API 33), crashing before PHP initialization on API 31. Both readers now use a buffered UTF-8 reader below API 33, retaining the original path on newer systems. Both debug APKs passed all eight workloads on the enforcing device; JIT consumed another 137,608 bytes and the sum of median timings fell from 100.65 to 44.95 ms. Release APKs using the native `libapp.so` image then passed the same benchmark on the enforcing device (101.04 to 44.95 ms, 2.25x), and the 3D scene rendered and resumed from background with JIT. Android ARM64 now defaults to tracing JIT; `MYPHP_ANDROID_JIT=0` selects the original non-JIT runtime. Both archives have distinct names and cache directories, and the runtime header's `HAVE_JIT` is checked before reuse. CI builds both, keeping iOS archive headers from the non-JIT Android source. Before the JIT archive is published, the first default build compiles from source. These checks do not replace prolonged application-specific lifecycle testing.

Android JIT archive publication: the previous phone CI run compiled PHP but failed when it hashed the relative invocation path after changing directories. Both phone build scripts now hash their absolute script path. A clean local Android build also found GNU sed first on PATH, so the Darwin `-i ''` patches now call the system sed explicitly. The PHP 8.5.12 ARM64 JIT archive was added to the existing Runtime release without replacing the non-JIT or iOS archives. A clean cache downloaded it from the default URL and built the launcher using only the published runtime and headers. The ELF has at least 16 KB load-segment alignment; the archive confirms JIT enabled and memfd locking disabled. The developer reported completing the device long run separately.

Android input and Game3D follow-up: the IME may issue `commitText` on key-down and subsequently forward `ACTION_UP` to `MyphpInputConnection.sendKeyEvent`; committing printable text on release duplicated every character. Consume that release without committing again; the existing key-down and composing paths remain. Game3D must not query the display-dependent `Device::isDesktop()` before `App::whenReady`; enable its virtual pad in the ready callback. Both fixes were verified with default-JIT Release builds on Android 12 and 17. IME-forwarded DPAD events also bypassed the activity's key dispatcher, and PHP's Android window only queued raw keys, not editing commands. Forward arrow down/up directly from the input connection and translate key-down into the existing text navigation selectors after the input hook; an untaken selector goes to the runtime for multiline fields and other controls. In both Android versions, typing `JITTest123`, pressing Left and typing `X` now produces `JITTest12X3`. A stock Android 12 Gboard Pinyin session also committed `你好` and inserted `是` between the characters. Enter initially bypassed `onTextKey` and inserted a newline in the message composer; the key path now passes Android's meta state through JNI, honors the field hook before editing, and submits single-line fields. Gboard's soft Return sometimes commits a standalone newline instead of sending a key event, so route that commit through the same Return handler for focused fields, preserving literal multiline commits and custom clients. Hardware and soft Return both sent the sample message on the device; Shift+Return and Shift+arrow are covered by headless tests.

The static PHP is 8.5 since (`MICRO_PHP`), the version of the phones'
runtimes, 2.3 MB more in the .app. A micro.sfx kept in `~/.myphp` was
taken as it was whatever its version, so the change would have reached no
machine that had built one: `microLacks` now reads the version it reports
and one of another is fetched or built again (not one's own, `$MYPHP_MICRO`).
The prebuilt one is published as `myphp-micro-<os>-<arch>-php-8.5.sfx`.

The release held a static PHP of Apple Silicon alone, so an app for Linux or
an Intel Mac could not be built on another machine. The runtimes' workflow
(`phone-runtimes.yml`, job `micro`) builds one on a runner of each of the
four desktop platforms with `myphp micro` and uploads it; its `targets`
input builds the phones' or the desktops' alone. On Windows `myphp doctor
--fix` installs PHP 8.5 now (winget's `PHP.PHP.8.5`), the PHP a Windows app
carries being the one that builds it.

Four of Windows's tests stopped in FFI, by two mistakes of the same kind,
a PHP value where a pointer was due. `DWrite::coverage` kept its `void *`
out slot between glyphs and cleared it with `$out->cdata = null`: a
pointer's CData has no `cdata` ("Attempt to assign field 'cdata' of non C
struct/union"), so no glyph was drawn; the slot is made anew for each
glyph again, as the file's other out slots are. `D3dRenderPass` set
`SemanticName`, a `const char *`, to the `char[n]` it had made, which FFI
refuses of memory it owns ("Attempt to perform assign of owned C
pointer"); it takes the address of the array's first element, cast, as
`DWrite`'s glyph run does.
With that past, `Mesh::uploadD3d` stopped next: `FFI::memcpy` takes its
source by reference, and the mesh's vertex and index bytes are readonly
properties ("Cannot indirectly modify readonly property"); it copies from
locals of them.

The plugins' native libraries (SQLite's, libghostty-vt: six platforms each)
were downloaded from the reference implementation's releases, as the manifests copied from it said:
a build that depended on another's repository, and printed its address.
They are on MyPHP's releases now, the same files under the same tags
(`sqlite-3.53.4-1`, `libghostty-vt-befcdfd2c3a1`), SQLite's renamed
`myphp-sqlite3-*`; the SHA-256 of each is unchanged, so what machines have
cached stays good. `plugin_manifests_test` holds every manifest to it.

`myphp build -platform darwin/arm64,android/arm64,ios/arm64` left only the
iOS app: the summary listed the .app, the .dmg and the APK at 0 KB, for
they were gone. `scripts/package-ios-app.sh` began with `rm -rf` of its
output directory, which by itself is `dist/ios`, its own, but `buildIOS`
passes the project's `out`, where every platform's app is. It removes its
own .app and .ipa alone now.

A static app held its files twice: `buildMicroLauncher` packs
`Resources/app` (Linux: `app/`) into the phar inside the launcher, and the
directory stayed. An empty project's .app was 38.7 MB, of which the static
PHP is 17.4. The directory is removed once the launcher is made: a static
app runs from its phar and reads nothing of it from disk (the note of
v1.28 above). One thing did, by the bundle's path, the update window's
icon (`Checker::icon`), which now reads `icon.png` from the running phar
when there is one.

The static app of an empty project stopped at its first frame: `Class
"PhpToken" not found` in `Reactive\Observer`, then "Throwing from FFI
callbacks is not allowed", since the frame runs inside the view's draw
callback and an exception cannot cross one, whatever threw it. The static
PHP had no tokenizer: `MICRO_EXTENSIONS` was written before the views'
closures were read with PhpToken, and nothing held the two together.
The extension is in the list now, `microLacks` finds a micro.sfx without it
and gets it again, and `static_app_test` holds the list to what the sources
call on. The prebuilt micro.sfx of the release must be built again with it.

GTK names the window class and the themed icon after the program name,
which was the app's name ("Counter") while the package installs
counter.desktop and the counter icon: a packaged app now sets its program
name, and the desktop id the portal is told, to its launcher's
(`CFBundleExecutable` of info.json), as the reference implementation's executable is.

The build test's macOS checks that left `-platform` out built darwin/<arch>
by default; on Linux the default is now linux, so they name darwin/arm64.

## The media player on Linux (Linux, step 4)

`Media\DesktopPlayback` reaches the system only through `Platform\Media`
(`Backend::media()`): the reader of what PHP does not read (`reader`, a
`Platform\MediaReader`: a Source with tags, ReplayGain and cover), the
`Platform\Renderers` that decode and play the packets on one clock
(`output`), the thumbnails' decoder (`Platform\Thumbnails`), the ticker,
what keeps the display awake (`Platform\Awake`), picture in picture, the
player's Now Playing, the thumbnails' JPEGs and the app's own sound
(`Audio\Output`'s device). macOS's code moved as it was into `Darwin\Media`
over the same Native classes (AssetReader, Renderers, ThumbnailDecoder,
Awake now implement the interfaces; `Renderers::frame()` is null there).
Recent documents' system note went behind `AppController::addRecentDocument`
/ `clearRecentDocuments`, as the reference implementation's: AppKit's on macOS, GtkRecentManager on
Linux (the player's open path called NSDocumentController directly).

On Linux it is FFmpeg 6 (libavcodec 60, libavutil 58), its five libraries
dlopened RTLD_GLOBAL so that one FFI instance (`Native\Av`) has all their
functions and structs; the structs are declared as far as they are read at
FFmpeg 6.1's layout, each offset checked with offsetof against its headers
(gcc) and FFI's own offsets, so another major version (other sonames, other
layouts) refuses to load rather than read wrong fields. `Native\AvReader`
(libavformat) reads MP4, MOV, MP3, Ogg… as AssetReader does, the tracks
named as Matroska names codecs and their extradata as CodecPrivate, so
`Native\AvDecoder` decodes Matroska's, MP4's (PHP's) and FFmpeg's packets
alike. libavformat reads by content where AVFoundation reads by type: a
JPEG became a one-frame film and a Matroska file named notes.txt a film
(examples_test, mediaplayer_test); the reader refuses still-picture
demuxers (image2, *_pipe) and a file whose extension is not one of its
demuxer's (av_match_ext). FFmpeg's log is off (its threads would call PHP);
return codes are thrown or logged.

`Native\AvRenderers` (Linux's and Windows's: what differs, the main
loop's timers, the sound's output and the windows, is the platform's
`Media`, a `Native\MediaHost`) decodes on the main thread as the packets
are given, the
video's give limited to a 10 ms slice (as Native\Renderers): libavcodec's
frame threads decode while packets are sent, the frames received later; at
most 8 decoded frames wait, ready() false beyond. A packet given not to be
shown leaves its time (microseconds) to drop its frame by. The clock is the
sound's: a 10 ms GLib timeout writes what the device takes then and sets
the clock to what was written less the device's latency, running on the
system clock between ticks and where no sound plays (no audio, no device,
a rate but 1, and once the last sound is written: PulseAudio kept a
latency at the end that held the clock 30 ms short of the end, so the
player never ended). The end of stream is sent to the video decoder once
the player gave all its packets (nothing given or refused since the pump
before): sent at the first `pump(true)`, the packets still queued failed
with EOF. A paused seek shows its first frame as it is decoded. The
picture is libswscale's RGBA (the frame's matrix and range), at most 2048
on a side (an image atlas page), in a `UI\Image` updated in place; the
windows whose last frame showed the player (their `videoPlaces`) are asked
to repaint, and `Painter::nativeHole` draws `Renderers::frame()` where macOS
opens a hole: black, the picture as `Player::picture` lays it out, from the
image's own slot (a level of it would be halved in PHP each frame).
Thumbnails are `Native\AvThumbnails`', the app's own sound
`Native\SoundDevice`'s, both over the same host; the sound outputs are
`Native\Sound`s.

The sound goes through `Native\Pcm`: PulseAudio, else ALSA's default device
opened non-blocking. the reference implementation uses PulseAudio's simple API from a goroutine
that waits in its writes; with one thread that wait is the UI's: writing
what `AHEAD - latency` allowed still blocked 80 ms a tick (the latency
counts the sink's, the write waits on the stream's own buffer). It is the
asynchronous API on a threaded main loop with no callback (PHP never runs
on its thread): states polled under the loop's lock, `pa_stream_writable_size`
the room, ADJUST_LATENCY, a prebuffer of 10 ms (a short end after a seek
would otherwise never start). A write now takes under 0.1 ms. The app's own
sound (`Native\SoundDevice`) mixes from a 10 ms timer what the device takes.

On Windows FFmpeg is the DLLs of a shared build (avcodec-61.dll…), loaded
by LoadLibraryW's search (the app's directory, PATH) or from MYPHP_FFMPEG's
directory, each looked for first as a data file, then kept loaded. An FFI's
functions there are its library's alone (there is no RTLD_GLOBAL, and an FFI
of no library found none: "Failed resolving C function" at the first call),
so `Av::ffi()` is an `AvFunctions` on Windows: the types' FFI, its
`new()`/`cast()`, and every function a pointer of a struct GetProcAddress
filled from the DLLs, read through a pointer (`Com::typed`) and called by
name. The layouts are those of Linux (the same ABI: no `long` among them). CI takes FFmpeg 7.1's from a pinned
release. Video decodes with D3D11VA where hardware decoding is asked, the
codec has it and a Direct3D 11 device opens (`AvDecoder::hardwareOf`, VA-API's
path with Windows's device type: the frames copied to memory), else in
software, as libavcodec falls back where the adapter has no decoder (WARP's
on CI). JPEGs are WIC's (`Native\Wic`): pixels as a bitmap of memory,
converted to the BGR the JPEG encoder takes, written at an ImageQuality
into a stream of memory; decoded from a stream of the bytes, scaled by
Fant's interpolation, converted to RGBA. What plays shows in the system's
media controls (`Windows\NowPlaying`, SystemMediaTransportControls of the
app's window through their interop, the Windows Runtime's classes by
HSTRINGs of their names); their buttons and seeks are the player's, or the
app's (AppHandler::mediaCommand), from the queue. The sound goes through WASAPI
(`Native\Wasapi`): a shared-mode stream of the endpoint (the default, or
one of `audioOutputs()`' "wasapi/<endpoint id>"), 32-bit floats the mixer
converts (AUTOCONVERTPCM), its buffer AHEAD seconds; room is the buffer
less its padding, delay the padding, a flush Stop and Reset, started again
at the next write; timers are the app window's (SetTimer, of 10 ms at
least, which modal loops dispatch). A runner without an output plays on
the system's clock, as Linux without a device.

Measured here (Xvfb, PulseAudio's null sink, its monitor recorded): an
H.264/AAC MP4, a VP9/Opus WebM, an AV1/Vorbis MKV and an MP3 play, the
frame's burnt-in time within a frame of the clock; the sound's RMS 0.062
while playing, 0 while paused; pause, exact seeks paused and playing, the
end; a thumbnail of 96 pixels in 5 ms.

## The system's symbols on Linux (Linux, step 4)

`UI\Image::symbol` draws through `Platform\Symbols` (`Backend::symbols()`:
`exists`, `draw`), as the player's views ask whether a symbol is there
(`DesktopPlayerWindow::firstSymbol`, `MediaPlayerSettings::has`); macOS's
`Darwin\Symbols` calls `Native\Symbols` as before. `Linux\Symbols` maps the
SF names to freedesktop icon names (`NAMES`, from every name the core's
views pass: the literals of DesktopPlayerWindow*.php and LogViewer.php, their
"base+badge" pairs split) and draws the theme's symbolic icon with
GTK_ICON_LOOKUP_FORCE_SIZE | FORCE_SYMBOLIC, recolored by
`gtk_icon_info_load_symbolic`, premultiplied. Two things showed here: the
lookup must name the "-symbolic" icon (by the plain name GTK found its own
colored 16-pixel PNGs first, which the color does not change), and without
GdkPixbuf's SVG loader (librsvg2-common, missing in this container) every
symbolic icon of Adwaita fails to load; a lookup or a load that fails
draws the empty square and says why in the log, so the packages now
depend on the loader. examples/video also needed `Linux\Window::fitVideo`
(it threw Unsupported): the window sized to the film as Darwin's does, in
the monitor's work area, mpv's geometry read as Darwin's reads it.

## The media player on Linux, part two (Linux, step 4)

The film's media controls: `Linux\Media::showNowPlaying` shows it through
the MPRIS player (`Linux\NowPlaying::show`, which set() now calls), its
commands going to the player's handlers rather than the app's
MyPHP\NowPlaying while it shows, as macOS's Now Playing keeps one owner.
The audio outputs: `Media::audioOutputs` by mpv's names ("pulse/<sink>",
"alsa/<device>"; "coreaudio/<uid>" on macOS, which the settings and the
menu built before); PulseAudio's sinks are listed on a pa_mainloop of
their own, iterated on the main thread, so that its callback runs where PHP
does (the stream's threaded loop never calls PHP), else ALSA's device
hints. A device chosen opens the stream on it anew (pa_stream_connect_playback
to the sink), the sound from the clock written there.

PulseAudio's latency before its first timing update was taken as all that
was written, which held the clock still for the second a suspended sink
takes to wake (a device switch, a film opened on an idle null sink); now
it is unknown (null) and the clock runs on the system's until the device
tells. The sound goes through a libavfilter graph (`Native\AvFilter`, FFmpeg
6's libavfilter.so.9 or 7's .10, one graph string per track: abuffer, the
equalizer's bands as Native\Equalizer's, volume of the gain, Media\AudioFilters'
stages as the FFmpeg filters they were read from, aformat to 48 kHz stereo
floats), which replaced libswresample's context: made again when its text
changes (the settings, the frames' format). The sound is kept at the film's
speed; at a rate but 1 what is written goes through atempo (chained past
0.5–2), the clock the device's frames heard times the rate. The picture's
graph (bwdif, eq, hue, unsharp, negate, lut3d from a .cube written of the
Lut3d, delogo) runs on the decoded frames; each frame is kept as decoded (a
reference) till its picture passes, so that a change of the filters while
paused filters the picture shown again. Rotation, flip and mirror are
drawn as macOS lays its layer out (`Painter::moviePicture` through
DisplayList transforms). Measured: equalizer +12 dB at 500 and 1000 Hz took
a 440 Hz tone's RMS from 0.088 to 0.393, lowpass=f=200 to 0.018; at 1.5× and
0.75× the clock ran at the rate and the tone stayed at 440 Hz; brightness
60 took the frame's mean from 0.47 to 0.77; an interlaced clip lost its
combing.

FFmpeg 7: the sonames of 7 are looked for first, each alone (RTLD_LOCAL,
closed), then the whole set loaded globally, else 6's: one version half
loaded globally would clash with the other's. Its struct layouts were taken
from FFmpeg 7.1's headers (a clone of its n7.1 tag) and checked as 6.1's
were, gcc's offsetof against FFI's: AVFrame keeps key_frame but loses its
deprecated fields after the time base, AVCodecParameters moved its side
data and frame rate up and lost the old channel layout, AVFormatContext
gained stream groups and moved its chapters up; AVPacket, AVStream,
AVChapter are the same. A minimal shared build of 7.1 played H.264/AAC,
VP9/Opus and MP3 with their sound here.

VA-API: AvDecoder sets AVCodecContext's hw_device_ctx (offset 864 in 6.1,
560 in 7.1) to a device opened once (av_hwdevice_ctx_create; the render
node $MYPHP_VAAPI_DEVICE, else libva's), where the codec has a VA-API
configuration; libavcodec's default get_format then picks VA-API's surfaces
(a get_format of PHP would run on its frame threads) and falls back to
software where the driver cannot. Surfaces are copied to memory
(av_hwframe_transfer_data) and go on as software's frames. Which path a
film takes is logged at debug ("video: … decodes with VA-API" or "in
software: why"); the Inspector's hwdec and decoder show it. Here, with no
/dev/dri, the device does not open and every film decodes in software.

## System materials off macOS (Linux, step 4)

`Node::systemMaterial` opened a hole and noted a material place, which the
Darwin window fills with NSGlassEffectView or NSVisualEffectView; on Linux
nothing was under the hole, and the player's control bar, title bar and
sidebars showed black. The platform now says whether it has the materials
(`Platform\Window::hasSystemMaterials`, true on Darwin, false on Linux),
which the core window sets on the runtime as each frame builds
(`Runtime::$systemMaterials`; `hasVibrancy` says something else: a window
material behind the content). Where it has none, `systemMaterial` fills the
node with myphp's own material instead (Node::material: Glass, Glass Clear,
or `Plugins\Glass\Vibrancy`, a Blur veiled in the theme's tint), no hole
and no material place; the Painter is as it was. As the picture is the
renderer's own texture there, the glass blurs it as it blurs anything
painted before it: the control bar over a playing film shows the film
through it.

## myphp screenshot, automation on Linux

- `myphp screenshot [dir]` runs the project's entry with `PHP_BINARY`, in
  the project, with `MYPHP_AUTOMATION` on a socket in a temporary
  directory of its own (mode 0700, a short path: a socket's has about 100
  bytes), `MYPHP_ENV=development`; output and errors go to a log there,
  whose tail is shown when the app exits early. `App::run` adds the
  plugin itself when the variable is set, the app is in development and
  not in a bundle, and it did not add it (`Ipc::pluginUsed`): no app
  needs a change, and a bundle `myphp build` made never listens unless it
  added it. The command waits for a window that shows (`windows`), its
  `idle`, then `capture` and `tree`, and quits the app with SIGTERM, which
  quits as Quit. Each request is given the whole `-timeout` to answer;
  the loops that wait (a window, a size) the time left. On Linux without
  DISPLAY nor WAYLAND_DISPLAY it starts `Xvfb -displayfd 3` (a display it
  picks, written on fd 3 once it takes connections), 2560×1600×24.
- The automation plugin reaches the platform through `Platform\Window`:
  `framePending` (Darwin: `Metal::framePending`; Linux: a frame asked or
  drawing, or a shown window whose GL area has no context yet, which
  realize asks for: frameNow drops the asks made before it),
  `automatedKey` (Darwin: the NSEvent through `View::automatedKey`, as
  before; Linux: keyDown's path, `press`, without the input method, which
  types), `automatedText` (`insertText:`; Linux's IM commit) and
  `chooseMenuItem` (the main menu's titles; Linux: the window's menu bar
  by its items' labels, `Menus::activate`, an item with an icon holding
  its label in a box). Darwin's code moved as it was.
- Linux quits on SIGINT and SIGTERM as Quit, a second exiting at once,
  those the parent ignores left so: GLib's
  `g_unix_signal_add` runs the handler from the main loop; `sigaction`
  reads whether the parent ignored it.
- Found there: GTK's quit returns, where AppKit's `terminate:` exits, so
  a `menu` request that quit the app came back to `Server::poll` with the
  socket closed (onQuit) and wrote to a closed stream, a throw in an FFI
  callback, fatal; `poll` stops once the server is closed. The protocol's
  `ctrl` and `cmd` follow the keyboard's: on Linux, Control is
  `Key::COMMAND` and Super `Key::CONTROL`, as `Linux\Window::mods`.
- Linux captures came out with speckled, gray-fringed text: blending
  leaves the GL frame's alpha below 1 under glyphs and translucent fills,
  which an opaque window's GL area never shows, but cairo's ARGB32 read
  it as premultiplied. `Linux\Window::capture` writes RGB24 unless the
  window is transparent.
- macOS captures came out with every channel moved (a dark window as a
  pale, nearly clear wash, the blue accent purple): NSBitmapImageRep read
  Metal's B G R A bytes as big-endian ARGB whatever its little-endian
  flag. `ImageIO::pngFromBGRA` makes the PNG through Core Graphics,
  which takes the byte order (`kCGBitmapByteOrder32Little`).
- Chosen rows and cells as the reference implementation's `Selected`: filled with the accent,
  focused or not, where they had been a band of the translucent
  selection color. the reference implementation styles the row before its children, which
  inherit `AccentText`; a myphp row is what the row closure builds, so
  `Context::list` gives the list's own text style the accent's text color
  while a chosen row builds, and a chosen cell's box takes it before its
  content.
- `App::wait()` before the app runs (a test's) turned on macOS only once
  NSApp existed; `Darwin\App::step` now runs the NSRunLoop alone until then,
  where `App::after`'s performs and CurlLoop's timers fire, as Linux's
  GLib loop does.
- `myphp screenshot file.php` runs a script as the entry of the project in
  its folder, as the examples' `main.php`, which name no config.
- `-theme light|dark` sets `MYPHP_THEME`, which `App::run` applies with
  `Theme::setSource` before the backend starts (so before `whenReady`),
  under the plugin's condition: development, not packaged. `-data dir`
  sets `MYPHP_DATA_HOME`, which `App::path` reads in place of `~/Library`
  on the Mac under the same condition, and on Linux the XDG variables
  (`config`, `cache`, `data`, `state` under it), which `xdgPath` and GTK
  and WebKitGTK read; nothing reads HOME differently.

## What building three apps turned up

- A text area drew its border, padding and face itself, ignoring what
  the app set after `textarea()` (`borderWidth(0)`, `padding(16, 20)`,
  `background()`), where the reference implementation's `TextArea` is `TextAreaBase` with
  `Padding(Space(1.5), Space(2.5)).Radius().Background(Surface).Border(1)`
  that a later call replaces. `textarea()` now sets them on the node and
  `paintArea`, the runtime's caret and hit geometry (`Node::areaInsets`)
  and a form's levelling read them; `textAreaBase()` takes the padding
  given it. And `borderWidth()` never took away `border()`'s: the two were
  kept apart (`borderSide` prefers the per-side width only when above 0),
  so `borderWidth(0)` on an input left its border. As the reference implementation has one border,
  `borderWidth()` on a bordered node now replaces it (uniform widths into
  `borderWidth`, others per side) and `border()` clears the per-side ones.
- A form's label was levelled with its control from last frame's rects
  (`fh` of the label's box set to the control's middle), so the first
  frame, which a screenshot may be, showed it at the top. Fields in a form
  now set `Node::$baselines`, and `Layout::arrange` runs the reference implementation's
  `alignBaselines` on that row after laying it out: the first lines of
  text of the label and of the control (an input's line inside its
  padding, a text area's first line, a control without text centered on a
  line of the label's), moving down the higher. Same frame, any control.
- A row with `alignItems(Node::STRETCH)` kept buttons at their measured
  height (`fh > 0` read as a size of their own), where the reference implementation stretches them;
  `Node::$sizedH` (height(), size()) tells one given apart, as `sizedW`
  did across a column. A primary button is 2 points shorter than a plain
  one as in the reference implementation (no border inside it); stretching evens a row.
- The headless harness sent every `shortcut()` with key code 0, which is
  `Key::A`: `$c->shortcut(Key::N, …)` never fired and `Key::A` fired for
  any letter. It now sends the US key code of the character, and Command
  with A, C, X, V, Z, Y as the Edit menu's command, as the Linux window
  and the Mac's menu do. `byLabel()` searched every node's `label()`
  before any text; it now goes in tree order with the name a field gives
  its control, as the reference implementation's `Tester.Find` over the runtime's labels.

## What three harder apps turned up

- A split view's second pane with a wrapping text, or a `wrap(0)` row,
  drew 60 frames a second forever, and the text overflowed its padding.
  The second layout pass (`Layout::wrapTexts`) measured a wrapped text as
  wide as the width it wrapped at, and a wrapping row as its widest line,
  so the panes' flex base sizes changed between the passes: the row's
  shrink, weighted by them, gave the pane another width than the one it
  wrapped at (348 then 317 points), `Runtime::record` saw a wrap width
  that was not the node's and asked for a frame, and the next frame did
  the same. As the reference implementation's intrinsic sizes (`leafWidths`, `measureIntrinsic`
  with max-content), a wrapped text keeps the width it asks unwrapped and
  a wrapping row the width of its children on one line; only their
  heights follow their lines, so the second pass gives them the first's
  widths. A split's first pane gives way to a wide second's content as in
  the reference implementation (CSS's shrink by base size).
- A search field's clear button was placed `at()` the field's width last
  frame, wrong on the first frame and after a resize, with no frame to
  correct it; it is placed with `absolute()->right()` from this frame's
  layout.
- A page left out an optional argument (`date?` of `string $date = ''`):
  JSON turned `undefined` into `null` and PHP threw a TypeError. the reference implementation's Go
  side takes the zero value for `null`; `Ipc::arguments` gives the
  parameter's default for a `null` when its type takes none.
- Linux: `Theme::setSource()` only flagged the app dark, so GTK's widgets
  and WebKitGTK's `prefers-color-scheme` stayed light. As the reference implementation's linux
  theme, it sets `gtk-application-prefer-dark-theme` (the portal's color
  scheme for System), and for Light takes a "-dark" theme's light variant.
- Linux: `App::wait()` on a condition only time makes true blocked: a
  turn of the main loop (`g_main_context_iteration(…, TRUE)`) waits for an
  event that never comes. `Backend::step` adds a 50 ms timeout source
  first, the Mac's `nextEventMatchingMask:untilDate:` wait.
- Linux: `CurlLoop` drove transfers only on the Mac's run loop and in
  `pump()`, so a request in a running app (the player's web APIs, and
  `MyPHP\Http`, made public now) never moved. In a running app on Linux
  its sockets are GLib fd sources (`g_unix_fd_add_full`, level-triggered:
  no draining) and its timeouts the main loop's timers; without the app,
  `pump()` drives a multi handle of its own.
- `myphp screenshot`: a SIGTERM (a tool's timeout) killed the command
  without its `finally`, leaving Xvfb and the app running; signals now
  fail the run as an error does. A web page was captured as soon as it
  loaded, before what its calls of PHP fetched rendered; it is now
  captured once those calls are answered and two frames drawn
  (`window.__myphp.calls()` in bridge.js).

## Android backend: toolchain & runtime (v1.147)

Android is the third implementation of `Platform\Backend` (target
`aarch64-linux-android`, API 31+). `scripts/build-android-php.sh` builds
`libphp.so` (PHP 8.5 embed SAPI) using NDK Clang against a static `libffi`
(`ext-ffi`), with `opcache`, `mbstring`, `zlib`, `curl`, `openssl`, `dom`, and `xml`. Bionic differences
(lack of `getdtablesize`, incomplete `resolv.h` symbols) are patched at
configuration. The launcher (`src/Platform/Android/launcher/myphp_launcher.c`,
compiled to `libmyphp.so`) starts an attached `pthread` with an `ALooper`,
initializes PHP embed with `ffi.enable=1`, and pipes standard IO to
`__android_log_print` under the `MyPHP` tag. Packaging runs without Gradle
(`scripts/package-android-apk.sh`): `aapt2` compiles resources and links the
base APK, `javac` and `d8` produce `classes.dex` for `MyphpActivity`, and
`zipalign -p 4` with `apksigner` outputs the signed APK (`resources.arsc` and
shared libraries stored uncompressed per API 30+ requirements).

## Android backend: native GPU rendering (P1)

Native UI renders directly onto an Activity's `SurfaceView` via EGL and
OpenGL ES 3.2. The desktop GLSL 3.30 shader (`Native\GlShader`) is adapted
on Android (`GlShader::adapt`) to `#version 320 es` with highp precision,
reusing the single buffer texture quad pipeline and instanced draws. A GPU
of GLSL ES 3.10 with `GL_EXT_texture_buffer`/`GL_OES_texture_buffer` gets
`#version 310 es` and the extension; one without texture buffers (GLSL ES
3.00, as the Android emulator's on a Mac) gets `#version 300 es`, its quads
and transforms in RGBA32F 2D textures of rows of `GlShader::TEXEL_ROW`
texels, read by `texelRow()` in place of `texelFetch` on a `samplerBuffer`
(`GlShader::esVersion`, `GlShader::texelRows`).
`libmyphp.so` provides function pointer slots for the GL entry points,
allowing `Native\Gl` to run unchanged between Linux and Android. The frame
cadence is paced by `AChoreographer64` dispatched on the PHP worker thread's
`ALooper`: frames are rendered only on demand (clicks, animations), running at
60/120 fps without idle repaints. Touch events from `MyphpActivity.onTouchEvent`
are passed through an atomic pipe to the PHP event loop and translated into
pointer down/move/up events in the window's `UI\Input`. Text shaping uses
Android 12's `TextRunShaper`, and uncached glyphs are rasterized on demand into
`Bitmap.Config.ALPHA_8` via `Canvas.drawGlyphs` through JNI into the shared
glyph atlas (`Native\Gl::attachAtlas`).

## Android backend: touch gestures, fling inertia and IME (P2)

Touch interaction is classified into tap, scroll and inertial fling.
Touch slop (8 pt) discriminates between stationary taps and dragging:
movements exceeding the slop enter a scrolling state that pushes incremental
`['scroll', $x, $y, $dx, $dy, true, false]` events directly into `UI\Input`,
enabling native pan on lists and horizontal strips. On finger release with
sufficient velocity, an exponential velocity decay driver (`drawFrame`)
delivers momentum scroll frames until stopped by friction or a subsequent tap.
Text input integrates through Android's `InputConnection` (`BaseInputConnection`)
on `SurfaceView`: text fields acquiring focus in `UI\Input` automatically
request soft keyboard display via JNI `InputMethodManager.showSoftInput`,
passing committed characters, composing pre-edit text, and backspace deletions
through the event pipe into `TextState` and `TextInputClient`.

## Android backend: lifecycle, EGL preservation and insets (P3)

Activity lifecycle events (`onPause`, `onResume`, `surfaceDestroyed`, `surfaceCreated`)
are dispatched to the PHP event loop. When the app is backgrounded or screen locked,
the physical `ANativeWindow` and `EGLSurface` are destroyed to release the display buffer,
while the `EGLDisplay`, `EGLConfig`, `EGLContext` and compiled GPU resources (glyph atlas,
quad shaders, VAO) are preserved in memory. Upon resume, `initEgl` recreates the `EGLSurface`
over the fresh native window and binds the existing context in microseconds without atlas
re-upload. Non-blocking `poll()` on the event pipe prevents looper deadlocks when
`AChoreographer` is paused. System insets (status bars, notch cutout, navigation bars)
and dark mode configuration are tracked via `WindowInsets` and synced to `Platform\Android\Window`.

## Android backend: system services (P4)

Standard system platform services are bridged to Android APIs through JNI and FFI:
- `Clipboard`: system clipboard read/write via Android's `ClipboardManager`;
- `Shell`: URL dispatch via `Intent.ACTION_VIEW` (`Shell::openExternal`);
- `Dialogs`: modal alerts via Android `AlertDialog.Builder`, spinning the PHP run loop until button selection without UI blockage;
- `Power`: display wake lock via `FLAG_KEEP_SCREEN_ON` (`Power::keepAwake`); `App::setIdleTimerDisabled` holds exactly one independent release closure from this existing five-platform service, so repeated calls do not increment its count and disabling does not cancel another consumer's request. Normal termination releases it after quit callbacks. Scene3D, Game3D and the JIT benchmark opt in rather than changing the phone's global charging settings. On Android 12 the first request from `whenReady` initially aborted in ART `Thread::InitStackHwm` because JNI attached from a Fiber stack. `Android\Power` now queues its native update with `App::later` if called in a Fiber and reads the current reference count on dispatch, so a request released before dispatch cannot leave the display awake. Verified on a stock Enforcing device: with the global stay-on setting off, the window holds a bright-screen wake lock while foregrounded, releases it on Home and obtains it again on resume;
- `Notifications`: system notifications with channel management (`NotificationManager`);
- `Network`: connection state inspection through Android's `ConnectivityManager`.

## Android backend: web pages and embedded WebView (P5)

Embedded web capabilities are backed by `android.webkit.WebView` stacked over the
activity's root `FrameLayout`. Web pages (`Platform\Android\Page`) run full DOM/CSS
with JavaScript enabled, communicating with the PHP thread via a two-way IPC bridge:
- Page to PHP: `window.myphp.__send` via `@JavascriptInterface` (`__myphp_native`),
  delivering messages over the native event pipe into `Page::onMessage`;
- PHP to Page: `Page::deliver` evaluates `window.myphp.__deliver(...)` preserving
  the standard bridge.js messaging protocol across platforms;
- Embedded layout: `Platform\Android\WebView::place` dynamically updates the view's
  `FrameLayout.LayoutParams` according to the quad holes emitted by `Context::webView`.

## Android backend: command-line packaging without Gradle (P6)

`bin/myphp build -platform android/arm64` packages projects directly into production-ready,
page-aligned, signed APKs (`<out>/<name>.apk`) in 2–3 seconds without Gradle:
- Assets staging: copies the project's entry script (`main.php` to `app.php`) and MyPHP framework `src/`;
- Resource compilation: `aapt2 compile` and `aapt2 link` against `android.jar`;
- Dexing: `javac` compiling Java bridge classes and `d8` converting `.class` into `classes.dex`;
- Assembly & Alignment: uncompressed packaging of `resources.arsc` and native `.so` libraries,
  followed by 4-byte/4KB page-alignment via `zipalign`;
- Signing: V1/V2 APK signing through `apksigner` with debug or release keystores.
Google Play distribution policies, 16KB alignment, and AAB specifications are detailed in `docs/android.md`.

## Network sensing and macOS status bar typography (Tray dual-line & SF Symbols)

MyPHP extends `NetworkStatus` beyond upstream the reference implementation's boolean flags by querying
Apple's `Network.framework` C API (`nw_path_uses_interface_type`) directly via FFI,
exposing standard interface types (`wifi`, `cellular`, `wired`, `none`, `other`)
and convenience predicates (`isWifi()`, `isCellular()`, `isWired()`).
`Network::onChanged` fires instantly on interface switches (e.g. Wi-Fi dropping to a 4G/5G
hotspot) without waiting for polling, enabling zero-latency reconnects in network utilities.
For menu bar status monitoring, hand-rasterized bitmap icons and single-line titles suffer
from jagged edges, wrong metrics, and inconsistent baselines compared to macOS native apps.
`MyPHP\Tray` provides first-class support for Apple SF Symbols (`setSystemIcon`, e.g.
`dot.radiowaves.left.and.right`) and compact dual-line titles (`setDualLineTitle`).
On macOS, dual-line status buttons require an exact typography formula: `monospacedDigitSystemFontOfSize:10.0 weight:0.0`
(Regular), a tight paragraph style (`lineSpacing: -1.5`, `maximumLineHeight: 10.5`), and a negative
baseline offset (`NSBaselineOffset: -5.5pt`). This breaks `NSStatusBarButton`'s default top-heavy
alignment and achieves 1:1 vertical centering and pixel-identical glyph heights with native
system accessories (like iStatistica and macOS Battery/Wi-Fi icons).

On Android (`src/Platform/Android/launcher/myphp_launcher.c`), connecting to
classic BR/EDR L2CAP channels such as AirPods AACP (PSM `0x1001`, type
`TYPE_L2CAP = 3`) requires calling the `@hide` `android.bluetooth.BluetoothSocket`
constructor (on Android 16 QPR3 / Android 17: `(BluetoothAdapter, BluetoothDevice, int, boolean, boolean, int, ParcelUuid)`).
When `(*env)->GetMethodID` is called from a JNI method that was itself invoked
by an app Java frame (`MyphpActivity`), ART's Hidden API enforcement walks the
call stack, sees the non-bootclassloader Java caller, and denies the lookup.
Because MyPHP runs PHP on its own native `pthread` (`php_worker_thread`) with
zero Java frames on the stack, resolving and instantiating `BluetoothSocket`
directly in C (`probe_l2cap_ctor_from_c` / `create_l2cap_socket_from_c`) before
calling into `MyphpActivity` has no app Java frame on the stack and succeeds
without a reflection bypass library.

On iOS (`arm64-apple-ios16.0`), `MyphpMetalView` subclasses `MTKView` and hosts a `CAMetalLayer` with `CADisplayLink` added to `NSRunLoopCommonModes` (up to 120Hz ProMotion via `CAFrameRateRangeMake(60, 120, 120)`). Touch events flow through a thread-safe ring buffer into PHP's worker thread, driving the same smooth 8pt touch-slop and exponential momentum fling engine as Android, while `safeAreaInsetsDidChange` dynamically reports notch, Dynamic Island, and home indicator insets to `Window::contentBounds()`.

## The phone, made to work (v1.173)

What the first real app on a phone turned up, each a paragraph:

**HTTPS on a phone** is the APK's own `libcurl.so` (OpenSSL inside) or the
`libcurl.a` linked into the iOS app, built by the runtime scripts; the
desktop keeps the system's libcurl and its trust store. The OpenSSL in the
app trusts nothing by itself, and curl's `--with-ca-fallback` did not pick
up `SSL_CERT_FILE` as hoped (the peer failed verification), so every handle
is told its bundle outright: `Native\Curl::trust($h)` sets `CURLOPT_CAINFO`
to the file `SSL_CERT_FILE` names (Android: the system store written out
as PEM by the activity at every start, user-added roots included; iOS:
curl's `cacert.pem` in the bundle), throwing when the file is missing. The
six places that make a handle call it after `NetProxy::apply`.

**The transfers' sockets on a phone** are polled: `CurlLoop::watch` uses
`CFFileDescriptor` on macOS and GLib's sources on Linux, both loops that
call PHP back on the thread PHP runs on; Android's `ALooper` belongs to the
launcher and iOS's main run loop to the UI thread, neither of which runs
PHP's callbacks. So on the phones `watch` only records what curl waits for,
and the backends' `step` calls `CurlLoop::pollSockets()` every turn, which
`poll(2)`s each socket for 0 ms (`ready()`, `nfds_t` a long on Linux) and
tells curl. The first attempt loaded `libgtk-3.so.0` on Android and threw
from inside curl's socket callback, which PHP forbids ("Throwing from FFI
callbacks is not allowed") and which ended the app.

**Pinyin in the iOS Simulator stopped after a letter** (v1.178): typed
from the Mac's keyboard while the Mac's own Chinese input source was on,
every app of the simulator, Notes and Safari too, took the first letter
as marked text and no more key after it. A hand-made `UITextInput`, a
hidden `UITextView` and the scene setup were each suspected and changed in
turn for it, and none was the cause: the input method is switched inside
the simulator (iOS's keyboard), and a system app is tried first.

**An app's autoloader on a phone**: the launcher requires the framework's
`src/autoload.php` before `app.php`, so an app needs none. The examples'
`require __DIR__ . '/../../src/autoload.php'` (since v1.178) named a file
the package has not, and ended the app at its first line on iOS; they
require it only where `MyPHP\App` is not loaded yet, as the template's
`boot.php` returns then. The examples'
one-liner `fn($c) => require __DIR__ . '/../../src/' . …` required a file
for every class asked for, and `class_exists(Normalizer::class)`
(MediaPlayerKeys) asks for one: on the desktop ext-intl answers before any
autoloader runs, on the phone's libphp without intl the example's closure
ran and failed on a missing file, ending the app in 4 ms with no message.
The examples guard it with `str_starts_with($c, 'MyPHP\\') &&`, and the
Android bootstrap logs why PHP ended (a shutdown function for a fatal, a
catch that logs and rethrows an uncaught exception): the 4 ms exit had
left nothing in the log.

**SVG on a phone needs libxml2**: `UI\Svg\Elem` reads with `XMLReader`;
the phones' libphp was built without libxml, so the tab bar's icons ended
the app. The runtime scripts build libxml2 static and PHP's xml,
xmlreader, xmlwriter, dom and simplexml with it; `myphp doctor` names it.

**Edge to edge on Android**: the activity's theme was
`NoActionBar.Fullscreen` (no status bar, so a top inset of 0) and the
insets came from two sources that disagreed (the view's listener, the root
window's raw insets on resume). Now `setDecorFitsSystemWindows(false)`, the
bars transparent with their icons set by the theme's darkness, so the
insets are the real safe area both ways; the keyboard's inset is reported
apart from the bars (`Context::$safeArea`, `$keyboard`).

**Android Back at the root backgrounds the task**: it must not shut down Embed. Previously root Back ended the PHP run loop and finished only the Activity, so Android could create another Activity in the same process and re-enter `php_embed_init` against process-global launcher/SAPI state. Back now lets the keyboard, presented UI and navigation handle it first (the main WebView uses its history), then posts `moveTaskToBack(true)` to Android's UI thread. When PHP actually ends, the launcher shuts down Embed before asking the UI thread to remove the task and terminate the process. This does not reconnect a recreated Activity to a running PHP worker.

**Diagnose stack use before increasing the phone stack**: Android's reported 988 KB was ART's stack size, not actual use. Its text shaper shares the PHP worker's pthread stack, but ART can also reject a call made from a PHP Fiber. Deep layout alone is not established as the cause: the default toast is built separately, and a macOS PHP 8.6.1 headless fixture on a 1 MiB stack showed at most about 27 KiB used at the sampled text call sites across depths 8 and 192 and JIT off/on (no ART or real font calls). The previous 16 MiB mitigation was withdrawn on both platforms. Android's opt-in launcher probe reads the actual pthread bounds, logs new lows by phase at native text calls, and distinguishes off-stack samples from small headroom. The Android shaping and rasterization bridges still log and clear pending exceptions and stop a failed JNI operation. Stock Android profiling of the affected app is needed before choosing a layout, JNI or scheduling change. No PHP binary change is required.

**Confirmation sheet separators and Cancel**: a point-wide border was several pixels thick on a phone and changed the title's layout. Paint the separators over the action group instead, using the display list's backing scale × zoom (not the shared glyph atlas scale); keep the window's scale when clearing the list for an atlas repaint. The declarative presentation passes a localized cancel title separately from the indexed choices. A missing title takes the framework string in the view's locale, as for Alert's default OK. The alert uses spaced buttons, not these separators.

**The iOS simulator on Xcode 27 and its Metal view**: Xcode 27 replaced
`Simulator.app` with `DeviceHub.app` (`com.apple.dt.Devices`), which opens
a booted simulator's window at `devices://device/open?id=<udid>`; `myphp
run -d ios` checks `open -Ra Simulator` first and falls back to
`com.apple.dt.Devices`. On iOS, `Metal::adopt` takes the UI thread's
`MTKView` while `Metal::render` runs on PHP's worker thread: touching
`view.layer.presentsWithTransaction` from PHP's thread tripped UIKit's
main-thread layer assertion (`_raiseExceptionForBackgroundThreadLayerPropertyModification`),
so adopted views leave `presentsWithTransaction` at its default `NO` and
present via `presentDrawable:`; `UIViewControllerBasedStatusBarAppearance`
is omitted from `Info.plist` so UIKit 27 does not assert on the deprecated
`-[UIApplication statusBarStyle]`; and `g_needs_render` from the UI thread
(safe-area insets, keyboard frame, picker results) is polled by PHP's
window loop (`myphp_ios_take_needs_render`). `navigationBar` and `tabView`
zero the safe-area edges they consume so a nested `safeArea()` does not
pad for them a second time, and `Route::title` triggers another build pass
when it changes a page's title so a `navigationBar` built above
`Router::view` shows the title on the first frame.

## Hot reload on the phones (v1.176)

`Content::file` hot reloads a view file when the file
`ViewFile::hotReloadFile()` names lists it, looked at by a repeating
`App::after` — and on the phones it never fired, for two reasons. The
launchers run the app through an eval that first requires
`src/autoload.php`, so neither `$_SERVER['SCRIPT_FILENAME']` nor the first
of `get_included_files()` is `app.php`: the app looked for `.myphp-reload`
in `src/`. The launchers now set `MYPHP_HOT_RELOAD` beside `app.php`, and
the file's relative lines start from its own directory. And iOS's
`Backend::step()` ran the due timers while it walked its list, then wrote
back the list it had walked, so a timer set inside a callback (every
repeating timer) was dropped after its first run; it now takes the due
timers out first and runs them after, as Android's does. iOS's PHP,
configured with `--disable-all`, also lacked the tokenizer, which
`ViewFile::declared()` reads a view file with (`PhpToken`):
`build-ios-php.sh` enables it, as Android's PHP has it by default.

## Desktop reloads do not authorize a restart

`myphp dev` separates the watcher from the process lifetime. Desktop view
files are reevaluated with the original state. The entry, framework and
packaged build inputs only prompt for a rebuild by default; a generated
file under `resources/` no longer has the side effect of closing an editor.
Existing view edits in the same poll still reload. The app only picks up
code already declared in PHP, new packaged resources and regenerated
bindings after an explicit restart (`R`), or if started with
`--auto-restart`. Unlike an explicit `App::relaunch()` request, a nonzero
exit is not treated as permission to start a new process on the next save.

### Acknowledged desktop reloads and bundle reuse

The CLI watches project PHP content in addition to metadata, so a same-length
edit with an unchanged timestamp is not lost. It uses a private session
directory and publishes each desktop request atomically. `ViewFile`
acknowledges it after loading or rejecting the new closures and invalidating
any windows. The CLI correlates results by ID, keeps one request in flight,
and combines later edits instead of replacing the pending request. A timeout
is not a success. This acknowledgement concerns view source loading, not
whether a later render throws. Mobile still accepts the existing request
format without acknowledgements.

The development launcher reads PHP from the checkout, so the bundle
fingerprint is separate from the PHP watcher. A restart recomputes the inputs
that affect the bundle (metadata, launcher entry, signing inputs, catalogs,
resources and the detected native libraries). It reuses the installed
launcher and resources if they still match, then starts a fresh PHP process.

The repository preflight runs the API generator in check mode and runs the
router and reload tests in the same PHP process. This deliberately exercises
the live view registry across tests; isolated test runs previously hid an
incorrect wildcard assumption. Linux CI runs this preflight before its full
suite.

## Images on Android (v1.177)

`UI\Image` decoded with Core Image alone, so an Android app showed no
picture. Android decodes with AImageDecoder (NDK, libjnigraphics, API 30;
the app's least is 31): `image_decoder.c` in the launcher copies the bytes,
decodes them on a detached thread of its own into malloc'ed premultiplied
RGBA (the decoder scales to fit `$max` itself, and turns the picture
upright by EXIF), and flags the job done; `Native\ImageDecoder` polls the
flag, a fiber yielding meanwhile as Core Image's wait does, then hands the
pixels to `Image` through `Mem::pointer()`, so that `Mem::free` (libc's
free) frees them as it frees `Mem::alloc`'s. No PHP runs on that thread.

## `myphp dev` running out of memory (v1.178)

Symptom: after a minute or two of `myphp dev`, "Allowed memory size of
134217728 bytes exhausted" in `devInputs()`. Cause: its `$walk` closure is
recursive (`use (&$walk, $add, …)`), a cycle, and through `$add` (`use
(&$out)`) it held the stamps of every input it gathered; polled 4 times a
second, each poll's ~245 KB stayed until the cycle collector ran, later
than the 128 MB `bin/myphp` runs with. Rule: a recursive closure that
reaches what it builds lets itself go when done (`$walk = null;`), or is a
function. A loop of 2,000 polls now stays at 2 MB.

The same probe on the frames (the collector off for 50 frames, then
`gc_collect_cycles()`) found the apps' trees garbage of the same kind:
examples/mobile left 1 MB of cycles a frame, gallery 410 KB, router 46 KB.
A node's `draw`/`drawOver` callback that held the node (`$n->draw(fn(…) use
($n))`, the grouped section's separators) or, not static, the Context
(`$this`, which holds the root) tied the tree into a cycle that
`Runtime::detach` does not cut. `Painter` passes the node to the callback
as its third argument, every such callback in src is static, and
`dateInput`'s page holds its button through a WeakReference. A Markdown
view's state kept the Context of its last build and its footnotes'
numbering bound to itself, a cycle of 200 objects when a list row
scrolled out; it lets them go after each build. `Headless` ages the text
layouts as a window's frame does (`System::endFrame`), or a test's memory
only grows. `MemoryWatch` logs and warns in development
(docs/ui/performance.md); `tests/memory_test.php` keeps the frames free of
cycles.

A declarative `TextField(axis: .vertical)` and `TextEditor` lost what was
typed: the field's state (`Runtime::local`) was keyed by
`upcomingId(Node::INPUT)`, a one-line field's id, while they build a
`TEXTAREA` node; the runtime lets go of a local whose id no node had, so
the state was made anew every frame. It is keyed by the kind of node it
builds (`tests/declarative_test.php`). `Headless::load` of an example a
test loaded before evaluates it again without its declarations (classes,
functions, constants), so two tests may load one example.

A hot reload that brought a view calling a method the framework only has
after a restart (`labelsHidden()`, added with it) ended the app: the error
was thrown from Metal's draw callback, and PHP ends a process an FFI
callback throws from. In development a view that throws shows
`UI\ViewError`'s screen instead, logged once, the app and its state
kept; and `myphp dev` restarts the app when the entry or a framework file
changed, which no hot reload can take.

## Declarative views: traps found converting the examples

- A styled Text did not wrap. Symptom: `Text(…)->foregroundStyle(…)` stayed
  one line past the window's edge where a plain Text wrapped. Cause:
  `Layout::restyle` set the node's `metrics` to null ("once"), and
  `Node::wrapsAtWidth` needs them. Rule: only a button's metrics are
  dropped; a text restyled keeps them and measures the same again.
- State of another kind at a node's id. Symptom: "Undefined property
  ScrollState::$fit" switching the files example from its icons to its
  table. Cause: an `if`'s branches build different nodes at one place, so
  one id, and `Runtime::local` handed the table the scroll state the grid
  had kept there. Rule: `local($id, $make, Foo::class)` makes the state
  anew when the one kept is not a Foo; a view keeping a stdClass keeps it
  by a node of its own (Table, LazyVGrid wrap theirs). A key salted with
  `^` is no fix: `Runtime` drops a local whose id no node had (its rect).
- `Headless::withoutDeclarations` cut a class short at a `}` inside a
  string ("delete {{$list}}"). Rule: braces count by token id (123, 125),
  not by text.
- `onChange(of:)` of an array of the state's properties never ran.
  Symptom: the widgets example's bottom line stayed "nothing yet". Cause:
  a property a view binds (`Stepper(value: $this->count)`) is a PHP
  reference, and `get_object_vars()` copies it into the array as one, so
  the array kept from the frame before changed along with the property.
  Rule: build such an array by assigning each value
  (`foreach (get_object_vars($this) as $k => $v) { $out[$k] = $v; }`).
- A Chart's stacked areas came out flat (the charts example's visits by
  week). Cause: the x values keyed an array as strings, and PHP makes the
  key "3" the int 3, so a strict `array_search('3', array_keys(...))` found
  nothing and every point went to the first column. Rule: key such maps
  with a prefix (`'x' . $value`).
- A ScrollView with `animation(_:value:)` showed nothing (chat-glow's
  conversation). Cause: the modifier kept its last value as a
  `Runtime::local` at the view's node id, typed, which replaced the
  ScrollView's own scroll state there every frame. Rule: what a modifier
  keeps of the view before it is built goes in its Lifecycle
  (`Lifecycle::ofId($c, $c->upcomingId())`), never in the node's local.
- A Canvas swallowed the views after it (chat-glow's greeting inside its
  orb). Cause: `Canvas::build` opened a column and returned it unended.
  Rule: a view's build ends what it opens.
- A click on a field over a canvas went to the canvas too (the wind
  example blew a ripple under its composer). Cause: `Runtime::inputAt`
  gives a press to the smallest node taking input (handleInput) under the
  pointer, whatever is drawn over it, and in a ZStack the field over the
  canvas is no node of the canvas's. Rule: a focusable node under the
  pointer that is neither inside the input node nor around it takes the
  press, as the topmost view takes the pointer in SwiftUI; and a
  Representable returns a node closed, a box or a column it ended, or the
  views after it go inside it.
- A suggesting TextField crashed in `Context::autocomplete` ("Undefined
  property stdClass::$seen"): the field kept its text by the input's id,
  where autocomplete keeps its own. Rule: a field whose control keeps a
  local by the input (search, suggestions) keeps its text by a box around it.
- Down in a `ListView(selection:)` did nothing (the gallery's list stayed on
  its row). Cause: an arrow key chooses in `Runtime` before the build, and
  `ListView::bind` then put the app's selection, still the old row, back
  into the state. Rule: `bind` takes a change the state already has as the
  user's choice first; only a selection the app changed moves the list.
- Frames in frames came out wrong (confetti's panel narrower than its
  `frame(width: 280)`, its Spacer not pushing Reset down; chat-glow's
  composer, `frame(maxWidth:)` over a Canvas background, tall, mid-window
  and at the left). Causes: the boxes of the layers inside the outermost
  were placed as if in the parent stack (`renderBox` gave all of them the
  stack's axis); a background view, moved under the view, was read as the
  view for the box's flexibility; flexbox lays a stretched box capped by a
  max width at the start, SwiftUI centers it; the outermost box shrank below
  a fixed width inside. Rule: only the outermost box is in the stack, the
  others in a column; a finite max across is `widthPercent(100)` and
  centered; a size of its own inside keeps the outermost box from shrinking.
- Confetti's page jumped shorter while bursts flew. Cause: a ZStack placed
  in its cell only the node a view returned; an `Each` builds its views in
  the stack and returns none, so the grid put them in rows of their own,
  under the page. Rule: a container places every node a child built.
- What a `clipShape(Circle())` or `Capsule()` held did not show on the Mac
  (chat-glow's send arrow, drawn every frame, 34 by 34). Cause: those clip
  with a radius of 100,000, which `rect()` caps at half a side for the box's
  face, but `Painter::roundClip` gave the mask of what is inside as it was,
  and past half a side the mask's corners cut out all of it. Rule: a rounded
  clip's mask rounds at most to half the shorter side, as `rect()` does.
- A plain TextField's text drew 11 points left of the field, against the
  edge of the box around it (chat-glow's composer). Cause: `textInputBase`
  took the field's text inset back with `inset(-FIELD_INSET)`, which only
  cancels the inset of a field without a padding of its own; given one
  (`padding(.vertical, 8)`), the inset is not added but was still taken.
  Rule: a bare field has a padding of 0, not a negative inset.
- chat-glow's caret stopped blinking after 30 seconds at rest, though the
  orb went on animating. Cause: `Runtime::caretVisible` kept the caret on
  past `BLINK_FOR`, where the reference implementation only stops asking for frames. Rule: the
  caret's phase alone shows it; at rest `nextBlink` asks for one frame more
  if it is off, so that it stops on.
- A LabeledContent in a Form on the Mac drew its text a size larger than
  the form's other rows, a section's header in a phone's capitals. Cause:
  the declarative views on the desktop reach `ContextMobile`'s builders
  (`cell`, `section`, `swipeActions`…), which wrote UIKit's sizes as
  numbers (17, 13, 20, 34). Rule: a builder's text takes the theme's size
  (`$t->fontSize`) or a text style (`preferredFont(Font::FOOTNOTE)`), which
  is iOS's on a phone, the Mac's on the desktop, and scales with the
  system's text size; a number only for what only iOS has (the large title).
- A view file importing `MyPHP\UI\Font as Face` (the engine's styles beside
  SwiftUI's `Font`) had `Font::system` resolve in the example's namespace in
  the tests. Cause: `Headless::declarativeUses` read `Font` in the use line
  as imported. Rule: an alias names what follows `as`.
- On Android a phone's tab bar labels sank under their icons after the
  first tap, and stayed there (8 points down at first, 16 after). Cause:
  `AndroidTextEngine::shape` caches what it shaped and gave the cached
  glyphs themselves, which `Text\System::line` moves onto the line's
  baseline, so each layout of the same text moved them again. CoreText's
  and Pango's engines shape anew each time. Rule: a cache of glyphs gives
  copies (`copied()`); layout owns the glyphs it is given.
- A phone's Form did not look like iOS's (airpods on Android): switches
  before their titles and blue, segments white in a border with the chosen
  one gray, a picker's row 55 high, a thick separator, a small title in a
  white bar over the gray page. Cause: the declarative controls drew the
  engine's desktop controls in the phone's colors. Rule: what SwiftUI
  draws on iOS, the phone theme draws on iOS and Android alike, the font
  aside: a form's Toggle leads with its title, which wraps, the switch at
  the row's end, on in
  systemGreen; segments as UISegmentedControl's; rows 52 high, groups
  rounded 26, headers as written, the switch 63 × 28 (iOS 26's); separators
  a hairline; a stack's title large (`automatic`); the bars clear over
  the page's color (`Env::backdrop`). In a phone's form row a Button of the
  automatic style is its title in the tint and a TextField has no box (two
  bordered buttons in an HStack ran past the row); a plain List's rows are
  cells with separators; what scrolls up fades under the bar (iOS 26's
  scroll edge) rather than being cut at it. A phone's tab bar floats over
  the page: the page's first scroll takes its height as room after its
  content (`Context::$bottomInset`), a page that takes none keeps above it.
- A tap on the floating tab bar did not change tabs on the phone: a row the
  page scrolled under the bar took it (airpods' Connection, a switch
  there). Cause: a click goes to the first node built that is under it,
  and only an absolute node at the root was over what was built before
  it. Rule: a node floating over the page sets `Node::$floats`.
- Under the floating tab bar the rows showed sharp through its glass
  (airpods' Packet Log). Rule: what scrolls under the bar fades into the
  page's color there, as iOS 26's scroll edge does at the bottom too.
- On Android bold text drew regular (a large title, a bold Text), or in
  the weight of whatever was shaped last. Cause: `MyphpActivity` kept the
  font of each glyph by its id alone, and Roboto is one variable font whose
  glyph ids are the same in every weight; 600 asked for regular too. Rule:
  the glyph's font is kept by style and id, in the weight shaped (its
  'wght' axis set); the style passes the weight itself (`weight << 2`).
- On a phone, rows flashed pressed as a finger set off to scroll over
  them. Cause: the press went down at once, and with it the pressed look.
  Rule: what a finger presses looks pressed after 0.1 s held still
  (`Runtime::touchSettling`), as UIScrollView's delaysContentTouches.
- On Android a text never wrapped (a footer ran past the phone's edge in
  one line). Cause: `AndroidTextEngine::shape` gave one line whatever the
  width, where `Engine::shape` breaks its lines at the width asked, as
  CoreText's and Pango's engines do. Rule: it breaks after spaces and
  hyphens, beside CJK characters, inside a word too long for a line,
  each line's clusters the paragraph's runes.
- At the accessibility text sizes a phone's form ran past its edges: a
  switch's title drawn on one line under the switch, segments wider than
  the row, a menu's choice past the card. Rule: a form's Toggle is a row
  of its title (a Text, wrapping) and the switch; segments and a menu's
  choice shorten; a row's title goes over its control from
  accessibility1; a view lays itself out by
  `DynamicTypeSize::current()->isAccessibilitySize()`.

- MemoryWatch warned of thousands of cycles collected every ten seconds on
  the phone (airpods). Cause: the fade under the floating tab bar, a
  drawOver on the page, held the tabs' node, which holds the page: a cycle
  each frame. Rule: a callback a node keeps holds no node above it nor
  the Context; it takes the node it is given, or a WeakReference.

- MemoryWatch warned of thousands of cycles every ten seconds in a
  browser, and its hint (a callback a node keeps) sent the search into
  the frame's tree, which left none. Cause: the app's outline of its
  sidebar, built every frame by a closure that calls itself
  (`use (&$walk)`): the closure holds itself, and the rows it gathered,
  until the collector runs. Rule: the warning names that cause first;
  such a closure is set to null after its last call, or is a method.

- A view could hear the pointer come and leave (onHover), not move:
  controls that show while the pointer moves over a page had nothing
  to go by. Rule: `onContinuousHover` reports at build, as onHover
  does, the pointer's place when it differs from the frame before (a
  move asks for a frame), and its leaving once; the last place is kept
  per modifier (`Lifecycle::hoverMoved`), as onChange keeps its values,
  so two on one view do not undo each other.

- An app's Local Network alert showed the system's general text, not
  the description its Info.plist declares. Found: the main executable,
  micro.sfx with the app inside, kept micro.sfx's LC_UUID, the same in
  every app and every build, and local network privacy tells programs
  apart by it (TN3179). Rule: the launcher takes a UUID of the app's
  own before it is signed (`MachO::setAppUuid`), from the identifier
  and the UUID replaced, so it stays the same from build to build.

- An overlay's Escape closed the view under it, built first: onKeyPress
  took a key before its action ran and dropped the action's answer.
  Rule: an action answering `KeyPressResult::ignored` gives the key
  back (`Runtime::leaveShortcut`), to the next view that asks and then
  to what a key no view took does. And what a modifier remembers of the
  frame before is kept per modifier, by its place among the view's:
  two onHover on one view shared a flag, and the second heard nothing.

- Under an animation a frame's size and a solid color changed in one
  frame, where a pose and a gradient's colors went over. Rule: what a
  declarative view sets on a node and SwiftUI animates starts from the
  value the view gave before (`Runtime::$given`) and moves on the
  engine's channels (`View::movingLength`, `movingColor`); a value is
  given a channel only once an animation finds it changed, so a node
  that never moves costs an array entry, and a view with a transition
  or a match is moved by that alone.

- Quick Look's thumbnail generator answers on another thread, where
  PHP cannot run. Rule, as for the notification center's answer: a
  handler that does nothing takes it, and what the system leaves
  behind is the answer, here a PNG saved to a temporary file, waited
  for in the caller's fiber (`Darwin\Shell::fileThumbnail`).

- accessibilityHidden on a split view's sidebar list made it another
  kind of list. Rule: a modifier that shows, fades, silences or hides
  the source list without changing what it is is the column's, and is
  named where the split view decides what its sidebar is drawn as
  (`NavigationSplitView::asList`).

- A list's row did not swipe (swipeActions), nor did a row that is a
  Button. Causes: in a row along a stack the swipe's row was as wide as
  its text, and a press on a button inside a draggable stayed the
  button's, the move a scroll. Rule: the swipe's row takes the row's
  width (Context::$swipedRow); a press on a node that only clicks goes to
  the draggable around it once it moves far (Runtime::$pressDraggable),
  whose axes a phone's window then follows.
- A long press on a row with a contextMenu did nothing on a phone. Causes:
  the long press sent a double click (to select a word), never the right
  click a contextMenu opens on; and the phones' popupMenu shows nothing
  (iOS) or throws (Android). Rule: a long press over a contextMenu is a
  right click (`Runtime::hasContextMenuAt`), and on touch the menu is the
  view's own, built over the window (`Runtime::$touchMenu`,
  `Context::touchMenu`), destructive items in red (`MenuItem::destructive`).
- The context menu opened in the middle of a swipe, the row left half
  open under it. Cause: the long press's timer looked only at scrolling,
  not at a swipe that had taken the touch. Rule: as UIKit's gestures, the
  long press fails once the finger moves 10 points or another gesture
  takes the touch; once the menu opens the touch is the menu's (its moves
  and lift reach nothing else). The menu fades in and out, never gone
  between two frames (that read as a flash).
- Copy on iOS threw (ArgumentCountError in `Data::text()`). Cause: the
  iOS clipboard called a `Data` API that does not exist (`text()`,
  `setText()`), and no test loads it (FFI). Rule: a platform's clipboard
  reads and writes through `Data::read(Format::TEXT)` and `Data::text()`,
  as Android's.
- A swiped row sometimes performed Delete with its button only half out.
  Cause: the snap chose from where the flick would carry the row
  (`Motion::project`), so a quick short swipe reached the full swipe's
  48 points past the buttons. Rule: as UIKit's, the full swipe is decided
  by where the finger let go, past half the row, its crossing felt and
  shown (the first button across the room); a flick only opens or closes.
- A full swipe on Delete jumped the row back before it went, and the row
  taking its place could slide in from the side. Rule: the row slides out
  first, the action reported once it is (nearly) there; for a destructive
  action the offset is put back at once (`DragRec::hold`), not animated,
  as the node is the next row's.
- A phone's context menu lifts its node over the blurred window as
  UIKit's preview: the node is painted again (`Painter::copyOf`, which
  `dragCopy` shares), not built twice. Rule: the runtime keeps the node as
  `record` meets it (`Runtime::$liftNode`); the draw callback that paints
  the copy holds no node, finding it through a WeakReference to the
  runtime, and its rect comes from the node's world (scrolled), not
  `rectOf` (laid out).
- The lifted row was cut at its start (the "RX" half gone) and on a gray
  of its own. Cause: it lifted the node with the contextMenu, inside the
  list cell's padding, on the theme's surface. Rule: what lifts is the
  cell around it (`Node::$contextPreview`, which `ListView::row` sets), on
  the color painting behind it (`Runtime::$liftColor`, as `record` walks).
- A list's row of a button or with a context menu answered only on its
  text, not across the row as SwiftUI's List. Cause: the cell's padding
  was outside the control. Rule: such a cell gives its padding to the
  innermost control of its one child, the nodes on the way stretched
  (`ListView::fillWithControl`); a button's label stays at the start.
- A SecureField and a TextField shown in each other's place with
  `TextFieldStyle::plain` stayed bullets. Cause: the two share the field's
  `TextState` (kept by the node's id), `Context::input()` clears
  `$state->password` each frame before `password()` sets it, and
  `ContextBase::textInputBase()` did not. Rule: every builder of a field
  clears what a modifier sets on the shared state.
- On a phone, a page's background stopped at the safe area, the status
  bar and the home indicator left in the theme's color, and
  `ignoresSafeArea()` did nothing. Cause: `Content::render` pads the root
  into the safe area, the background's node with it. Rule, as SwiftUI's:
  `background()` of a color or gradient reaches into the safe area on the
  sides where its node touches the safe area's edge (`Node::$bleed`, which
  `Layout::arrange` answers in `$bleedBy` and `Painter::bled` paints; a
  rounded node keeps to itself), and `ignoresSafeArea()` gives the node
  itself that room in `Layout::arrange` (`Node::$ignoresSafeArea`), so its
  children are laid out there. Both are null off the phones.
- `Shape->stroke()` and `->border()` of a color with an opacity drew it
  opaque (a hairline of black at a tenth: a black frame). Cause:
  `Node::border()` took no alpha. Rule: `border($width, $color, $alpha)`
  keeps it in `Node::$borderAlpha`; under 1 over a background, the face is
  painted whole and the ring over it, so the background shows through
  the border as SwiftUI's overlay does, not what is behind the node.
- TextField's `keyboardType`, `textContentType`, `submitLabel`,
  `textInputAutocapitalization` and `autocorrectionDisabled` did nothing
  (`return $this`), and a SecureField was not secure entry to the system.
  Rule: the modifiers set `TextState::$traits` (a `UI\TextInputTraits`)
  each frame, as `password` is; each platform's window maps it with a
  pure function the tests check (`iOS\Window::keyboardTraits`,
  `Android\Window::editorInfo`, `Windows\Window::inputScope`,
  `Linux\Window::inputPurpose`) and tells the system only when
  `TextInputTraits::key` changes: iOS's view answers UITextInputTraits
  and reloads its input views, MyphpActivity's EditorInfo restarts the
  input, Windows sets the window's InputScope (a password's IME off, as
  Microsoft asks of password fields), GTK's IM context takes
  input-purpose and input-hints. A field that asks nothing maps to what
  the native side starts with, so nothing changes for it. On the Mac a
  password with the keyboard in the key window turns secure event input
  on, as NSSecureTextField does, and off at once on blur (a frame that
  draws nothing runs no afterFrame) and on close.
- iOS's keyboard never corrected, predicted or capitalized by the text
  typed: the view's UITextInput document was the composition alone, so
  corrections were off (they would have replaced the wrong text), and
  `autocorrectionDisabled()` was how every field was. Rule: the document
  is the field's text. `iOS\Window::document` tells the launcher the
  text of the field with the keyboard and its selection, in UTF-16 units,
  whenever they change (`myphp_ios_set_text_document`), none for a
  SecureField or a view taking its own input (`TextInputClient`); the
  view keeps it, with what an input method marks inside it, and does to
  it at once what the keyboard does, as the keyboard reads it back at
  once; each edit goes to PHP as an input event, two of them new: a
  range replaced (a correction, a prediction, a smart quote:
  `Window::replace`, an undo step of its own) and a range selected (the
  space bar's drag: `Window::select`). PHP's document is taken only once
  PHP has taken every event the view queued (`acked` against the count
  it pushed) and not while text is marked, which PHP's text has not, so
  a frame told before the keyboard's last edits does not undo them; the
  view tells the keyboard what changed (textWillChange,
  selectionDidChange). Corrections, spelling and smart punctuation are
  UIKit's defaults with a document, as a UITextField's, corrections and
  spelling off for `autocorrectionDisabled()` (keyboardTraits' sixth
  value, UITextAutocorrectionTypeNo), all off without one.
  `tests/ios_document_test.php`. Android's input connection still sees
  the composition alone.
- Ten declarative modifiers were accepted and did nothing (`return
  $this`): zIndex, scrollIndicators, scrollDismissesKeyboard,
  accessibilityHidden, listRowBackground, listRowInsets,
  listRowSeparator, scrollContentBackground, presentationCornerRadius,
  presentationDragIndicator. Rule: each is SwiftUI's now, and
  `tests/modifiers_test.php` fails on any declarative modifier whose body
  is only `return $this`. zIndex orders `Node::paintOrder()` (a stable
  sort, only for a parent marked `zOrdered`), which the painter and
  `Runtime::record` (pointer order) follow; the layout keeps the views'
  order. The scroll ones go through the environment to
  `View::scrollTraits` on each scroll container: its bars
  (`scrollbars(false)`), its clip (`scrollClipDisabled(true)` →
  `Node::$scrollUnclipped`, skipping the scroll box's clip in `Painter`,
  `Runtime::record` and `RuntimeAccess`), and `Node::$dismissesKeyboard`,
  the height from
  which a finger scrolling it takes the focus from a field: -INF at once,
  the keyboard's top interactively; `Runtime` keeps the container a
  finger scrolls until it lifts (`scrollEnd`), so a finger moved on past
  its edge onto the keyboard closes it. accessibilityHidden leaves the
  node and what is inside it out of the tree and of a container's label
  (`Node::$accessHidden`). A row's background is the cell's color, or a
  view built into the cell (`Context::into`) under its content, absolute
  and as large; its insets replace the cell's padding before it goes to a
  control across the cell; its separators (`Node::$hideSeparators`) are
  skipped by the section's and the list row's hairlines, the one above a
  row by the row before it.
- Views that overlap gave a tap to the one built first, not to the one on
  top: `ZStack(A, B)` tapped A where B covers it, as `Runtime::clicked`
  answered the first node to ask that the point was under. Rule: a click
  is given its takers as it comes (`Runtime::clickTakers`, by last
  frame's): the topmost node there taking the pointer (`pressTarget`, the
  last recorded, which is the last painted, a `zIndex` counted) and those
  around it up to the first taking clicks, as a button around the label
  it focuses; `clicked()` answers those alone. A view around a button
  that takes taps does not get the button's; one with
  `allowsHitTesting(false)` lets it through. A click on no such node (the
  first frame's) goes as before. `tests/hit_test.php`.
- `App::setMenu` threw `Platform\Unsupported` on a phone, so an app
  setting its menus as it does on a desktop (examples/http) did not start
  there. SwiftUI's `.commands` are no error on an iPhone, which shows none;
  so is the menu here: kept (`App::menu()`), installed nowhere (the phone
  backends' `setApplicationMenu` is empty), and `refreshMenus` leaves the
  Dock, which a phone has not, alone.
- On iOS an app built on a PHP runtime built from source showed a black
  screen: "FFI API is restricted by the ffi.enable configuration
  directive". The launchers set `php_embed_module.ini_entries` (FFI on,
  and on iOS memory_limit=512M) before `php_embed_init`, which sets them
  to its own `HARDCODED_INI`: they were lost, and FFI was on only where
  `build-android-php.sh` had patched `HARDCODED_INI` in the php-src both
  scripts build from (the prebuilt runtimes, a machine that built
  Android's first). Rule: the launchers give their INI as php_embed's
  defaults (`ini_defaults`, the hook its comment names, read as its
  configuration starts, under an INI file, which a phone has not), so
  FFI is on whatever php-src they link; `tests/embed_ini_test.php` checks
  both, and `package-ios-app.sh` refuses a libphp.a without ext-ffi.
  `build-android-php.sh` no longer patches `HARDCODED_INI` (a `sed` of
  its exact text, which a PHP of other text would have left undone
  without a word); the test checks that no script patches php_embed.c.
- An app did not install on an iPhone: "Failed to verify code signature
  … 0xe8008014 (The executable contains an invalid signature)".
  `package-ios-app.sh` signed ad hoc (`codesign -s -`), which the
  simulator runs and an iPhone refuses: it installs an app signed by a
  development or distribution certificate with a provisioning profile in
  it (embedded.mobileprovision) that names the app, the device and the
  certificate. Rule: as Xcode's automatic signing, `iosSigning` (bin/myphp)
  chooses before the build, for an iPhone (`myphp run` on a device, its
  UDID; `myphp build -platform ios`, any device): the profile
  (`ios.provisioningProfile`, else the best of the ones Xcode keeps,
  `Native\Build\Provisioning::choose`: the app's own identifier over a
  wildcard, the longer wildcard over `*`, of `ios.teamId` when set, listing
  the device, not expired, the last to expire), the identity
  (`ios.signingIdentity`, else the keychain's whose certificate the profile
  names, by its SHA-1, as codesign takes it) and the entitlements
  (`Provisioning::entitlements`: the app's identifier, team, get-task-allow
  of a development profile and its keychain group; nothing of a wildcard's
  `*`). The script embeds the profile and signs with them, and stops for
  an iPhone without them; it signs ad hoc for the simulator alone. One
  that cannot be signed stops before the build, saying how to get a
  profile. `tests/ios_signing_test.php`.
- On iOS every HTTP request failed: "cannot load libcurl (the app's own):
  Failed resolving C function 'curl_easy_init'". Cause: `Curl::ffi()`
  finds libcurl in the app's own process there (FFI::cdef without a
  library), linked in whole (`-force_load`); since the launcher was linked
  with `-exported_symbols_list` (to keep the `myphp_ios_*` bridge through
  `-dead_strip` and `strip -x`), only what the list names stays exported,
  and the list held the bridge alone, so the curl_* functions were gone
  from the app. Rule: what FFI finds in the process is in the list:
  `package-ios-app.sh` adds `_curl_*` (ld takes patterns there; libcurl's
  internal functions are `Curl_*`), and `tests/ios_exports_test.php`
  checks every function Native\Curl and Native\iOS declare against the
  list as the script makes it. Not `grep curl_ Curl.php`: it also takes
  `curl_slist` and the `myphp_curl_*` typedefs, which are no symbols, and
  ld fails on a name the list has that the app has not.
  That was not all: a libcurl.a built before `--disable-symbol-hiding`
  was added to `build-ios-php.sh` (curl's configure defaults to
  `-fvisibility=hidden`, and a static libcurl's CURL_EXTERN is empty, so
  every function, curl_easy_init too, is `private external`) cannot be
  exported whatever the list says, and the script built libcurl only
  when there was none, so the old one stayed. Rule: `build-ios-php.sh`
  builds libcurl again when the one it has (or downloaded) hides
  curl_easy_init (`nm -m`: private external), and `package-ios-app.sh`
  fails the build when the stripped app does not export it, rather than
  every request failing in the app.

## The Windows backend, stage by stage

`Platform\Windows` is the reference implementation's internal/windows over FFI, built in stages, each
checked on CI's windows job (PHP's official x64 build; the runner has no
GPU, so Direct3D 11 is WARP's), what is not there yet throwing Unsupported.
`tests/testdata/windows_probe.php` tried first what it rests on: Win32
calling a window procedure of PHP, COM through vtables (DXGI, Direct3D 11,
HLSL by d3dcompiler_47), and Windows calling a COM object of PHP's
(DirectWrite drawing through an `IDWriteTextRenderer` of closures).

- `Win32`: each library a cdef of its own, its types in it (another's reach
  it as void *); wide strings (an array, which a pointer parameter takes);
  one window procedure for every class, a window's messages
  to the closure `createWindow` was given for it; a handle's address read
  through a slot, as `ffi_addr_test` asks.
- The loop (stage 1): the thread's queue; the app's hidden window (the reference implementation's
  appHwnd) gets ready, dispatch and run-next posted to itself, the timers
  (SetTimer, 10 ms at the least; none is the queue's next turn), WM_SETTINGCHANGE (ImmersiveColorSet: the
  theme; intl: the locale), WM_DISPLAYCHANGE, and power and the session.
  `step()` waits 50 ms at most (MsgWaitForMultipleObjectsEx) and posts
  WM_QUIT again for the loop outside. The process is per-monitor DPI aware
  (v2) and COM apartment threaded. The window is made at init, or before it
  as a timer, a signal or a wait asks (a test's App::wait without the app
  running), as GLib's loop runs before GTK's init.
- The paths are Go's there: the roaming AppData holds the user data and
  logs, the local AppData the cache. The displays are in points, a
  monitor's pixels over its effective DPI's scale (96 a point). The theme
  is Settings' apps' mode, the preferences the DWM's accent, animation and
  transparency effects, a contrast theme and the text size. The languages
  are the display languages, the region the user's formats (LOCALE_SNAME,
  the first weekday, the time format's hour cycle). The clipboard has text
  (and HTML and images, below); the shell opens with ShellExecute, shows in Explorer, trashes to
  the Recycle Bin; power is WM_POWERBROADCAST, WTS's lock and unlock, and
  the thread's execution state.
- `windows_backend_test` runs an app of no windows on it and checks each.
- Windows (stage 2, `Windows\Window`): a top-level window of the class
  every window shares, its frame in points (a pixel of its display's DPI
  over 96 a point; WM_DPICHANGED moves it to the size Windows suggests, in
  the new DPI), the frame around the content of its style
  (AdjustWindowRectExForDpi), the limits of its size (WM_GETMINMAXINFO),
  its title bar dark with the app's appearance (DWMWA_USE_IMMERSIVE_DARK_MODE);
  closing asked (WM_CLOSE), closed, focus and blur (WM_ACTIVATE), moved,
  resized, minimized and restored (WM_SIZE) to the core; full screen a
  frameless window over its display, its style and placement kept for
  after; opacity a layered window's; Close off as the window menu's
  SC_CLOSE grayed. Native UI's frames are asked for from the queue
  (`requestFrame`, one at a time, another asked while one draws following
  it), built at the client area's size in points, drawn by `Native\D3d`
  into the window's swap chain at its pixels and presented at the
  display's refresh; WM_PAINT shows the last frame again (a window of no
  native UI is painted its background). `windows_window_test` drives one
  and reads its frame back.
- Text (stage 2, `Native\DWrite`, `DWriteEngine`: the reference implementation's dwrite engine): a
  paragraph is an IDWriteTextLayout of a text format of its style (the
  first family of its list the system has, a generic one's best: Segoe UI,
  Cascadia Mono…), its spans' families, weights, styles, sizes, letter
  spacing and languages over their ranges; DirectWrite falls back to other
  fonts, shapes and breaks lines, and hands its glyph runs to a renderer of
  PHP's (an IDWriteTextRenderer of closures), each run at its origin on its
  line, right to left from the right for that direction. Glyphs rasterize
  with IDWriteGlyphRunAnalysis, grayscale, natural symmetric as Direct2D
  draws them (four positions a pixel), aliased where the system does not
  smooth fonts; baselines on whole pixels. Not yet: color glyphs' layers
  (they draw as their outlines), glyph outlines, fonts the app registers.
- COM through FFI is `Native\Com`'s, which DirectWrite and Direct3D 11
  share: GUIDs (a library's vtables take an IID as `const void *`, so one
  GUID type serves every FFI), QueryInterface, Release, HRESULTs, and
  pointers made of their addresses (`Com::typed`): FFI's cast of a pointer
  is a view of the variable holding it, which dangles once it goes.
- The renderer (stage 2, `Native\D3d`, `D3dShader`: `Native\Gl`'s on
  Direct3D 11, not the reference implementation's gpu/d3d11, upstream-deviations.md): Direct3D 11, shader model 5, its HLSL GlShader's line for line. One
  device serves every window (WARP where there is no GPU of feature level
  11): the shaders, states and the atlases' textures (glyphs R8, images a
  texture array of RGBA8) are shared; a renderer has its quads' and
  transforms' buffers (dynamic, read as `Buffer<float4>`) and a window's
  flip-model swap chain. Pixel rows count from the top in a back buffer and
  a texture alike, so nothing draws upside down (uFlip 1). SV_InstanceID
  counts from 0 whatever a draw's first instance, so each draw's first quad
  is the constant buffer's (uFrom). `readBack` gives BGRA, premultiplied,
  rows top down, as Gl's. A list is drawn split at each quad that reads
  the backdrop (glass, blurs): the target so far copied (`CopyResource`),
  blurred at half size across then down by `D3dShader::BLUR`'s fullscreen
  triangle into a texture the quads after read; the shaders let go of
  the backdrop and the target its output before the copy, as Direct3D
  reads nothing it writes. Canvases render first, each from its list
  into an RGBA texture of its size (premultiplied, blurred if it asks)
  copied to its place among the canvases' layers of the image texture
  (`CopySubresourceRegion`). An app's shader draws its runs with its pixel
  stage: `UI\Shader\Hlsl` writes its library, its
  uniforms the cbuffer of b2, its images textures t6 to t9, which
  `D3dShader`'s SHADER tail calls as GlShader's does, compiled the first
  time it draws; its images are textures of their own, a canvas's copied
  from its place, its backdrop the glass's snapshot or blur.
  `windows_render_test` compiles the HLSL and reads back.
- The mouse and the wheel (stage 3, `Windows\Window::pointer`: the reference implementation's
  surface's messages) go into the core window's Input as Linux's window
  gives them, in points: Ctrl the shortcut modifier (Command), Alt Option,
  the Windows key Control (GetKeyState as each comes). A press focuses the
  window and captures the mouse while a button is held; its clicks count
  by the double-click time and rectangle at the window's DPI (the class
  has no CS_DBLCLKS: a second press is a press). A right button's release
  goes on to DefWindowProc (WM_CONTEXTMENU). The pointer's leaving is
  asked for as it moves in (TrackMouseEvent). A wheel's notch scrolls the
  system's lines, 33 points a line, not precise; a delta of no whole
  notches is a touchpad's, precise, and with Ctrl a pinch (a
  magnification, three notches' worth zooming twice as large). The side
  buttons and WM_APPCOMMAND's back and forward are keys.
- The keys (stage 3, `Windows\Keys`, `Window::key`): a key's macOS code is
  its place's (its scancode, set 1, of an ANSI keyboard), or, for the keys
  that type nothing, its virtual key's; its characters the layout's with
  the keys held now (ToUnicodeEx of flag 4, which leaves dead keys as they
  are; a chord of Ctrl its key's character, as GDK's keyval), AppKit's for
  the function keys. A press goes the way Linux's goes (the key hook, the
  Edit menu's Ctrl commands, the node taking its input, the text system's
  command of a key typing nothing: `Linux\Keys`' tables, shared), and
  what TranslateMessage makes of it, WM_CHAR, types, unless the press was
  taken; a surrogate pair types once whole, control characters none. With
  Alt they go on to DefWindowProc, so Alt+F4, Alt+Space and F10 keep
  working. An input method (IMM32, the reference implementation's surface's) composes into the
  content as Linux's preedit does (the method's own composition window
  hidden: WM_IME_SETCONTEXT without ISC_SHOWUICOMPOSITIONWINDOW), what it
  settles on typed (GCS_RESULTSTR), its composition and candidate windows
  at the caret after each frame; the window has an input context only
  while a node takes text with input methods (ImmAssociateContextEx), so
  shortcuts and a field without them get the layout's keys, and one taken
  away completes what it composed. `windows_input_test` sends a window the
  messages and reads what its Input heard, and types into a field.
- Menus (stage 4, `Windows\Menus`: the reference implementation's menu.go): a window's menu bar is
  the application menu's (flyouts and panels have none), built before the
  window is sized, so its content keeps the size asked with the bar. Items
  are command ids of 16 bits (the system's from 0xF000), mapped back to
  the items they were built from and tracked per owner (a bar, a popup, a
  submenu filled anew as it opens: WM_INITMENUPOPUP tells the core, whose
  onOpen replaces its items). A shortcut shows after a tab as Windows
  words it ("Ctrl+Shift+Z") and runs its item as its key goes down: the
  app's items before the content, an editing role's only once the content
  left the key, and its WM_CHAR types nothing. The editing roles go to the
  content of the window, as Linux's. A context menu is TrackPopupMenuEx's
  over the window (its owner brought to the front, or it would not close),
  at the point or the pointer, right to left as asked. The menus follow the
  appearance (`Windows\MenuDraw`: the reference implementation's darkmenu.go, menudraw.go): popups
  by uxtheme's preferred app mode (its ordinals 135 and 136, Windows 10
  1903 and later), the bar drawn by the window through the UAH messages
  (on Windows 11 always, on 10 while dark; a contrast theme keeps the
  system's). On Windows 11 popup items are drawn in its style
  (MFT_OWNERDRAW, their strings kept for mnemonics, screen readers and the
  tests): WinUI's metrics, a highlight inset with rounded corners
  antialiased in a DIB, Segoe Fluent Icons' marks, the shortcut fainter;
  Windows widens items past what they ask by what it does not tell, which
  is learned from the first menu drawn at each DPI. A hook of the thread
  while menus show rounds their windows as Windows rounds its own, outlined
  in their colors. The bar is taller there (30 DIPs), so a window with
  one is grown by what its content lacks after AdjustWindowRectEx. Items'
  icons are decoded once with their `MenuIcon`, fit to
  16 points and kept by size and color, a template's in the text's: on
  Windows 11 drawn in a column of their own between the checks' and the
  labels (one given an icon later gives its menu the column), a colored
  one faded while disabled; on Windows 10 the item's bitmap, a DIB section
  of their premultiplied pixels, freed with its menu. A menu bar's show
  none. `windows_menu_test` reads a window's bar back and runs its items.
- The tray (stage 4, `Windows\Tray`: the reference implementation's tray.go) is a notification
  area icon of Shell_NotifyIcon, its callback message to the app's window
  by its number. It is added from the queue once the call that made it
  gave it its number, image and tooltip: the notification area keeps the
  user's choice to show an icon by the executable and the icon's number,
  names it by its first tooltip, and keeps none for one added blank. An ID
  numbers it by its FNV-1a hash with the high bit set, which the numbers
  counted never reach. Its image is CreateIconFromResourceEx's of the PNG;
  a template's drawn white on a dark taskbar (the system's mode, which may
  differ from the apps'). A left button's release is a click, a right
  one's a right click and its menu, shown at the pointer over the app's
  window, which hears its menus' messages. `windows_tray_test` sends the
  app's window the icon's messages.
- Global shortcuts and notifications (stage 5: the reference implementation's tray.go): a shortcut
  is RegisterHotKey's on the app's window (MOD_NOREPEAT, its key the menus'
  virtual key), WM_HOTKEY telling its id; keys another app or this one
  holds are refused. A notification is a tray icon's balloon, which Windows
  10 and later show as a toast: the first icon showing none shows it, else
  a temporary icon of the app's icon, which goes with it; its subtitle over
  its body, NIIF_NOSOUND when silent. Its click (NIN_BALLOONUSERCLICK) is
  the app's, it or its timeout finishing it; an empty balloon hides one
  removed. `windows_services_test` sends the app's window the messages.
- Dialogs (stage 5, `Windows\Dialogs`: the reference implementation's dialog.go): files opened
  and saved through the Common Item Dialog (IFileOpenDialog,
  IFileSaveDialog through their vtables), modal to their window or the
  app, a folder and name to start at parsed into an IShellItem, the
  filters COMDLG_FILTERSPECs; a message is a task dialog
  (TaskDialogIndirect, its packed TASKDIALOGCONFIG laid out by hand),
  which is version 6 of the common controls': an activation context of
  shell32.dll's manifest (its resource 124) brings it to an executable
  without one, as PHP's; a plain MessageBox where there is none. A prompt
  and a login (IINA's; upstream has neither on Windows) are dialogs of a
  template made in memory (DialogBoxIndirectParamW): the dialog manager's
  loop gives them Tab, Enter and Escape, and under that activation context
  their edits are version 6's, a login's placeholders cue banners. A
  template's sizes are dialog units, which scale with its font (Segoe UI
  9) and the monitor's DPI; the texts' heights are estimated from their
  widths, a wide character two average ones. A prompt's check runs on each
  EN_CHANGE, its complaint under the field and OK disabled, and OK is
  refused while it complains (Enter on a disabled default button still
  sends IDOK). A page's file input is an open dialog (WebView2 shows its
  own). `windows_dialogs_test` answers each from a timer its modal loop
  runs.
- The taskbar and the shell (`Windows\Taskbar`, `Windows\Shell`: the reference implementation's
  taskbar.go, icon.go, apps.go, jumplist.go): a window's progress is the
  shell's ITaskbarList3's, put again when Explorer sends the window
  TaskbarButtonCreated (it makes the button once the window shows, and
  again when it restarts); the app's icon (Dock::setIcon) is an HICON of
  the PNG on each window's title bar and button (WM_SETICON), a new
  window's too, none the executable's again; a bounce flashes the buttons
  (FlashWindowEx); the about panel is a message, Windows having none. A
  file's icon is IShellItemImageFactory's (icons only, a SIZE passed by
  value as one 64-bit integer, as both x64's and arm64's conventions pass
  an 8-byte struct), its DIB section's straight-alpha BGRA a PNG through
  WIC; the app's is its executable's. The installed apps are the shell's
  Applications folder's, each a shell item shell:AppsFolder\<ID>. Hiding
  the app hides its windows shown, unhiding shows them inactive;
  activating brings its highest window forward. The window's capture is
  its last frame, read back, as a PNG (`Native\Wic::png`).
- Drag and drop (`Windows\DragDrop`: the reference implementation's surface_drag.go,
  surface_drop.go) is OLE's, its COM objects PHP's: structs of a vtable of
  closures and an id, counted, freed at none (a destination such as
  Explorer may hold a data object past the drop). Each window is a drop
  target (RegisterDragDrop, after OleInitialize over Backend's apartment);
  a page's web view, a child window, is WebView2's own target. A drag's
  formats are enumerated, unread, as it moves (CF_UNICODETEXT, CF_HDROP,
  CF_HTML, "PNG", UniformResourceLocatorW, names of types), the ones the
  content took read once dropped; a drag of this process carries its
  session, which the core resolves to its data as it is. A drag out is
  DoDragDrop of a data object rendering each format as asked (HGLOBALs
  only), keeping what the shell sets on it (the drag image's bits); it
  starts only with the left button held, as DoDragDrop ends at once
  without. A POINTL passed by value is one 64-bit integer to the closures.
  `windows_window_test` reads a data object as another app would and
  drops a file through the target's vtable.
- The system's symbols (`Windows\Symbols`) are glyphs of Segoe Fluent
  Icons, else Segoe MDL2 Assets (the same code points), DirectWrite's
  coverage in the color asked, the font's em box the icon's square; a name
  no Fluent icon means (`Symbols::GLYPHS` null), or one the font lacks, is
  drawn as Android's, a Material Symbol. `windows_symbols_test` checks every
  name Linux maps is mapped and every code point is a glyph of the font.
- A window's material (`Window::setVibrancy`, the reference implementation's SetVibrancy) is
  Windows 11 22H2's system backdrop (DWMWA_SYSTEMBACKDROP_TYPE: Mica, Mica
  Alt for "tabbed", Acrylic for the rest), the frame extended over the
  whole client area. It shows behind the content only where nothing
  covers it: a window made with a material on a Windows that draws
  backdrops has no redirection bitmap (WS_EX_NOREDIRECTIONBITMAP, fixed at
  creation), its frames a swap chain of premultiplied alpha shown through
  DirectComposition (`D3d::attach`, a visual of it the root of the
  window's target), cleared transparent, a page's background transparent;
  elsewhere it shows in the title bar alone, as upstream's.
- The command line on Windows is `bin\myphp.cmd` (cmd runs no shebang).
  `myphp devices` lists the Windows desktop, `run -d windows` runs the app
  on the PHP running myphp, as the other desktops do; `Cmd` runs tools
  without a shell (NUL, PATHEXT). `myphp build -platform windows/<arch>`,
  on Windows of that architecture (`Native\Build\Windows`), makes the app
  as Linux's is laid out (app/, info.json, the resources next to the
  launcher; `Bundle` reads it the same) with the PHP building it in php/,
  Windows having no package to depend on: its launcher is a C program of
  the GUI subsystem (MinGW's gcc or MSVC's cl; its icon an .ico of the
  app's PNG, compiled in when windres or rc is there) that runs php.exe
  with no console window (CREATE_NO_WINDOW), no php.ini but the
  extensions the building PHP had loaded, and gives back its exit code.
  The process is php.exe's, so a built app names itself to the taskbar
  (SetCurrentProcessExplicitAppUserModelID of its identifier) and its
  windows take its icon (info.json's MyPHPIcon); FFmpeg's DLLs go next to
  php.exe for an app that plays media. The zip is Windows's own tar's
  (bsdtar: Git's GNU tar, often ahead of it on PATH, makes no zip).
  `windows_build_test` builds an app, runs its launcher, installs it with
  its installer and uninstalls it.
- Shipping a Windows app (the reference implementation's nsis.go, winsign.go, installps1.go,
  checksums.go; myphp.json's windows, `Native\Build\Windows::config`): the
  build lays the app out as its folder (windows.installDirName) with the
  files next to it. The installer is NSIS's (`Nsis`), downloaded into
  %LOCALAPPDATA%\myphp on Windows when none is installed, its SHA-256
  checked (Windows's own curl and tar fetch and unpack it): a per-user
  install in %LOCALAPPDATA%\Programs, the install folder kept in the
  uninstall entry so that updates and install.ps1 find it, Start menu and
  desktop shortcuts, the file associations and URL schemes in HKCU, the
  app quit first (a PowerShell script written line by line: NSIS strings
  hold 1024 characters), its script UTF-8 with a BOM (NSIS reads one
  without in the code page). Signing (`WinSign`) is signtool's of a .pfx
  or the app's own command; makensis signs the uninstaller it makes by
  running `myphp sign-uninstaller` (!uninstfinalize, NSIS 3.08). With
  updates, the archive holds the folder's files at its top
  (`Publish::writeFlat`, deltas of the folder too); `Update` stages them
  for a PowerShell helper started with CreateProcessW
  (`Native\Detached`: proc_open's would hold PHP's exit) that waits for
  the app and the launcher to exit, then moves each file in, the old one
  aside and back on a failure, the uninstaller kept, and opens the app
  again after App::relaunch. install.ps1 installs the latest installer
  for the machine's architecture after checking it against SHA256SUMS,
  which an upload merges with the one the release holds (another
  architecture's build). `windows_package_test` checks the scripts, the
  sums, the PE signature check and an update of a folder on every
  system.
- Secrets and the network (stage 5: the reference implementation's secrets.go, network.go): a
  secret is a generic credential of the Credential Manager, as keytar keeps
  them (the target "service/account", the user name the account, persisting
  as keytar's), which the system encrypts for the user; ERROR_NOT_FOUND is
  SecretNotFound. The network's status is the system's connectivity hint
  (GetNetworkConnectivityHint, Windows 10 2004 and later; before, online and
  unmetered, as the browsers take it): online beyond the computer, metered
  as Microsoft's guidance for metered connections says; the hint names no
  interface. Its changes are read again every two seconds, since
  NotifyNetworkConnectivityHintChange calls back on a thread of the
  system's, where PHP cannot run. `windows_services_test` keeps, reads,
  replaces and deletes a secret.
- The clipboard's HTML and images (stage 5: the reference implementation's system.go and
  clipboard.go): HTML is written as its type and as CF_HTML ("HTML
  Format", the fragment in a header of byte offsets), a PNG as its type,
  as the registered "PNG" browsers and Office copy, and as a CF_DIB (a
  top-down 32-bit BITMAPINFOHEADER bitmap, straight colors). Read, the
  app's own come first, then CF_HTML's fragment, the "PNG", and a
  bitmap's pixels encoded as a PNG (24 or 32 bits, bottom up or top down,
  its alpha only past BITMAPINFOHEADER's header, its size bounded, as
  the clipboard's are untrusted). `windows_services_test` writes and reads
  them, and reads a bitmap another app put there.
- Pages (stage 6, `Windows\WebView`: the reference implementation's webview.go, webview2.go) are
  WebView2's. Its environment is made once, without WebView2Loader.dll:
  the client library (EmbeddedBrowserWebView.dll) of the Evergreen runtime
  the registry names (EdgeUpdate's ClientState, the 32-bit view, per
  machine then per user, Stable before Beta, Dev and Canary), or of a fixed
  version one by WEBVIEW2_BROWSER_EXECUTABLE_FOLDER, is asked for one by
  CreateWebViewEnvironmentWithOptionsInternal, as the loader does; its user
  data in the local AppData of the app. A page's controller is made in its
  window as the window shows it, the calls made meanwhile waiting; its view
  fills the client area and follows it. The handlers WebView2 calls are COM
  objects of PHP's sharing one vtable, Invoke(result or sender, args)
  dispatched by the handler's number; their QueryInterface refuses IMarshal,
  IAgileObject and INoMarshal, any other interface answered by the
  handler itself, and a result kept is held by AddRef, not asked for again; an HRESULT comes in a 64-bit
  register, its upper half undefined. The page's bridge posts to
  window.webkit.messageHandlers.myphp, as WebKit's: a script added before
  the page's hands its posts to chrome.webview, whose WebMessageReceived
  is the core's message. callAsync is the DevTools protocol's
  Runtime.evaluate, its promise awaited; loadHTML is NavigateToString,
  which knows no base URL. The app's schemes (Protocol) are served from
  http://<scheme>.localhost/, their other hosts from
  http://<host>.<scheme>.localhost/, which
  WebResourceRequested lets the app answer, its request's headers and body
  read and a deferral held till the core's task finishes (WebView2 takes a
  response whole, of an IStream: SHCreateMemStream); Chromium takes
  *.localhost for a secure origin, and http blocks no mixed content; the
  core sees <scheme>://<host>/ URLs. window.open() and target=_blank links
  are the core's to open (NewWindowRequested handled); the camera, the
  microphone, location and notifications are the core's to grant; a
  download goes where the core says (ICoreWebView2_4's DownloadStarting,
  its end told as its state changes). A web view in native UI is a child
  window of the window's holding its controller, placed and clipped (a
  region) where the content puts it (upstream-deviations.md). Cookies are
  the profile's ICoreWebView2CookieManager's, which WebView2 has only
  through a web view: a page's, or before one shows a hidden web view's in
  the app's window (`Windows\WebsiteData`); each call waits for its
  completion handler (App::wait), a change till GetCookies sees it.
  Content rules are matched in PHP (`Native\ContentRuleList`, the reference implementation's
  contentrules): a page applying them asks about every request (a "*"
  filter), a blocked one redirected to data:, or a page's an empty 403,
  and a script hides what css-display-none rules select. A session is a
  WebView2 profile (`Windows\DataStore`: "myphp-" and its UUID, or an
  InPrivate one of its own for an ephemeral session) named in the options
  of its web views' controllers (ICoreWebView2Environment10, a runtime of
  1.0.1185 or newer); its cookie calls take a web view of the profile, a
  hidden one of its own before its pages show. A page's capture is
  CapturePreview's PNG into a stream of memory (CreateStreamOnHGlobal, its
  HGLOBAL read); a PDF is DevTools' Page.printToPDF, its data base64 (the
  page sizes in inches); muted and audible are ICoreWebView2_8's, one put
  of IsMuted in flight at a time, as WebView2 may lose a second before
  IsMutedChanged; picture in picture is the video's request through
  Runtime.evaluate with userGesture. The capture and session states stay
  none, as upstream's: WebView2 has no API of them. `windows_webview_test` shows HTML,
  reads its document, answers the bridge's call, serves a scheme's page
  and its fetch, sets and deletes cookies before a page shows and after,
  and applies content rules; `content_rule_list_test` matches rules on
  every system.
- Paths of the file system are `Native\Paths`' (Go's filepath.IsAbs and
  Abs): a drive's, a share's and the current drive's root are absolute on
  Windows, a file URL is file:///C:/x for C:\x; URLs' and routes' paths
  keep their slashes. zlib is PHP's extension there (`Native\Zlib`), the C
  library the UCRT (`Native\Mem`). The player's system (`Windows\Media`)
  plays nothing before its stage: a player's state works, a film throws.
  A plugin's package is unzipped by Windows's tar (bsdtar), unzip elsewhere.
- **Native PHP 8.4+ fine-grained reactivity & retained subtrees (`UI\Reactive`)**:
  `Observer` tracks dependencies via `WeakMap<object, array<string|int, array<int, WeakReference<Scope>>>>`
  so state objects and `Scope` instances never form reference cycles (`gc_collect_cycles() === 0`).
  Automatic Observation is the counterpart of SwiftUI's `@Observable`: ordinary view-bound PHP
  properties are tracked by cached closure token analysis and compared at synchronization points,
  without annotations, inheritance or hooks. This is not interception of every plain property write;
  deeply nested mutations or state reached through globals/statics need explicit tracking. For these,
  use PHP 8.4 native Property Hooks (`Observer::get` / `Observer::set`) or `State<T>` (`State(initial)`).
  Note two PHP 8.4/8.5 Zend Engine rules: (1) a short-arrow `set => expr` assigns
  the return value of `expr` to the backing store, so `Observer::set($this, 'prop', $this->prop, $value)`
  takes the old backing value by value and returns `$value`; (2) a property with a `set` hook cannot be
  taken by reference (`&$obj->prop`), so controls bind to hooked properties via `Binding::of($this, 'prop')`
  or `State<T>`. Wrapping a view subtree in `Computed(fn() => ...)` binds it to a persistent `Scope` in
  `Runtime`: when its tracked properties do not change, `Runtime::reactiveMemoHit` reuses the retained
  `Node` subtree across build, layout, hit-test recording and GPU quad painting (`4.74 ms/frame` down to
  `0.30 ms/frame` on a 10×25 declarative page in `tests/bench.php`, 15.8× faster).

## A game's sounds and the audio device; frames that do not come

A game played a sound, then nothing for a while, then another: each of
those stopped it 50 to 115 ms. The output closes five seconds into a
silence (an app that plays nothing keeps no device), and the next sound
opened the Audio Queue anew on the main thread. Game engines keep their
device open while the game runs, outputting silence; `Audio::hold()` does
that, `GameAudio` holding it while it lives, and `Output::lost` reopens a
held output as it reopens one that plays. Found with a game's own frame
log, which told the time of its sounds apart from the rest of an update.

The same game stopped half a second or a second at a time with nothing in
its update, its drawing or PHP's collector, and `MYPHP_FRAME_STATS` logged
no slow frame then. It was the closing, not the opening: five seconds after
a sound, `Output::close` ran from `App::later`, between frames, and
`AudioQueueStop` and `AudioQueueDispose`, both immediate, kept the main
thread 0.5 to 1 s. Held open, the game's output never closes, and the stops
went with the others. To tell such stops from slow frames, with the
variable set `Metal::requestFrame` now notes when the next frame was first
asked for and how it was to come, and a frame that comes more than 100 ms
later is logged with both; `Window` logs frames held for a window that does
not show.

## iOS on a device, not the simulator (v1.201)

An app that ran in the simulator stopped on an iPhone in three ways, none of which the simulator can show: it is the
Mac underneath. **OPcache's lock file**: OPcache makes it in `opcache.lockfile_path` as it starts, `/tmp` by default,
which a device's sandbox refuses ("Unable to create opcache lock file in /tmp: Operation not permitted", exit 254);
the launcher gives it the app's own tmp in its INI defaults (`myphp_ini_defaults`: `TMPDIR`, set by
`php_worker_thread` before `php_embed_init`). **Nothing in `myphp run`**: on a device it shows `devicectl device
process launch --console`, which forwards the app's stdout and stderr and never the system log, while the launcher
wrote PHP's output (`ub_write`), PHP's log (`log_message`), `MyPHP\Logger`'s lines (`myphp_ios_log`) and its own
steps to `os_log` alone: a fatal was a black screen. Each now goes to both through `myphp_log_line` (stderr is
unbuffered, so the line before PHP dies arrives); the simulator still reads the system log, launched without
`--console`, so nothing shows twice. **`ObjC::boot` refused the phone**: `php_uname('m')` on an iPhone is its model
(`iPhone17,1`), not `arm64`; iOS is arm64 only, so `App::isIOS()` (the launcher's `MYPHP_PLATFORM`) passes the check
there. `tests/embed_ini_test.php` and `tests/ios_backend_test.php` check all three.

**The edit menu, as a UITextField's**: a tap in the field with the keyboard showed no Paste and no Writing Tools, as
the Metal view had no edit menu at all. It has UIKit's now (`UIEditMenuInteraction`), and UIKit fills it: the view
answers `canPerformAction:` for Cut, Copy, Paste and Select All by what PHP's field would take now
(`Runtime::commandEnabled`, told as bits each frame they change: `myphp_ios_set_edit_commands`; Paste only while the
pasteboard `hasStrings`), Select itself (the tokenizer's word at the caret), and leaves the rest (Writing Tools,
AutoFill, Look Up) to UIKit; `writingToolsBehavior` is none where the document is the marked text alone. PHP shows it
the frame after a touch in the focused field lifts (`iOS\Window::editMenuAfterTouch`): over a selection the touch made,
or at the caret it tapped without moving it, unless it showed as the touch began (`myphp_ios_edit_menu`'s 2: the second
tap takes it away); again over what Select and Select All selected. A touch, typing or the keyboard going takes it
away. Paste reads `UIPasteboard` in `paste:`, as the user pastes, and sends the text along (`['edit', 'paste', $text]`,
`RuntimeMenu::editCommand`'s `$pasted`): read later from PHP's thread, iOS asks the user whether to allow it. A
hardware keyboard's Cmd+X, C, V and A reach the same actions. The input event's text became the launcher's `strdup`
(freed by PHP): a `char[256]` cut a paste, dictation or Writing Tools' rewrite at 255 bytes.

**The Passwords bar on every field after a password's**: the keyboard reads `secureTextEntry` and `textContentType`
only as a responder becomes first, and the password AutoFill it starts (the Passwords bar) stays through
`reloadInputViews`. Moving between UITextFields changes the responder; here one view types into every field, so when
either trait changes (`myphp_ios_set_text_traits`) it resigns and becomes first responder again, in the same turn of
the run loop (the keyboard stays); the other traits still take `reloadInputViews`.

**A focused field whose keyboard did not come up, or went away**: `iOS\Window` previously called `myphp_ios_show_keyboard`
only on the edge where `$hasInputFocus` went from `false` to `true` (`!$this->keyboardVisible`). If the first frame asked
for the keyboard before the `UIScene` had become `UISceneActivationStateForegroundActive` (`sceneDidBecomeActive:`), or
if UIKit resigned the first responder / dismissed the keyboard externally (an alert or file picker presented, an iPad's
dismiss key, or returning from background) while PHP's `TextField` kept its focus, tapping the field again never called
`myphp_ios_show_keyboard`. Now a completed tap in `iOS\Window::onTouch` resets `$this->keyboardVisible = false` so the
frame re-asserts the keyboard when a field holds focus, `myphp_ios_show_keyboard` ensures `g_window` is key and calls
`reloadInputViews` if `g_view` is already first responder with `g_keyboard_height <= 0`, and `sceneDidBecomeActive:`
re-triggers it when `g_wants_keyboard` was set before the scene activated.

**r and R on a device**: `myphp run` on an iPhone ran `devicectl device process launch --console` straight to the
terminal, without `phoneHot`: r and R were echoed and nothing reloaded; and the simulator's way, copying the saved
files into the installed bundle, cannot work there, as a device's bundle is read-only. Now the app `myphp run` makes
for a device carries `MyPHPRun` in its Info.plist (`MYPHP_IOS_RUN=1`, `package-ios-app.sh`), and its launcher runs a
copy of its PHP in its own data, `Library/Application Support/myphp-run` (`myphp_run_root`), made once an install
(the executable's time): the PHP files copied, everything else linked to the bundle's, so code that looks beside
itself finds its files. `phoneSync` copies the saved files there with `devicectl device copy to --domain-type
appDataContainer` (the development-signed app allows it), then `.myphp-reload` (r). The log is still the launch's
`--console`, now through `streamLog` with `phoneHot` (`ios-device` lines: the logger's with their time, the
launcher's as the app's); R ends it with `$relaunch` and the app is launched again (`--terminate-existing`), its
console followed. A file in a folder new since the install needs `myphp run` again.

## myphp upgrade

Composer exit status 0 can mean “nothing to install”. The GitHub release is a target, not proof of what was installed. Both update paths read `VERSION` from the CLI at the original root, not a second `myphp` on `PATH` or the constant already loaded in the running process. A missing or unreadable version fails verification. After matching the package root against Composer’s global vendor directory, the CLI runs `composer global require owner888/myphp:^N.0` for a higher major N and `composer global update owner888/myphp` within the same major. Below-target results report the installed version and exit nonzero with a `why-not` command. Project requirements are never edited. A `--prefer-source` dependency is still Composer-managed, even with `.git` present.

Users had no way to MyPHP's next release, nor a `myphp` once installed: `bin/myphp` had no such command;
`composer.json` declared no `bin`, so `composer global require owner888/myphp` linked no `myphp` into Composer's
bin; and `install.sh` without Composer put `bin/myphp` alone from `main` in `~/.myphp/bin`, which runs nothing
(`FRAMEWORK` is its parent: `src/`, `scripts/`, `bin/skills/`). Now `install.sh` is pig's (`app/Views/myphp/install.sh`
on myphp.ai): PHP 8.4 with `ext-ffi` checked before anything (`brew install php` offered on a Mac), Composer installed
if missing, `composer global require owner888/myphp` the one way MyPHP is installed, and `myphp` linked into a
directory already on the PATH, Composer's bin added to the shell's profile when the user says so. `myphp upgrade`, as
`flutter upgrade`, goes by where MyPHP is: Composer's global install (its `vendor-dir`) follows the global SDK policy above; a git checkout pulls (`--ff-only`, refused over uncommitted changes); a project's own `vendor/` is the
project's (`composer update owner888/myphp` there). `--check` and `myphp doctor` only say whether one is out.

## A frame on a phone's GPU: what a pixel costs (Android)

A list page of 600 quads scrolled at 50 frames a second on a 1440 × 3200, 120 Hz phone (Snapdragon 8 Gen 3, Adreno
750) where the system's own apps hold 120. PHP was not what held it: `MYPHP_FRAME_STATS` showed build, layout and
paint in 12 ms and `eglSwapBuffers` waiting 9 ms more, and SurfaceFlinger (`dumpsys SurfaceFlinger --timestats`)
25 ms from a buffer queued to its fence signalled. The GPU was busy 95% at its top clock
(`/sys/class/kgsl/kgsl-3d0/gpubusy`, `gpuclk`): 16 million clock cycles a frame, where 120 Hz leaves 7.5 at that
clock. And the thread that waits in the swap is idle half the time, so the CPU's governor clocks it down (1 GHz of
3): PHP's 12 ms were the same wait seen again, 6 ms once frames came every 8.

What the cycles went to, found by leaving kinds of quads out in the vertex shader one at a time:

- **The fragment shader works out both sides of what a pixel decides.** `contCoverage` returns early where a pixel is
  far from a corner, but Adreno's compiler turns such a branch into a select: the four corners' curves, three times
  over, in every pixel of every fill, square ones too. A branch on what a whole quad decides (a `flat` varying: the
  kind, the radius, the mask) is a real one. So the two quads that fill most of a frame, a square fill through no
  mask and a glyph through none, leave `main()` first with what `quadPaint()` gives them (`Native\GlShader`); the
  pixels are the same. A test on the pixel's place (inside the rect by more than its corners) in the same spot saved
  nothing: it has to be the quad's.
- **A rounded fill is square between its corners.** A card is all but its corners, yet each of its pixels paid for
  them. `DisplayList::rect` draws a large rounded fill on whole pixels in seven pieces
  (`DisplayList::betweenCorners`): three square fills where its edges are straight, and its four corners, copies of
  the quad clipped to the squares their curves stay in (1.528665 radii, the shaders' `contExtent`), as `Bands` cuts a
  ring. Outside those squares the shaders cover a pixel by its overlap with the rect alone, so the pixels are the
  same in exact arithmetic; `noBands` draws it whole to compare. Not through a map (the clip is the window's).
  Where corners meet across one axis only, keep both curved ends and split off just the straight middle.
- **The same rect filled again hid nothing.** `cull()` kept an occluder half a point inside its rect for its smoothed
  edge, so a page's background over the window's, both the window's size, left both drawn: three screens of black
  under the content. A square fill on whole pixels (`pixels`) covers each of its pixels whole: its occluder is its
  rect. A blended pixel is not free on a tile renderer, which sorts out hidden surfaces only among opaque draws.

With the three: 3.5 million cycles a frame, the GPU 80% busy at 540 MHz of 903, every frame of a fling 8 ms apart.
What is left is the box shadows (their inset solved by iteration in every pixel: 0.8 million for the tab bar's), the
bordered boxes and the rounded fills drawn through a map. `lastDraw()` on Android gives `MYPHP_FRAME_STATS` the
quads, the backdrop blurs and the milliseconds of the GL calls and of the swap: a swap that waits is the GPU behind.
`glFinish` after the draw makes the GPU's time a frame's, but the governor then clocks the GPU down: count cycles
(busy time × clock), not milliseconds.

## iOS window geometry and the idle frame scheduler

A paused `MTKView` does not render simply because UIKit rotated its scene.
When the controller lays out a new view size or its safe area changes, the
launcher wakes the same on-demand scheduler used by input events. The PHP
window reads the laid-out bounds and places its native WebViews as part of
that frame; it does not poll for rotation or reload a page. In the simulator,
returning to portrait had left the Metal chrome and WebView at landscape
coordinates until another input. The queued update fixed that round trip.

An independent rendering defect survived the wake-up. On a 2× iPad simulator
a 1376×1032 pt window reported 2752×2064 px through `MTKView.drawableSize`,
but `CAMetalLayer.drawableSize` was still 2064×2752 px. The geometry was
correct; the fragment clip in pixels ended too soon. Our adopted views call
`nextDrawable` directly instead of using MetalKit's draw cycle. At layout,
propagate a changed nonzero drawable size to both the base and overlay layer.
Do not change clip math or the app's sidebar height. Both landscape directions
now show a full sidebar down to the safe area.

## One adaptive split (UI-SPLIT-01)

A floating toggle attached outside the split used the enclosing padding box
even after `Content` inset the split. Its hit target overlapped the iPad status
bar. Keeping it in the split's own coordinate space works for a root split
and for adaptive tabs; there is no second safe-area calculation. A selected
data item is not a top-level destination: a regular split can stay open in
portrait even when adaptive tabs would move to the top. The app-writing skill
now tests the actual same view across resizes and Back, not a copy of the
framework's thresholds.

## Preserve the split accessory in a compact stack (UI-SPLIT-03)

A compact source list could no longer reach the actions in the split's
bottom accessory. The regular split rendered it, but `collapsed` passed
only the list into NavigationStack. The SDK exposes safeAreaInset(edge:
alignment:spacing:content:) and tabViewBottomAccessory, not a native
NavigationSplitView bottomAccessory. Keep our existing extension and
apply a bottom safe-area inset to a clone of the compact source list.
Never mutate the stored list or add a second dock to the detail.

## Compact selection for a mixed split sidebar (UI-SPLIT-02)

In a regular split the source-list renderer writes a row's tag to selection.
In a compact stack the same static list went through the grouped renderer,
where a label displayed without being actionable. At the stack root only,
project tagged content into plain buttons, preserving tag types, the original
selection binding, section hierarchy, disabled state and untagged actions.
Clone the root and sections rather than mutating the views used after a
resize. Data lists still use their own virtualized selection path. No new
export, Runtime build or navigation breakpoint.

## iOS embedded WebKit boundary (IOS-WK-01)

The old launcher registered the message handler even for untrusted HTML and
the PHP facade treated requested URLs as committed. Give isolated pages a
separate nonpersistent WKWebsiteDataStore, no bridge registration, no user
scripts, and native navigation and UI delegates. Keep the trusted path intact.
WebKit's weak delegates have a launcher owner until detach. KVO feeds
history/loading snapshots for both modes. Isolated document events and IPC
share queue order, but an out-of-band native flag chooses the decoder. No
page can turn a posted JSON object into a commit or policy reply. PHP is not
reentered by WebKit; a single outstanding same-origin decision per view has
a ticket, supersession and detach cancel it, and a late answer is ignored.
The action and response use native URLs. Trust uses default handling, never
a credential exception. A response policy is not a subresource filter or a
guarantee that a redirect made no request. Keep app fixtures CSP-restricted.

An offline macOS WKWebView probe found no back-forward item for base-less
HTML even after fragment changes. Observe its local fragment independently;
test history on separate data documents. The probe is not an iOS permission
or network qualification. FFI exports changed: repackage, no PHP runtime
binary change. No new public API or private WebKit selectors.

## Close and same-document races on iPadOS (IOS-WK-02)

An offscreen iPad simulator host links the actual launcher, cached Embed
runtime and the application's pinned SQLite. It substitutes only the window
surface; the phone loop, FFI queue, WKWebViews and lifecycle handlers run.
A tab closed while `eval` waited left its result stranded: the PHP waiter
had gone. Associate pending native results with the page ID; on close unlink
and free only its results, ignore later completions, and free pointers that
PHP already took even if the waiting fiber resumes after close.

On iPadOS 27.2 a fragment change survived a policy cancellation dispatched
on the next main-loop turn. The same synchronous decision stopped it. For
isolated HTML with no base, block document actions synchronously except
reload and the host's explicit initial load. A History API address change
is still not a commit. Do not port this into a claim that `willNavigate`
can stop every same-document mutation. `loadSimulatedRequest` skips response
policy: test the predicate separately and still require real redirect and
attachment checks before qualifying websites. No app bundle or TLS trust
exceptions are part of the test.

## Enable longer simulator WebKit fixtures explicitly (IOS-WK-90)

The simulator CLI host stopped every Embed task at 15 seconds, before an application minute timer could fire. Only MYPHP_TEST_LONG_WEBKIT=1 selects a bounded 110-second test watchdog. The default deadline, four-second object-release check, input policies, launcher and runtime archive are unchanged. Never set this on ordinary short tests to conceal hangs.

## Discard unread WebKit messages when a page is destroyed (IOS-WK-89)

The close path already frees evaluation results. The message FIFO also owns duplicated strings until PHP polls. A host stopping just after a burst can no longer consume those messages. Both simulators reported no live views, delegates, stores or zoom entries but a nonempty FIFO with state notifications. Unlink only the retired page on actual destruction, rebuild the tail while traversing, and reject subsequent callbacks without a live native view. Keep the native/IPC flag and FIFO of every survivor. Do not discard notifications on renderer loss: the page is still registered for recovery. No new public API, runtime build or store lifetime change.

## Release stalled WebKit transfers (IOS-WK-88)

The transport's timeout does not guarantee delivery of a delegate event to the owner. Use a single weak, main-run-loop inactivity timer on the current segment. Reset on start, accepted redirects, admitted response and measured byte advances. Retire before pausing, completion, terminal cleanup or handing off to a brief UIKit lease. A continued task with live progress remains tracked. Resume creates a fresh deadline; a late start cannot reclaim a retired job. Never timeout a Files decision. The interval is not a substitute for permissions, activation or transfer confirmation. No PHP API change or runtime archive rebuild.

## Measure the staged Range prefix (IOS-WK-87)

A paused Range transfer checkpoints an actual prefix, not an estimate. With 4 KiB loopback writes, iPadOS 26.0 repeatedly reported 249856 even with a 262144-byte regular file. Do not wait for a final NSProgress notification or push pause sooner than the bytes exist. At the existing 8 Hz sampling point read only the metadata of the current, randomly named segment for validator-backed downloads. Reject missing files, symlinks, nonregular entries and complete or oversized lengths. Never count that metadata as completion. Keep the descriptor, length, ETag, MIME and response checks, utility-queue copying and Files receipt unchanged. No new API or runtime binary.

## Read the current HTTPS certificate chain (IOS-WK-86)

Use the existing WKWebView serverTrust, committed URL, isolated-page and load guards, SecTrustCopyCertificateChain and Security date APIs. The host hashes bounded DER and returns metadata only. No new trust delegate or credential handling. Launcher rebuild, not Embed.

## In-process iPad object drops (IOS-WK-85)

UIKit holds only a marker. PHP resolves the live object in the source runtime, checks node and revision and dispatches an ordinary local value event. Native sessions are app-restricted and do not grant access to the object through the pasteboard.

## Remember the first scroll before a host URL load (IOS-WK-84)

WebKit may cache the live document before saving the final scroll. Traversal and reload already recorded offsets, but the preceding host-initiated load did not. Use the same weak history-item map and opt-out-aware, event-driven correction. Only a settled isolated current HTTPS item can seed it. Do not change history permissions, site script policy or how fresh responses are handled. A 383 pt keyboard-only height change is not text reflow: preserve the top line when width, zoom and document size are unchanged. Clamp to the new bottom; keep relative reading center for actual reflow. When the DOM reports zero on this expansion and UIKit still carries the old offset, transition from observing size to observing offset. Apply once at the top or discard the observer on interaction, replacement or expiry. For identical wrapping, also recognize the exact old-center displacement the iPadOS 27.2 scriptless probe supplied (640 − (480 − 320)/2 = 560 pt); preserve other nonzero adjustments.

## Move an isolated iPad page to a new scene (IOS-WK-83)

Correlate a connection with a one-shot value via a non-indexed, non-Handoff NSUserActivity. No page state or URL in the activity. Validate the live window and document before synchronously reparenting the complete history viewport on the main thread. Clear stale input regions and permission context; do not rebuild the page or change its store. Route future page events to the new host, and ignore old placement work after a move.

## Opt-in iPad window connections (IOS-WK-82)

The keyboard defaults belong to each zero-initialized scene host (UIKit default keyboard and correction are zero; sentence capitalization is explicit). Check the scene-backed responder accessors, and require the player clip and its upper controls to share the current host. The old process-global source checks no longer describe either path.

Keep one PHP executor and display clock, not one global Metal surface. Main-thread callbacks use their own connection; asynchronous writes capture the initiating host. Route page events by page ID, gate accessibility and native holes by attached UIWindow. Disconnect invalidates drop revisions and detaches a single PHP window. Application activity is aggregate, while individual resign and URL decisions are per connection. Apps not registering the window factory retain the ordinary one-window contract. This changes launcher symbols, not PHP Embed flags, runtime binaries or minimum OS.

## Modal accessibility isolation (IOS-WK-81)

Use the existing AccessElements top dialog or menu identity. Once dismissed, a mobile sheet can still animate below the screen. Hide that outgoing subtree from accessibility at the same point it stops taking input. Do not navigate the page or inject JavaScript to isolate the accessibility tree. No bundled PHP binary changes.

## Copy drops on iPad (IOS-WK-80)

Use UIDropInteraction on the existing Metal view, not on the WKWebView. Only fetch bytes on performDrop. Copy one URL or bounded regular UTF-8 text representation. Reject stale region revisions and inactive contexts. Do not publish temporary file paths. No bundled PHP change.

## Indirect input over native controls (IOS-WK-79)

Do not synthesize taps on hover. Coalesce pointer positions. Keep wheel deltas in points at the start location until end; allow all scroll types but no touches on the pan. The existing WebKit hit test keeps native page gestures. No runtime binary change.

## More UIKit command shortcuts (IOS-WK-78)

Mirror explicit shortcut masks to UIKeyCommand, not raw presses. A shifted letter has an uppercase registration token and distinct input event. Only dispatch current commands from an active key window; keep system editing keys out. No bundled PHP changes.

## Visible page thumbnails (IOS-WK-77)

Use WKWebView takeSnapshotWithConfiguration, never capture the window. Limit to the upper viewport, 320 px target and 96 KiB JPEG. Reuse the asynchronous reply queue, not a JavaScript bridge. No on-disk cache.

## Isolated page reading text (IOS-WK-76)

Use a fixed, read-only main-frame DOM query in the isolated client world without changing page script preferences. Exclude hidden elements, controls, editing, navigation and subframe content. Refuse oversized documents (512 paragraphs or 96 Ki UTF-16 text). Treat results only as text. Check URL, trust, process and document generation before delivery and reuse the existing async result ownership.

## WebKit print panel (IOS-WK-75)

Use UIPrintInteractionController with the live WebKit view formatter, a host-only job name, and a source rect on iPad. Refuse a competing modal or transfer. Explicit host command only, never expose window.print as host IPC. Release the formatter when the page retires.

## Current inline PDF export (IOS-WK-74)

Keep link offers separate. A matching main-frame navigation with PDF MIME marks the live document at commit, never a path suffix. The app must supply the exact address again; require key scene, server trust and no competing transfer. No redirect for this new request. The regular WebKit download limits and cleanup apply.

## System share sheet (IOS-WK-73)

Use UIActivityViewController on the active main window. An explicit choice is required; only HTTP(S) URLs without credentials become URL items, all other strings remain text. Never coerce paths to file exports.

## UIKit memory warnings (IOS-WK-72)

Use the existing launcher flag and wake, not a macOS dispatch source. Drain native page events first so listeners see touches and transfers before releasing pages. `Warning` is an event, not an estimate of free RAM. Preserve cache trimming and report no synthetic recovery.

## Bounded provider-local consent steps (IOS-WK-71)

After a provider-local POST commits another document at the same origin,
carry only the original return origin and the decremented budget. Clear
the navigation identity and require a new local POST, not a reload,
link, third-party POST or unrelated redirect. The first actual return
consumes the grant. Preserve one-step behavior by default.

## Explicit link menu downloads (IOS-WK-70)

An optional fifth label exposes a native selection, never a fetch.
Check the offer, page generation, navigation ticket, secure foreground
document and same-origin rule at selection. Only the exact URL may
subsequently be used by the normal single-consumption download path.
No navigation, speculative request, new storage or permission policy.

## Same-origin download hops (IOS-WK-69)

Keep the original target for authorization and a separate last approved
URL for the response. WKDownload alone follows the redirect. Check live
transfer and page ownership, GET, origin and hop budget before each
continuation. Never resume a redirected transfer: a validator belongs to
one resource. Keep generated names, MIME, length and Files checks.

## Cross-origin frame documents (IOS-WK-68)

Use the native action and response frame flags, independently from top
navigation. Allow only bodyless HTTPS GETs to a foreign frame. Reject
child-initiated top loads and retain the configured website data store,
content rules, script and permission policies. No PHP per-resource calls.

## Provider-local form and a single return (IOS-WK-67)

A host command ending one origin away may remember its initial origin
only (no path, query or fragment). With separate opt-in the landing
page's first same-origin main-frame form POST can return through a
bodyless GET redirect to that exact origin. Require the provisional
WKNavigation throughout, clear on replacement or completion, consume
on approval, and do not carry the grant into history. WebKit keeps
`FormSubmitted` on the 303 and the following GET, unlike a direct URL
load. The iOS 26 request label cannot identify an HTML form submission.
Never copy the form or infer authentication success.

## Related windows are document-scoped (IOS-WK-66)

A new URL load cannot reconstruct an opener. Like Chromium iOS
`crw_wk_ui_handler.mm`, use WebKit's exact configuration for the child.
Never infer a gesture from the action type. Recheck the live secure
foreground document at approval and creation. The short grant admits a
single top-frame same-origin HTTPS GET. The child has no host page ID,
no PHP IPC, upload or prompt grants. Reuse the navigation delegate with
a narrower same-origin policy. Retire on document replacement, hiding,
process failure, scene background, user dismissal or WebKit close.
No change to the embedded PHP runtime. Rebuild the launcher.

## Server-managed authorization fixture (IOS-WK-65)

The two ephemeral servers use distinct hosts as well as ports. Only the
relying site checks the fixture callback against its HttpOnly state cookie
and issues a session. The browser does not interpret a code as success.
These GETs model an existing provider session, not an interactive login,
credential exchange, PKCE implementation or an opener.

## Opt-in origin changes for a single GET (IOS-WK-64)

Only `loadURL` sets the weak command identity. Require the current provisional
navigation (27+) or its carried request property (26), GET, HTTPS and a
remaining hop budget. Move the response origin only when policy accepts
the same live command. No redirect permission is inferred from URL equality,
reload, a form or a web click. The iOS 26 location callback remains unavailable.

## Native per-host content modes without policy changes (IOS-WK-63)

WebKit calls the preferences delegate instead of the original action
delegate. Forward to the original selector exactly once, including every
veto and asynchronous decision. Return the original preferences and only
set preferredContentMode on approved top-level HTTPS requests for an
exact host and default port. Never change allowsContentJavaScript or
inject an identifying user-agent string. Each view owns a bounded lookup
table. No callbacks to PHP per request for this feature and no disk state.

## A selected link command, not implicit navigation (IOS-WK-62)

`setLinkMenu` opts one isolated page into the public WebKit context-menu
interaction. `WKContentViewInteraction.mm` registers it under
`allowsLinkPreview` and may fall back to data detectors for a nil
configuration. For link callbacks always return a configuration, no
destination preview provider, and ignore suggested actions. A short
HTTPS host labels the menu. Only a selected UIKit action emits a native
event. Recheck the current item, committed address, scene, ticket and
one-shot generation at selection. No JS message channel, clipboard write
or loading in this delegate. The app must validate the URL and active
workspace too. The file-export trust check is not a URL-action predicate:
27.2 reported nil serverTrust on an HTTPS page. TLS, lock indication,
permission, file and navigation policies remain independent and unchanged.

## Do not move the WebKit accessibility origin during a swipe (IOS-WK-61)

iPadOS 27.2 sometimes retained a link's last translated coordinates in
the WebKit accessibility tree after the page had visibly snapped back.
A longer predicate wait did not resolve it. Keep the WKWebView model
transform at identity; replace one keyed Core Animation presentation
translation per pan update and settle from the visible layer. Remove
only that key on rollback, completion, hide or teardown. Never touch
WebKit's own animations or send move events through PHP.

## Wait for UIKit's late reset after a repaired history entry (IOS-WK-60)

The earlier event-based repair was limited to iOS 26. On 27.2, after a
cross-origin Forward immediately followed by Reload, the fresh DOM also
reported zero while UIKit still reported the old 1280 pt offset. Treat
the measured mismatch as the trigger, not the OS number. Only the exact
reload of a restored history entry with automatic restoration can observe
the reset. Include live restores even when WebKit itself recovered the
position. An IANA reload reported 261 pt twice, then 230.5, 139.5 and
smaller offsets. Only the actual reset to the top can trigger the repair,
never an intermediate animation frame. The observer cancels on interaction.
A view being dragged, mismatched geometry, a new navigation or manual
restoration remains off limits. Expiry removes the observer without scrolling.

## Protected history transitions on iOS (IOS-WK-59)

Put opted-in WebKit views inside a fixed clipping viewport. UIKit translates
the live child, not the hit-test region, an image, or the Metal workspace.
A local directional card may show an eligible host only by explicit opt-in.
There is no promise that a hostname itself is harmless. Never prefetch,
rasterize a page or infer privacy from ephemeral storage. Validate the exact
adjacent entry, URL, frame and decision ticket again after the departure
animation. Cancel synchronously on hide, replacement, resize, scene loss or
detach; reject stale completions by card identity. Commit reveals the real
page. A tap can dismiss the cover even while a slow load is pending.

## Page-local edge history on isolated iOS WebKit (IOS-WK-58)

The isolated constructor bypassed the normal swipe option. System
interactive history cannot identify a host traversal before the cursor
moves, and a screen-edge recognizer misses an inset page. Install a
one-finger UIKit pan only on opted-in views. Remember the two native
items, frame and ticket, not a URL to reload. At release require the
same adjacent item on the visible, settled page; use `traverse:forward:`
so action identity, veto, offsets and repost checks still apply.
WebKit may start highlighting before a pan begins. Allow simultaneous
observers in the same view, not competing pans or zoom. Do not inspect
private recognizer names. No PHP events for movement, no JS bridge,
page snapshots or synthetic back stack. Repackage the launcher and
PHP bridge together; no change to the PHP binary.

## Preserve native alert roles on iOS (UI-ALERT-01)

`Dialog::message` lost the PHP roles when passing just labels to the
launcher. Copy destructive flags with the titles before dispatch and
use UIKit `UIAlertActionStyle` and `preferredAction`. Destructive wins
over the automatic cancel fallback and cannot be preferred. Retain
original callback indices when UIKit changes the layout. Give the new
FFI signature a distinct symbol: repackage with its corresponding host.
No PHP binary, extension, or toolchain change.

## Estimate list rows from the measured viewport (UI-SCROLL-03)

`Context::list` used the larger of the viewport and window heights,
then added half again for overscan. A 160 pt inset in a 1376 pt window
built rows for 2064 pt. Keep the initial window estimate, then use
1.5 times the measured list height. No per-list option or native work:
`Layout` already requests a second pass in the same frame if rows fall
short when the list grows. This budgets rendered rows, not the model
or all PHP view descriptions. Do not infer constant-time data access.

## Window-local touch drags (UI-DRAG-03)

SwiftUI's `draggable` describes a transferable; UIKit distinguishes
the lift from a scroll (`UIDragInteraction.h`). MyPHP already has
typed window-local targets, but `draggable(value:)` also required
data for other processes. Allow the documented PHP-only form without
creating external representations. Keep transfer options with data.
Use the host down timestamp and the existing 8 pt pan decision. A
local-only source can lift after 200 ms, between pressed feedback and
the stationary menu. This is a framework policy, not an Apple timing
guarantee. Explicit grips and pointers are immediate. Include sources
around a button, retain ownership after lazy recycling and resolve the
destination at release. No new timer or native PHP build.

## Retire a lifted touch menu on the last animation frame (UI-MENU-02)

Choosing Delete removed the underlying item, but the closing check
read the previous frame's fade. animate() then advanced it to zero
and scheduled no more work. The lifted copy and action labels could
remain until another input. Advance the closing channel to the frame
clock before testing for removal. Preserve intermediate fade frames;
never introduce an app-side delay or force continuous rendering.

## A local reorder under a stationary touch (UI-DRAG-02)

Runtime already auto-scrolls in-app value drags, but a DragGesture
monitoring the source compared only its window translation. While this
source is moving under the finger, also compare the local location.
Keep drag gestures that move their own views translation-driven.
Cancelling a touch clears a local value drag and never commits an
onEnded; a real coalesced move and release still deliver the final value.
No native data transfer or change to desktop drag handling.

## Consecutive toolbar actions on iPad (UI-TAP-01)

On 27.2 a cancelling UIKit single-touch tap recognizer began on the second
press (UITouch.tapCount 2), followed by touchesCancelled, not touchesEnded.
Moving the button did not help. During normal recording collect only clipped
enabled button bounds in toolbars; include toolbar ancestry in memo keys.
Publish changed bounds through the launcher bridge, independently of VoiceOver.
UIView.gestureRecognizerShouldBegin declines a cancelling one-finger single-tap
recognizer only for a repeated touch within the same button rectangle. Never
manufacture a release. Keep blank title space, pans and multi-touch alone.
No view hierarchy changes or private selectors. Repackage, no Embed rebuild.

## Start scrolling between rows (UI-SCROLL-02)

The touch hosts ask `Runtime::isDraggingControl()` before turning a
moving press into a scroll. An input callback alone does not make a
scroll container a drag control: in a gap the sidebar itself receives
the press, and its wheel handler needs scroll events, not a simulated
drag and a click where the finger lifted. Explicit drags, selections,
thumbs and custom input controls remain separate. One lookup for an
input node on touch movement, no new API or native rebuild.

## Reveal a keyed item in a pinned strip (UI-SCROLL-01)

The SwiftUI SDK exposes `ScrollViewProxy.scrollTo(_:anchor:)`. Keep
the existing ListView path for virtual rows and anchors. For a plain
ScrollView, resolve the last unanchored request against this reader’s
built descendants after content construction, then let the existing
layout reveal the complete keyed cell with minimal movement. No
per-frame ID table, retained nodes or continuous tracking; missing
targets expire. One scroller per reader; explicit anchors remain
list-only. In touch splits the source list's wheel handler must be on
the rows: a handler on the column stole pans from a horizontal inset
before scrolling could start. Full lists install their own. Keep the
desktop column behavior. PHP views only, no Embed rebuild required.

## Preserve Back beside a long title (UI-STACK-01)

A touch navigation bar's zero-basis leading group used to shrink to
the chevron itself. Reserve the standard button width in that group,
prevent the glass button from shrinking, and let the single-line
title truncate with 8 pt breathing room. This changes neither the
desktop bar nor the choice of compact presentation. A product with
many commands should still group secondary actions in a Menu.

## Clear the floating iPad window controls (UI-INSETS-01)

A Metal surface has no UINavigationBar to arrange custom controls.
Keep UIKit's default window controls. On iPadOS 26+, query
`UIViewLayoutRegion` with vertical safe area corner adaptation in
`layoutSubviews` and `safeAreaInsetsDidChange`. Use only a larger top
edge: preserve system bottom and sides. Don't force per-frame redraws
when all four host floats are unchanged. No geometry breakpoint or
change to the PHP ABI. Repackage iOS apps; no Embed rebuild.

## Single-line application prompts (IOS-DIALOG-01)

`Dialog::prompt` runs inside an app task, not a page delegate. Match
`UIAlertController` with one text field and a preferred OK action. Only
the foreground root may present; a concurrent request returns null.
Disable OK at every edit and deliver the new value to the caller's
Fiber via the main loop. Match both token and text, recheck the approved
value on acceptance and release the alert even on validator failure.
Cancel on resign. The iOS alert presents errors in its message rather
than a custom accessory. Launcher-only FFI additions: repackage, no PHP
Embed rebuild. Do not implement `window.prompt` or collect passwords.

## Open nested touch menus (UI-MENU-01)

Like UIKit nested UIMenu actions, present child choices in place.
The touch menu is a framework overlay already; no new native hosts or
PHP runtime changes. Preserve the lifted node and dismissal shield;
keep parent arrays until Back, outside dismissal or leaf activation.
Leave hidden, empty and disabled submenus unavailable. The global
positive action sequence is retained regardless of depth. Rerender
only on interaction and reuse the localised Back label.

## Dispatch Command letters from the active scene (IOS-KEY-01)

Use UIViewController's public addKeyCommand/removeKeyCommand.
Reuse the declarative runtime's shortcut queries (including Command
queries from onKeyPress). Send only distinct ASCII letters for the
current frame, retaining UIKit's first-responder priority. Suppress
stale and background commands, native presentations and standard
edit keys. Send accepted letters as modifier events in the existing
input queue, never as committed text. Do not use private HID APIs,
global hotkeys or mandate priority over system behavior. Repackage
iOS launchers; existing Embed libraries work unchanged.

## Deliver the last touch translation (UI-DRAG-01)

On iOS, a finger can end at a new point before PHP builds another frame.
A moved control needs that last sample. Preserve the press location
for ordinary taps and leave directional scroll cancellation alone.
At release of a touch gesture, read `DragTrack`'s window translation
rather than the cleared hover position. Reuse the normal threshold and
duplicate filter, then deliver `onEnded`. The headless test interleaves
a 42pt frame and a final 100pt movement with release in one frame.

## Present declarative popovers inside touch windows (UI-POPOVER-01)

A live mobile runtime has a Window reference, unlike most headless
tests. That does not mean it can host a second desktop flyout. Use the
existing `Context::popover` layout and binding when `Runtime::$touch`
is set. A transparent root tap target beneath it lets the outside
press reach the runtime instead of a link in a WKWebView. Desktop
flyouts are unchanged. No UIKit replica or app-only menu. The in-frame
panel uses automatic placement, not the desktop arrow-edge override.

## Observe every tab at the simulator load barrier (IOS-WK-57)

Before-waiting sampling alone missed a complete cohort on 27.2 when
two batches each loaded and closed twelve isolated views in sequence.
An empty registry cannot prove that an object is no longer retained.
Let the simulator fixture synchronously take the same weak sample at
its all-loads-finished barrier, before close. Keep the idle observer
and deadlines. Retain no new strong content, delegate or store handles.
Test host only: neither a production API nor an Embed runtime change.

## Keep the open panel reply through Files presentation (IOS-WK-56)

Just as with export, a document browser can start asynchronously.
The in-flight open panel belongs to the selected page. Retain the
delegate through that owner, not an extra strong completion cycle.
A late presentation after cancellation cannot reactivate the panel.
Keep validation of the requesting frame, original address and secure
foreground context at delivery. No app call can supply arbitrary files.

## Wait for asynchronous Files export presentation (IOS-WK-55)

UIKit may return from presentation with neither controller linked
while the remote Files service is starting. The old immediate check
ended a valid WKDownload and unlinked its staged file. A visible
picker alone is not success. Validate the presenting relationship in
the completion callback and recheck the identity of the current job.
Dismiss a late presenter after cancellation. Keep the byte reservation
and private staging until success, cancellation or failure. No altered
directory permissions, Documents sharing or PHP file paths.

## Keep iOS controls above embedded pages (IOS-WK-54)

On UIKit keep the Metal input view, its material children and the
WKWebViews under a common root. The existing Metal hole pipeline now
actually exposes sibling pages underneath, including rounded corners.
Keep one accessibility traversal through the renderer. Clear the base
view background only when creating web content. Like the Linux input
shape path, compute reachable window clips minus `webViewCovers` from
the retained UI frame. Copy changed arrays before the asynchronous
native call. Empty and destroyed regions cannot pass a touch. UIKit
checks rectangles locally, without calling PHP from `hitTest`. No
sampled GPU pixels, snapshots, script injection or browser-specific
layout. This does not qualify arbitrary 3D transforms or layered overlapping
native documents.

## Respect WebKit document opacity (IOS-WK-53)

UIKit's `WKWebView` owns the page canvas. The iOS backend previously
discarded `WebViewOptions::transparent` and always cleared both view and
scroll layer. The native renderer cuts out the document rectangle, so
black text on a default canvas disappeared even when WebKit reported
successful navigation. Only enqueue clearing for explicit transparency,
after creation and before placement. No injected CSS or change to
document permissions. The zoom Embed test inspects the live UIKit flag;
validate compositing separately in the installed application.

## Verify native picker wiring and multipart forms (IOS-WK-52)

Keep the loopback scene substitution at `secureFileContext` and
intercept the final UIKit presentation. Assert actual picker identity,
delegate and multiselect policy before providing fixture URLs. Use
`requestSubmit` on a server-provided HTML form, not a hand-built
multipart payload. The bounded local server checks field names, values,
basenames and bytes (including a 64 KiB binary file), then returns a
303. Test exact requests on two origins: no rejected form body reaches
the second port. The host observes no file names or paths in events.
The 26 run leaves document scripts disabled; host activation is not a tap.

## Require consent before iOS POST resubmission (IOS-WK-51)

Follow Chromium iOS `crw_wk_navigation_handler.mm` for POST with
`WKNavigationTypeFormResubmitted`. Normal form submissions and 303 GET
redirects remain ordinary navigation. Do not reconstruct the request:
hold the native ticket through `willNavigate` and a UIKit alert, and
revalidate the same secure, visible foreground page when Send is chosen.
No body, file, query or form fields are needed for the prompt. The title
is the destination host. Hiding, resigning, replacement, Stop and detach
retire the decision. A stale action cannot answer a different ticket.
The CLI uses real action callbacks with simulated scene eligibility and
presentation, never a fake POST.

## Verify form sign-in and session retirement (IOS-WK-50)

A test-only loopback handler accepts an exact synthetic form body.
A failed attempt leaves a retry form; the next POST issues an HttpOnly
SameSite cookie and redirects to a GET. Verify membership from the
server, not from JavaScript. Logout expires the cookie and the other
tab observes the change on the next request. A separate store remains
signed out. No POST is sent to the second port. The host activates
forms without enabling document scripts, inspects the IPC shape, and
waits for the expected title as well as finish: the original immediate
assertion raced WebKit title KVO. No product transport change.

## Request continued execution for approved large WebKit bodies (IOS-WK-49)

Apple [continued processing](https://developer.apple.com/documentation/backgroundtasks/performing-long-running-tasks-on-ios-and-ipados)
allows network use while a foreground-initiated job continues. Do not
substitute a [background URLSession](https://developer.apple.com/documentation/foundation/downloading-files-in-the-background):
it always follows redirects, contrary to the WebKit export gate.
Use the public iOS 26+ scheduler only for opted-in apps and a body
already admitted by WebKit. Submit off the main queue with a unique
job ID and immediate-only policy, using the asynchronous SDK 27 API
where available. No GPU request, new network session or cookie copy.

Bind grant, progress and expiry to one WKDownload instance. A pause,
cancel or error ends the system job; a resumed suffix has its own
identity. While away publish byte progress to the system only. Finish
the job at verified segment size, not as a Files receipt. Keep the short
UIKit path if no grant is active. No expectation of execution after
suspension, force quit or task expiration.

## Opt in to a one-shot download checkpoint (IOS-WK-48)

`Page::deferDownload` applies only to a paused named-store transfer.
The main queue commits one slot per store UUID by renaming a file in
the app sandbox, with complete file protection in Caches. A utility
queue hashes the prefix and fixed metadata in 64 KiB blocks using
CommonCrypto. The checksum detects corruption, not a hostile sandbox.
Keep digests of the URL and representation (MIME and strong ETag), not
raw header values, requests or opaque resume data. Full named-store
clearing removes the slot and reports a deletion failure.

Only a new confirmed offer can claim a matching prefix. Reject entries
24 hours old on lookup; purge is lazy, and the OS can evict sooner.
After relaunch the original validator is not available for If-Range.
Require the same validator digest, exact URL, MIME, length and 206
Content-Range before writing the suffix. No 200 fallback after a claim.
The active budget includes the entire payload once claimed. A retained
prefix consumes separate cache space. No launch-time network job.

## Defer export while the scene is inactive (IOS-WK-47)

The owning scene requests a distinct `UIApplication` background task at
resign for an already admitted WKDownload body only. This is independent
of the PHP state-save grant, not a background URLSession. Do not start
new requests, sample progress or open Files while away. A finished
transfer releases the grant immediately; return to the same scene runs
the original foreground and file checks before presentation. Activity
generations reject stale expirations. Denial or expiry cancels a live
transfer and retires its staging. No new entitlement, background mode,
cookie export or persistent download state.

## Bound large exports across isolated pages (IOS-WK-46)

Reserve the declared payload when the initial 200 is accepted on the
main queue. Keep it through pauses, suffixes and Files, release once on
terminal cleanup. This limits overlapping exports without reading device
capacity or buffering payloads in PHP. It is not a disk quota: joining a
suffix or copying to a provider can temporarily need another file's
worth of space. If a write fails, retire the export without a receipt.
The test writer alone injects ENOSPC and leaves the host volume intact.

## Pause and resume validated exports (IOS-WK-45)

`WKDownload.cancel:` may return nil resume data. Rather than decode
private data or assume resumed responses are equivalent, keep the
sampled prefix using an open descriptor before cancellation. A utility
queue copies at most 64 KiB per iteration into the private checkpoint;
report Paused only after the write succeeds. Use the originating view
and original token. Strong ETag, byte ranges, unchanged MIME, identity
encoding, exact length and Content-Range are required. Each suffix is
another WKDownload subject to the same URL, trust and redirect rules.
No prefix, validator, credential or opaque resume data enters PHP.
The test adapter replaces scene eligibility and Files, not transport.

## Qualify response policy controls before enabling scripts (IOS-WK-44)

WebKit [parses response header operations](https://github.com/WebKit/WebKit/blob/main/Source/WebCore/contentextensions/ContentExtensionActions.cpp)
but the request application path alone doesn't establish response
enforcement. In a separate simulator executable compare a plain
document, one with server-set Permissions-Policy and CSP, and one
with the same proposed headers in test-only rule JSON. A matching CSS
rule proves list installation. Read the navigation response and a
parser-owned script marker. Both OS versions: plain 0/0/1, server
1/1/0, rule 0/0/1 (permission header/CSP/inline). Neither document
policy introspection property was present. This diagnostic does not
request location or infer denial. It runs no unsupported rule in the
product. No change to PHP, launcher, SDK gate or runtime binaries.

## Document-scoped media prompts (IOS-WK-43)

WKUIDelegate's media callback and WKWebView capture states are public
from iOS 15. The isolated scripted HTTPS gate remains iOS/SDK 27.
Use per-document context identity, the active key scene, live WebKit
trust, both usage descriptions and a main-frame origin match. A
combined request needs both Ask flags. Navigation, hiding, background,
trust loss, process loss and detach revoke the flags. A KVO notification
after revocation stops late capture. The app can stop but not start
capture via setCaptureState. Don't substitute an application prompt for
WebKit or system consent. The first test assumed the permission probe
had no purpose strings; it deliberately embeds both. Test missing
strings by substitution, retaining the executable's real strings for
the Ask matrix. No native permission panel is accepted automatically.

## Inspect and remove exact WebKit website groups (IOS-WK-42)

The WKWebsiteDataStore public record API returns display names and
types, not a reliable list of individual origins. Keep Page::clearSiteData
Chromium-only. The iOS Page extensions expose DNS-style display names
and a cookie-present boolean for one store only. The launcher sorts,
groups and filters native records. No per-cookie enumeration or raw
values reach PHP. Removal fetches again, checks view identity and
process validity, selects exact groups only, calls removeDataOfTypes
for those records, and waits for completion. A live page can recreate
storage and some types may apply to multiple subdomains.

## Live WebKit export progress and cancellation (IOS-WK-41)

WKDownload conforms to NSProgressReporting; cancel: is public.
Reuse Page downloadProgress and cancelDownload. An accepted isolated
export starts at zero bytes with unknown total. Publish the accepted
response length and sample completedUnitCount on the main thread up
to eight times per second while data is in flight. A weak tick neither
owns the page nor decides completion. Progress and terminal updates
carry no URL or file path. Only a successful Files reply completes the
operation. Reject mismatched page/token pairs and ignore stale updates.
No pause, resume or background task. The loopback test blocks the
response until disconnect, not for a guessed download duration.

## Path-free WebKit export receipts (IOS-WK-40)

The WKDownload delegate already checks the completed file size.
Capture only its generated basename before temporary cleanup. Send
that and the verified count with the existing saved outcome after
the picker confirms export. No second success event or Files URL.
The iOS Page backend validates metadata against the launcher's
fixed extension and size bounds. Older single-result handlers can
ignore trailing arguments; treat missing details as unavailable.

## Opt-in named website storage (IOS-WK-39)

Nook v1.7.0 `Packages/NookWeb/Sources/NookWeb/Profile.swift` and Chromium
`ios/web/web_state/ui/wk_web_view_configuration_provider.mm` associate
named stores with profiles, not individual views. Keep a store per
UUID on the main thread. Explicit `Session::newSession` only, never the
default store. A stable name maps to separate identifiers per script
policy, so upgrading the OS cannot grant script access to scriptless data.
The UUID API is iOS 17+; the isolated HTTPS gates still apply separately.

A command-line 26.0 probe lost a cookie written directly through
WKHTTPCookieStore on exit. An early native removal probe without any
WebKit initialization crashed. Use actual navigation and document
writes for persistence tests. Releasing the last page's store before
shutdown in Embed reproduced cookie loss; retaining the named generation
until explicit clear fixed it on both systems. No delays or private
flush API. Close all pages, block reattach, await the public
`removeDataOfTypes:modifiedSince:completionHandler:` for each policy
and release its registry entry. Completion is not secure disk erasure.

## Explicit same-origin file export (IOS-WK-38)

The iOS WKWebView startDownloadUsingRequest API uses the current
view and cookies. A download attribute is not proof of a gesture:
cancel first, report only a secure same-origin main-frame GET, then
require the app to confirm the exact candidate. Invalidate on navigation,
hide, loss or detach. Use WKDownloadDelegate to refuse redirects and
authentication, retaining default TLS. Reject encoding, unknown or
oversize length, unlisted MIME and non-200 responses. Use a generated
file name under a private temporary directory and the native
UIDocumentPickerViewController export sheet. Never return a path to
the app or launch downloaded bytes. PHP needs no runtime rebuild.

## Keep website file selection inside UIKit (IOS-WK-37)

Apple exposes WKUIDelegate runOpenPanelWithParameters from iOS 18.4,
not a Boolean WebKit preference. `allowsFileUploads` is a MyPHP
PageOptions extension, off by default. Use the UIKit Files importer
with UTTypeData and asCopy:YES. No application paths or directory
grants, no PHP decision bridge, no camera or photo permission.
Recheck secure visible main-frame state, reject mixed content, and
invalidate the one pending reply on navigation, hide, stop or loss.
The loopback test substitutes only the presenter and scene/trust
predicate, and invokes the delegate with a synthetic selection. It
does not prove system presentation. Rebuild the launcher, not PHP.

## Share an explicit temporary website session (IOS-WK-36)

Use `Session::newEphemeralSession()` and `PageOptions(session:)` rather
than a platform-specific public API. The core owns page accounting;
the launcher retains one nonpersistent WKWebsiteDataStore per live
generation, including through queued create/close. Drop the generation
at zero, also detaching on failed construction. Never bind the same
generation to both script policies. No copying cookies into PHP.
Launcher rebuild only; no bundled PHP runtime change.

## Keep favicons in the WebKit sandbox (IOS-WK-35)

Nook v1.7.0 `FaviconCache.swift` deduplicates host downloads; Chromium
`FaviconHandler::OnUpdateCandidates` consumes document candidates.
Do not transfer Nook's disk cache to ephemeral tabs. No public iOS
WKWebView equivalent was found. Use a fixed function in the client
content world only when subscribed and after finish. WebKit performs
the HTTP fetch, streaming size check, bitmap decode and canvas raster
inside the renderer. The application receives a normalized PNG instead
of decoding arbitrary site files in the host. Only the first declared
icon is checked. Invalidate on document replacement, process loss,
unsubscribe or detach. There is no PHP page bridge or site-supplied
executable input. No PHP runtime rebuild, but rebuild the launcher.

## Bind security and title to the finished document (IOS-WK-34)

Use the system trust decision, not a second evaluator or an exception.
After a matching finish, observe serverTrust and hasOnlySecureContent
for the same history item. Suppress speculative transitions. A loss,
new commit or unconfirmed destination must not inherit the former lock.
Title KVO alone may precede commit, so publish the final title too.

## Review cancelled links without granting popups (IOS-WK-33)

Nook v1.7.0 `PageSession+Navigation.swift` explicitly calls out scripted
clicks. Chromium iOS `CRWWKNavigationHandler` separates user initiation
from link type. WebKit link activation is not an authorization. Emit
a bounded destination only after cancellation, from the committed main
origin, without passing a request body, referrer or window handle. PHP
discards events for a stale address, closed page or lost process. The
recipient may offer a draft, never grant the original navigation.

## Explicit scriptless HTTPS on iOS 26 (IOS-WK-32)

Choose the mode before constructing the view. `PageOptions` defaults to
allowing content JavaScript. A false value is supported only by isolated
iOS views and has a separate FFI creation entry, not an ignored option.
Use WKWebpagePreferences, not a JS override. In this mode a site cannot
invoke script-only APIs including geolocation. There is no claim that
a 26 location prompt would return denial. Host evaluation is privileged
even in this mode: never pass site-authored code to it. The earlier
srcdoc experiment returned an empty child, not proof of blocked execution;
test two real HTTP responses with visible text in each frame instead.

This qualifies static HTTPS only on 26. The 27 path still uses the
location delegate. No PHP runtime rebuild, deployment target change,
ATS exception, credential handler, or popup grant. Rebuild the launcher.

## Restore the approved iOS 26 history entry (IOS-WK-31)

On 26 the initial, non-instant item callback precedes action policy.
A process swap can ask again *after* action approval, either regular
or Instant Back. Refusing every repeat stranded the cursor. Allow a
one-shot continuation for the identical item, command and approved
destination, with no outstanding policy. Mismatched native starts stop
the traversal. The 27 path retains the WebKit action identity check.

The 26.0 fixture needs `scroll` when `scrollend` is absent. Verify the
actual target, not elapsed time. With auto restoration a resized cached
process could put p16 at the old p12 reading center. Reapply the relative
center on 26. On immediate reload after a repair, the new DOM can report
zero while UIKit still shows the prior position. Observe the late offset
only for this mismatch; the existing expiry cancels rather than scrolling.

## Bind identical requests to a native start (IOS-WK-30)

Scope the Foundation property to the 26 path. Only `Other` plus an
unspent native command can begin a labelled GET. After that, the
returned WKNavigation at provisional start owns redirects, limited to
its original origin and still subject to the app's veto. Ignore stale
actions before touching the pending decision. Reload and history cannot
consume this grant. A response needs a live provisional load and the
approved destination excluding fragment; a URL match alone cannot prove
response identity on 26. Do not turn this into a general URL grant.

## Request properties do not identify a new navigation (IOS-WK-29)

In a separate simulator harness, Foundation's public
`NSURLProtocol.setProperty:forKey:inRequest:` distinguished two otherwise
identical native GET commands without using a header. WebKit preserved
the second label on the 302 and 307 actions. A document assignment to
the original URL had none, but reload carried the old label on both
26.0 and 27.2. This is observed behavior, not an API guarantee about
WebKit process boundaries. Never authorize a new request based on
metadata alone. The harness does not modify the launcher or grant URLs.
Response attribution, history and stale replies need separate checks.

## History item policy before cursor movement (IOS-WK-28)

`WKNavigationDelegate` offers `shouldGoToBackForwardListItem` from
iOS 26. WebKit's `WebPageProxy::shouldGoToBackForwardListItem` consults
the client before moving the cursor. A script and a host request can
name the identical object. Reject cross-origin script history there;
never use an item as proof of a host command. For an explicit cross-origin
traversal keep the one-shot navigation identity and `willNavigate`
decision on the normal path. Refuse cross-origin Instant Back: the SDK
says it can omit action policy. Do not apply a blanket item veto to all
host requests: experimental rejection there left WKWebView.loading true
even after stopLoading. Verify real Instant Back behavior in a window.
The 26 URL restriction and ordinary same-origin checks remain unchanged.

## App-level location preflight (IOS-WK-27)

On iOS, WebKit's `WKGeolocationProviderIOS` can request app authorization
when a per-site delegate decision is unavailable. Apple documents
[required purpose strings](https://developer.apple.com/documentation/corelocation/requesting-authorization-to-use-location-services).
Metadata alone cannot exclude a grant retained after an upgrade.
Expose an opt-in read-only snapshot through the existing iOS FFI. Check
the bundle and current localization, then use the instance property on a
short-lived CLLocationManager. No request, location update, coordinates,
cached status or private API. Existing grants, unrecognized states, missing
metadata and off-main calls fail the check. Undecided is not a denial.
This does not change the default behavior of other apps or enable isolated
URLs on 26. A previously created view does not inherit a revocation policy.

## Opaque URL fragments on iOS 26 (IOS-WK-26)

On the 26.0 simulator, both `about:blank#second` and `about:blank%23second`
serialize as the latter via NSURL.absoluteString. NSURLComponents cannot
recover that boundary. NSURL.dataRepresentation preserves it. Compare the
original UTF-8 bytes as a string only for absolute `about` URLs without a
base. Accept the exact blank address or a literal fragment delimiter after it.
Report the same address for KVO, policy and commit. Never convert `%23`
into a delimiter or use the special case for HTTPS.

## Local-only iOS 26 test lane (IOS-WK-25)

The standard suite needs a positive URL load for real redirects, server
receipts and TLS. Running it on 26 would stop before reaching Embed.
Keep the full suite unchanged by default. The explicit baseline checks
the simulator runtime and runs local probes and the optional Embed host.
The host exposes its real OS major and compiled URL capability to tests,
not to documents. SDK macro reduction cannot install an older WebKit.
No app policy change. A missing permission callback or a JavaScript
timeout is not evidence of denial.

## Isolated page presses (IOS-WK-24)

A WKWebView sits above the app's rendered tree. A tap handler on a
declarative ancestor cannot reliably see the beginning of a touch.
Observe UIKit's `gestureRecognizer:shouldReceiveTouch:` on the isolated
view only. Return NO, disable cancellation and delays, and remove the
observer on detach. Never replace a WebKit gesture delegate. The
existing native queue carries one page-scoped `press` with no touch
object, coordinates or document data. The receiver reuses `mouseDown`.
The application checks current ownership and visibility; this is not a
synchronous gesture or permission token. A script-generated pointer
event cannot enter the native channel.

## NSError identity and local retry (IOS-WK-23)

Append the native domain to the isolated failure event. The previous
four fields and three-argument LoadError constructor remain valid. A
missing domain stays null. Synthetic Foundation URL failures carry
NSURLErrorDomain; real failures retain NSError.domain. Keep interpretation,
localized copy and retry policy in the client, not the engine.

Stop before first commit can produce the same pair of indistinguishable
about:blank actions as process loss. While a host local load is starting
without a committed document or action identity, wait for its matching
didStart before consuming the intent. Never defer consumption for an
external URL. No new launcher exports or Embed runtime changes.

## Isolated URL capability floor (IOS-WK-22)

On iOS the SDK and runtime must both provide WKNavigationAction and
WKNavigationResponse main-frame identities, geolocation decisions (27)
and file panels (18.4). Refuse isolated URL loads before superseding an
existing navigation or invoking WebKit. Signal an unsupported URL through
the existing failure queue. Do not change trusted app views or imply a
network sandbox for supplied HTML. Keep the committed local source until
a replacement commits. A rejected HTML base must not overwrite it either.

Before the first commit, loss followed by an immediate local retry can
produce two identical actions without identities. Only in this case keep
the base-less HTML intent until didStart identifies the retry. Retired
starts remain ignored. No new URL, link or live document gets this rule.
The simulator test header limits only the navigation header's SDK paths;
it cannot simulate older WebKit implementations or OS consent.

## PHP stream resolution on iOS (IOS-WK-21)

PHP 8.5.12 `configure.ac` uses a run test for `getaddrinfo`. Its
cross-compile default for Darwin is no. In `main/network.c`, IPv6 support
alone cannot take the dual-stack `php_network_getaddresses` path. Supply
the known iOS SDK result `php_cv_func_getaddrinfo=yes` only to the iOS
configure invocation. No PHP source patch, replacement resolver, socket
FFI or change to Android, WebKit, curl or the scheduler.

A script hash alone can adopt an unstamped old library. Both local and
prebuilt checks require the two config defines and the resolver reference
in `network.o` itself. A stale header over an old binary must not pass.
The same check runs before compiling the launcher from an archive. Reuse
header-only PHP source subsets when the runtime is already valid. Rebuild
the two arm64 runtimes independently; existing apps need repackaging.

## Loopback hosts and local network privacy (IOS-WK-20)

`localhost`, `127.0.0.1` and `[::1]` are distinct URL hosts even when
the resulting requests arrive on the same machine and port. Keep the
three literal exceptions in the simulator fixture only. Cross-check
server receipts against script execution; never resolve each web request
in PHP. Neither WKContentRuleList nor the app's navigation delegate is a
resolved-address filter. Apple's [TN3179](https://developer.apple.com/documentation/technotes/tn3179-understanding-local-network-privacy)
excludes WKWebView traffic from the local network access requirement.
The simulator cannot validate native local network permissions.

## Selective rule evidence (IOS-WK-19)

Keep the exact-origin exception in the loopback fixture and the exact
HTTPS root exception in the separate opt-in fixture. A block followed
by an anchored ignore action in one list leaves another list effective.
In the same document, re-request a warm script before, during and after
that additional block. Compare execution to receipts: a memory hit can
execute without a GET, and a Fetch rejection can follow a real GET.
The redirect test uses the serving port embedded in each script response.
No launcher exceptions, trust changes, per-request PHP or claims about
revoking code already executing. This is WebKit resource reuse, not the
Cache Storage API or the WKContentRuleListStore compilation cache.

## WebKit content rules on iOS (IOS-WK-18)

Use the existing ContentRules, PageOptions and Page APIs. The iOS
AppController used to return null, the page setter did nothing, and
isolated views rejected the option. The launcher now asks the public
WKContentRuleListStore to look up or compile the identifier already
derived by ContentRules. The calling Fiber waits for a main-queue wake,
never a nested loop or a synchronous callback into PHP. Same-ID compiles
wait for earlier cleanup; cleanup matches only that ID's exact hash suffix
and never precedes successful compilation. The application cache is
separate from a nonpersistent WKWebsiteDataStore. The simulator harness
uses its own disposable directory.

The native ticket retains a compiled list until PHP releases it. Resolve
every ticket before enqueueing a replacement. Capture the lists, not FFI
buffers, and install on the page's own WKUserContentController in the same
FIFO as creation and loading. This orders host loads after installation,
not a promise of retroactive cancellation or atomicity with in-flight
page requests. A failed initial installation closes the incomplete page.
The controller retains installed filters independently of the PHP object.
No per-request PHP callbacks, JS interception or private API. Four launcher
exports require repackaging, not a new PHP Embed runtime.

## Resource requests are not frame navigations (IOS-WK-17)

The two-port fixture runs the same operations against two fresh isolated
views, varying the document policy. Keep the production delegate and only
adapt its transport predicate in the simulator. Count frame actions, script
execution, response visibility, CSP violation events and the exact server
request multiset. A failed network call alone does not distinguish a
browser refusal from a response the script cannot read. In particular,
the control server saw WebSocket upgrade requests even though it returned
403; the restricted constructor instead threw SecurityError synchronously.
No websocket session is needed to test the first request.

CSP on fixed HTML blocks the tested resource paths. It is not an
application-wide policy. Neither CORS, WKNavigationDelegate nor the lack
of an app bridge is a general packet filter. The file check concerns a
single generated marker accessed with Fetch, not an audit of filesystem
or OS sandbox behavior. No public API or runtime change.

## Exercise the requesting document and native decisions (IOS-WK-16)

Calling WKUIDelegate methods by hand does not verify that WebKit selects
the right delegate. A hidden document deferred getCurrentPosition. Without
usage descriptions, the CLI did not expose navigator.mediaDevices, even
when linked with AVFoundation. Attach the test view to a temporary UIKit
window and embed usage strings only in the permission probe executable.
No app metadata, entitlement, privacy setting or production transport rule
changes. Check secure context, visibility and transient activation in the
document and verify main-frame origin and replies in a forwarding delegate.
The server must see one request. WebKit can share one native decision for
motion and orientation. Check both web results without assuming two prompts.
The missing Notification API cannot establish a permission decision.

The public Page API previously retained callbacks never called by the
isolated iOS launcher. Reject non-null permission and popup handlers rather
than suggesting they can widen policy. Also deny the generic permission
callback's opaque-origin shortcut for isolated iOS pages. This is defense
in depth, not evidence that the native delegate ever granted permission.
Trusted frontend behavior and Chromium's opt-in policy remain separate.
No Embed, launcher ABI or PHP runtime rebuild is needed.

## Recovering a base-less page without a history item (IOS-WK-15)

In the simulator, WebKit logged `launchProcessForReload: no current item
to reload` after a real WebContent exit. In WebKit's `WebPageProxy.cpp`,
`launchProcessForReload` returns null in this case: no policy ticket can
request replacement HTML. Keep ordinary Stop/reload policy unchanged.
Between `webViewWebContentProcessDidTerminate` and the next commit, the
iOS backend can instead use the existing committed HTML provider on an
explicit host reload. Do not promote an uncommitted request to a source.
No automatic replay, URL fallback, bridge or private process API.

Bind HTML starts and unfinished commits to WKNavigation identities. Retire
them with provisional work on loss. Publish idle before `renderProcessGone`
and resample loading at provisional start when an immediate retry leaves
the native loading bit continuously true. Invalidate pending find and
evaluation work per view. The launcher drops unconsumed replies and checks
the process generation at scheduling and completion. The PHP wait also
checks its generation after Fiber resume: a reply could already have
been removed from the native queue. Never use the page ID alone to infer
that the same process is still running. The launcher must be rebuilt;
the PHP Embed binary and FFI signatures did not change.

## Isolated store ownership and release (IOS-WK-14)

A nonpersistent store belongs to one isolated WebView, not to the tab URL,
window or app. Use a real loopback server to test HttpOnly cookies as well
as DOM-visible state. A read after a completed IndexedDB transaction and a
reload distinguishes persistence within a view from a write still pending.
Give a new view the exact same URL, both with another tab alive and after
closing every view. No manual purge, shared store or timed grace period.

An empty launcher registry is necessary but not sufficient. The simulator
host watches isolated views, delegates and stores weakly, drains the CLI
autorelease pool and lets the main loop process asynchronous teardown.
This tests object lifetime, not erasure of all OS-managed data.
In a plain nonpersistent WKWebView control and with MyPHP, Cache Storage
returned a response in the live document but missed after reload. Do not
change the store to a persistent one to mask this behavior.

## Transport trust does not grant app trust (IOS-WK-13)

An isolated iOS page leaves server trust to WebKit. A certificate callback
used to be stored but never consulted. Reject it explicitly rather than
implying the host can override or additionally validate a certificate this
way. Clearing the callback remains safe. Trusted app views are unchanged.

The optional CLI check uses the real launcher with a fixed URL and a fresh
nonpersistent view, not the HTTP test adapter. After finish a test-only
function reads WKWebView's secure-content flag and serverTrust. It copies
the committed chain into a new system SSL evaluation for example.com with
additional network fetches disabled. This is evidence after the connection,
not a trust decision or an alternate set of anchors. The script's read of
the page environment checks bridge exposure only; page output cannot prove
certificate validity. No app, launcher flag or production FFI export is added.

## Isolated iOS find sessions (IOS-WK-12)

`WKFindResult` only reports a boolean. The public UIKit find delegate can
supply a `UITextSearchingFindSession` for the WebView without presenting
the system navigator. Use its searchable object and `UITextSearchAggregator`
to get native ranges, decorate them and reveal the active range. A new
query owns a new aggregator; the main loop changes only the prior and
current range on a step. Only a ticket, count and index cross back to
PHP on the native event channel. No page-controlled script, selection,
query or text is used as a result. End the session at stop, commit,
process loss and detach. A stale ticket cannot consume the next completion.

The [WebKit implementation](https://github.com/WebKit/WebKit/blob/6f916b1e53c1a2f8f0ddf2a92230e63a038e6c5c/Source/WebKit/UIProcess/ios/WKContentView%2BFind.mm)
reports ordered ranges with nil document IDs and requests at most 1,000
matches. That bound is not an SDK guarantee. Reject synchronous isolated
find and unavailable native sessions rather than using the trusted app
bridge. Trusted app content keeps its existing search implementation.

## Page zoom in the iOS launcher (IOS-WK-11)

Both iOS page constructors pass the initial factor before the first load.
The PHP loop runs on the main thread and queues WKWebView mutations in
order, including creation. A getter can run before that queue drains.
Keep the latest requested factor by page ID until applied, then read
`WKWebView.pageZoom` directly. Do not block the main queue, emulate
layout with document scripts, or conflate a factor with a completed frame.
The system Page API owns step selection, while site policy belongs to the
app. No change to history authorization, pinch scaling or bridge access.

## History after reflow (IOS-WK-10)

A cached process can retain its old CSS layout width even though the
view's bounds changed. Ask UIKit for layout at commit, not after finish.
The [WebKit iOS history path](https://github.com/WebKit/WebKit/blob/6f916b1e53c1a2f8f0ddf2a92230e63a038e6c5c/Source/WebKit/WebProcess/WebPage/ios/WebPageIOS.mm#L572)
also considers the relative visible center when layout sizes differ.
For explicit history traversal remember the dimensions and native page
zoom. If WebKit returned to the top or retained the old offset after
reflow, map the prior visible center into the new content height and
clamp. Preserve other positions, changed insets, pinch zoom, manual
restoration and active interaction. Do not identify content by text.

At finish UIKit can still report the previous document's height. Compare
with the isolated scrolling element height at the current scale. Observe
native contentSize only on mismatch. Remove the observer on success,
replacement, Stop or teardown; a 500 ms deadline only abandons a mismatch.
No navigation waits on this. A relative center approximates a reading
position, not semantic restoration across arbitrary page changes.

## Immediate cross-origin history and the zero offset (IOS-WK-09)

On the iPadOS simulator pagehide reported 1280 and the same cached document
returned with scrollY and UIScrollView at zero. Reading interactionState or
waiting before Forward did not help. Upstream [WebPage.cpp](https://github.com/WebKit/WebKit/blob/6f916b1e53c1a2f8f0ddf2a92230e63a038e6c5c/Source/WebKit/WebProcess/WebPage/WebPage.cpp#L4266)
updates the history item on pageStoppedScrolling, after a separate 300 ms
hysteresis in that revision. This is consistent with the race, not an SDK
timing contract. Do not sleep or serialize interactionState.

For host cross-origin traversal only, keep vertical geometry under weak
WKBackForwardListItem keys. Recheck navigation and item identity when the
isolated read of history.scrollRestoration completes. No preload, handler
or script-driven scrolling. Respect manual restoration, existing nonzero
offsets, user interaction and changed geometry. Skip a fresh network
response except an explicit reload of the just-corrected item: the simulator
could otherwise read zero again. Discard aborted departures and drop state
on teardown/process loss. This is in-memory correction, not session restore.

## Scope Back and Forward to one adjacent entry (IOS-WK-08)

WebKit moves its history cursor before asking about the action. An action
type alone cannot distinguish page script from an app command. Capture the
adjacent HTTPS item before invoking native Back/Forward. For a cross-origin
step require the same WKNavigation returned by the command, a main-frame
BackForward action, the exact captured item at the cursor and its URL.
Consume this authorization once; retire a vetoed request before replying.
The native policy event distinguishes this from a redirect; both can be
vetoed by the app. A script gets no grant. Wait for asynchronous cursor
rollback on denial. Missing identity fails closed. The history test models
settled edits only; there is no app delay or scripted scroll restoration.

## Verify a live WebKit history traversal, not just its URL (IOS-WK-07)

An unchanged scroll offset can survive a reload. A cached HTTP response
may avoid network activity without retaining the document. In a dedicated
simulator view check all three independent signals: server GETs, the
page's own pageshow.persisted flag and a heap marker plus form draft.
Wait separately for navigation, title and native scroll restoration.
Compare every settled history cursor with the loading/back/forward event.
Leave caching and restoration to WebKit; no production scripts or snapshots.

## Retire an explicit URL load before cancelling its policy (IOS-WK-06)

A URL does not identify an in-flight request. On iPadOS 27.2 two immediate
loads of one URL let the first action consume the second host authorization.
The launcher now records the WKNavigation returned by loadRequest until
provisional start. On replacement or Stop, retire starting and provisional
identities before cancelling the pending decision. The weak set also covers
response cancellations. Ignore retired actions before they can cancel a
new ticket, and ignore their terminal callbacks, not all interruptions:
the new navigation can fail legitimately. Loading KVO is view-wide and can
fall between requests. Use document commit for history. These tests cover
pre-commit replacement on iOS 27, not arbitrary overlapping post-commit work.

## One failure per rejected main-frame response (IOS-WK-05)

The simulator delivered a WebKit interruption after our explicit rejection
of an attachment. A second failure overwrote the policy reason. Mark the
navigation before cancelling, report the rejected response URL once and
ignore its following provisional failure. Weak identity tracking does not
keep completed loads alive or suppress another request for the same URL.
Do not filter error code 102 globally: it can be the only notification for
a different cancelled action. Unlike a veto, a response implies a request.

## Bind server hops to a provisional navigation (IOS-WK-04)

On iPadOS 27.2 the next action arrives before the redirect notification.
Comparing it with the visible page rejected the first same-origin hop and
let a new origin redirect back to the old page's origin. Capture the approved
origin at provisional start. Require it on subsequent actions and responses;
only a matching WebKit navigation identity may replace the committed-origin
check. Older SDKs or missing identities require both, so a first redirect
can fail closed. Keep the PHP veto even for native-validated hops. End the
pin on the corresponding commit or failure. The HTTP probe adapts transport
only in a temporary test header and checks both servers' GETs, not just
page events. No app HTTP exception, trust override or subresource guarantee.

## Stop owns the outstanding navigation decision (IOS-WK-03)

In the iPadOS 27.2 Embed fixture `stopLoading` completed but a deferred
PHP `loadHTML` immediately replaced the document. Plain `reload` lost the
HTML (WebKit loaded an empty `about:blank`), and issuing HTML immediately
could commit before the first observable loading notification. Instead the
isolated iOS backend returns the committed HTML as part of the pending
reload decision. WebKit consumes that decision on the main queue only if
its ticket still matches and both documents are local. Stop cancels the
ticket and clears the unconsumed host request. Late or repeated replies do
nothing. A new explicit request clears the stopped state. Keep the source
across these local commits, not across a different document. Other backends
still use their existing reload path. The changed C export requires a
matching launcher rebuild, not a new PHP runtime.

## What a stock phone refuses (v1.203)

What ran on the developer's phone and the simulator did not run on a user's. Each of these only shows on a stricter device.

- **OPcache's lock, Android.** OPcache locks a `memfd` by default, and `fcntl()` on one is denied by a stock SELinux policy (`untrusted_app` has no `lock` on a memfd's tmpfs): `Cannot create lock - Permission denied`, the app ends at its first line. A permissive phone only logs `avc: denied`, so it passed every test on the developer's phone. `build-android-php.sh` builds PHP without `memfd_create` (a `sed` on `php_config.h`, as the bionic differences are patched) and the launcher's INI sets `opcache.lockfile_path` to the app's cache folder: a file lock there is allowed. The same problem on an iPhone is the `/tmp` of the default lock path (`main.m` sets it to `TMPDIR`). Check: an emulator image of the `user` build (Android TV's arm64 image is one) with `getenforce` saying `Enforcing`, and no `avc: denied` of the app in `logcat`; the `phone-runtimes` workflow reads the published archive's `php_config.h`.
- **Fresh PHP files and JIT are separate on iOS.** OPcache was already loaded and active, but its two-second file-update protection excludes a file written close to or after the start of the single Embed request. The iOS launcher now explicitly enables OPcache, sets `opcache.file_update_protection=0`, and keeps timestamp validation and the lock in the app's `TMPDIR`; `ViewFile` forces invalidation before reloading an edited view. On the simulator, a newly written script changed from uncached to cached and an explicit invalidation loaded the replacement. Apple limits writable executable pages to processes with approved dynamic code-signing entitlements, so ordinary signed iOS/iPadOS builds, including the simulator variant, still compile without PHP or PCRE JIT. macOS's entitlement does not transfer to iOS distribution.
- **configure's libcurl check, iOS.** A runtime unpacked from an archive has no `lib/pkgconfig`, so pkg-config fell back to the host's search path and read Homebrew's `libcurl.pc`, the Mac's (`-lcurl -lldap`; the iPhone SDK has no libldap: `library 'ldap' not found`). Both scripts now name `OPENSSL`, `LIBXML`, `CURL`, `FFI` and `ZLIB` (`_CFLAGS`/`_LIBS`) and set `PKG_CONFIG_LIBDIR` to the sysroot's. `ZLIB_CFLAGS` must not be empty: configure takes an empty one for unset. The archives do not carry the `.pc` files, whose paths are those of the machine that made them.
- **A runtime made again by a file's time.** `build-ios-php.sh` made `libphp.a` again when the script's file was newer; a Composer upgrade writes every file anew, so each `myphp upgrade` compiled PHP again (10-20 minutes) instead of using the archive. The SHA-256 of the script is kept beside the runtime (`.build-script-sha256`, `phone-build-dir.sh`); a changed script replaces the runtime with the prebuilt archive, from source in a checkout (a developer's edit is not in the archive). A runtime with no stamp is taken as current. `doctor` reads the stamp.
- **iOS `HOME`.** The launcher set `HOME` to Documents, so `App::path` put the app's data and caches in `Documents/Library/...`: backed up to iCloud and, with file sharing on, shown in Files. It is the container now (`NSHomeDirectory()`): `Library/Application Support`, `Library/Caches`, `Library/Logs`, `tmp`, and `Documents` for the user's own.
- **Info.plist.** `ios.infoPlist` adds keys (the usage descriptions: an app that uses the camera, the microphone, Bluetooth or the local network without its key is ended by the system, and without `NSLocalNetworkUsageDescription` a connection to the LAN fails silently on iOS 14+); `ITSAppUsesNonExemptEncryption` is `false` unless set. The merge is `plutil` to JSON and back (`ios-info-plist.sh`), objects kept as objects (`UILaunchScreen` is an empty dictionary).
- **No processes, no downloaded code.** iOS, tvOS and visionOS have no `fork`/`exec`: `proc_open` fails with a warning and `false`, which reads as a missing program; what starts one (`Process::run`, the terminal, `YtDlp`, the player plugins, `App::relaunch`) throws `Platform\Unsupported::requireProcesses`. `NativeLibrary` does not download a library on a phone (iOS code signing, App Store 2.5.2, Google Play's 4.9).
- **The app bundle (`-format aab`).** No Gradle and no bundletool: `aapt2 link --proto-format`, the base module laid out as `manifest/ dex/ lib/ assets/ res/ resources.pb`, `BundleConfig.pb` (11 bytes: the version string bundletool writes by default), zipped and signed with `jarsigner`. `extractNativeLibs="true"` stays in the manifest, as an app's `libxray.so` is run as a program. Checked with bundletool (`validate`, `build-apks --mode=universal`, installed).
- **No 32-bit runtime, and none can be made yet.** The framework takes a 64-bit PHP integer: `hrtime(true)` is a float on a 32-bit PHP (`Runtime::$now` is a typed `int`, so a `TypeError` at the first frame), constants over 2^31 are floats, `pack('P'|'J'|'q'|'Q')` is unavailable. Android builds `arm64-v8a` only.
- **Android TV.** The app starts and the wide layout is right (sidebar), but nothing moves the focus by the remote: D-pad keys arrive as `Key::UP/DOWN/LEFT/RIGHT` and scroll; there is no directional focus engine, `Tab` goes to a text field and opens the keyboard, and a view that is an `onTapGesture` is not focusable.

## Data: SwiftData's models over SQLite (`src/Data`)

- **One SQLite, the plugin's, on every platform (`scripts/sqlite-amalgamation.sh`)**: the system's SQLite was the next step, and was dropped: `winsqlite3.dll` is 3.23 on one Windows 10 and 3.43 on another, serviced only by Windows Update; Debian 11's is 3.34, below the 3.37 `sqlite3_changes64` needs, so the plugin would not even load; Android's is reachable only through Java's `android.database.sqlite`, another API, at the version of the device. pdo_sqlite was weighed too: it binds no doubles (a float becomes text or an integer) and returns a BLOB as a string like TEXT. What was not the plugin's release was the phones': Android built 3.49.1 without R*Tree or default foreign keys, iOS loaded the system's. Both now build the plugin's release (`myphp-plugin.json`'s source) with its features; iOS links it into the app and exports `sqlite3_*`, as it does libcurl, and `Lib::load(null)` checks the process's SQLite is that release, not the one iOS's own frameworks load.
- **Why its own SQLite, and which**: `pdo_sqlite` is in none of the PHPs an app ships (iOS's and Android's are built `--disable-all`, `MICRO_EXTENSIONS` has neither SQLite extension), would put SQLite in every app's `libphp` whether it uses it or not, and still needs a libsqlite3 under it; so the models go through `Plugins\Sqlite` (FFI), which only an app that uses it carries.
- **Android packaging and mobile window metrics**: `data-notes` on Android failed to open its store because the packager detected only direct `Plugins\Sqlite` imports. Detect `MyPHP\Data\` too (with its backslash: `MyPHP\DataDrag` is not the model layer) and bundle the same 16 KB-aligned library; `myphp build`'s `natives()` had the same gap for the desktop bundles and counts `MyPHP\Data\` as using the SQLite plugin. Give the example its own package ID so it cannot replace another example using the generic package. Both mobile windows return the named `height`, `left`, `right` title-bar metrics (all zero without desktop window controls), not a numeric tuple, so `NavigationSplitView` reads them without warnings. Android maps `note.text` to a Material description icon.
- **Changes are found by comparing, not by hooks (`ModelContext::save`, `$hasChanges`)**: a control binds a model's plain property by reference (`TextField(text: $note->title)`), which no hook sees, and a `#[Model]` written with a hook on every property would be the boilerplate SwiftData's macro spares. A context keeps each loaded model's columns as last saved (`WeakMap`) and a save writes the columns that differ, inserts and deletes in the same transaction. Autosave follows from that: an insert or a delete is saved on the next turn (`Host::later`), a property within `$autosaveDelay` by a timer armed only while models are loaded, and the rest as the app resigns active or quits. The run loop's turns and timers go through `Native\Docs\Host`, as documents' do, so the test drives them on a clock.
- **iOS resign-active delivery**: on an iPhone, a new edit was still in memory after Home but never reached the store: the scene delegate only paused rendering, and the PHP worker never notified `App::onDidResignActive`. UIKit now publishes ordered activity generations at `sceneDidBecomeActive` and `sceneWillResignActive`; the PHP worker delivers them after processing pending input and frames. A generation-specific UIKit background task keeps the worker alive during synchronous save callbacks and is ended on acknowledgement or expiration. A late acknowledgement cannot end a newer task. `App::isActive()` reads the actual activity state, independently of the render pause. Verified by copying the store from a physical iPhone immediately before Home, immediately after, and after relaunch.
- **Identity**: `PersistentModel`'s `public private(set) ?int $id` is the row's key; a context sets it through `Closure::call` on the model, so the trait must be on the model's own class, not a parent's. A context gives one object a row (`$registered`, weak), so a `Query`'s results are the objects the view already edits.
- **Predicates are closures turned into SQL (`Data\Predicate`)**: `#Predicate` is a macro that the compiler turns into the store's query; a closure of the model is the PHP that reads the same, and is turned the same way: its tokens (`UI\Reactive\ClosureSource`, which Observer's dependency tracking was moved onto) are parsed as one expression, the model's properties becoming columns and what it captures read at that moment and bound, a part reading no column worked out in PHP. Filtering in PHP over fetched rows would have read the whole table each time. Observer, finding two closures on one line, takes them in turn; a predicate throws instead, since a wrong guess there is wrong data.
- **A phone's NavigationSplitView collapses (`NavigationSplitView::collapsed`)**: `data-notes` on a phone squeezed a 260pt sidebar beside the note; the notes example had worked around it by building a `NavigationStack` itself when `Device::isMobile()`, which it no longer does (files keeps its own phone browser: a folder at a time, pushed, is another design than its desktop's places beside a table). SwiftUI collapses the split view at a compact width, so it does here, where `tabsPlacement()` says the tabs go to the bottom: a `NavigationStack` (its own `Router`, kept by node) whose root is the sidebar and whose one destination is the detail, pushed when the selection becomes something, the selection cleared when Back pops it, popped when the app clears the selection (`tests/declarative_test.php`).
- **Relationships (`Data\Schema`, `ModelContext`)**: a to-one is a column of the other model's id with a foreign key whose `ON DELETE` is the inverse's delete rule, so the store cascades and nullifies rows the context never loaded; the context does the same to the models it has (`forget`). A to-one not loaded is a PHP 8.4 lazy ghost (`newLazyGhost`), its id set raw, so reading the id loads nothing; a to-many array is loaded with its model, all a fetch's in one `IN (…)` query per relationship. Plain properties and arrays see no change as it is made, so the two sides are put in step as the context saves: an array's additions and removals against what it last loaded set the to-ones first, then the arrays are rebuilt from the to-ones. Inserts that relate to models inserted after them need those ids within the same transaction: `DB::transaction()` takes a function of the connection for that, and an insert gives back its id by `RETURNING`, which is also how an upsert (`ON CONFLICT … DO UPDATE`) of a unique value tells the row it updated. A many-to-many is a table of pairs (`Schema::joinTable`, `WITHOUT ROWID`, each id a key cascading); its arrays load with their model as ghosts of the other side (`reference`), which load their own arrays only as they are read, so a fetch stops at one hop instead of loading the graph. Its pairs are written from each array's changes against what it last loaded (`INSERT OR IGNORE`, `DELETE`), then put into the other side's loaded arrays; its `cascade` and `deny` are the context's (`deleteRules`), as no key reaches across the pairs.
- **The inverse on one side (`Schema::closure`)**: SwiftData finds the other side's type from the side that names it; PHP's arrays have no element type, so an array is kept pending as its class is read, and the container finds its class from the relationship that names it (a to-many's `inverse:`, or a to-one's `#[Relationship(inverse:)]`). One no relationship of the container's names throws. Schemas are cached per class, so the resolved side stays resolved, and the closure follows it.
- **Query**: its `$results` hook fetches again when its filter's SQL and arguments (the filter is turned on every read, so a captured `$this->search` is seen), sort or limit, or the context's count of saves of that table (`generation()`), differ from the last fetch, and tracks `Observer::track($context, $class)`, which a save triggers. A fetch reads what is saved: pending inserts and deletes show after the save, which autosave makes the next turn.
- **Pending changes in a fetch (`ModelContext::pending`)**: SwiftData's fetch finds what the context has not saved, as Core Data's `includesPendingChanges`. Writing the changes into a savepoint and rolling it back would have used SQLite's own predicate and order, but a `deny` (`RESTRICT`) or a unique value would make a fetch throw for what only the save may refuse, and each fetch would write. Core Data's way instead: the store is asked for its rows less those changed or deleted (`"id" NOT IN (SELECT "value" FROM json_each(?))`, one argument however many), and the models inserted or changed are matched by calling the predicate closure itself, which a `#Predicate` macro could not do but a closure can; both are sorted as SQLite does (NULL, numbers, text by its bytes; `Schema::order` always ends in `"id"`, so the two sides agree on ties) and the limit and offset taken over the whole. The store is asked for `offset + limit` rows when models changed, as many as could come before. A predicate naming a model not saved yet binds one empty `Blob`, which no key equals: one object, as a Query compares its last fetch's arguments with `!==`. Inserts and deletes count as changes for a Query (`touch`), property edits wait for the save, as nothing sees a plain property change.
- **Blobs, external storage and JSON values (`Schema::encodings`)**: a `Blob` column is compared as its bytes (a save's diff) and bound as a `Blob`, as the plugin tells TEXT from BLOB by it. `Attribute::externalStorage` keeps the bytes in a file whose name the column holds; the model's `Blob` is a lazy ghost reading it, and `Schema` remembers which `Blob` object came from which file per model (a `WeakMap`), so a save writes only a `Blob` that is new, and a `Blob` moved to another model is written again rather than shared. Files are written inside the save before its commit and removed if it fails; those replaced or deleted are removed after it, and the ones a key's cascade leaves are swept as the store opens, only under the names of the container's own columns (`Table.column.UUID`), as another container may open the same store for other classes. An array is a relationship unless `#[Attribute]` says it keeps values: guessing from whether any class names it as an inverse would turn a missing inverse into a JSON column silently. A value object is a Codable struct's equal: encoded by its public properties, made again by its constructor with named arguments, so `readonly` classes need no reflection into their scope, and a parameter the JSON lacks takes its default.
- **Fetches in batches (`FetchResultsCollection`, `ListView` of a `RandomAccessCollection`)**: SwiftData's `fetch(_:batchSize:)` gives a collection of the ids made into models a batch at a time, as Core Data's `fetchBatchSize`; a ListView reads a collection by offsets, as SwiftUI's List reads a `RandomAccessCollection`. Making every row a lazy ghost instead would have needed no new type, but costs an object and an identity-map entry a row (a few hundred bytes: a million notes, hundreds of MB), where an id is 16 bytes of a packed array. The list looks through every row's id each build the choice is not the row it holds (a note chosen and filtered out), and `scrollTo` does too; read by making the elements, that loads the table, so the collection gives an id without its element (`idAt`), which the list uses when its `id:` is a key path. With changes not saved yet the store is asked for the sort's columns too, to sort them among the ids as `ModelContext::sorted` does the models. Made models are kept, as Core Data's batched array keeps its objects once fired.
- **Undo (`UndoManager`, `ModelContext::registerEdits`)**: Foundation's UndoManager, an app's (`App::undoManager()`), which the Edit menu's Undo and Redo reach when no field takes them, as AppKit's responder chain ends at the window's: `Runtime::undoCommand`, also what enables the items, before the shortcut of ⌘Z an app asked for. Inserts and deletes register as they are made; properties are plain, so a model context compares them with what the last checkpoint saw, as Core Data's context does at Foundation's checkpoint notification (`onCheckpoint`): before an undo, a group and the questions, and as the window takes a click or Tab moves the focus, so a field's typing is one undo and a checkpoint per keystroke is not paid. A snapshot is taken as a model loads; what the context sets itself to keep the two sides in step after a save, or to load an array, goes into it too (`keep()`), not being the user's to undo: the save works out the other side again from what an undo puts back. What `arraysToOne` sets before a save is not kept, so it is undone with the array that made it. A delete undone after its save inserts the model again: its arrays still hold the models its cascade forgot and those it nullified, so the save's `reach` and `arraysToOne` bring them back, linked. The context is reached from its registrations by a `WeakReference`, the app's manager living as long as the app.

## Open items

Known limitations and open engineering items.

- A view that takes no taps over one that does (a `Color` or a `Text` over
  a button) does not keep the tap from it, as SwiftUI's would: what is
  under a tap is asked of the nodes taking the pointer (and overlays),
  not of what paints.
- A screen of never-seen strings costs a shaping burst (one dropped-frame
  second at 1000 rows); the shaped-line cache is swept by age but the
  burst itself is CoreText's.
- An icon turned every frame rasterizes a mask a frame;
  the masks of the turns before go as the atlas needs their room (v1.64).
- Text glyphs still come from CoreText: the SVG renderer could draw
  fonts' outlines on Linux and Windows once a font parser exists.
- `text()` measures with the old metrics unless its style needs the
  text system (`TextStyle::needsLayout`).
- Video: ASS's outlines are cut out per glyph, not per line (v1.64, its
  section and upstream-deviations.md; its styles, places and motion, v1.44;
  image subtitles, PGS and VobSub, v1.43); a size animated by \t
  rasterizes its glyphs anew each frame.
- Video: Vorbis is decoded in PHP (v1.55), FLAC by the system (v1.42),
  VP9, AV1 and Opus as v1.37 says; DTS and TrueHD do not play, the system
  having no decoder of them.
- Video: the hardware AV1 decoder's display layer sometimes shows a
  hidden frame (v1.52, its section).
- Closing the audio output (five seconds into a silence, in an app that
  does not hold it) stops the main thread 0.5 to 1 s: `AudioQueueStop` and
  `AudioQueueDispose` are called immediate, on the main thread.
- **tvOS / Android TV runtime notes (future target)**:
  - **tvOS (`appletvos` / `appletvsimulator`)**: Although Apple TV is `arm64` Darwin like iOS, Mach-O `LC_BUILD_VERSION` platform tags prevent linking an iOS `libphp.a` into a tvOS binary (`ld: building for 'tvOS', but linking in object file built for 'iOS'`). When targeting tvOS, cross-compile a dedicated `libphp.a` (+ `libffi.a`, `libssl.a`, `libcrypto.a`, `libcurl.a`, `libxml2.a`) with `-target arm64-apple-tvos16.0` (or `-simulator`), and pass `ac_cv_func_fork=no ac_cv_func_vfork=no ac_cv_func_system=no ac_cv_func_popen=no` to PHP's `./configure` because Apple's tvOS SDK marks `fork`/`vfork`/`system`/`popen` as `__OS_AVAILABILITY(tvos, unavailable)`. Also pass `-Wl,-exported_symbols_list` when linking the launcher with `-Wl,-dead_strip` so `ext-ffi` C bridge symbols are not stripped. Metal 2D/3D, CoreText, AudioQueue, and `GCController` (Siri Remote & gamepads) work unchanged.
  - **Android TV**: Shares the exact same `aarch64-linux-android` NDK ABI and `libphp.so` / `libmyphp.so` as Android phones; no separate PHP runtime build is required (only `<uses-feature android:name="android.software.leanback" android:required="false"/>` and a `LEANBACK_LAUNCHER` intent filter in `AndroidManifest.xml`). It starts and lays out, but has no D-pad navigation yet, and many boxes are 32-bit (see "What a stock phone refuses").
- **Flutter-style `libapp.so` / `__TEXT,__const` release bundles (`Native\Build\AppImage`, `src/Native/app_image.h`)**: `myphp build` prunes unused platform backends and `Native\Build` tools, strips comments and horizontal whitespace while keeping exact line numbers (so `#[Attribute]` metadata, `Reactive\Observer` closure line ranges, and exception stack traces stay exact), and packs the app + `vendor/` + framework `src/` into a sorted, raw-DEFLATE compressed `MYPHPAP1` read-only image: linked as `lib/arm64-v8a/libapp.so` on Android (~8.3 MB APK, zero `.php` files in the archive or extracted on launch) and into `__TEXT,__const` of the iOS executable (zero `.php` files in the `.app`/`.ipa`), and GZ-compressed inside desktop `micro` phars. Both mobile launchers hook `php_plain_files_wrapper` + `zend_resolve_path` with `stat` metadata so Zend OPcache caches every memory-opened script in SHM while disk resources beside the code (`__DIR__ . '/icon.png'`) keep working transparently; `myphp dev` and `myphp run` skip `AppImage` completely so live file-based hot reload stays untouched.
- **Cross-platform pitfalls solved during 4-platform app verification**: On Android, `System.loadLibrary("app")` loads `libapp.so` with `RTLD_LOCAL` inside the classloader linker namespace, so `dlsym(RTLD_DEFAULT, "myphp_app_blob")` returns `NULL`; `myphp_app_image_mount` falls back to `dlopen("libapp.so", RTLD_LAZY | RTLD_LOCAL)`. Android Bionic also rejects glibc's `RTLD_DEEPBIND` (`0x8`) in `dlopen` (Bionic already isolates namespaces) and `PHP_OS_FAMILY` is `'Linux'` there, so `NativeLibrary::cdef` skips `RTLD_DEEPBIND` and `Bundle::flat()` excludes `App::isAndroid()`. For mobile `Plugins\Sqlite`, Android bundles a 16 KB page-aligned `libmyphp-sqlite3.so` and iOS links SQLite into the app, both the plugin's release (see "One SQLite, the plugin's, on every platform"). On Windows, PHP lacks the `unix://` stream transport and `/dev/null`, so `Automation\Server` + `myphp screenshot` bind `tcp://127.0.0.1:0` and record the loopback address in `$MYPHP_AUTOMATION`, `proc_open` uses `NUL`, and `package-ios-app.sh` sets `UIDeviceFamily` `[1, 2]` so iPadOS runs universal apps natively rather than in `iPhone` compatibility mode.
- **Cross-platform `UpdateCapsule` & sidebar `bottomAccessory` (`UI\Declarative\UpdateCapsule`)**: Touch screens render Telegram's 40pt accent capsule floating above the tab bar, while desktops (`macOS`, `Windows`, `Linux`) pin Arc's 28pt pill at the bottom of `NavigationSplitView`'s / `TabView(.sidebarAdaptable)`'s sidebar (`8pt` inset). Hovering (or keyboard-activating) the pill morphs an `absolute()->bottom(0)->start(0)->end(0)` floating card (`floats = true`) upward to `96pt` (`73pt` for store builds) over `0.18s` without reflowing the sidebar rows above it, keeping hover latched against the full expanded target rect while opening and validating `Runtime::local`'s `$prop` sentinel against an actual property (`'cardId'`) so per-frame local state is retained.
- **Trap: a view built for last frame's width asked for a repaint, not a build (`Painter::invalidate`)**: `LazyVGrid`'s adaptive columns, `GeometryReader` and the selecting grid's row height are built from the box the frame before laid out, and the first frame has none, so it takes the window's. Beside a sidebar that is too wide: `GridItem::adaptive(minimum: 220)` made five columns of 180pt in a 950pt pane and stayed so until the pointer moved, the look of a view that "does not react" after a `TabView` switch (sliders inside such a grid came out narrow the same way). The adaptive grid asked for no frame at all; the other two asked from their `draw` with `Painter::animationFrame()`, which while painting means a frame that only paints the last nodes again (`Runtime::mayRepaint`), so the build never came and the window repainted every refresh. `Painter::invalidate()` (over `Runtime::invalidate`) asks for the next frame built anew; `GeometryReader` and the selecting grid use it. That alone left the adaptive grid one wrong frame, seen as a jump when its tab showed, so its columns are now counted by layout, in the width it arranges the grid at (`Node::adaptiveGrid`, as CSS's `repeat(auto-fill, minmax(min, 1fr))`): `Layout::wrapTexts` gives a grid arranged at a width fitting another count its columns and stops there, the tree is measured and arranged again, and a second round wraps the texts in its cells at the width they have then, so nothing is wrapped for the columns the build guessed (`tests/declarative_test.php`).
- **Trap: a tinted or labeled button showed no hover and no press (`Declarative\Button`)**: only a title-only button got its hovered and pressed face (`makeButtonNode`), and a `borderedProminent` one lost it again where a `tint` was set, the tint written over it; a button with a label (`systemImage:`) had a hover face only when bordered and no press at all. In an app tinted at its root every prominent button looked dead under the pointer, read as "the click did nothing" where its action's result looked the same. `Button::build` now picks the face for both kinds in one place: base, hover, pressed of the surface, the accent, or `Theme::shades()` of the tint or the destructive red (the mixes `withAccent` uses). A tinted `TabView` made the tint its pages' `accent` and left `accentHover`/`accentPressed` the theme's own, so a green button turned blue under the pointer: it sets the shades with the accent. The faces themselves were then measured on a real `NSButton` (bezel style push, a key window, light and dark) and the desktop's made to match: a bordered button is the text's color over what is behind it at 8%, 17% pressed (`Theme::BUTTON_VEIL`, `BUTTON_PRESSED_VEIL`), where it had been an opaque surface gray; a prominent one pressed goes 12% toward white in the dark and 8% toward black in the light (`Theme::pressed`), where it had gone darker in both; and neither changes under the pointer, as AppKit's do not. A touch screen keeps the theme's shades. And as AppKit draws a prominent button as a bordered one while its window is not key, so does a desktop's here (`Runtime::$windowFocus`, which a window's focus and blur already set and ask a frame for). Not done: the engine's own `Context::button` (segments, dialogs) keeps the reference implementation's hover shades.
- **One MyPHP on the machine, as the Flutter SDK (`myphp test`, `myphp.json`'s `"myphp"`)**: a project that had `owner888/myphp` in its `composer.json` was held at the release its `composer.lock` named, so a fix reached it only by `composer update` in that project, one by one; and `myphp init` wrote the absolute path of the MyPHP that made the project into its `myphp.json` (`framework`), a path of the developer's machine in a file that is committed and of no use on another. The commands already hand a project the MyPHP they belong to (`frameworkOf`, as `$MYPHP_HOME`); what was missing was a way to run the tests so (`myphp test`, as `flutter test`: each `tests/*_test.php` in a PHP of its own) and a way for the project to say what it needs (`"myphp": "1.205.4"`, checked where the project is read: older, the command says `myphp upgrade`). The templates no longer write `framework`, write the version that made them as `myphp`, and their `boot.php` and test say to use the command when MyPHP is not found (`tests/test_command_test.php`).
- **Trap: a CFFileDescriptor armed again that never fires (`CurlLoop::look`)**: eight fibers asking one HTTPS host at once (curl multiplexes them on one HTTP/2 connection, one socket) stood still about once in a few hundred requests, for good: every transfer waiting, the socket readable (`poll` said so), its descriptor armed for reading by the last `drain`, and no callback. Arming it once more from outside set everything going again, so the arming had been lost inside CFFileDescriptor; looking again right after arming, and disabling both callbacks before enabling, changed nothing, and why it is lost is not known. The descriptor tells changes; `poll(2)` tells the state, and is all the phones drive their transfers with (`pollSockets`): the tick that looks at the fibers' waits every 50 ms (`poll()`) now also acts on any watched socket that is ready (`look()`), so a lost arming costs a transfer 50 ms at most. Measured on 26 runs of 300 requests, eight at a time: none stood still on a readable socket again. What still can: a connection that never finishes its handshake (three of those runs, `poll` saying not writable), which only a request's timeout ends, as `URLRequest`'s `timeoutInterval`.
- **Requests over a network stack of MyPHP's own (`Net\PhpHttp`, `src/Net`, `Http::useTransport('php')`)**: the stall of `CurlLoop::look` came from handing curl's sockets to a facility of the system's to be told when they are ready, one per platform (CFFileDescriptor, a GLib source, a poll on the phones), each a place to go wrong. pig, the developer's coding agent, has a stack in PHP that waits on nothing but `stream_select`: an event loop with fibers, sockets with TLS by PHP's openssl, asynchronous DNS, HTTP/1.1 and HTTP/2 with HPACK and pools, proxies, WebSockets (`packages/async`, `packages/ai/src/Http`, 226 tests there). `scripts/sync-net.php` copies it into `src/Net/Async` and `src/Net/Http` with the namespaces made MyPHP's; the copy is committed (MyPHP is installed as a checkout) and never edited here, which `tests/net_sync_test.php` holds it to where a pig checkout is beside this one. Two things were added in pig for it: `Loop::turn()`, an iteration that does not wait, since in an app the system's run loop owns the thread, and gzip bodies undone for a request that asks (`InflatedBody`). `Net\PhpHttp` is Http's requests over it: the app's run loop turns the stack's loop from a timer, every 2 ms while a request is in flight and every 250 ms while only kept connections are open (turning it on every turn of the run loop took a whole core for the same speed; 5 ms was slower); outside a fiber the run loop turns meanwhile (`App::wait`), and without the app the request turns the stack's loop itself. Measured in a running app, eight fibers and 300 requests of 160 KB to one HTTPS host: 12.3–13.5 s against curl's 11.3–11.8 s, the same CPU, nothing standing still in 20 runs, and no CPU while idle. With chunked upload progress added on `Socket::write()` and `Request::$onUploadProgress`, the phone `SSL_CERT_FILE` passed to `stream_context_set_option(..., 'ssl', 'cafile', ...)` by `TlsRoots::systemFile()` and `Socket::enableTls()` (PHP's `ext/openssl` ignores `SSL_CERT_FILE` when `default_cert_file` is absent on the machine), `Dns::resolve()` returning the host name directly when `PHP_BINARY === ''` or `!function_exists('proc_open')` (and catching `\ValueError` in `Dns::start()`) so embedded mobile runtimes (`php_embed` on iOS/Android) and `phpmicro` bundles let `stream_socket_client()` resolve synchronously instead of throwing `ValueError: First element must contain a non-empty program name`, and the updater (`Native\Update\Http`) and WebSocket plugin (`Plugins\WebSocket\PhpTransport`) wired in, `'php'` is now the default transport (`MYPHP_HTTP=curl` or `Http::useTransport('curl')` switches back to libcurl), and the stack is published as `owner888/php-async` (runtime) and `owner888/php-http` (protocols); `scripts/sync-net.php` keeps `src/Net` and both standalone packages in sync. Only the media players (`Media\HttpBytes`, `Media\Download`) and the page's fetch plugin (`Plugins\Fetch`, which keeps repeated response headers apart) still call libcurl directly.
- **Host-owned network scheduling**: the shared php-http transport now depends on a five-method `Scheduler` interface for socket readiness, timers and deferred callbacks. A server with an existing event loop can register its scheduler before network work, without running a second poller. MyPHP retains `Loop::turn()` under its native GUI run loop; the public HTTP API and cross-platform behavior are unchanged.
- **Trap: a request in `whenReady` held the launch (`App::ready`, #27)**: the `onReady` and `whenReady` callbacks ran in `App::ready()` itself, outside any fiber, so a `URLSession` or `Http` request made there waited by turning the run loop (`App::wait`) inside `ready()`: the launch, the callbacks after it and, on iOS, the first frame waited for the answer, a black screen as long as the network took (its timeout, offline). Apps worked around it by loading in `onAppear`. Each callback now runs in a fiber of its own (`App::go`), as SwiftUI's `.task`: it runs at once up to its first wait, which suspends it and lets the launch go on (`tests/when_ready_test.php`).
- **Trap: a rounded clip inside another cut a rectangle (`Painter::roundClip`)**: the GPU takes one mask at a time, so only the outermost rounded clip rounded and any inside it fell back to its rectangle: an avatar clipped to a `Circle()` in a card clipped to a `RoundedRectangle` came out square, and apps rounded the picture itself (`cornerRadius` on the image) instead. An inner rounded clip lying wholly inside the outer one (`Painter::insideRound`: inside its rect, out of its corners' squares, or at a corner rounded no less) cuts all that both would, so its mask takes the outer's place while what it holds is painted (`tests/round_clip_test.php`). One reaching into an outer corner rounded more keeps the outer mask and cuts its own rectangle, as before; so does any rounded clip under a transform (a page sliding in).
- **Trap: what drew over a button let its tap through (`Runtime::pressTarget`)**: a tap went to the topmost node taking clicks under it (a button, a field, a list), and nothing else counted, so a `Color`, a `Text` or a filled shape a `ZStack` put over a button, or a card's background over it, left the tap to the button under it, where SwiftUI's topmost view that draws takes it. Views that draw now mark their node (`View::hitTestable()`: `Text`, `Image`, a `Color` not clear, a filled shape, a gradient; a `background` of a color that shows), and `pressTarget` gives the tap to the topmost of those over the control found, unless it is inside that control (a button's own label stays the button's); `clickTakers` then hands it up to the first view around it taking clicks, and the control covered gets none. As SwiftUI's, a stack's empty room, a shape only stroked, `Color.clear`, what is in an opacity of 0 and `allowsHitTesting(false)` take none (`tests/hit_test.php`). The first implementation checked only `Node::$opacity`, missing the sampled `poseFade` produced by declarative `->opacity()`. Record now tests both after `samplePose()`, so a fully faded drawing layer (or its descendants) stops blocking taps when it actually disappears, not when its animation is requested.
- **Default SwiftUI split-view window chrome (`NavigationSplitView`, `Window::answer`, `Platform\Window::enableSplitChrome`)**: Desktop `NavigationSplitView` (including `TabView(.sidebarAdaptable)`) previously required every app to repeat `titleBarStyle: 'hiddenInset'` and `vibrancy: 'sidebar'` in `WindowOptions`, otherwise macOS windows got a separate opaque title bar and a near-black (`mix(background, 0x000000, 0.22)`) sidebar in dark mode. Desktop `NavigationSplitView::build` now asks its window for `'splitChrome' => true`; when the window was constructed with default chrome (no explicit `titleBarStyle`, `vibrancy`, `backgroundColor`, `frameless`, `transparent`, `hideWindowButtons`, `panel` or `flyout`), `Window::answer` applies `enableSplitChrome()` once via `App::later` (enabling `FULL_SIZE_CONTENT`, transparent hidden title bar, borderless `NSToolbar`, and `'sidebar'` vibrancy on macOS; Windows 11 Mica backdrop on Windows), while explicit options or later `setVibrancy`/`setBackgroundColor` calls stay untouched. Non-vibrant dark sidebars now mix `background` with `surface` (0.55) instead of black (`tests/declarative_test.php`).
- **iOS real-device soft keyboard reliability (`Platform\iOS\launcher\main.m`)**: `MyphpMetalView` now implements iOS 18+ `UITextInput`'s `- (BOOL)isEditable` and `- (UIView *)textInputView`; `myphp_ensure_keyboard_on_main()` replaces the ineffective `[g_view reloadInputViews]` fallback (which sets `fromBecomeFirstResponder: 0` and never raises a dismissed keyboard on iOS) with a guarded `resignFirstResponder` → next-runloop `becomeFirstResponder` recycle tracked via `g_keyboard_presenting` and `UIKeyboardWillShow`/`DidShow`/`DidHide` notifications (and converts keyboard frame into `g_window` coordinates); `myphp_ios_set_text_traits` also defers `becomeFirstResponder` to the next main-queue turn after `resignFirstResponder` when `isSecureTextEntry`/`textContentType` changes so `InputUI` does not drop same-turn re-activations; and diagnostic logs report `becomeFirstResponder` failures or zero keyboard height after 0.7s (`tests/ios_backend_test.php`). `iOS\Window::$keyboardVisible` is now a tri-state `?bool` (`null` on `touchesEnded` instead of `false`) so tapping a non-field button whose `up` action removes the focused field (such as a custom back button calling `$router->back()`) still triggers `myphp_ios_hide_keyboard()` on the next frame while tapping a focused field still re-asserts `myphp_ios_show_keyboard()`.
- **Sidebar toggle requires a click**: `pressTarget()` reports what is under the pointer, not that a click occurred. Using it as a fallback when the mouse is up made hovering over the toggle repeatedly change sidebar visibility. Use `Context::clicked()` for activation; hover only changes the button's appearance (`tests/declarative_test.php`).
- **SwiftUI Form row defaults & single-point Chart safety (`TextField`, `Picker`, `LabeledContent`, `Ticks`, `Chart`)**: Desktop `Form` rows (`$env->formRow && !$touch`) now render leading titles automatically for single-line `TextField` and `PickerStyle::segmented` (previously `Picker` checked `!$env->inList`, which `ListView::row` clears to `false`, and `TextField` skipped `LabeledContent::control`), and clicking a `LabeledContent::control` label focuses its control (`$row->focusTo`) just like `Context::field`. `Ticks::spec` now guards `hi <= lo` instead of dividing by zero in `log10(0)`, and `Chart`'s numeric X scale widens `lo == hi` like Y while drawing single-point `LineMark` series as a visible dot (`tests/chart_test.php`, `tests/declarative_test.php`). Automatic leading labels for `TextField` and segmented `Picker` are scoped to `Env::$directFormRow` (cleared inside `Stack::build`) so legacy `HStack(Text, Spacer, TextField)` form rows never emit duplicate labels, and `Context::stepper` now draws the unified horizontal `[ − | + ]` capsule across desktop (`72×26`) and mobile (`94×32`), with `Runtime::holding` routing clicks by aspect ratio (`$r[2] > $r[3] * 1.5`).
- **Defer unfocused `TextField` focus until touch release (`Runtime::$pendingTouchField`)**: On Android and iOS, pushing `['down', x, y]` immediately on `ACTION_DOWN` / `touchesBegan` called `Runtime::pressAt()`, which focused any `TextField` under the finger on the very first frame and caused `Window` to pop the soft keyboard even when the user was starting a page scroll over the field. `pressAt()` now defers focusing an unfocused field on touch screens (`$this->touch || $this->touchMode`) into `$pendingTouchField` on single-press `down`; `cancelTouchPress()` clears it as soon as a scroll gesture starts, while a clean release (`up` with `!$moved && $pressedHere`) commits focus and places the caret (`tests/mobile_test.php`). Double/triple taps and already-focused fields still focus/place immediately so caret dragging and word selection stay unchanged.
- **Desktop automatic tabs need both axes (`UI\Declarative\TabView::desktop`)**: its outer column formerly called `View::takeRoom` with only `FLEX_X`. In a window's vertical root stack the column fit its contents and the flexible navigation/list region had no remaining height. On the Mac `examples/mobile` showed just the tab strip and title in the middle, while the automation tree still contained virtual rows. The desktop tab container now takes `FLEX_X | FLEX_Y`, as the other tab styles do; a `NavigationStack` with a large list receives the window's available height. `tests/declarative_test.php` reproduces the collapsed list and checks its laid-out height; the example was captured again with `myphp screenshot`.
- **A spring that carries a finger's speed into every property (`Animation::interpolatingSpring`, `MotionChannel::retarget`)**: a panel let go mid-swipe has to go on at the fingers' speed, and with it everything the same state change moves: an offset in points, an opacity from 0 to 1. `SpringOptions::$velocity` is one absolute number for all of them, so it could only be right for one. SwiftUI's `interpolatingSpring(initialVelocity:)` gives the velocity as a rate of the change itself, and that is what `Animation::$initialVelocity` is: on a retarget the channel adds `initialVelocity * (new target - old target)` to its own velocity. The spring was already additive in SwiftUI's sense, since a retarget keeps the value and its velocity and the equation is linear: the old spring and a new one from the old target to the new sum to the same motion. `tests/motion_test.php`, `tests/pose_test.php`.
- **A swipe that moves its own handler (`Runtime::deliver`, `$scrollTaker`)**: scrolling was offered, event by event, to the nodes under the pointer. A view pulled aside by the swipe it was tracking (a browser sliding off a panel under it) left the pointer behind half way, and the swipe stopped with the panel half out and no end event ever reaching the handler; the same happened to one told to take no more pointer during the pull. AppKit keeps a gesture's scroll events with the view it began over, and an app tracking one in its own event loop sees all of it. A touchpad swipe (`InputEvent::PHASE_*`) now stays with the node whose handler took it: it is asked first, wherever the pointer is and whether or not it still takes the pointer, until the next swipe begins or a wheel's notch comes; what it leaves goes to those under the pointer as before, and to it once. A taker gone by the time the swipe's momentum comes (a panel the swipe shut) leaves the momentum to nobody, as AppKit drops what is for a view no longer there: it used to scroll whatever had come under the pointer. Platforms and wheels without phases are unchanged. `tests/input_more_test.php`.
- **A source-list sidebar fades as a column (`NavigationSplitView`)**: `opacity()` and `allowsHitTesting(false)` on the sidebar `ListView` reached only the rows. The toolbar beside the window buttons, the pinned insets, the bottom accessory and the sidebar toggle stayed opaque and clickable, and the title band still dragged the window, so a sidebar that gives way to something under it (a library the window slides off) left its buttons floating over it and swallowed that view's clicks. The opacity was also set at once, where any other view's is a pose that `withAnimation` moves. Both are now the column's and the toggle's, the fade as a pose. `offset(x:)` still slides only the rows, which is what a pager of rows needs. `tests/declarative_test.php`.
- **What follows a finger was a frame behind it (`MotionChannel::retarget`, `Animation::NONE`)**: a pose changed outside `withAnimation` and `animation(_:value:)` goes to its new value with an animation that is none, a curve of 0.1 ms. The channel took the curve at the frame's own time, so that frame still showed the old value and asked for another to show the new one: every dragged view and every swipe-driven offset was one frame late (16 ms at 60 Hz), and a frame was drawn for nothing after each move. An animation that is none now sets the value in the frame that asks, with no velocity and no further frame. `tests/pose_test.php`, `tests/declarative_test.php`.
- **A page under an offset showed through a hole twice as far away (`Painter::nativeHole`)**: a web view's, a video's or a material's node opens a hole in the content where the system's own view shows under it, upright at the window's bounds of the node's box, which is also where the window places that view. The bounds were worked out through the node's map and then drawn through that map again: with no transform it is the identity and nothing showed, but under `offset(x: 300)` the page moved 300 points and its hole 600, so a browser sliding aside lost its page from the left as it went and showed none of it at rest. The hole and a video's picture are drawn through the identity. `tests/webview_test.php`.
- **`withAnimation` between frames belonged to the window that drew last (`Transaction::input`, `Runtime::deliver`)**: a transaction is bound to the runtime of the frame being built, which is right for a button's action, run as its window builds. An action of a view that takes its input as it comes (a swipe let go in `onScrollWheel`) runs between frames, and with two windows open the transaction went to whichever built a frame last: the view let go jumped to its place while the other window got an animation for nothing. Delivering an event binds the transaction to the window it came to. `tests/pose_test.php`.
- **A horizontal `ScrollView` of full-height columns, and a `LazyVStack` row across the list (`ScrollView::build`, `LazyVStack::scrolled`)**: a horizontal `ScrollView` was always as high as what it showed, so columns asking for all the height (`frame(maxHeight: .infinity)`, a board of them side by side) got their content's and sat in the middle of the room; SwiftUI offers them the scroll view's height, and it takes what they take. It now takes the height too when what it shows does. A `LazyVStack` set its alignment on every row, which took a row that asks for the width (`frame(maxWidth: .infinity)`) back to its content's width in the middle of the list; the alignment is now of the rows narrower than the list. `tests/declarative_test.php`.
- **A page moved by a frame shows with that frame's hole (`Metal::presentWithTransaction`, `Darwin\Window::placeViews`)**: on macOS a web view is a system view under the content, seen through a hole the frame leaves, and each frame sets the view's frame as it paints the hole. The view's new frame goes with the Core Animation transaction; the frame's drawable was presented as soon as the GPU had it, except for a new size (a live resize), so the two could show a refresh apart. Nothing told while a page stood still or moved slowly (a sidebar opening); a page sliding hundreds of points in a quarter of a second showed a strip of the window beside it. A frame that places a web view anywhere but where the last one did (moved, resized, shown, hidden) now presents with the transaction, as a frame for a new size does; the others are presented as before. macOS only, and not drawn by the headless tests: confirmed in the window of the browser that slides its page aside.
- **A Chromium page in the access tree (`Native\Access::apply`)**: the element of a node showing a web view takes the page's own view as its first child, so that VoiceOver and automation go on into the page. That view was read as `page()->web->ns`, a field only the `WKWebView` page has; for a Chromium page the child was nil, and adding it to the children's array threw inside the frame's draw: the app quit as soon as an accessibility client read a window with a page showing. The view is now `Platform\Page::handle()`, which each kind of page answers, and it is added once there is one (a Chromium page's clip view comes with its browser). macOS only, and not run by the headless tests; confirmed by reading the browser's window with a page showing, which no longer quits it.
- **A gradient is dithered where it is drawn (`ditherAt` in Metal's, OpenGL's and Direct3D's shaders)**: a gradient's color is worked out in floats and the window's drawable holds 8 bits a channel, so every pixel took the nearest of 255 levels and each channel changed level along one line straight across the gradient. Over a large area between colors close together that shows: a window's background 9 levels from top to bottom was nine bands 76 points tall. Its colors moved up to 99 levels apart, it showed more lines and closer, not none, which told the cause from the colors: in a capture of the window each channel changed level along a hard line, where a like gradient in a window the system draws (SwiftUI's) came out smooth. `box()` now adds to a gradient's paint, where it paints, the pixel's place in an 8 by 8 ordered dither: Bayer's matrix, worked out in floats from the bits of the pixel's x and y, the same lines in the three shaders, from half a level under to half a level over. Around each step the pixels take the level on either side, as many of each as the color lies between the two, and no line is left; over a cell of 64 they average the color to within 1/128 of a level. The place is the pixel's in the target, not in the quad: a frame drawn in part over the last (`FrameDamage`) is still the frame drawn whole, and nothing moves from frame to frame. A color that is a level stays that level, so plain fills, a gradient of one color and a gradient past its last stop are as they were. Not dithered: stripes, which are plain; the color picker's two-color strips (kinds 10 and 11), which pass a level in less than a point; alpha fades (kind 6), whose steps depend on the color under them, which the shader does not have. The step is an 8-bit channel's, 1/255, in a wide gamut's float drawable too, where it is below what shows. Checked on OpenGL by `myphp screenshot` (llvmpipe): every pixel of a gradient equal to the dither worked out apart; `gradient_test` holds the arithmetic and that the three shaders agree, `damage_test` (macOS) and `windows_render_test` draw one and read it back.
- **A gradient's colors animate (`View::movingGradient`)**: `animation(_:value:)` and `withAnimation` reached a view's pose only, so a gradient changed its colors in one frame where SwiftUI's goes over to them. Each color of a gradient is now one the engine animates, kept with the gradient's node under a key of its own (`gradient:from`, `gradient:to`, `gradient:<stop>`) by `Context::animateColor`, which mixes with premultiplied alpha as transitions do; the node is given a copy of the gradient with the colors of this frame, and the gradient itself when none is on its way. It is asked every frame, with an animation that is none when no animation is in effect, because the color a change starts from is the one the frame before showed. The places of the stops, the line and the kind of gradient show as they are; a plain background color and a frame's size are still not animated by `animation(_:value:)`.
- **Local Network Access reaches the permission handler (`host-macos.mm`, `PermissionRequest::LOCAL_NETWORK`, `LOOPBACK_NETWORK`)**: Chromium gates a public page's requests to the local network, and a page's to this device, behind two permissions it asks the embedder about. The host passed on four kinds and denied any other, so these were refused silently. They now go to the app's handler as the other generic prompts do, from the secure current origin of a page, as bits 16 and 32 of the request, and their site settings are read and reset with the rest. Chromium's check concerns what a page may reach; whether the app itself may reach the local network is the system's question on macOS 15 and later, asked once for the app, whose `Info.plist` gives the reason in `NSLocalNetworkUsageDescription`.
- **A Quick Look view under the content (`Context::quickLook`, `Darwin\Window::placePreviews`)**: a file shown as the system previews it has to be drawn by the system, in AppKit's `QLPreviewView`, which reads it out of process. It goes where a web view goes: under the native view, seen through a hole its node paints, so the app's own bar, menus and overlays paint over it. It follows the materials' way, not the web views': the frame notes a place by node (`Runtime::$previewPlaces`) and the window keeps one view per node for as long as the node is built, since there is no object of the app's to keep, only a path; a new path is given to the same view. The node takes the pointer (it is focusable) and the content view lets it through there, asked by the same closure as for web views (`Window::passPointer`), installed with the first web view or the first preview. The view's layer takes the node's background color, as what a hole shows is the window under it, not what the app painted there.
- **An app names the Chromium features it wants (`MYPHP_CEF_ENABLE_FEATURES`, `host-macos.mm`)**: Chromium keeps some of what it can do behind features that are off, parallel downloading on the desktop among them, and the host, which builds the browser process's command line, passed none on. It appends the variable's names to `--enable-features` after those already there, since Chromium reads the switch's last value; an environment variable set before the runtime starts, as for the extensions to load, because the command line is built once, before any page exists. What a feature does stays Chromium's: the host neither knows the names nor checks them.
- **Chromium's PDF viewer in a frame (`pdfViewerURL`, `host-macos.mm`)**: a PDF is shown by a page of Chromium's built-in extension, loaded out of process in a frame under the PDF's document, and the host, which lets frames navigate to HTTP(S) and two fixtures only, canceled it, leaving the gray document around it. The viewer's origin is let in for a frame that is not the main one, with its files and `chrome://resources/`; a rule by address and frame, as the others are, so that the main frame, an app's own `loadURL` and every other extension or `chrome:` page stay refused. Chromium itself keeps web content from loading those addresses.
- **An app downloads an address for the user (`Page::downloadURL`, `myphp_cef_download_url`)**: the only download an app could start was the context menu's Save Link, built in the host. A browser's own controls need the same for the document a page shows, a PDF above all, whose viewer's Download button does nothing in this backend (its save chooser never reaches the host; a first fix that waited for it there was removed as dead code). The call is Save Link's, by address: HTTP(S) only, through Chromium with the page's session, approved once, and refused unless the app listens for `willDownload`, which then decides where the file goes.
- **The PDF viewer without its toolbar (`MYPHP_CEF_HIDE_PDF_TOOLBAR`, `withoutPdfToolbar`)**: the viewer has one switch for its toolbar, the open parameter `toolbar=0` in the fragment of the document's address, read as the document loads, so adding it afterwards changes nothing. The host therefore puts it there before the request: a main-frame GET to a PDF's address is canceled and made again with the parameter. That is known from the address alone, a path ending in `.pdf`, as nothing says what a response will be before it is asked for; the cost is a navigation without the first one's referrer and an address that carries the parameter, which the app sees and has to hide.
- **A generic permission prompt is asked whatever the page's frames (`on_show_permission_prompt`, `host-macos.mm`)**: CEF's prompt does not name the frame that asks, and the host dismissed every prompt of a page that had a subframe rather than credit the main site with a frame's request. Most pages have a frame, so most sites were never asked; and Chromium counts each dismissal as the user's, three of them stopping the prompt for that site for a week (`permission_decision_auto_blocker.cc`), after which the request fails from the stored state with no handler called and nothing logged. Chromium itself asks in the embedding origin's name for a delegated permission (`PermissionUtil::GetCanonicalOrigin`), and a frame of another origin may ask only when the page hands it the permission, so the host now passes the prompt on for the main page's origin and no longer cancels a waiting one when the page has frames. An answer nobody saw must not be `Dismiss`: the host denies what it does not pass on.
- **A file chooser is offered whatever the page's frames (`on_file_dialog`, `myphp_cef_decide_file_selection`)**: the dialog callback does not name the frame that asks, so the host offered the chooser only to a page without subframes and cancelled a waiting one when a frame appeared, which left a file input dead on most real pages. A chooser needs the user's own click in the asking frame and returns only what the user picks, and neither Chromium nor Nook looks at frames for it, so the rule is gone. What the app is told is the main page's origin: an app's panel must not say the files go to that origin, since a frame of another may be the one receiving them.
- **An app that names no signing identity is signed with the keychain's (`macIdentity`, `Codesign::identities`)**: `myphp run -d macos` wrote `-sign -` into its build and `dev` and `build` defaulted to it, so every run was signed ad hoc, and an ad hoc signature is another identity after each build: macOS keeps camera, microphone and local network grants by the signature, asked again each time, and listed nothing for an app it could not tell from the last. Flutter's `run` finds an iPhone's certificate in the keychain, asks once when there are several and keeps the answer; the same is done here per use, an Apple Development certificate for an app run on its developer's Mac and a Developer ID Application for one built to ship, the choice kept under `~/.myphp`, never in `myphp.json`, as the name carries the team. `macos.signingIdentity` empty now means the keychain's, and only `-` means ad hoc.
- **A built app's UUID follows what is built into it (`MachO::setAppUuid`)**: MAC-01 worked the UUID out from the identifier and the runtime's UUID alone, so every build of an app carried one UUID over code that changed. macOS expects the linker's kind, a hash of the built code, each distinct image its own (TN3178), and with one UUID over many builds Local Network privacy asked again after each and listed the app once more, even signed with a certificate that lasts. The hash now takes the whole executable before signing. With it the system asked once and kept the grant from build to build, an installed second copy of the app, the other suspect, still in place. A build's first local request is still refused once before the system lets it through.
- **`String(localized:)` for the texts that are no view's (`declarations.php`, `Localized::say`)**: the text of a view is the key of its translation, but a menu item's label, a dialog's message and a window's title are strings an app hands over, and nothing looked those up; an app in two languages kept an English menu bar. Looking every label up inside `Menu` would translate what the user wrote, a document's or a tab's name that happens to be a key, with no `verbatim:` to say otherwise, so the app says which strings are its own words, as SwiftUI's `String(localized:)` does. It is said when the line runs: `App::relabelMenus()` says the roles' labels again, and an app's own labels need the menu built again, on `App::onLocaleChanged()`.
- **Dates where PHP has no ICU (`Native\DateTable`, `Native\CldrDates`, `bin/cldr-dates`)**: the PHP an app carries may have no `ext-intl`, and a test run by a PHP with ICU does not see what that app writes. The fallback had English names and six patterns, so thirty languages would have had English dates; carrying ICU is 30 MB and does nothing for the phones, whose PHP has none either. So the data is CLDR's own, generated for the languages MyPHP is written in, and the code is ICU's generator in small: the same candidates in the same order, the same distance, the same widening, checked against ICU itself with the CLDR that ICU was built from before the table was made from the CLDR the plurals are of. What ICU alone can do is refused aloud (a quarter, a zone's name), not written as digits. `tests/i18n_test.php` holds values of CLDR 48.2.0 that both ways of writing must give; the table grows by a line in the generator's list.
- **MyPHP's strings in thirty more languages; the likely script from CLDR (`src/l10n`, `Native\CldrScripts`, `bin/cldr-scripts`)**: an app in German had MyPHP's own words in English. Only the strings any app can meet were translated, 224 of 1396: the media player's belong to one product and fall back to English key by key, which a library's catalog already does. They are a machine's and are said to be so in the guide; an app corrects a word with `myphp.<key>` without waiting for MyPHP. A test holds every language to the same keys, to messages that format, and to exactly its language's plural categories, because a missing `few` writes Russian wrong only at 2, 3 and 4, which no one tries. The direction of a language was ICU's to tell, from the script of the first letter of the language's own name, so a PHP without ICU laid Arabic out left to right. The reference implementation reads CLDR's likely subtags; `I18n::likelyScript` now reads them too, from a generated table, and gives one answer with ICU and without, so a test run with ICU sees what an app without it does. A region changes the script where CLDR has it so (`pa-PK`, `sr-ME`). Chinese keeps its own rule, Traditional in Taiwan, Hong Kong and Macau only: CLDR's likely subtags have Traditional for `zh-US` and a dozen regions more, and following them would change which Chinese an app shows there.
- **Numbers and names where PHP has no ICU (`Native\NumberTable`, `Native\CldrNumbers`, `Native\CldrNames`, `bin/cldr-numbers`, `bin/cldr-names`)**: the stand-in wrote every language's numbers in Latin digits and named no language, so a picker of languages was blank in the app a Mac builds. The data is CLDR's, as for dates; the numbers keep CLDR's inheritance rather than a row per locale, because 766 locales mostly repeat their parent, and the generator reads every locale back through the same chain the runtime walks (`I18n::chain`), so a parent rule that differs between the two fails the build instead of a locale. The grouping is read from the table with ICU too, one answer either way. A system of no decimal digits throws rather than being written in Latin ones. A name is ICU's composition replayed on CLDR's data, so a table built from ICU's CLDR matches ICU wherever ICU has the locale; a tag outside CLDR's list stays ICU's, since composing it needs every region's name in every language. Generating the numbers found `I18n::normalize` mangling variants (`be--TARASK`): ICU's own form of a variant has an empty region, and BCP 47's is lower case after the region, as the reference implementation writes it.
- **What intl `src` calls, where PHP has no ICU (`grapheme_strlen`, `Locale::getDisplayLanguage`, `Locale::canonicalize`)**: one function with no stand-in was enough to stop the media player's settings in an app a Mac builds. Every intl function and class `src` calls now has a stand-in or is asked for first (`Normalizer`, whose NFKC needs Unicode's decomposition tables and is skipped). A language named in another is CLDR's for the languages it covers at its modern level, which is what a list of an app's languages or of a film's tracks mostly holds; a name for every language in every language would be two hundred times the size for codes almost never met. A row of names per locale keeps the table to one string per locale and inherits as the numbers do.
- **A title that is no key (`Localized::string`, `Label`, `View::help` / `accessibilityLabel` / `navigationTitle`)**: every title a view shows is the key of its translation, and a key with a placeholder also matches a string PHP has put together, so that `Text("Count: {$n}")` is translated; the price is that what the user wrote, shown as a title, can be said as a message of the app (a tab titled "Use Git", a catalog with `Use {name}`). PHP cannot tell a literal from a variable as Swift's `LocalizedStringKey` does, so the app says which is which: a `Text(verbatim:)` where a string was. `Localized::string()` takes the Text, so every view that says a title through it can be given one; those whose parameter is a Text today are the four that carry titles of documents.
