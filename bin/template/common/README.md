# MyPHP application

## Product goal

Describe the application, its users, the problem it solves, and the intended
platforms. State what is out of scope for the first release. The generated
starter is a runnable example, not a finished product.

Set the shared product name, identifier, version and icon in `myphp.json`.
Use the same identity when adding platforms; replace the starter's example
identifier before registering the app.

## Develop

Run these commands from this directory:

```sh
myphp dev
myphp test
myphp analyze
```

Use `myphp run -d <platform>` to verify actual platform behavior, and
`myphp screenshot -out screenshot.png .` to inspect the native UI where a
display is available. `myphp build` packages the app; it does not publish it.

## Project guide

- [AGENTS.md](AGENTS.md): development rules for people and AI agents.
- [ROADMAP.md](ROADMAP.md): milestones, tasks, acceptance criteria, and evidence.
- [docs/architecture.md](docs/architecture.md): design decisions and lessons.
- [docs/development-log.md](docs/development-log.md): feature, problem, cause, fix, verification comparison.
- `myphp.json`: app identity, minimum MyPHP version, and build configuration.
- `app.php`, `src/`, `view.php`: entry, state/actions, and declarative views.
- `tests/`: headless interaction and business logic tests.

Begin with the roadmap, implement one testable slice, verify it, and update
the roadmap and development log before moving on. See the [MyPHP guides](https://github.com/owner888/myphp/tree/main/docs).
