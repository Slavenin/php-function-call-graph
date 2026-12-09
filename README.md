# PHP Call Graph

*[Русская версия](README.ru.md)*

Build a SQLite index to search a whole PHP project in the 3D browser, or export
one method's callers and callees as HTML, DOT or JSON. PHPStan infers object
types. For Symfony projects, a compiled container helps resolve interfaces
to their implementations.

## Quick start with Docker

From this repository, build the CLI image and run the sample. It installs the
tool's dependencies, checks PHP syntax, records a live Xdebug trace and prints
a sample graph as JSON.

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

### One method without Docker

Use PHP 8.2+ and Composer, plus SimpleXML for XML and PDO SQLite for SQLite.
From the tool's root directory, run

```bash
composer install
php bin/php-call-graph 'App\Service\OrderService::checkout' \
  --project=tests/fixtures/simple --format=3d --out=call-graph.html --depth=8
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

`php bin/php-call-graph --config call-graph.yaml` uses these settings.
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
| `--diagnose` | off | Print index + target stats and, on a miss, similar method ids. |
| `--no-cache` | off | Ignore the per-file cache and rebuild the index from scratch. |
| `--cache-dir` | temp dir | Directory for the persistent per-file analysis cache. |
| `--run` | off | Run `php vendor/bin/phpunit` or use the command and arguments after `--`. |
| `--trace=FILE` | none | Import an Xdebug computerized trace (`.xt` or `.xt.gz`) or saved evidence. Repeat for multiple files. |
| `--trace-root=DIR` | none | Project root recorded in a trace from another filesystem, such as a Docker mount. |
| `--save-evidence=FILE` | none | Save the aggregated observations from `--run` or `--trace` for later import. |
| `--container=FILE` | auto | Load services and async routes from one compiled Symfony container XML. |
| `--app-container=NAME=FILE` | none | Add a separate application context from Symfony XML to the SQLite index. Repeat for multiple apps. |
| `--async-map=FILE` | none | Import async transitions from a JSON file. |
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

Composer dependencies have a 📦 prefix. Uncheck **Показать vendor** to hide their
nodes and edges. The original target stays visible.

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
php bin/php-call-graph 'App\Service\OrderService::checkout' \
  --project=/path/to/project --run --save-evidence=/tmp/calls.pcg \
  -- php vendor/bin/phpunit --testsuite integration

php bin/php-call-graph 'App\Service\AuditService::record' \
  --project=/path/to/project --trace=/tmp/calls.pcg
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
php bin/php-call-graph 'App\Service\OrderService::checkout' \
  --project=/path/to/project \
  --container=/path/to/project/var/cache/prod/App_KernelProdContainer.xml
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

Each file's contribution to the index is cached and keyed on the file's content hash, so
reruns only re-analyze changed files (the PHPStan pass is the dominant cost). The cache
dir resolves from `--cache-dir`, then `$PHP_CALL_GRAPH_CACHE_DIR`, then the system temp
dir, and is printed on each run.

Trade-off: declarations are a pure function of a file's bytes, but call edges depend on
PHPStan's cross-file inference, so a cached caller can keep a stale edge until its own file
changes. Use `--no-cache` for a fully correct rebuild.

## Development

`tests/fixtures/` holds small projects to analyze. Run the checks with PHP CLI.

```bash
php -l bin/php-call-graph
find src -name '*.php' -print0 | xargs -0 -n1 php -l
for file in tests/*.php; do php "$file" || exit 1; done
node tests/layout.cjs
```

Some live trace checks are skipped without Xdebug 3.3+. After building the image
and installing dependencies, run all PHP checks with

```bash
docker compose run --rm php sh -ec 'for file in tests/*.php; do php "$file"; done'
```

## Browse the index

Build the SQLite index, then start the local explorer from the repository root.
Omit `--app-container` for projects without compiled Symfony containers.

```bash
mkdir -p var/graph
php bin/php-call-graph --project=/path/to/project --format=sqlite \
  --vendor-depth=1 --out=var/graph/graph.sqlite \
  --app-container=app=/path/to/project/var/cache/dev/App_KernelDevDebugContainer.xml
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

Open [the explorer](http://127.0.0.1:8094/) and select a target method. Thick, bright
lines show routes from entry points, including alternatives within the depth limit.
Throughout the graph, blue-grey lines indicate static calls, green indicates calls
confirmed by tests, purple indicates calls seen only in tests, and orange marks
queue transitions. With several application contexts,
choose the one to browse. The browser address restores the target, application,
depth, and vendor filter.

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
configured queue transitions. Run `php tests/web.php` to check PHP traversal.
With the NetworkX version from `analysis/Dockerfile` installed, run
`python -B -m unittest discover -s analysis` for the Python tests.
