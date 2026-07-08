# PHP Call Graph

*[Русская версия](README.ru.md)*

Static call-graph explorer for PHP / Symfony projects. Point it at a single method and
it builds the graph of what calls it and what it calls (in both directions, up to a given
depth), then renders it as an interactive HTML page, Graphviz DOT, or JSON.

Call resolution is powered by PHPStan's type inference, so calls through interfaces,
parent classes, promoted/assigned properties and return types are resolved to concrete
methods — not just matched by name.

Requires **PHP 8.2+** and Composer.

## Quick start

```bash
composer install

vendor/bin/php-call-graph 'App\Service\OrderService::checkout' \
  --project=/path/to/php/project \
  --format=html \
  --out=call-graph.html \
  --depth=8

# open call-graph.html in a browser
```

The target method id is `Fully\Qualified\Class::method`; free functions are `funcName()`.
Target lookup is case-insensitive.

## Options

| Option | Default | Description |
| --- | --- | --- |
| `--project`, `-p` | current dir | Project root to analyze. |
| `--out`, `-o` | `call-graph.html` | Output file path. |
| `--format`, `-f` | `html` | `html`, `dot`, or `json`. |
| `--depth`, `-d` | `8` | Max BFS radius in each direction from the target. |
| `--include-vendor` | off | Index and traverse `vendor/` instead of treating it as a boundary. |
| `--show-infra` | off | Expand/traverse Symfony/Doctrine/Psr/PHPUnit/vendor infra nodes instead of leaving them as boundary leaves. |
| `--include-tests` | off | Include PHP files and service configs under test directories. |
| `--diagnose` | off | Print index + target stats and, on a miss, similar method ids. |
| `--no-cache` | off | Ignore the per-file cache and rebuild the index from scratch. |
| `--cache-dir` | temp dir | Directory for the persistent per-file analysis cache. |
| `--no-progress` | off | Disable progress bars. |

## Output formats

- **`html`** — a self-contained interactive D3 page (see below).
- **`dot`** — Graphviz DOT; pipe to `dot -Tsvg` etc.
- **`json`** — the raw graph slice (`nodes` + `edges`), for tooling.

## Interactive HTML

The page opens **collapsed**: only the target node and its direct neighbours are shown.
You expand outward as needed, so even a huge graph stays readable.

- **Node colours** — target (orange), application methods (blue), infrastructure/vendor
  boundary (grey). Edges are green (incoming to target), red (outgoing from target), or
  dashed grey (continuation deeper in the slice). `a → b` and `b → a` are drawn as two
  separate curved arcs so bidirectional relationships don't overlap.
- **Expand / collapse** — every node with hidden neighbours shows a small **`+N`** button
  (N = how many are hidden); click it to reveal them. An expanded node shows a **`−`**
  button to collapse it again. A dashed ring marks nodes that still have more to show.
- **Click a node** — selects it and shows its FQCN, file:line, and in/out degree in the
  side panel. A plain click never expands or collapses, so it can't disturb your layout.
- **Hover a node** — shows its full FQCN in a tooltip and highlights its direct links while
  dimming the rest.
- **Search** — dims everything except matching nodes and their edges.
- **Controls** — *Expand all* / *Collapse to target*, *Hide infra* (drop
  Symfony/Doctrine/vendor nodes), *Hide labels* (declutter a dense view; labels still
  appear on hover). Drag nodes to rearrange; scroll to zoom, drag the background to pan.

## How it works

The pipeline (see `src/Console/AnalyzeCommand.php`) runs five stages: load the Symfony
service→class map, index declarations with nikic/php-parser, resolve calls with PHPStan,
build the full call graph, slice it around the target with BFS, then render.

### Symfony services

The first stage scans the project's Symfony service definitions to map service ids to their
classes: service XML/YAML under `Resources/config`, plus the compiled container in
`var/cache` (`*Container.xml` / `*DebugContainer.xml`). Test/dev config is skipped unless
`--include-tests` is set, and YAML is parsed heuristically (no YAML dependency required).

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

There is no unit-test suite; `tests/fixtures/` holds small projects to analyze. Lint with:

```bash
php -l bin/php-call-graph
find src -name '*.php' -print0 | xargs -0 -n1 php -l
```

A full smoke test in a clean PHP 8.2 container (installs deps, lints, renders JSON against
a fixture) is available via `docker compose run --rm php`.
