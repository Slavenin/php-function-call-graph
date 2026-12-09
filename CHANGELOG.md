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
