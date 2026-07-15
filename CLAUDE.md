# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Project layout note

The git repository, Composer project, and `.claude/` config all live in this directory
(`php-call-graph`). The sibling `../untitled` directory is an empty PhpStorm project that
only references this one via `.idea/`; no code lives there.

## What this is

A CLI that builds a static call graph around a single PHP method for PHP/Symfony projects,
then renders it as an interactive D3 HTML page, Graphviz DOT, or JSON. Entry point is
`bin/php-call-graph`, which registers a single default Symfony Console command, `analyze`
(`src/Console/AnalyzeCommand.php`). Requires PHP 8.2+.

## Commands

```bash
composer install

# Analyze a method (project defaults to cwd; out defaults to call-graph.html)
vendor/bin/php-call-graph 'App\Service\OrderService::checkout' \
  --project=/path/to/symfony/project --format=html --out=call-graph.html --depth=8
```

Useful flags: `--format=html|dot|json`, `--depth=N` (BFS radius each direction),
`--include-vendor`, `--show-infra` (expand/traverse vendor/Symfony/Doctrine infra nodes
instead of leaving them as boundary leaves), `--include-tests`, `--diagnose` (print index +
target stats and, on a miss, similar method ids), `--no-cache` (ignore the per-file analysis
cache and rebuild from scratch), `--no-progress`.

Lint (there is no unit-test suite despite the `.idea/phpunit.xml` config — `tests/` contains
only fixture projects to analyze, no `*Test.php`):

```bash
php -l bin/php-call-graph
find src -name '*.php' -print0 | xargs -0 -n1 php -l
```

Full smoke test in a clean PHP 8.2 container (installs deps, lints, renders JSON against the
fixture, prints it): `docker compose run --rm php`. `compose.yml` has a commented-out
`/project:ro` bind mount you can point at a real project to analyze manually; the smoke
test's fixture run does not use it.

`phpstan/phpstan` is a runtime dependency used as a library (see below), **not** a linter for
this codebase; there is no `phpstan.neon` here.

## Pipeline architecture

`AnalyzeCommand::execute` wires five stages; read them in order to understand a run:

1. **`Symfony\ContainerMapLoader::load`** → `array<serviceId, class>`. Scans `Resources/config`
   service XML/YAML plus compiled `var/cache/*Container.xml`. (YAML is parsed with regex, not a
   YAML lib.)

