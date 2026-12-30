# PHP Call Graph 0.7.0

## PhpStorm plugin 0.1.6

- The tool window groups methods by class by default. The standalone browser
  still starts in method view.
- **Open in Browser** opens the graph currently displayed in the IDE, including
  branch changes. The link preserves the selected method, application, depth,
  grouping, expanded groups, layout, branch spacing, filters, route and search.
  The camera fits the graph to the new window.

## Calls, messages and events

- Inherited methods now show calls to subclass overrides through `$this`.
- The indexer follows synchronous Messenger handlers, Symfony event listeners
  and direct OldSound RabbitMQ publications. It resolves more Messenger
  dispatches through typed parameters, local variables and envelopes.
- YAML `app_rules` describes custom sender locators and transitions through
  storage between requests. The graph distinguishes the logical route,
  transport and physical queue.
- The CLI and explorer report missing listener methods and incompatible event
  types in the compiled Symfony XML.
- The web client retries a failed connection during NetworkX startup and
  allows up to 30 seconds for the service to load a new index.

## Upgrading from 0.6.0

- The new default `depth: -1` removes the hop limit. Setting `depth: 8` restores
  the previous overview depth. The overview still limits the number of methods
  and edges to 2,000 and 6,000 respectively.
- `docker compose up -d --build web` rebuilds the analysis and watch services.
  The next index build upgrades compatible SQLite snapshots while retaining
  method IDs. With watch disabled, the command is `pcg --no-watch --no-run`.
