# Project development workflow

Start a MyPHP app with `myphp init <dir>` or `myphp create <dir>` (aliases).
Use `-template 3d` for a 3D scene. Both templates provide a working starter,
a headless UI test, and the same development documents:

| File | Purpose |
|---|---|
| `README.md` | Product vision, target users and platforms, scope and how to run |
| `AGENTS.md` | Shared implementation and verification rules for humans and AI agents |
| `ROADMAP.md` | Ordered milestones, concrete tasks, acceptance gates, evidence and blockers |
| `docs/architecture.md` | Technical decisions, reasons, alternatives and lessons |
| `docs/development-log.md` | Searchable feature / problem / cause / fix / verification comparison |
| `tests/ui_test.php` | Executable starting point for headless interaction verification |

These files belong to your project and should be committed with it. The
`myphp-app` skill is installed separately and globally with `myphp install-skills`;
it supplies current framework API guidance, not your product requirements.
Creation requires an empty directory and never overwrites an existing roadmap.
For an existing project, adapt the document templates manually instead of
running create over it.

## One app identity across platforms

Before adding a target, read the root `myphp.json` and check the existing
store records. Reuse the product name (`name` or `displayName`), stable
`identifier`, release `version` and original icon artwork. Generate platform
packages from that source. Do not create a second identity just because a
target uses another engine, screen size or testing channel.

- Keep platform-specific permissions, signing, build numbers and icon formats
  separate. For example, derive the opaque iPad icon from the same artwork
  as the macOS icon, without baking in the desktop shadow.
- Do not append `Preview`, `.ipad` or `.beta` by default. A genuinely separate
  product, an existing store ID or intentional side-by-side testing may need
  a different ID. Record why and get approval first. Never rename a shipped
  identifier just to match another target: it can break upgrades and access
  to local data.
- Before distribution, inspect each built package and launch it from the
  system icon. Check the visible name, identifier, version, artwork and any
  ID-derived registrations. Matching IDs alone do not share data or signing.

## The delivery loop

1. **Vision and scope:** agree on the problem, intended users, target platforms,
   first release and non-goals in README. Do not ask an agent to guess.
2. **Architecture:** document major choices, constraints and uncertain
   dependencies. Validate the hardest or riskiest capability before investing
   in dependent product features.
3. **Roadmap:** turn the scope into sequential milestones with dependencies,
   individual testable tasks, and observable acceptance criteria. Define what
   success means before calling a feature complete.
4. **Implementation:** select the current milestone and a small task; write
   code and tests. Keep unrelated scope out; resolve clear defects and ask
   before changing agreed product or architecture decisions.
5. **Verification:** `myphp analyze`, `myphp test`, and real platform checks
   with `myphp run -d <platform>` or `myphp screenshot` when appropriate.
   Test packaged behavior for release-sensitive work. Record commands, actual
   results, platform/environment and limitations. If there is no display or
   device, record that check as pending, not passed.
6. **Update and submit:** update the roadmap's evidence, blockers and next task
   and document solved problems in the architecture log. Add/update a development-log row for each feature, defect or regression: problem, cause, fix, actual test/commit, platform and verification status. Preserve failed attempts and pending checks; link detailed decisions rather than duplicating them. Review and commit when
   requested. Complete a milestone only when its acceptance gate passes;
   release only when requested.

```sh
myphp create my-app
cd my-app
myphp analyze
myphp test
```

The starter's roadmap is intentionally generic: M0 scope/feasibility, M1 first
usable workflow, M2 release readiness. It does not claim that the starter
checks already passed or invent your product's goals. Replace generic tasks
with your real ones; a small app can keep a short roadmap, while a larger
project can split milestones into more stages. Update the plan when evidence
changes, recording why. Do not spend more effort maintaining the plan than
building the product.

The three engineering records have different roles: ROADMAP is the remaining plan and acceptance gates; architecture explains why; development-log indexes what changed, what went wrong, the repair and real evidence. Keep the log compact and use Verified/Partial/Pending for the stated scope. A roadmap is not a runtime feature or a substitute for tests. A compiled
binary is not evidence of correct GUI behavior, a headless test is not a
device test, and a screenshot is not proof of all interactions. The goal is a
persistent, verifiable engineering record that another contributor or AI
session can pick up without guessing.