2. **`Analysis\ProjectIndexer::index`** → a `ProjectIndex` (classes, methods, services). Two
   sub-passes, gated by a per-file cache (see below):
   - *Declarations* (`collectDeclarations`): nikic/php-parser walks every file, recording
     classes/interfaces/traits, methods, property types, constructor-promoted + assigned
     property types, and return types. `NameResolver` fully-qualifies names. Returns the created
     `ClassInfo`/`MethodInfo` (so they can be cached).
   - *Calls* (`PhpStan\PhpStanCallCollector::collect` + `applyPhpStanCalls`): **PHPStan is the
     active call-resolution engine.** It boots a PHPStan container and runs `FileAnalyser` over
     the files needing analysis with five custom `Rule`s (`MethodCallRule`, `StaticCallRule`,
     `NewRule`, `FunctionCallRule`, `ClassAncestryRule`) that push into the static `CallStorage`/
     `AncestryStorage`. `collect($root, $allFiles, $filesToAnalyze, …)` takes the full file list as
     type-resolution context but only extracts calls from `$filesToAnalyze`. Records carry the
     callee's PHPStan-inferred type(s); `applyPhpStanCalls` then resolves each to concrete method
     id(s) and appends `CallSite`s to the caller `MethodInfo`. Resolution depends on dispatch kind:
     virtual instance calls (`$obj->m()`) go through `ProjectIndex::resolveMethods`, which follows
     parent classes **and fans out to interface/parent implementors**; non-polymorphic calls
     (`static::`/`self::`/`parent::` and `new`, flagged `CallRecord::$static` by `StaticCallRule`/
     `NewRule`) go through `resolveDirectMethod`, which walks only up the parent chain to the one
     concrete target. This split is essential: without it a single `parent::__construct()` in an
     abstract base fans an edge to *every* sibling subclass — e.g. one shared `RuntimeException`
     base turned a 84-edge graph into 1538 edges of all-to-all exception mesh.

     Two refinements make the implementor fan-out both complete and precise:
     - **Transitive implementor resolution via PHPStan ancestry.** The declaration pass only sees a
       class's *direct* `extends`/`implements`. But a concrete class often reaches an interface only
       through an intermediate base (e.g. `PaymaticoRepayment extends Repayment implements
       RepaymentInterface`, where `chargeFromCard` is declared on the *leaf*, not the interface).
       `ClassAncestryRule` records each class's full transitive ancestry (parents + interfaces,
       incl. vendor types PHPStan can see) into `ClassInfo::$ancestors`; `resolveImplementorMethods`
       matches on it, so an interface call resolves to leaf implementors it couldn't reach before.
     - **Signature-based narrowing.** Fanning out a virtual call to *every* implementor of an
       interface over-approximates: `$repayment->chargeFromCard(...)` where `$repayment:
       RepaymentInterface` would edge to every provider's repayment. `MethodCallRule` records the
       call site's argument count + per-position argument types on the `CallRecord`; the declaration
       pass records each method's parameter types/arity on `MethodInfo`. `applyPhpStanCalls` then
       drops a candidate when `ProjectIndex::signatureAccepts` finds a *definite* mismatch (wrong
       arity, or an argument whose indexed type isn't assignable to the parameter). It is
       deliberately conservative — unknown/unindexed types keep the edge, and if the filter would
       eliminate *every* candidate it falls back to the full set (better an extra edge than none).
       This is what tells sibling implementations with divergent signatures apart (e.g. Paymatico's
       4-arg `PaymaticoApiInterface` call vs Ecommpay's 5-arg one).

3. **`Graph\CallGraphBuilder::build`** → `CallGraph`: one node per indexed method, one edge per
   call whose callee node exists. `CallGraph` maintains `in`/`out` adjacency lists.

4. **`Graph\GraphSlice::around`** → BFS forward and backward from the target id up to `--depth`.
   Nodes flagged `infrastructure` (vendor path, or `Symfony\`/`Doctrine\`/`Psr\`/`PHPUnit\`
   namespace) appear as boundary nodes but are not traversed through unless `--show-infra`.
   Target lookup is case-insensitive.

5. **`Output\{Html,Dot,Json}Renderer`** renders the slice to the `--out` file.

### Incremental cache (`Cache\IndexCache`)

Between runs, each file's contribution to the index (its `ClassInfo`/`MethodInfo` declarations
plus the `CallRecord`s extracted from it) is cached as `<baseDir>/index-<hash>/<sha1(path)>.json`,
keyed on the file's content `sha1`. On a rerun, unchanged files are served from cache and only
changed/new files are re-parsed and re-run through PHPStan (the dominant cost); if every file is
cached the PHPStan pass is skipped entirely. The cache dir hash also folds in the
`--include-vendor`/`--include-tests` flags and an `IndexCache::VERSION` constant — **bump
`VERSION` whenever the cached shape or the extraction logic changes**, or stale entries will be
reused.

`<baseDir>` resolves in this order: `--cache-dir` option → `$PHP_CALL_GRAPH_CACHE_DIR` env →
`sys_get_temp_dir()/php-call-graph`. **In Docker this matters:** `docker compose run --rm`
destroys the container (and its `/tmp`) every run, so `compose.yml` mounts a named
`callgraph-cache` volume at `/cache` and sets `PHP_CALL_GRAPH_CACHE_DIR=/cache` to keep the cache
alive across runs. The project being analyzed is mounted read-only (`/project:ro`), so the cache
deliberately lives outside it. The actual cache dir is printed as a progress message each run.

Correctness caveat (accepted trade-off): declarations are a pure function of a file's bytes, but
call records depend on PHPStan's cross-file type inference. If file Y changes a return type, a
cached caller in file X keeps stale edges until X itself changes. Use `--no-cache` to force a
full, correct rebuild.

### Conventions and gotchas

- **Node ids**: `Fully\Qualified\Class::method` for methods; `funcName()` for free functions.
  See `Support\PhpName` (`methodId`/`functionId`/`typeToString`/`isBuiltin`) — reuse it rather
  than formatting ids by hand.
- **Real edges vs. visual chains**: every `GraphEdge`'s `from` is the *lexical* enclosing method
  (correct for reachability/BFS). A fluent chain `a()->b()->c()` would otherwise fork all calls
  off the enclosing method, so `MethodCallRule::visualPredecessor` records a `visualFrom` on each
  chained call pointing at the *preceding* call's callee. The renderer (`HtmlRenderer.php`,
  `linkMap` aggregation: `const s = byId.has(e.visualFrom) ? e.visualFrom : e.from`) draws the
  source from `visualFrom` when set, yielding a linear chain. `visualFrom` is purely cosmetic —
  slicing/traversal always uses `from`.
- **Interactive HTML is collapse-first**: the D3 page starts with only the target plus its direct
  neighbours; every node with hidden neighbours shows a dashed ring + `+N` badge and toggles its
  neighbours on click (`expanded` set + `computeVisible` fixpoint in `HtmlRenderer.php`). Adjacency
  (`adj`) is undirected and drives both expansion and hover-highlight. Call sites between the same
  visual pair are aggregated into one `linkMap` entry; a↔b pairs are detected there and drawn as
  two opposite-bowing quadratic arcs (`linkPath` `curve`) so bidirectional edges don't overlap.
  Hovering a node shows its full FQCN in `#tip` and dims all but its direct links.
- **PHPStan parser hack**: in direct `FileAnalyser` mode PHPStan leaves method bodies empty, so
  `PhpStanCallCollector::useRichParser` swaps in the `currentPhpVersionRichParser` service via
  reflection to get expression nodes. The collector also honors the target project's
  `phpstan.neon`/`phpstan.neon.dist` if present.
- **Dormant custom-AST path**: `ProjectIndexer::collectCalls`/`findCalls` and
  `Analysis\MethodScope` implement an alternative, hand-rolled call/type resolver (and are the
  only consumers of the `ProjectIndex::$services` container map, e.g. `$container->get(...)`
  resolution). `index()` does **not** call them — they are not part of the active pipeline. If
  you touch call extraction, confirm which path you mean.