# PHP Call Graph 0.3.0

Keep one SQLite graph up to date as you edit files or switch Git branches.
The web explorer can keep reading the previous graph until the new one is ready.

## What changed

- Run `pcg --watch` to follow Git changes. Enable `watch.local_changes` to
  include uncommitted edits. A Bash loop starts PHP only for a build.
- Reuse PHPStan results, Composer maps and compiled Symfony metadata across
  builds. The SQLite analysis cache tracks dependencies and symbol references
  to find files that need another pass.
- Set `workers` in YAML or pass `--workers=4` to analyse large batches in
  parallel. The default is one worker.
- Export static calls directly to SQLite at vendor depth zero or one.
  Trace imports, test runs and manual async maps still use the graph builder.
- Update changed groups of calls in a temporary copy of the graph.
  A writer lock prevents simultaneous updates to the same output.

## Upgrading from 0.2.0

Rebuild the CLI image with `docker compose build php` for `fd-find`, Git and
`pcntl`. Keep the same cache mount and project path inside Docker. The first
build imports compatible JSON cache entries and leaves the original files
in place. Incompatible graph databases are rebuilt automatically.

[Watch mode](README.md#watch-mode) ·
[Фоновая индексация](README.ru.md#фоновая-индексация)

# PHP Call Graph 0.2.0

Search a whole PHP project by class or method and see which entry points can
reach it. The 3D explorer highlights routes to the selected method while
keeping surrounding calls visible.

## What changed

- Build a reusable SQLite index with `--format=sqlite`. The web UI queries
  NetworkX for paths and picks up a rebuilt index without a restart.
- Follow calls from controllers, console commands and queue handlers.
  Queue nodes show asynchronous transitions. Projects without registered
  entry points can use methods with no incoming calls as candidate roots.
- Run tests with `--run` or import Xdebug traces with `--trace`. The graph
  distinguishes static calls, calls confirmed by tests and calls seen only
  at runtime. An unconfirmed edge alone does not prove a coverage gap.
- Configure test suites in YAML, run them in parallel and reuse snapshots
  for unchanged suites. The Docker CLI image includes Xdebug 3.5.3.
- Limit dependency traversal with `--vendor-depth` and hide vendor nodes
  in the explorer. Adjust the layout and pan with the arrow keys.

## Upgrading from 0.1.4

Run `composer install` to install the YAML parser. Docker users should rebuild
the CLI image with `docker compose build php`. Single-method exports now default
to 3D. Pass `--format=html` to keep the previous 2D view.

[Docker quick start](README.md#quick-start-with-docker) ·
[Инструкция на русском](README.ru.md#быстрый-старт-с-docker).
Keep machine-specific paths and test commands in the Git-ignored
`call-graph.local.yaml`.
