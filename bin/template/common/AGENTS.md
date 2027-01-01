# AGENTS.md — Project development rules

Read [README.md](README.md), [ROADMAP.md](ROADMAP.md),
[docs/architecture.md](docs/architecture.md), and
[docs/development-log.md](docs/development-log.md) before implementation. Use the
globally installed `myphp-app` skill for exact MyPHP APIs
(`myphp install-skills` once per machine). See the official [project workflow](https://github.com/owner888/myphp/blob/main/docs/project-workflow.md).

## Development workflow

1. **Goal and scope:** clarify the user, problem, target platforms, constraints,
   and non-goals in README. Ask the developer when requirements or design choices
   are ambiguous; do not invent a product goal.
2. **Architecture and roadmap:** record material technical decisions and their
   reasons in `docs/architecture.md`. Define ordered milestones, dependencies,
   tasks, and observable acceptance criteria in ROADMAP. Prioritize feasibility
   and high-risk work; keep unrequested features out of scope.
3. **Implement:** choose the current milestone and a small testable task. Make
   concrete changes, adding tests for new behavior and regressions. Keep code
   small; do not add dependencies or silently change the agreed architecture
   without approval.
4. **Verify:** run `myphp analyze` and `myphp test`; exercise affected platforms
   with `myphp run -d <platform>` and `myphp screenshot` when applicable and
   available. Check packaged behavior for release-sensitive changes. Do not
   confuse compilation, headless tests, screenshots, or simulator results with
   real device validation. Record unavailable environments and failed checks.
5. **Record:** update ROADMAP with actual results, blockers, and the next task.
   Mark a milestone complete only when its acceptance criteria are met.
   Document significant decisions, solved pitfalls and measurements in
   `docs/architecture.md`. Update `docs/development-log.md` for each feature,
   defect or regression with the problem, cause, fix, actual test/commit,
   platform and status; preserve failed attempts and pending checks. Keep the plan proportionate to the project's size;
   revise it when evidence changes, with the reason.
6. **Submit and release:** review the diff and test evidence before committing.
   Commit/push and publish only as requested; never include secrets, personal
   machine paths, or private data in source, logs committed to Git, or history.

## Performance debugging

For slow scrolling, repeated builds, high CPU/GPU use, memory growth, slow
requests or a performance regression, use `myphp-app` and measure the
affected action **before** changing code. Skip profiling for routine work.

- Check `myphp version` and `myphp profile --help`. Prefer existing evidence:
  `myphp profile --diagnose report.json` accepts a single-session profile.
  For scroll stutter use `myphp profile --frames --budget-ms 8.333 scroll.log`
  (120 Hz example). Compare `workload.touchDown`, `scrollFirst` (part of `scrollFirstTwo`), `scrollLater` and `scrollEnd`,
  including `nodesBuilt`, `recordNs` and `imageLevelNs`. For Android lag
  drag from rest and reverse without lifting: injection skips touch scheduling, and
  `scrollFirst` does not measure input-to-display latency. Compare `imageLevels`
  at the same display scale and separate cache hits. Compare `threadCpuNs`
  (if present) with `drawNs` on the same frame. For navigation compare
  `slideForward` and `slideBack`, separating first mount from repeated
  builds (`lazyBodiesReused`, `nodesBuilt`). Compare `buildImageDecodeNs`
  within `buildNs` on the first and second visit. Check `paintImageRestoreNs`
  on the first visible draw; it can overlap `imageLevelNs`. For queued images
  compare `imageStartNs`, `imageAdvanceNs` and `imageJoinNs` across the slide.
  On iOS `imageAdvanceNs` is not worker time; compare the full slide.
  On Android distinguish a smaller variant after a larger decode from first use.
  Avoid app-side caches.
- For trusted native desktop scenarios, see `myphp replay --help` and use
  `myphp replay --diagnostics --out NEW_DIR scenario.json .` only with
  disposable data. It repeats real actions. For phone development builds,
  use `--frame-trace` instead of replay.
- Change one thing. Repeat the same action and check state, stable screenshots
  and `myphp profile --compare before.json after.json`. Confirm without
  probes. Report missing evidence, not a guessed cause or speedup.

## MyPHP conventions

**One app identity:** use the root `myphp.json` for the product name,
`identifier`, release version and icon artwork across targets. Adapt packaging,
permissions, signing and icon formats, not the product identity. Document and
confirm exceptions before splitting IDs. Never change a shipped ID just for
consistency.

- PHP 8.4+ / 8.5 with native SwiftUI-style declarative views, no invented
  HTML/CSS/React syntax. Put state and business actions in `src/`, return view
  closures from `view.php` and `pages/*.php`; no named classes or functions
  in reloadable view files.
- Ordinary view-bound state uses Automatic Observation. Use stable IDs with
  `Each` / `ListView`, explicit `State` or Property Hooks for deeper tracking,
  and closure children for fine-grained updates.
- Follow system HIG and native controls/materials; do not override OS
  appearance to imitate another platform. Keep UI build free of side effects.
- Use `MyPHP\Logger` for application logs, `App::go()` for asynchronous
  operations, and `App::path()` for platform paths. Read official [docs](https://github.com/owner888/myphp/tree/main/docs)
  before inventing an API.
- Format new or edited PHP files with `myphp fmt` (uses project `mago.toml` or MyPHP's declarative-view defaults).
