# Project roadmap

**Status:** starter scaffold created; product scope and initial checks are
pending. Adapt this roadmap to the application before implementing features.

## M0 — Scope and feasibility

- [ ] Define the product goal, first-release scope, and target platforms in README.
- [ ] Record important architecture decisions and constraints in `docs/architecture.md`.
- [ ] Verify the generated starter with `myphp analyze` and `myphp test`.
- [ ] Prototype the riskiest required capability, if any, on its target platform.

**Acceptance:** agreed product scope and architecture, passing starter checks,
and evidence that the project's critical dependencies are feasible (or an
explicitly recorded blocker).

## M1 — First usable version

Replace these generic tasks with concrete user workflows and acceptance criteria
once M0 is agreed.

- [ ] Implement the smallest complete user workflow.
- [ ] Write tests for business state and UI interactions, including error states.
- [ ] Verify the workflow on its intended platforms.

**Acceptance:** the agreed main workflow works end to end with relevant tests
and real platform evidence. Unverified platforms remain explicitly pending.

## M2 — Release readiness

- [ ] Address agreed defects and essential accessibility, reliability and security issues.
- [ ] Validate production packaging on the intended release targets.
- [ ] Compare the packaged name, identifier, version and icon with the shared product identity.
- [ ] Update user documentation and record the release checks.

**Acceptance:** the agreed release scope and verification pass. Release only
when the developer requests it.

## Progress and evidence

- Current milestone: M0.
- Next task: agree the product goal and scope.
- Verification: not yet run.

For each task, record relevant commands/results, target platforms and any
blockers or open checks. Record the feature/problem/cause/fix and actual
verification in [docs/development-log.md](docs/development-log.md). A build is not proof of correct runtime behavior.
Do not mark a milestone complete until its acceptance criteria pass. Adjust
the roadmap and note why when new evidence changes the plan.