- The [plugin ZIP for PhpStorm 2026.3](https://github.com/Slavenin/php-function-call-graph/releases/download/0.7.0/php-call-graph-phpstorm.zip)
  installs via **Settings → Plugins → Install Plugin from Disk**.

# PHP Call Graph 0.6.0

## Branch changes

- **Изменения ветки** shows related changes and their callers together. A
  separate menu lists disconnected groups.
- The selected method is red. Other methods in the diff are gold. Selecting
  another method in the same group moves the camera without reloading the
  graph.
- Dashed lines connect isolated changes to other changed methods in the same
  class. They do not count as calls or participate in path searches.

## Graph navigation

- **Найти на графе** highlights visible nodes by method, route or queue name
  and shows the number of matches.
- Clicking a node highlights all shortest directed paths between it and the
  target. Path searches respect filters and application boundaries.
- The general graph lists entry points across applications. The indexer also
  reads Symfony event listeners registered through `addListener` in the
  compiled container.

## Incremental indexing

- Branches share an analysis cache. Changes to Symfony service bindings trigger
  a recheck of matching literal service lookups and their dependents.
- Docker Compose starts `watch` with `web`. When watch mode is disabled, the
  worker exits. The explorer and PhpStorm show when indexing is in progress and
  offer a refresh when the new graph is ready.

## Upgrading from 0.5.0

`docker compose up -d --build web` rebuilds the analysis and watch services.
Background indexing requires `watch.enabled: true` in `call-graph.local.yaml`
and an absolute host path in `PHP_CALL_GRAPH_PROJECT_DIR` in `.env`. For a
one-time index update, the command is `pcg --no-watch --no-run`.

[Branch changes](README.md#branch-changes) · [Изменения ветки](README.ru.md#изменения-ветки)

# PHP Call Graph 0.5.0

## Graph navigation and rendering

- Moving the pointer over a stationary graph updates tooltips without redrawing
  the WebGL scene. Camera, viewport and graph changes render at up to 30 FPS.
- **Группировка** folds methods by class or namespace. Clicking a group reveals
  its methods. The target, entry points, changed methods and queues stay visible
  as separate nodes.
- **Только маршрут** hides surrounding calls. The entry-point dialog lists
  methods and route names on separate lines. Selecting an entry keeps all
  highlighted paths from that entry to the target.
- The explorer serves its JavaScript libraries locally. Both 2D and 3D HTML
  exports include their dependencies and open offline.

## Index and trace fixes

- The branch diff reports when the selected method is unavailable under the
  current filters and keeps the remaining methods available for selection.
- The watcher retries failed builds even when the input files have not changed.
  A change to Git HEAD or the comparison base during analysis stops publication
  of the pending index or evidence snapshot.
- Evidence snapshots now include SHA-256 hashes of call-site files. Rebuilding
  the index skips observations from modified or missing files.

## Upgrading from 0.4.0

The Docker update command is `docker compose up -d --build web`. The updated
explorer works with the existing SQLite index and PhpStorm plugin.

Automatic imports skip v1 snapshots because they lack source hashes. A new
test run with `pcg --run` generates v2 snapshots. With `changed_only`, suites
with v1 snapshots run again. Explicit imports with `--trace` still accept v1
and issue a warning.

[Graph controls](README.md#legend-and-controls) · [Легенда и управление](README.ru.md#легенда-и-управление)

# PHP Call Graph 0.4.0

- **Изменения ветки** lists changed PHP methods and named functions by class and
  shows the size of each method's caller graph. The comparison includes committed
  and working-tree changes since the merge base. Disconnected changes are
  available in the same menu.
- The graph follows incoming calls to the selected method. For an interface or
  abstract method it also includes implementations and their callers. The selected
  method is red, other changed declarations are gold, and pink links connect
  implementations to their contracts.
- The branch diff opens in free layout. The collapsible graph legend explains
  the visible node and edge colors and the mouse and keyboard controls.
- The PhpStorm tool window follows the method at the caret, supports pinning
  the graph and opens a declaration on double-click. Hiding the window releases
  the embedded browser. [Plugin installation](phpstorm-plugin/README.md#install).

### Upgrading from 0.3.0

The branch diff requires the updated NetworkX service and a SQLite index built
with access to the project's Git history. With the Docker quick-start configuration,
the commands are `docker compose up -d --build web` and `pcg --no-run`.
Reloading the explorer opens the updated index.

[Branch changes](README.md#branch-changes) · [Изменения ветки](README.ru.md#изменения-ветки)

# PHP Call Graph 0.3.0

The watcher updates a single SQLite graph after file edits or Git branch changes.
The web explorer reads the previous graph until the new one is ready.

## What changed

- `pcg --watch` follows Git changes. The `watch.local_changes` setting includes
  uncommitted edits. A Bash loop starts PHP only for a build.
- The indexer reuses PHPStan results, Composer maps and compiled Symfony metadata
  across builds. The SQLite analysis cache tracks dependencies and symbol
  references to identify files that need another pass.
- The YAML setting `workers` and the CLI option `--workers=4` control parallel
  analysis of large batches. The default is one worker.
- The indexer exports static calls directly to SQLite at vendor depth zero or one.
  Trace imports, test runs and manual async maps still use the graph builder.
- The SQLite writer updates changed groups of calls in a temporary copy of the
  graph. A writer lock prevents simultaneous updates to the same output.

## Upgrading from 0.2.0

The updated CLI image includes `fd-find`, Git and `pcntl`. The rebuild command
is `docker compose build php`. Cache reuse requires the same cache mount and
project path inside Docker. The first build imports compatible JSON cache entries and leaves the original files
in place. Incompatible graph databases are rebuilt automatically.

[Watch mode](README.md#watch-mode) ·
[Фоновая индексация](README.ru.md#фоновая-индексация)

# PHP Call Graph 0.2.0

The explorer supports project-wide searches by class or method and identifies the entry
points that reach a method. The 3D view highlights routes to the selected method while
keeping surrounding calls visible.

## What changed

- `--format=sqlite` builds a reusable project index. The web UI queries
  NetworkX for paths and picks up a rebuilt index without a restart.
- The explorer traces calls from controllers, console commands and queue handlers.
  Queue nodes show asynchronous transitions. Projects without registered
  entry points can use methods with no incoming calls as candidate roots.
- `--run` traces a test command, and `--trace` imports Xdebug traces. The graph
  distinguishes static calls, calls confirmed by tests and calls seen only
  at runtime. An unconfirmed edge alone does not prove a coverage gap.
- YAML test suites support parallel execution and snapshot reuse for unchanged
  suites. The Docker CLI image includes Xdebug 3.5.3.
- `--vendor-depth` limits dependency traversal. The explorer supports hiding
  vendor nodes, adjusting the layout and panning with the arrow keys.

## Upgrading from 0.1.4

The YAML parser is installed by `composer install`. Docker installations require
a CLI image rebuild with `docker compose build php`. Single-method exports now
default to 3D. `--format=html` selects the previous 2D view.

[Docker quick start](README.md#quick-start-with-docker) ·
[Инструкция на русском](README.ru.md#быстрый-старт-с-docker).
The Git-ignored `call-graph.local.yaml` holds machine-specific paths and test commands.
