# Architecture and decision log

## Starting architecture

- PHP 8.4+ / 8.5 and MyPHP native declarative GPU UI.
- `app.php` creates the application state and opens a window.
- `src/` contains state objects and business actions; `view.php` contains
  declarative view closures with Automatic Observation.
- `myphp.json` defines app identity, required MyPHP version and packaging.
- `tests/` contains headless verification of the starter and future behavior.

The starter makes no product-specific networking, data storage, dependency or
platform decisions. Record these when the product scope requires them.

## Decisions and lessons

For important decisions, write the context/problem, chosen approach, why,
alternatives or limitations, and verification. Record solved pitfalls and
measurements with reproducible evidence. Keep this separate from the roadmap:
architecture explains why; the roadmap tracks what is next and what passed.
