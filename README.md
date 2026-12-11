# PHP Call Graph

*[Русская версия](README.ru.md)*

Build a SQLite index to search a whole PHP project in the 3D browser, or export
one method's callers and callees as HTML, DOT or JSON. PHPStan infers object
types. For Symfony projects, a compiled container helps resolve interfaces
to their implementations.

In PhpStorm, place the caret in a PHP method and choose **Show in PHP Call Graph**
to open its graph below the editor. [Build and install the PhpStorm plugin](phpstorm-plugin/README.md#install).

## Quick start with Docker

Build the CLI image from the repository root. It includes `fdfind` (Debian's
`fd-find` package) for finding PHP files and Symfony config directories in one
pass. Rebuild the image when upgrading. The sample installs PHP dependencies,
checks syntax, records a live Xdebug trace and prints a graph as JSON.

```bash
docker compose build php
mkdir -p var/graph var/cache
docker compose run --rm --user "$(id -u):$(id -g)" \
  -e PHP_CALL_GRAPH_CACHE_DIR=/app/var/cache -e COMPOSER_CACHE_DIR=/tmp/composer php
```

Create `call-graph.local.yaml` in the tool's root directory. Git ignores it.
The container sees the tool at `/app` and your code at `/project`. For Symfony,
uncomment the last two lines and point them at your compiled XML.

```yaml
project: /project
format: sqlite
out: var/graph/graph.sqlite
vendor_depth: 1
# app_containers:
#   app: /project/var/cache/dev/App_KernelDevDebugContainer.xml
```

Set the absolute host path to your project. The `pcg` function lasts for this
shell session. To try the sample, set `PROJECT="$PWD/tests/fixtures/simple"`.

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

Open the [graph](http://127.0.0.1:8094/) and search by class or method.
Try `OrderService::checkout` in the sample. After code changes, run
`pcg --no-run` again and refresh the page. It reuses existing test snapshots.
Run `docker compose down` to stop the services and keep the index on disk.

### Confirm calls with tests

The `php` image includes Xdebug with tracing off by default. For a trusted
project with PHPUnit installed and its test environment configured, run

```bash
pcg --run -- php vendor/bin/phpunit --do-not-cache-result
```

`--run` enables tracing for the test command and updates the index.
Omit `--` and the command to run `php vendor/bin/phpunit`. Configure custom
commands and parallel runs in [test suites](#test-suites-in-yaml).

The project mount is read-only. Mount writable cache or log directories
separately if needed. The CLI image does not provision your database or services.
If tests need extra PHP extensions or a separate environment, run them there
and [import the traces](#confirming-calls-with-tests). For `No Xdebug traces`,
check `php --ri xdebug` in the environment that actually runs the tests.

### Export one method

Use the `pcg` function from the quick start.

```bash
PROJECT="$PWD/tests/fixtures/simple" pcg 'App\Service\OrderService::checkout' \
  --project=/project --format=3d --out=call-graph.html --depth=8
```

Open `call-graph.html` in a browser. For your own code, supply the project root
and a fully qualified `Namespace\ClassName::method` or `funcName()`. Lookup is case-insensitive.

## YAML configuration

Put a `call-graph.yaml` in the project directory or select a file with
`--config FILE`. See [call-graph.yaml.dist](call-graph.yaml.dist).

```yaml
format: sqlite
out: var/graph/graph.sqlite
vendor_depth: 1
app_containers:
  app: var/cache/dev/App_KernelDevDebugContainer.xml
```

`pcg --config /project/call-graph.yaml` uses these settings.
Append flags such as `--out=other.sqlite` or `--no-include-vendor` to override
them. The CLI looks for the default config in `--project` or the current
directory. This repository ignores `call-graph.local.yaml` in Git. The local
file works on its own and overrides `call-graph.yaml` when both files exist.
For a custom filename such as `example.yaml`, use `example.local.yaml`.
Mappings merge by key, and lists are replaced. An empty list clears an inherited list.
`--no-config` uses CLI flags and defaults.

YAML keys follow the long options below, using underscores.
`app_containers` maps application names to XML paths, `trace` is a list of
files, and `cache` and `progress` take booleans. Set the target with
`method` and test settings under `tests`. YAML paths are relative to the
config directory. If `project` is omitted, the config directory is the project
root. CLI paths keep their usual meaning. `trace_root` is the project path
recorded in a trace from another filesystem.

## Options

| Option | Default | Description |
| --- | --- | --- |
| `--config`, `-c` | `call-graph.yaml` if present | Load project settings from YAML. |
| `--no-config` | off | Ignore project YAML. |
| `--project`, `-p` | current dir | Project root to analyze. |
| `--out`, `-o` | `call-graph.html` or `graph.sqlite` | Output file path. |
| `--format`, `-f` | `3d` | `3d`, `html` (2D), `dot`, `json`, or `sqlite`. |
| `--depth`, `-d` | `8` | Max BFS radius in each direction from the target. |
| `--include-vendor` | off | Include methods from referenced Composer dependencies. |
| `--vendor-depth=N` | `1` | Max consecutive vendor nodes on a path. Implies `--include-vendor`. |
| `--vendor-dir=DIR` | auto | Use one Composer installation for dependency lookups. Paths are absolute or relative to `--project`. Implies `--include-vendor`. |
| `--show-infra` | off | Traverse project methods in Symfony, Doctrine, Psr and PHPUnit namespaces. |
| `--include-tests` | off | Include PHP files and service configs under test directories. |
| `--workers=N` | `1` | Run PHPStan analysis with up to N processes (1–16). |
| `--diagnose` | off | Print index + target stats and, on a miss, similar method ids. |
| `--no-cache` | off | Build without reading or writing the analysis caches. |
| `--cache-dir` | temp dir | Directory for persistent analysis caches. |
| `--run` | off | Run `php vendor/bin/phpunit` or use the command and arguments after `--`. |
| `--trace=FILE` | none | Import an Xdebug computerized trace (`.xt` or `.xt.gz`) or saved evidence. Repeat for multiple files. |
| `--trace-root=DIR` | none | Project root recorded in a trace from another filesystem, such as a Docker mount. |
| `--save-evidence=FILE` | none | Save the aggregated observations from `--run` or `--trace` for later import. |
| `--container=FILE` | auto | Load services and async routes from one compiled Symfony container XML. |
| `--app-container=NAME=FILE` | none | Add a separate application context from Symfony XML to the SQLite index. Repeat for multiple apps. |
| `--async-map=FILE` | none | Import async transitions from a JSON file. |
| `--watch` | off | Keep the SQLite index updated as project inputs change. Use `--no-watch` to override the YAML setting. |
| `--no-progress` | off | Disable progress bars. |

## Output formats

- **`3d`** — the default interactive WebGL view. It loads 3d-force-graph from jsDelivr.
- **`html`** — the 2D view. It loads Cytoscape.js and Dagre from jsDelivr.
- **`dot`** — Graphviz DOT; pipe to `dot -Tsvg` etc.
- **`json`** — the raw graph slice (`nodes` + `edges`), for tooling.
- **`sqlite`** — the full project index with tables for methods, calls, and entry points. Requires PDO SQLite. The target method is optional.

SQLite indexes all discovered methods. `--depth` applies to the other output formats.
Pass `--app-container=NAME=FILE` for each application to load its entry points,
async routes, and call overrides. XML paths can be relative to the current
directory or `--project`. Class availability requires generated Composer maps
and the XML inside the corresponding application's directory. Keep the index
outside the web root.

The index reads command entries, explicit event listener methods, RabbitMQ
consumers, and Messenger handlers from the compiled container. HTTP entry points
come from the sibling `url_generating_routes.php` cache. Messenger dispatches
are linked when the injected bus, the message created at the call site, the
async transport and the handler can all be resolved. Dynamic messages and
ambiguous bindings can leave gaps.

## Interactive 3D view

The page starts with the target method and its neighbours. Drag to rotate and scroll
to zoom. Search by method, route or queue name, select a node to inspect it, and
use **Соседи** to expand the selection. **Весь срез** shows the entire exported slice.
Use **К началу** to return to the original target.

The 3D view renders up to 30 FPS during interaction and pauses after 200 ms of
inactivity. Switching to another browser tab pauses it immediately.

Composer dependencies are hidden by default. Check **Показать vendor** to show
their nodes (📦) and edges. The original target stays visible.

An async transition appears as two arrows with an orange route node between the
sender and handler. The node details list the logical route and physical queue
when known. Routes to different handlers or queues stay separate. Each transition
still counts as one edge in the exported slice and one step of traversal.

## Composer dependencies

`--include-vendor` reads declarations for referenced dependency methods.
`--vendor-depth=2` also analyzes calls from the first layer of vendor methods.
The limit counts consecutive vendor nodes in either direction and resets when a
path returns to project code. `--depth` still limits the whole path.
Reverse traversal uses calls found in analyzed files.

Lookups use Composer's generated maps from the installation nearest to the
caller's file. At vendor depth 1, byte-identical class files share nodes. If the
sources differ, method IDs get an `@<sha256>` suffix and calls follow their
installed version. Deeper analysis requires one installation per class. To
resolve a conflict, choose an installation with `--vendor-dir` or run once per
application with `--project`. An Xdebug observation with only a method name
cannot distinguish suffixed vendor versions. The 3D page includes the exported slice.

## Interactive 2D view

The page opens with the target method and its direct neighbours. Dagre arranges calls
from left to right. Slices above 200 visible nodes or 600 drawn edges use columns
based on distance from the target.

- Select a method to see its full name, file and line in the sidebar. Use the button
  under its details to show or collapse its neighbours. The layout keeps the
  selected method in place when the branch changes.
- Search by class or method name and choose a result to reveal it. Use the namespace
  menu or the focus checkbox to highlight part of the graph.
- Use the edge filters to show calls by evidence or to isolate async transitions.
  Async arrows and infrastructure node borders are dashed. Hover or click an arrow
  to see call sites, recorded execution counts and queue routes.
- Scroll to zoom, drag the canvas to pan, or drag an individual node. Use
  **Вместить граф** to fit the visible graph and **К выбранному узлу** to centre
  the selected method at a readable scale.

## Confirming calls with tests

Run tests in the project directory with Xdebug 3.3 or later. PHP Call Graph uses
`vendor/bin/phpunit` by default. Put a custom command and its arguments after `--`.
The command runs directly, so use your own script if you need shell pipelines.

```bash
pcg 'App\Service\OrderService::checkout' \
  --project=/project --format=3d --run --save-evidence=var/graph/calls.pcg \
  -- php vendor/bin/phpunit --testsuite integration

pcg 'App\Service\AuditService::record' \
  --project=/project --format=3d --trace=var/graph/calls.pcg
```

Test output goes to the terminal. If the command fails, PHP Call Graph returns the same
exit code and writes no graph. For Docker or CI, you can run tests in their usual
environment and import the files with `--trace`. Set `XDEBUG_MODE=trace` and use these
Xdebug settings in PHP CLI.

```ini
xdebug.start_with_request=yes
xdebug.trace_format=1
xdebug.collect_params=0
xdebug.collect_return=0
xdebug.collect_assignments=0
```

For example, use `--trace=trace.xt.gz --trace-root=/app` when the test container
mounted the project at `/app`. Use `--include-tests` to include calls from indexed
test methods in the graph.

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
outside the requested slice. Keep one snapshot per code revision and test environment
and refresh it when either changes.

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

Select a trusted file with `--config` to run its configured tests. With an
automatically discovered config, pass `--run` to permit command execution.
`--no-run` builds the graph from existing data. The command after `--run --`
replaces the configured test run.

- `suites` maps names to test definitions. `discover` takes glob patterns for
  PHPUnit XML files relative to the project root. The built-in PHPUnit command
  passes discovered XML with `-c`. Include `{config}` in a custom command.
- `command`, `setup` and `teardown` take argument lists. Setup and teardown
  run once per batch. `env` maps environment variable names to strings.
  `working_dir` and `suites.<name>.directory` are relative to the project root.
  Each suite can override `command`, `env`, `timeout` and `trace_root`.
- `parallel` defaults to 1 and allows up to 32 simultaneous suites. Make sure
  shared test databases and queues support concurrent tests. `timeout` is in
  seconds, with 0 for no limit.
- `changed_only` reuses successful snapshots when source, test and configuration
  fingerprints match. Add inputs via `watch` globs relative to the project root
  or via a suite's `watch` relative to its working directory. Changes to indexed
  project code can trigger all suites.
- Named snapshots live in `<out>.evidence/suite-<name>.pcg`. By default, a failure
  preserves the previous SQLite index. With `partial: true`, the new index
  includes successful suites. `publish_every` refreshes the index after every
  N successful suites and requires `partial: true`.

Docker commands or wrappers can use `{trace_dir}`, `{project_dir}`,
`{suite_dir}` and `{config}`, where the last value is the discovered PHPUnit XML.
PHP inside Docker must write to the mounted trace directory. When mounting
`{trace_dir}` at its original absolute path, add it to `PHP_INI_SCAN_DIR` so PHP
reads the generated `zz-call-graph.ini`. Pass `XDEBUG_MODE=trace` to the container
and set `trace_root` to the container's project root. Use your setup and teardown
commands to prepare and clean up databases or Docker services.

## Async transitions

Use `--container=FILE` to select the compiled Symfony container for the application
and environment under analysis. For RemoteTransport's `.async` service wrappers
with a `SimpleRouter`, the analyzer reads the service wiring and finds the handler
and physical queue in `OldSoundConsumersCollection`. It recognizes the classes
by their bundle and class paths, with any vendor namespace prefix. A queue
name can serve multiple routes. The graph links each sender to its handler.

```bash
pcg 'App\Service\OrderService::checkout' --project=/project --format=3d \
  --container=/project/var/cache/prod/App_KernelProdContainer.xml
```

Pass `--async-map=FILE` to add routes manually, including routes from other queue
systems. `from` and `to` are indexed methods. `route` is the logical route and
`queue` is the optional physical queue name. You can omit `file` and `line` if the
publish site is unknown. File paths can be relative to the project root.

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

Call resolution distinguishes dispatch kinds:

- **Virtual instance calls** (`$obj->method()`) fan out to interface/parent implementors —
  so a call on an interface links to every implementation.
- **Non-polymorphic calls** (`new`, `static::`, `self::`, `parent::`) resolve to the single
  concrete target and never fan out. This matters: without it, one `parent::__construct()`
  in a shared abstract base would spray an edge to *every* sibling subclass.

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

Set the cache directory with `--cache-dir` or `cache_dir` in YAML. The fallback
is `$PHP_CALL_GRAPH_CACHE_DIR`, then the system temporary directory. PHPStan
stores its symbol index under `.pcg-phpstan/`, keyed by project root, PHP
version and PHPStan version. To reuse it across Docker runs, mount the same
cache directory and keep the project's container path stable. Use a trusted
directory because the cache contains executable PHP files. With `--no-cache`,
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
even when PHPStan reuses its records. Use `--progress` to see reuse counts and
how many files were read from the raw PHPStan cache.

Set `workers: 4` in YAML or pass `--workers=4` to speed up large PHPStan
passes in the CLI container. Small batches run sequentially. More processes
increase peak memory use. The PHP memory limit applies to each process.

### Watch mode

Run `pcg --watch` with `format: sqlite`, or set `watch: true` in the YAML file
and run `pcg`. Use Ctrl-C to stop. After a rebuild, refresh the graph in
the browser.

Bash starts a PHP process for the first build and after it detects a change.
In a Git repository it checks HEAD every five seconds by default. It also
checks the configured YAML, container XML, routes, async maps and explicit
trace files. Outside Git it compares the source and configuration files.

```yaml
watch:
  enabled: true
  interval: 5
  branches: true
  local_changes: false
```

Set `local_changes: true` to hash changed and untracked source and
configuration files in Git. `branches: false` turns off rebuilds triggered by
HEAD alone. PHP rereads YAML when it builds. Restart the watcher after changing
what it watches or its polling settings.

The worker analyzes the files found by its initial scan and reuses their
content hashes for the cache. It scans and hashes the inputs again before
publication to catch changes made during the build. A failed build leaves
the previous graph in place. An active build holds the writer lock for its
output. The watcher retries if another build holds that lock.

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
are imported. Use `--no-watch` for a one-off test run.

## Development

`tests/fixtures/` holds small projects to analyze. Run the PHP checks in the
CLI container after the quick start. Docker supplies `fdfind` and Xdebug for
the discovery and trace tests.

```bash
docker compose run --rm php sh -ec 'for file in tests/*.php; do php "$file"; done'
node tests/layout.cjs
```

## Browse the index

Use `pcg` from the quick start to build the SQLite index, then start the explorer.
Omit `--app-container` for projects without compiled Symfony containers.

```bash
mkdir -p var/graph
pcg --project=/project --format=sqlite \
  --vendor-depth=1 --out=var/graph/graph.sqlite \
  --app-container=app=/project/var/cache/dev/App_KernelDevDebugContainer.xml
docker compose up -d --build web
```

Each SQLite rebuild reads the `*.pcg` snapshots directly inside the output's
`.evidence` directory, such as `var/graph/graph.sqlite.evidence/`. Keep one file
per test suite. Import a trace and save it there by adding
`--trace=trace.xt.gz --save-evidence=var/graph/graph.sqlite.evidence/integration.pcg`
to the SQLite command above. Reusing that name replaces the suite's previous
counts. SQLite exports with `--run` save to `run.pcg` in the same directory
by default. Use `--save-evidence` to name each suite when running several.
To override the test command, use `--run -- php vendor/bin/phpunit`.
Keep the same project root path across rebuilds, since snapshots store resolved
source paths. Refresh or remove obsolete snapshots when the source or test
environment changes.

Open [the explorer](http://127.0.0.1:8094/) and select a target method under **Поиск**.
Selecting a method closes the search panel. **Поиск** and **Детали графа** open one
panel at a time. If a recently added method is missing, rebuild the index with
`pcg --no-run` and reload the graph.

Thick, bright lines show routes from entry points, including alternatives within the depth limit.
Throughout the graph, blue-grey lines indicate static calls, green indicates calls
confirmed by tests, purple indicates calls seen only in tests, and orange marks
queue transitions. With several application contexts,
choose the one to browse. The browser address restores the target, application,
depth, and vendor filter.
When PhpStorm opens a method available in exactly one application, the explorer
uses that application's entry points.

By default, callers appear to the left of the target and outgoing calls to its
right. Open **Детали графа** to adjust branch spacing or switch
to the free layout. Arrow keys pan the graph on screen. Hold Shift to triple
the step. After typing in a field, click the graph background to resume panning.

Projects with neither registered applications nor entry points can show possible
entries in purple. These methods have outgoing calls and no incoming calls in
the indexed graph. The label indicates an inference from graph structure.

The PHP API searches method names in SQLite. Its internal NetworkX service
loads the graph into memory for traversal and reloads it when the SQLite file
is atomically replaced. Both services mount the index directory read-only. Only
the web port is published on loopback. Set `PHP_CALL_GRAPH_DB_DIR` to use a
different directory containing `graph.sqlite` or `PHP_CALL_GRAPH_WEB_IMAGE` to
use a local PHP 8.2+ image with PDO SQLite. If NetworkX is unavailable, graph
queries return HTTP 503. Set `PHP_CALL_GRAPH_ANALYSIS_URL=` and recreate
`web` with `--no-deps` to run the PHP traversal for comparison.

The view defaults to eight steps in each direction and fits up to 2,000 methods
and 6,000 call edges. Web traversal allows one consecutive vendor method. The page
reports when it reaches a limit. Highlighted routes can include inferred calls and
configured queue transitions. Run `docker compose run --rm php php tests/web.php`
to check PHP traversal.
With the NetworkX version from `analysis/Dockerfile` installed, run
`python -B -m unittest discover -s analysis` for the Python tests.
