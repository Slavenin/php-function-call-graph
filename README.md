# PHP Call Graph

*[Русская версия](README.ru.md)*

PHP Call Graph builds a SQLite index of calls across a PHP project. The browser
uses the index to search for methods and display their callers and callees in 3D.
Single-method exports are available in HTML, DOT and JSON. PHPStan infers object
types. In Symfony projects, the compiled container helps resolve interfaces to implementations.

In PhpStorm, **Show in PHP Call Graph** in the editor context menu opens the graph
below the editor for the method at the caret. [PhpStorm plugin installation](phpstorm-plugin/README.md#install).

## Contents

- [Quick start with Docker](#quick-start-with-docker)
- [Browse the index](#browse-the-index) · [Branch changes](#branch-changes) · [Legend and controls](#legend-and-controls)
- [CLI reference](#cli-reference) · [YAML configuration](#yaml-configuration) · [Options](#options)
- [Output formats](#output-formats) · [Interactive 3D view](#interactive-3d-view) · [Interactive 2D view](#interactive-2d-view)
- [Confirming calls with tests](#confirming-calls-with-tests) · [Test suites in YAML](#test-suites-in-yaml)
- [How it works](#how-it-works) · [Async transitions](#async-transitions) · [Incremental cache](#incremental-cache) · [Watch mode](#watch-mode)
- [Development](#development)
- [PhpStorm plugin](phpstorm-plugin/README.md#install) · [Changelog](CHANGELOG.md)

## Quick start with Docker

The following commands build the CLI image from the repository root and run the
sample. The image includes `fdfind` (Debian's `fd-find` package) to find PHP files
and Symfony configuration directories in one pass. Upgrades require an image rebuild.
The sample installs PHP dependencies, checks syntax, records an Xdebug trace and prints the graph as JSON.

```bash
docker compose build php
mkdir -p var/graph var/cache
docker compose run --rm --user "$(id -u):$(id -g)" \
  -e PHP_CALL_GRAPH_CACHE_DIR=/app/var/cache -e COMPOSER_CACHE_DIR=/tmp/composer php
```

Local settings belong in `call-graph.local.yaml` in the tool's root directory.
Git ignores this file. Inside the container, the tool is at `/app` and the
project is at `/project`. The commented `app_containers` example shows where
to specify a compiled Symfony container XML file.

```yaml
project: /project
format: sqlite
out: var/graph/graph.sqlite
vendor_depth: 1
# app_containers:
#   app: /project/var/cache/dev/App_KernelDevDebugContainer.xml
```

`PROJECT` is the absolute path to the project on the host. For the sample
project, its value is `PROJECT="$PWD/tests/fixtures/simple"`. The `pcg`
function is available in the current shell session.

```bash
PROJECT=/path/to/project
pcg() {
  docker compose run --rm --user "$(id -u):$(id -g)" \
    -e PHP_CALL_GRAPH_CACHE_DIR=/app/var/cache -v "$PROJECT:/project:ro" php \
    php -d memory_limit=2G bin/php-call-graph "$@"
}
pcg --no-run
docker compose up -d --build web
```

The [web explorer](http://127.0.0.1:8094/) supports searches by class or method
name. The sample project includes `OrderService::checkout`. After a code change,
`pcg --no-run` updates the index using existing test snapshots. Reloading the
page shows the updated graph. `docker compose down` stops the services and keeps the index on disk.

### Confirm calls with tests

The `php` image includes Xdebug with tracing off by default. This example assumes
a trusted project with PHPUnit installed and its test environment configured.

```bash
pcg --run -- php vendor/bin/phpunit --do-not-cache-result
```

`--run` enables tracing for the test command and updates the index.
With no command after `--`, the default is `php vendor/bin/phpunit`.
[Test suites](#test-suites-in-yaml) support custom commands and parallel runs.

The project mount is read-only. Tests that write cache files or logs require separate
writable mounts. The project database and services require separate setup. Tests that
depend on extra PHP extensions or a separate environment can run there, followed by
a [trace import](#confirming-calls-with-tests). For the error `No Xdebug traces`,
`php --ri xdebug` reports the Xdebug configuration when run in the test environment.

### Export one method

This example uses the `pcg` function from the Docker quick start.

```bash
PROJECT="$PWD/tests/fixtures/simple" pcg 'App\Service\OrderService::checkout' \
  --project=/project --format=3d --out=call-graph.html --depth=8
```

The output file, `call-graph.html`, opens in a browser. For other projects the
inputs are the project root and a fully qualified `Namespace\ClassName::method`
or `funcName()`. Lookup is case-insensitive.

## Browse the index

In this example, the `pcg` function from the quick start builds the SQLite index
and Docker Compose starts the explorer. Projects without compiled Symfony containers
can omit `--app-container`.

```bash
mkdir -p var/graph
pcg --project=/project --format=sqlite \
  --vendor-depth=1 --out=var/graph/graph.sqlite \
  --app-container=app=/project/var/cache/dev/App_KernelDevDebugContainer.xml
docker compose up -d --build web
```

### Method search and entry points

The **Поиск** panel in the [explorer](http://127.0.0.1:8094/) selects the target
method and closes after selection. **Поиск** and **Детали графа** open one panel
at a time. If a recently added method is missing, `pcg --no-run` updates the
index. Reloading the page displays the updated graph.

Thick, bright lines show routes from entry points, including alternatives within the depth limit.
Throughout the graph, blue-grey lines indicate static calls, green indicates calls
confirmed by tests, purple indicates calls seen only in tests, and orange marks
queue transitions. The application selector is available when the index contains
multiple contexts. The browser address restores the target, application,
depth, and vendor filter.
When PhpStorm opens a method available in exactly one application, the explorer
uses that application's entry points.

Projects with neither registered applications nor entry points can show possible
entries in purple. These methods have outgoing calls and no incoming calls in
the indexed graph. The label indicates an inference from graph structure.

### Branch changes

**Изменения ветки** shows the indexed PHP methods and named functions whose
declarations changed since the common ancestor with `origin/master`, `master`,
`origin/main`, or `main`, in that order. The indexer includes committed changes
and the current working tree, including new unignored PHP files. Changes outside
declarations, such as a service configuration edit, do not mark a method.
Deleted declarations are counted separately.

The menu lists changed methods by class. Each method shows its graph's node count,
including queue nodes, for the current application, depth and vendor setting.
The graph follows direct and indirect callers up to the depth limit, including
branches with no registered entry point. For an interface or abstract method, the graph also includes
implementations and their callers within the application and vendor filters.
Pink lines mark implementation relationships. The method selected in the menu
is red. Other declarations changed in Git are gold. Shared callers and
implementation relationships connect changes into groups. The diff view
requires NetworkX and a SQLite index built with access to Git history.
The comparison uses local refs and refreshes on index rebuild.
If the selected method is absent from the diff for the current filters, the
explorer displays a message and keeps the changed-method menu available when
there are other matches.

### Legend and controls

**Легенда** in the upper-right corner of the graph shows the colors of the nodes
and edges visible with the current filters. Its **Управление** section lists
mouse and keyboard controls. The legend starts collapsed in narrow windows.

The branch diff opens in free layout. The single-method graph opens in left-to-right
layout, with callers to the left of the target and outgoing calls to its right.
In **Детали графа**, the slider and the **−** and **+** buttons adjust branch
spacing in either layout and keep the current camera position. Arrow keys pan the graph. Shift triples the step. Clicking the
background after typing in a field returns keyboard focus to the graph.

In **Детали графа**, **Группировка** folds visible methods into class or
namespace nodes. The target, entry points, changed methods and queues
remain separate. Clicking a group reveals its methods. **Свернуть раскрытые
группы** folds them again. Group edges retain the original call sites and
evidence. The graph hides calls within folded groups.

**Только маршрут** keeps highlighted chains that reach the target with the
current filters. **Все точки входа** opens the entry-point dialog. After
selection, the button shows the method name and the graph shows all highlighted
paths from that method to the target. In branch diff, the default shows all
highlighted callers of the selected method, including callers without a
registered entry point.

## CLI reference

### YAML configuration

The default configuration file is `call-graph.yaml` in the project directory.
The `--config FILE` option selects another file. [Sample configuration](call-graph.yaml.dist).

```yaml
format: sqlite
out: var/graph/graph.sqlite
vendor_depth: 1
app_containers:
  app: var/cache/dev/App_KernelDevDebugContainer.xml
```

`pcg --config /project/call-graph.yaml` uses these settings.
CLI flags such as `--out=other.sqlite` and `--no-include-vendor` take precedence.
The CLI looks for the default configuration in `--project` or the current
directory. This repository ignores `call-graph.local.yaml` in Git. The local
file works on its own and overrides `call-graph.yaml` when both files exist.
For a custom filename such as `example.yaml`, the local filename is `example.local.yaml`.
Mappings merge by key, and lists are replaced. An empty list clears an inherited list.
`--no-config` uses CLI flags and defaults.

YAML keys follow the long options below, using underscores.
`app_containers` maps application names to XML paths, `trace` is a list of
files, and `cache` and `progress` take booleans. The `method` key sets the target
and `tests` contains the test settings. YAML paths are relative to the
config directory. If `project` is omitted, the config directory is the project
root. CLI paths keep their usual meaning. `trace_root` is the project path
recorded in a trace from another filesystem.

### Options

| Option | Default | Description |
| --- | --- | --- |
| `--config`, `-c` | `call-graph.yaml` if present | Loads project settings from YAML. |
| `--no-config` | off | Ignores project YAML. |
| `--project`, `-p` | current dir | Project root to analyze. |
| `--out`, `-o` | `call-graph.html` or `graph.sqlite` | Output file path. |
| `--format`, `-f` | `3d` | `3d`, `html` (2D), `dot`, `json`, or `sqlite`. |
| `--depth`, `-d` | `8` | Max BFS radius in each direction from the target. |
| `--include-vendor` | off | Includes methods from referenced Composer dependencies. |
| `--vendor-depth=N` | `1` | Max consecutive vendor nodes on a path. Implies `--include-vendor`. |
| `--vendor-dir=DIR` | auto | Selects one Composer installation for dependency lookups. Paths are absolute or relative to `--project`. Implies `--include-vendor`. |
| `--show-infra` | off | Traverses project methods in Symfony, Doctrine, Psr and PHPUnit namespaces. |
| `--include-tests` | off | Includes PHP files and service configs under test directories. |
| `--workers=N` | `1` | Runs PHPStan analysis with up to N processes (1–16). |
| `--diagnose` | off | Reports statistics for the index and target. Lists similar method IDs if the target is missing. |
| `--no-cache` | off | Builds without reading or writing the analysis caches. |
| `--cache-dir` | temp dir | Directory for persistent analysis caches. |
| `--run` | off | Runs `php vendor/bin/phpunit` or the command and arguments after `--`. |
| `--trace=FILE` | none | Imports an Xdebug computerized trace (`.xt` or `.xt.gz`) or saved evidence. Accepts multiple occurrences. |
| `--trace-root=DIR` | none | Project root recorded in a trace from another filesystem, such as a Docker mount. |
| `--save-evidence=FILE` | none | Saves the aggregated observations from `--run` or `--trace` for later import. |
| `--container=FILE` | auto | Loads services and async routes from one compiled Symfony container XML. |
| `--app-container=NAME=FILE` | none | Adds a separate application context from Symfony XML to the SQLite index. Accepts multiple occurrences. |
| `--async-map=FILE` | none | Imports async transitions from a JSON file. |
| `--watch` | off | Updates the SQLite index when project inputs change. `--no-watch` overrides the YAML setting. |
| `--no-progress` | off | Disables progress bars. |

## Output formats

- **`3d`** — the default interactive WebGL view with 3d-force-graph.
- **`html`** — the 2D view with Cytoscape.js and Dagre.
- **`dot`** — Graphviz DOT output, suitable for conversion to SVG with `dot -Tsvg`.
- **`json`** — the raw graph slice (`nodes` + `edges`), for tooling.
- **`sqlite`** — the full project index with tables for methods, calls, and entry points. Requires PDO SQLite. The target method is optional.

Both HTML exports include the JavaScript libraries and open offline. The
explorer serves its bundle locally. See [library versions and licenses](public/assets/README.md).

SQLite indexes all discovered methods. `--depth` applies to the other output formats.
Each `--app-container=NAME=FILE` argument supplies one application's entry points,
async routes and call overrides. XML paths can be relative to the current
directory or `--project`. Class availability requires generated Composer maps
and the XML inside the corresponding application's directory. The index should
reside outside the web root.

The index reads command entries, explicit event listener methods, RabbitMQ
consumers, and Messenger handlers from the compiled container. HTTP entry points
come from the sibling `url_generating_routes.php` cache. Messenger dispatches
are linked when the injected bus, the message created at the call site, the
async transport and the handler can all be resolved. Dynamic messages and
ambiguous bindings can leave gaps.

### Interactive 3D view

The page opens with the target method and its neighbours. Dragging rotates the graph,
and the scroll wheel controls zoom. Search accepts a method, route or queue name.
Selecting a node shows its details. **Соседи** expands the selection, **Весь срез**
shows the entire exported slice, and **К началу** returns to the original target.

The 3D scene redraws on changes to the camera, viewport or graph, up to 30 FPS.
Hovering updates the tooltip without redrawing the scene. Hidden tabs pause
rendering.

Composer dependencies are hidden by default. **Показать vendor** displays their nodes
(📦) and edges. The original target stays visible.

An async transition appears as two arrows with an orange route node between the
sender and handler. The node details list the logical route and physical queue
when known. Routes to different handlers or queues stay separate. Each transition
still counts as one edge in the exported slice and one step of traversal.

### Interactive 2D view

The page opens with the target method and its direct neighbours. Dagre arranges calls
from left to right. Slices above 200 visible nodes or 600 drawn edges use columns
based on distance from the target.

- Selecting a method shows its full name, file and line in the sidebar. The button
  below the details expands or collapses its neighbours. The selected node keeps
  its position when the branch changes.
- Search accepts a class or method name. Selecting a result reveals it in the graph.
  The namespace menu and focus checkbox highlight part of the graph.
- Edge filters select calls by evidence or isolate async transitions. Async arrows
  and infrastructure node borders are dashed. Hovering over an arrow or clicking it
  shows call sites, recorded execution counts and queue routes.
- The scroll wheel controls zoom. Dragging the background pans the canvas, and
  dragging a node moves it. **Вместить граф** fits all visible nodes. **К выбранному узлу**
  centres the selected method at a readable scale.

## Confirming calls with tests

Tests run in the project directory and require Xdebug 3.3 or later. The default
command is `php vendor/bin/phpunit`. A custom command and its arguments follow
`--`. The CLI executes the command directly. Shell pipelines require a wrapper script.

```bash
pcg 'App\Service\OrderService::checkout' \
  --project=/project --format=3d --run --save-evidence=var/graph/calls.pcg \
  -- php vendor/bin/phpunit --testsuite integration

pcg 'App\Service\AuditService::record' \
  --project=/project --format=3d --trace=var/graph/calls.pcg
```

Test output goes to the terminal. If the command fails, PHP Call Graph returns its
exit code and skips the graph write. Tests in Docker or CI can run in their usual
environment, with `--trace` importing the resulting files. Recording these traces
requires `XDEBUG_MODE=trace` and the following PHP CLI settings.

```ini
xdebug.start_with_request=yes
xdebug.trace_format=1
xdebug.collect_params=0
xdebug.collect_return=0
xdebug.collect_assignments=0
```

For a project mounted at `/app` in the test container, the import options are
`--trace=trace.xt.gz --trace-root=/app`. The `--include-tests` option includes
calls from indexed test methods in the graph.

| Evidence | Meaning |
| --- | --- |
| `static` | A statically resolved call or configured async transition with no matching observation. |
| `confirmed` | The trace recorded the same caller, callee, file and line as a static call. |
| `runtime` | The trace recorded a call between indexed symbols that static analysis did not find. |

Observed calls describe the run and its configuration. A static edge can remain
unconfirmed because of dynamic dispatch, environment differences, or untested code.
The graph aggregates call counts per edge and source location. `--run` removes its
temporary traces after import. A large suite can still use substantial temporary disk
space. `--save-evidence` keeps call observations across the project, including those
outside the requested slice. Each code revision and test environment needs a
separate snapshot. Changes to either require a new snapshot.

### Test suites in YAML

```yaml
format: sqlite
tests:
  enabled: true
  changed_only: true
  suites:
    unit:
      command: [php, vendor/bin/phpunit, --testsuite, unit]
    integration:
      command: [php, vendor/bin/phpunit, --testsuite, integration]
      timeout: 900
```

An explicit `--config` selection authorizes the test commands in a trusted file.
An automatically discovered configuration requires `--run` for command execution.
`--no-run` builds the graph from existing data. The command after `--run --`
replaces the configured test run.

- `suites` maps names to test definitions. `discover` takes glob patterns for
  PHPUnit XML files relative to the project root. The built-in PHPUnit command
  passes discovered XML with `-c`. A custom command needs an explicit `{config}` argument.
- `command`, `setup` and `teardown` take argument lists. Setup and teardown
  run once per batch. `env` maps environment variable names to strings.
  `working_dir` and `suites.<name>.directory` are relative to the project root.
  Each suite can override `command`, `env`, `timeout` and `trace_root`.
- `parallel` defaults to 1 and allows up to 32 simultaneous suites. Shared test
  databases and queues must support the configured concurrency. `timeout` is in
  seconds, with 0 for no limit.
- `changed_only` reuses successful snapshots when source, test and configuration
  fingerprints match. A top-level `watch` adds globs relative to the project root.
  A suite's `watch` is relative to its working directory. Changes to indexed
  project code can trigger all suites.
- Named snapshots live in `<out>.evidence/suite-<name>.pcg`. By default, a failure
  preserves the previous SQLite index. With `partial: true`, the new index
  includes successful suites. `publish_every` refreshes the index after every
  N successful suites and requires `partial: true`.

Docker commands or wrappers can use `{trace_dir}`, `{project_dir}`,
`{suite_dir}` and `{config}`, where the last value is the discovered PHPUnit XML.
PHP inside Docker must write to the mounted trace directory. When `{trace_dir}`
is mounted at its original absolute path, `PHP_INI_SCAN_DIR` must include that
path so PHP reads the generated `zz-call-graph.ini`. The container environment
requires `XDEBUG_MODE=trace`, and `trace_root` must match the project root inside
the container. Setup and teardown commands can prepare and clean up databases or Docker services.

### SQLite evidence snapshots

Each SQLite rebuild reads the `*.pcg` snapshots directly inside the output's
`.evidence` directory, such as `var/graph/graph.sqlite.evidence/`. Each suite uses
a separate file. Adding
`--trace=trace.xt.gz --save-evidence=var/graph/graph.sqlite.evidence/integration.pcg`
to the SQLite command imports the trace and saves the snapshot in that directory.
Reusing the filename replaces the suite's previous counts. SQLite exports with `--run` save to `run.pcg` in the same directory
by default. With several suites, `--save-evidence` gives each snapshot a separate
filename. For a custom test command the syntax is `--run -- php vendor/bin/phpunit`.
Snapshots store the resolved path and SHA-256 hash of each call-site file.
Rebuilds skip observations from files whose contents changed or are unavailable.
Legacy v1 snapshots have no source hashes and are skipped during automatic import.
Their suites run again on the next test run. An explicit `--trace` still imports
legacy snapshots with a warning. Raw traces and legacy snapshots must come from
the source version being indexed.

If Git HEAD or the comparison base changes during analysis, the CLI aborts
before publishing new evidence or the SQLite index.

## How it works

`src/Console/AnalyzeCommand.php` loads the Symfony service map and starts the indexer.
The indexer reads declarations with nikic/php-parser and resolves calls with PHPStan.
`CallGraphBuilder` builds the graph and applies traces and async routes. The CLI then
takes a slice around the target and renders the output.

### Symfony services

The CLI loads service IDs from the XML selected by `--container`. It automatically
selects an XML file when `var/cache` contains exactly one `*Container.xml` or
`*DebugContainer.xml`. If several files exist, it prints a hint to select one.
Without a selected XML, the tool reads source service definitions in XML and YAML.
Test/dev config is skipped unless `--include-tests` is set, and YAML is parsed
heuristically.
For a typed Symfony container, literal `$container->get('id')->method()` calls can use
this map when PHPStan cannot infer a class. Service IDs with conflicting definitions
are ignored.

Call resolution depends on the dispatch kind.

- **Virtual instance calls** (`$obj->method()`) link the call site to each applicable
  implementation of the method on an interface or parent class.
- **Non-polymorphic calls** (`new`, `static::`, `self::`, `parent::`) resolve to a
  single target. For example, a `parent::__construct()` call in a shared abstract
  base class links to the parent constructor.

### Composer dependencies

`--include-vendor` reads declarations for referenced dependency methods.
`--vendor-depth=2` also analyzes calls from the first layer of vendor methods.
The limit counts consecutive vendor nodes in either direction and resets when a
path returns to project code. `--depth` still limits the whole path.
Reverse traversal uses calls found in analyzed files.

Lookups use Composer's generated maps from the installation nearest to the
caller's file. At vendor depth 1, byte-identical class files share nodes. If the
sources differ, method IDs get an `@<sha256>` suffix and calls follow their
installed version. Deeper analysis requires one installation per class.
`--vendor-dir` selects a specific installation. Separate runs with `--project`
can also isolate applications. An Xdebug observation with only a method name
cannot distinguish suffixed vendor versions. The 3D page includes the exported slice.

### Async transitions

`--container=FILE` selects the compiled Symfony container for the application
and environment under analysis. For RemoteTransport's `.async` service wrappers
with a `SimpleRouter`, the analyzer reads the service wiring and finds the handler
and physical queue in `OldSoundConsumersCollection`. It recognizes the classes
by their bundle and class paths, with any vendor namespace prefix. A queue
name can serve multiple routes. The graph links each sender to its handler.

```bash
pcg 'App\Service\OrderService::checkout' --project=/project --format=3d \
  --container=/project/var/cache/prod/App_KernelProdContainer.xml
```

`--async-map=FILE` adds manually specified routes, including routes from other
queue systems. `from` and `to` are indexed methods. `route` is the logical route,
and `queue` is the optional physical queue name. `file` and `line` are optional when
the publish site is unknown. File paths can be relative to the project root.

```json
[
  {
    "from": "App\\Service\\OrderService::checkout",
    "to": "App\\MessageHandler\\OrderPlacedHandler::__invoke",
    "route": "orders.placed",
    "queue": "orders.worker",
    "file": "src/Service/OrderService.php",
    "line": 42
  }
]
```

A manual entry takes priority over an automatically detected edge with the same
sender, handler, file and line. At such a site, the route replaces a statically
inferred synchronous call, while a direct call observed in a trace stays visible.
A configured route is static evidence. A PHP function trace cannot confirm
delivery between a producer and a worker process.

### Incremental cache

The analysis cache uses `index-*/index.sqlite` under the cache directory.
It stores declarations, PHPStan call records, and constructor and call-site
facts. Its SQLite indexes find files affected by changed declarations and
follow their PHPStan dependencies back to callers. Declarations are still
loaded for the whole graph. At vendor depths zero and one, the indexer loads
raw PHPStan call records from the cache only when it needs to resolve their
targets again. For deeper traversal, it reads the records to find dependencies
whose method bodies need analysis.

The first run imports compatible entries from an existing version 7 JSON
cache. It leaves the JSON files in place. If an imported snapshot lacks
dependency information, the next source change can trigger a full PHPStan
pass. If another process has the analysis cache locked, the build runs
without that cache.

The metadata cache stores parsed Composer autoload maps and normalized
Symfony container data. Installing different dependencies or updating the
container XML or its sibling `url_generating_routes.php` invalidates the
affected entries. Composer autoload maps are read as data. Symfony bindings,
queue transitions and entry points are resolved against the current index.

`--cache-dir` or `cache_dir` in YAML sets the cache directory. The fallback
is `$PHP_CALL_GRAPH_CACHE_DIR`, then the system temporary directory. PHPStan
stores its symbol index under `.pcg-phpstan/`, keyed by project root, PHP
version and PHPStan version. Reuse across Docker runs requires the same cache
mount and the same project path inside the container. The cache contains
executable PHP files and requires a trusted directory. With `--no-cache`,
PHPStan uses temporary storage inside the container and bypasses the
persistent cache.

PHPStan's cached call records also depend on other source files. The cache
stores those dependencies and references to names in PHP and PHPDoc, including
references PHPStan could not yet resolve. Adding, renaming or removing a
declaration rechecks files that reference the symbol or its owning class,
then follows their dependencies to callers. Changes to the analysis
environment still require a full PHPStan pass. After upgrading, a source
change can trigger one full pass if the old cache lacks this information.

With vendor depth zero or one, the indexer also caches resolved call targets
by source file and Composer installation. It reuses them while the PHPStan
records, dispatch declarations and reached vendor methods still match.
Changes to inheritance or method signatures can require resolving calls again
even when PHPStan reuses its records. `--progress` reports reuse counts and
the number of files read from the raw PHPStan cache.

`workers: 4` in YAML or `--workers=4` runs large PHPStan batches with up to four
processes in the CLI container. Small batches run sequentially. More processes
increase peak memory use. The PHP memory limit applies to each process.

### Watch mode

Watch mode requires `format: sqlite`. It starts with `pcg --watch`, or with
`pcg` when the YAML file sets `watch: true`. Ctrl-C stops the watcher. After a
rebuild, reloading the browser page displays the updated graph.

Bash starts a PHP process for the first build and after it detects a change.
In a Git repository it checks HEAD and the diff base ref every five seconds by
default. It also checks the configured YAML, container XML, routes, async maps
and explicit trace files. Outside Git it compares the source and configuration files.

```yaml
watch:
  enabled: true
  interval: 5
  branches: true
  local_changes: false
```

With `local_changes: true`, the watcher hashes changed and untracked source and
configuration files in Git. `branches: false` disables rebuilds triggered by
changes to HEAD or the diff base ref. PHP rereads YAML at build time. Changes to
the watched paths or polling settings take effect when the watcher restarts.

The worker analyzes the files found by its initial scan and reuses their
content hashes for the cache. It scans and hashes the inputs again before
publication to catch changes made during the build. A failed build leaves
the previous graph in place. An active build holds the writer lock for its
output. Failed builds retry even when the inputs stay the same. Lock contention
and input changes use the polling interval. Other failures increase the retry
delay up to 60 seconds, with the polling interval as a minimum.

The SQLite writer updates a temporary copy of a compatible index. It compares
outgoing call hashes stored in that database and replaces groups whose targets,
locations, or trace evidence changed. Methods keep their IDs when their names
stay the same. Application metadata and async edges are recalculated.
The writer builds a fresh database if the index is missing or incompatible.
It publishes the result by atomically replacing the SQLite file.

For static SQLite builds with vendor depth up to one, the writer reads
resolved calls directly from the project index, one caller at a time.
Trace imports, test runs, and explicit async maps use the graph builder.
Compiled Symfony containers supply application metadata and async edges
in both cases.

For SQLite builds without test execution and with vendor depth up to one,
the CLI pauses PHP cycle collection after the project PHPStan pass and
restores its original setting at the end of the command.

Watch mode skips test commands and saved evidence under `<out>.evidence`.
Only trace files explicitly selected through `--trace` or YAML `trace`
are imported. `--no-watch` allows a one-off test run.

### Query service and limits

The PHP API searches method names in SQLite. Its internal NetworkX service
loads the graph into memory for traversal and reloads it when the SQLite file
is atomically replaced. Both services mount the index directory read-only. Only
the web port is published on loopback. `PHP_CALL_GRAPH_DB_DIR` sets the directory
containing `graph.sqlite`. `PHP_CALL_GRAPH_WEB_IMAGE` selects a local PHP 8.2+
image with PDO SQLite. If NetworkX is unavailable, graph queries return HTTP 503.
Setting `PHP_CALL_GRAPH_ANALYSIS_URL=` and recreating `web` with `--no-deps`
enables PHP traversal for comparison.

The view defaults to eight steps in each direction and fits up to 2,000 methods
and 6,000 call edges. Web traversal allows one consecutive vendor method. The page
reports when it reaches a limit. Highlighted routes can include inferred calls and
configured queue transitions.

## Development

`tests/fixtures/` contains sample projects for analysis. The PHP checks run in the
CLI container built in the Docker quick start. The image includes `fdfind` and
Xdebug for the discovery and trace tests.

```bash
docker compose run --rm php sh -ec 'for file in tests/*.php; do php "$file"; done'
node --test tests/*.cjs
```

The PHP traversal check runs with
`docker compose run --rm php php tests/web.php`. The Python tests run with
`python -B -m unittest discover -s analysis` and require the NetworkX version
specified in `analysis/Dockerfile`.
