<?php

declare(strict_types=1);

namespace PhpCallGraph\Analysis;

use Composer\InstalledVersions;
use PhpCallGraph\Cache\IndexCache;
use PhpCallGraph\Cache\MetadataCache;
use PhpCallGraph\PhpStan\CallRecord;
use PhpCallGraph\PhpStan\PhpStanCallCollector;
use PhpCallGraph\Support\PhpName;
use PhpCallGraph\Symfony\ProxyCallSites;
use PhpCallGraph\Symfony\ServiceLookup;
use PhpParser\Error;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\Parser;
use PhpParser\ParserFactory;

final class ProjectIndexer
{
    private const NAME_RESOLUTION = [
        'preserveOriginalNames' => true,
        'replaceNodes' => true,
    ];

    private ?IndexCache $pendingCache = null;

    public function __construct(private readonly bool $guardedBuild = false, private readonly int $workers = 1)
    {
    }

    public function __destruct()
    {
        $this->pendingCache?->finish();
    }

    public function commitState(): void
    {
        try {
            $this->pendingCache?->commit();
        } finally {
            $this->pendingCache?->finish();
            $this->pendingCache = null;
        }
    }

    /**
     * @param array<string, string> $containerMap
     * @param null|callable(string, array<string, mixed>): void $progress
     * @param ?array<string, string> $phpHashes
     * @param null|callable(): void $afterAnalysis
     */
    public function index(
        string $projectRoot,
        bool $includeVendor,
        array $containerMap,
        ?callable $progress = null,
        bool $includeTests = false,
        bool $useCache = true,
        ?string $cacheDir = null,
        int $vendorDepth = 1,
        ?string $vendorDir = null,
        ?string $target = null,
        ?ComposerVendors $vendors = null,
        ?ProjectFiles $projectFiles = null,
        ?array $phpHashes = null,
        ?callable $afterAnalysis = null,
    ): ProjectIndex {
        $this->pendingCache?->finish();
        $this->pendingCache = null;
        $services = $containerMap;
        ksort($containerMap);
        $options = ($includeVendor ? 'v' : '') . ($includeTests ? 't' : '');
        $cache = new IndexCache(
            $projectRoot,
            $useCache,
            $options . ':project',
            $cacheDir,
        );
        $legacy = new IndexCache($projectRoot, $useCache, $options . ':' . sha1(serialize($containerMap)), $cacheDir);
        $serviceReferences = [];
        foreach ($containerMap as $id => $class) {
            $serviceReferences[ServiceLookup::referenceKey((string) $id)] = $class;
        }
        ksort($serviceReferences);

        $vendors ??= new ComposerVendors($projectRoot, $includeTests, $vendorDir, new MetadataCache($useCache, $cacheDir));
        $files = ($projectFiles ?? ProjectFiles::discover($projectRoot, $includeTests, $vendors->excludedPaths()))->php;
        $progress?->__invoke('message', ['message' => sprintf('Discovered %d PHP files', count($files))]);
        $cache->start($files, $legacy, $serviceReferences);

        if ($useCache && !$cache->enabled()) {
            $progress?->__invoke('message', ['message' => 'Analysis cache unavailable; analyzing without cache']);
        }
        $gcWasEnabled = gc_enabled();

        try {
            return $this->build($projectRoot, $includeVendor, $containerMap, $services, $progress, $vendorDepth, $vendorDir, $target, $vendors, $files, $phpHashes, $afterAnalysis, $cache, $serviceReferences);
        } catch (\PDOException|\JsonException $error) {
            if (!$cache->enabled()) {
                throw $error;
            }
            $cache->finish();
            $this->pendingCache = null;

            if ($gcWasEnabled && !gc_enabled()) {
                gc_enable();
            }
            $progress?->__invoke('message', ['message' => 'Could not use analysis cache: ' . $error->getMessage()]);

            return $this->build($projectRoot, $includeVendor, $containerMap, $services, $progress, $vendorDepth, $vendorDir, $target, $vendors, $files, $phpHashes, $afterAnalysis, new IndexCache($projectRoot, false), []);
        } finally {
            if ($this->pendingCache !== $cache) {
                $cache->finish();
            }
        }
    }

    private function build(
        string $projectRoot,
        bool $includeVendor,
        array $containerMap,
        array $services,
        ?callable $progress,
        int $vendorDepth,
        ?string $vendorDir,
        ?string $target,
        ComposerVendors $vendors,
        array $files,
        ?array $phpHashes,
        ?callable $afterAnalysis,
        IndexCache $cache,
        array $serviceReferences,
    ): ProjectIndex {
        $index = new ProjectIndex($services, $cache);
        $parser = (new ParserFactory())->createForHostVersion();
        $useCache = $cache->enabled();
        $configFiles = $useCache ? PhpStanCallCollector::analysisInputs($projectRoot) : [];
        $inputs = $useCache ? [
            'PHP or PHPStan version' => [PHP_VERSION, InstalledVersions::getReference('phpstan/phpstan')],
            'PHPStan configuration' => $this->inputHashes($configFiles),
            'root Composer inputs' => $this->inputHashes($vendors->rootAnalysisInputs()),
        ] : [];
        $environment = hash('sha256', serialize($inputs));
        $previousState = $cache->state();
        $previousFiles = $previousState['files'] ?? [];
        $deleted = array_diff_key($previousFiles, array_fill_keys($files, true));
        $changed = array_fill_keys(array_keys($deleted), true);
        $legacyServices = $useCache && !isset($previousState['services']) ? $cache->legacyServices() : null;
        $previousServices = $previousState['services'] ?? $legacyServices ?? $serviceReferences;
        $serviceChanges = self::changedKeys($previousServices, $serviceReferences);
        $rebuildReason = null;

        if (isset($previousState['inputs'])) {
            $changedInputs = self::changedKeys($previousState['inputs'], $inputs);
            $reason = [];
            foreach ($changedInputs as $input) {
                if ($input === 'PHP or PHPStan version') {
                    $reason[] = $input;
                    continue;
                }
                $paths = self::changedKeys($previousState['inputs'][$input] ?? [], $inputs[$input] ?? []);
                $visiblePaths = array_slice($paths, 0, 5);
                $suffix = count($paths) > count($visiblePaths) ? sprintf(', +%d more', count($paths) - count($visiblePaths)) : '';
                $reason[] = $input . ' (' . implode(', ', $visiblePaths) . $suffix . ')';
            }
            $rebuildReason = $reason === [] ? null : implode(', ', $reason);
        } elseif ($previousState !== null) {
            $oldEnvironment = $this->legacyEnvironmentFingerprint($configFiles, $vendors, $vendorDir);
            $rebuildReason = $oldEnvironment === $previousState['environment'] ? null : 'legacy analysis environment changed';
        } elseif ($cache->hasDeletedLegacyEntries()) {
            $rebuildReason = 'legacy cache contains deleted sources without dependency information';
        }
        $state = [];
        $declarations = [];
        $ready = [];
        $dirty = [];
        $cached = [];
        $references = [];
        $backfilled = [];
        $jobs = [];

        $entries = $cache->declarations();
        $progress?->__invoke('start', ['phase' => 'Pass 1/2: declarations', 'total' => count($files)]);
        foreach ($files as $file) {
            $previous = $previousFiles[$file] ?? null;
            $hash = $useCache ? ($phpHashes[$file] ?? $cache->hash($file)) : '';
            $generation = $previous['generation'] ?? null;

            while ($entries->valid() && strcmp($entries->current()['path'], $file) < 0) {
                $entries->next();
            }
            $row = $entries->current();
            $entry = null;

            if ($row !== null && $row['path'] === $file && $row['hash'] === $hash && $row['generation'] === $generation
                && ($previousState === null || ($previous['hash'] ?? null) === $hash)) {
                $entry = $cache->restore($row);
            }

            if ($entry !== null) {
                $this->restoreDeclarations($index, $entry);
                $declarations[$file] = ['classes' => $entry['classes'], 'methods' => $entry['methods']];
                $jobs[$file] = [$entry['callCount'], $entry['seeds']];
                $ready[$file] = $cached[$file] = true;
                $state[$file] = ['hash' => $hash, 'symbols' => $previous['symbols'] ?? null, 'generation' => $generation];

                if ($legacyServices !== null && $rebuildReason === null) {
                    $serviceKeys = $this->legacyServiceReferences($parser, $file);

                    if ($serviceKeys === null) {
                        $dirty[$file] = true;
                    } elseif ($serviceKeys !== []) {
                        $backfilled[$file] = $serviceKeys;
                    }
                }

                if ($entry['proxyFacts'] !== null) {
                    $index->proxyFacts[$file] = $entry['proxyFacts'];
                }

                $progress?->__invoke('advance', ['file' => $file]);
                continue;
            }

            $symbols = null;
            $fileSymbols = $useCache ? new FileSymbols(options: self::NAME_RESOLUTION) : null;
            $stmts = $this->parseFile($parser, $file, $fileSymbols);

            if ($stmts !== null) {
                $declared = $this->collectDeclarations($index, $stmts, $file, $projectRoot);
                $ready[$file] = true;
                $dirty[$file] = true;

                if ($useCache) {
                    $declarations[$file] = $declared;
                    $symbols = $fileSymbols->declarations();
                    $references[$file] = $fileSymbols->references();
                }
            } elseif ($this->guardedBuild) {
                throw new \RuntimeException(sprintf('Could not parse %s', $file));
            } else {
                $progress?->__invoke('message', ['message' => sprintf('Could not parse %s', $file)]);
            }

            if ($useCache && ($previousState === null || ($previous['hash'] ?? null) !== $hash)) {
                $changed[$file] = true;
                if ($previousState === null && $legacyServices !== null) {
                    $rebuildReason ??= 'legacy cache has changed sources without a dependency snapshot';
                }
            }
            $state[$file] = ['hash' => $hash, 'symbols' => $symbols, 'generation' => ''];
            unset($stmts, $declared, $fileSymbols);
            $progress?->__invoke('advance', ['file' => $file]);
        }
        unset($entries, $row, $entry);
        $progress?->__invoke('finish', ['phase' => 'Pass 1/2: declarations']);

        if ($rebuildReason !== null) {
            $dirty += $ready;
            $progress?->__invoke('message', ['message' => 'Cache invalidation: ' . $rebuildReason . ' (all project files)']);
        } else {
            if ($serviceChanges !== []) {
                $serviceUsers = $cache->symbolUsers($serviceChanges, includeUnknown: false);
                foreach ($backfilled as $file => $serviceKeys) {
                    if (array_intersect($serviceKeys, $serviceChanges) !== []) {
                        $serviceUsers[$file] = true;
                    }
                }
                foreach ($references as $file => $fileReferences) {
                    if (array_intersect(explode("\n", $fileReferences), $serviceChanges) !== []) {
                        $serviceUsers[$file] = true;
                    }
                }
                $progress?->__invoke('message', ['message' => sprintf('Cache invalidation: %d Symfony service IDs changed, %d referencing files plus dependents', count($serviceChanges), count($serviceUsers))]);
            }

            $symbols = $this->changedSymbols($changed, $previousFiles, $state);
            $changed += $symbols === null ? $cached : $cache->symbolUsers($symbols);
            $dirty += $cache->dependentFiles(array_keys($changed + ($serviceUsers ?? [])));
        }

        if ($legacyServices !== null) {
            $progress?->__invoke('message', ['message' => sprintf('Analysis cache migration: %d cached files with literal Symfony service references', count($backfilled))]);
        } elseif ($useCache && $previousState === null && $cached === []) {
            $progress?->__invoke('message', ['message' => 'Analysis cache miss: no project snapshot']);
        }
        $toAnalyze = array_keys(array_intersect_key($ready, $dirty));
        $declarations = array_intersect_key($declarations, $dirty);
        $cacheHits = count($cached) - count(array_intersect_key($cached, $dirty));
        $jobs = array_diff_key($jobs, $dirty);
        unset($cached, $ready, $dirty);

        if ($useCache) {
            $progress?->__invoke('message', ['message' => sprintf('Cache dir: %s', $cache->directory())]);
            $progress?->__invoke('message', ['message' => sprintf('Cache: %d/%d files reused, %d to (re)analyze', $cacheHits, count($files), count($toAnalyze))]);
        }

        $recordsByFile = [];
        $completed = [];
        $dependencies = [];

        if ($toAnalyze !== []) {
            foreach ($declarations as $declaration) {
                foreach ($declaration['classes'] as $class) {
                    $class->ancestors = [];
                }
            }
            $cache->disconnect();
            $collector = new PhpStanCallCollector($cache->baseDirectory());
            $result = $collector->collect($projectRoot, $files, $toAnalyze, $this->propertyTypes($index), $progress, $containerMap, workers: $this->workers);
            $index->addAncestry($result['ancestry']);
            foreach ($result['calls'] as $record) {
                $recordsByFile[$record->file][] = $record;
            }
            foreach ($recordsByFile as $file => $records) {
                $classes = [];
                foreach ($records as $record) {
                    if ($record->calleeMethod !== '') {
                        $classes[$record->calleeClass] = true;
                    }
                }
                $jobs[$file] = [count($records), array_keys($classes)];
            }

            if ($useCache) {
                $generation = bin2hex(random_bytes(12));
                $completed = $result['completed'];
                $dependencies = $result['dependencies'];
                foreach ($toAnalyze as $file) {
                    $state[$file]['generation'] = '';
                }
                foreach ($completed as $file) {
                    if (!array_key_exists($file, $references)) {
                        $fileSymbols = new FileSymbols(options: self::NAME_RESOLUTION);

                        if ($this->parseFile($parser, $file, $fileSymbols) !== null) {
                            $state[$file]['symbols'] = $fileSymbols->declarations();
                            $references[$file] = $fileSymbols->references();
                        }
                    }
                    $state[$file]['generation'] = $generation;
                }
            }
            unset($result, $records);
        } elseif ($cacheHits === count($files)) {
            $progress?->__invoke('message', ['message' => 'All files served from cache; skipping PHPStan pass']);
        }

        $afterAnalysis?->__invoke();

        // Preserve the sorted source order after incremental analysis appends fresh records.
        ksort($jobs, SORT_STRING);
        $jobs = array_filter($jobs, static fn (array $job): bool => $job[0] !== 0);
        $resolvedWrites = [];
        $vendorScopes = [];
        $deep = $includeVendor && $vendorDepth > 1;
        $shallow = $includeVendor && $vendorDepth === 1 && $vendors->targetScopes() !== [];
        $thisCalls = new ThisCallSites($parser, new MetadataCache($useCache, $cache->baseDirectory()), $state);
        $composerScopes = [];

        if ($useCache && $shallow) {
            foreach ($vendors->targetScopes() as $scope) {
                $composerScopes[$scope] = hash('sha256', serialize($this->inputHashes($vendors->scopeInputs($scope))));
            }
            ksort($composerScopes);

            if (isset($previousState['composerScopes']) && $previousState['composerScopes'] !== []) {
                foreach (self::changedKeys($previousState['composerScopes'], $composerScopes) as $scope) {
                    $progress?->__invoke('message', ['message' => 'Composer inputs changed for call resolution: ' . $scope]);
                }
            }
        }

        if ($includeVendor && $vendorDepth > 0) {
            $vendorCache = new IndexCache($projectRoot, $useCache, 'vendor-declarations', $cache->baseDirectory());
            $vendorCache->start();

            try {
                $vendorCache->begin();

                if ($shallow) {
                    $dispatch = $useCache ? $this->dispatchFingerprint($environment, $index->classes, $index->methods, $thisCalls) : null;
                    $this->indexVendorLeaves($index, $parser, $vendors, $vendorCache, $projectRoot, $files, $jobs, $recordsByFile, $target, $progress, $dispatch, $state, $composerScopes, $thisCalls, $resolvedWrites);
                } else {
                    $frontier = [];

                    if ($deep) {
                        foreach ($jobs as $file => $_) {
                            $records = $recordsByFile[$file] ?? $cache->calls($file, $state[$file]['hash'], $state[$file]['generation']);
                            array_push($frontier, ...$records);
                        }
                    }
                    $vendorScopes = $this->hydrateVendors($index, $parser, $vendors, $vendorCache, $projectRoot, $files, $frontier, $vendorDepth, $target, $progress, seeds: $jobs);

                    if ($deep) {
                        $recordsByFile = [];
                        $jobs = [];
                        foreach ($frontier as $record) {
                            $recordsByFile[$record->file][] = $record;
                        }
                        foreach ($recordsByFile as $file => $records) {
                            $jobs[$file] = [count($records), []];
                        }
                        unset($frontier, $records);
                    }
                }
                $vendorCache->commit();
            } finally {
                $vendorCache->finish();
            }
        }

        if (!$shallow) {
            $dispatch = $useCache && !$deep
                ? $this->dispatchFingerprint(serialize([$environment, $vendorScopes]), $index->classes, $index->methods, $thisCalls)
                : null;
            $this->applyPhpStanCalls($index, $jobs, $recordsByFile, $progress, $vendors, $vendorScopes, $vendorDepth === 1, [], $dispatch, $state, 'project', $thisCalls, $resolvedWrites);
        }

        if ($useCache) {
            $progress?->__invoke('message', ['message' => sprintf('Raw PHPStan cache: %d files loaded', $cache->loadedCalls())]);
            $snapshot = ['environment' => $environment, 'files' => $state, 'inputs' => $inputs, 'services' => $serviceReferences, 'composerScopes' => $composerScopes];
            $stateChanged = $previousState !== $snapshot;

            if ($stateChanged || $completed !== [] || $resolvedWrites !== []) {
                $cache->begin();
                foreach ($deleted as $file => $_) {
                    $cache->forget($file);
                }
                foreach ($completed as $file) {
                    $declaration = $declarations[$file];
                    $facts = $index->proxyFacts[$file] ?? null;
                    $cache->put(
                        $file, $state[$file]['hash'], $declaration['classes'], $declaration['methods'],
                        $recordsByFile[$file] ?? [], is_string($facts) ? $facts : null,
                        $dependencies[$file], $state[$file]['generation'], $references[$file] ?? null,
                    );
                }
                foreach ($backfilled as $file => $serviceKeys) {
                    $cache->addReferences($file, $serviceKeys);
                }
                foreach ($resolvedWrites as $scope => [$fingerprint, $rows]) {
                    $cache->putResolvedCalls($scope, $fingerprint, $rows);
                }

                if ($stateChanged) {
                    $cache->putState($snapshot);
                }

                if ($this->guardedBuild) {
                    $this->pendingCache = $cache;
                } else {
                    $cache->commit();
                }
            }
        }

        return $index;
    }

    /**
     * Order matters because visual callers use the first matching implementation.
     * @param array<string, ClassInfo> $classes
     * @param array<string, MethodInfo> $methods
     */
    private function dispatchFingerprint(string $seed, array $classes, array $methods, ?ThisCallSites $thisCalls = null): string
    {
        $hash = hash_init('sha256');
        hash_update($hash, serialize([1, $seed]));
        $overrideFlags = [];
        foreach ($classes as $class) {
            $localMethods = [];
            foreach ($class->methods as $name => $method) {
                $localMethods[$name] = [$method->id, $method->abstract];
            }
            hash_update($hash, serialize([$class->name, $class->parent, $class->abstractContract, $class->interfaces, $class->ancestors, $localMethods]));

            if ($thisCalls !== null && $class->methods !== []) {
                $ancestors = [];
                $parent = $class->parent;
                while (isset($classes[$parent]) && !isset($ancestors[$parent])) {
                    $base = $classes[$parent];
                    $ancestors[$parent] = true;

                    if (!$base->abstractContract) {
                        foreach (array_intersect_key($base->methods, $localMethods) as $method) {
                            $overrideFlags[$method->id] ??= $thisCalls->canOverride($method);
                        }
                    }
                    $parent = $base->parent;
                }
            }
        }
        foreach ($methods as $method) {
            hash_update($hash, serialize([$method->id, $method->paramTypes, $method->minArgs, $method->variadic, $method->vendor ? $method->file : null]));
        }
        // The cached declaration format omits visibility and final modifiers.
        hash_update($hash, serialize($overrideFlags));

        return hash_final($hash);
    }

    /** @param list<string> $files @return array<string, ?string> */
    private function inputHashes(array $files): array
    {
        $files = array_unique($files);
        sort($files, SORT_STRING);
        $hashes = [];

        foreach ($files as $file) {
            clearstatcache(true, $file);
            $hashes[$file] = is_file($file) ? (hash_file('sha256', $file) ?: null) : null;
        }

        return $hashes;
    }

    private function legacyEnvironmentFingerprint(array $configFiles, ComposerVendors $vendors, ?string $vendorDir): string
    {
        $fingerprint = hash_init('sha256');
        hash_update($fingerprint, serialize([PHP_VERSION, InstalledVersions::getReference('phpstan/phpstan'), $vendorDir]));
        foreach ($this->inputHashes([...$vendors->analysisInputs(), ...$configFiles]) as $file => $hash) {
            hash_update($fingerprint, serialize([$file, $hash]));
        }

        return hash_final($fingerprint);
    }

    /** @return list<string> */
    private static function changedKeys(array $before, array $after): array
    {
        $changed = array_diff_key($before, $after);
        foreach ($after as $key => $value) {
            if (!array_key_exists($key, $before) || $before[$key] !== $value) {
                $changed[$key] = $value;
            }
        }

        return array_keys($changed);
    }

    /** @return ?list<string> */
    private function legacyServiceReferences(Parser $parser, string $file): ?array
    {
        $source = @file_get_contents($file);

        if ($source === false) {
            return null;
        }

        if (stripos($source, 'get') === false) {
            return [];
        }

        try {
            $stmts = $parser->parse($source);
        } catch (Error) {
            return null;
        }

        $references = [];
        foreach ((new NodeFinder())->findInstanceOf($stmts ?? [], Expr\MethodCall::class) as $call) {
            $reference = FileSymbols::serviceReference($call);

            if ($reference !== null) {
                $references[$reference] = true;
            }
        }

        return array_keys($references);
    }

    /** @return ?list<string> Null when a legacy snapshot lacks symbol fingerprints. */
    private function changedSymbols(array $changed, array $previous, array $current): ?array
    {
        $symbols = [];
        foreach ($changed as $file => $_) {
            $before = isset($previous[$file]) ? $previous[$file]['symbols'] : [];
            $after = $current[$file]['symbols'] ?? [];

            if (!is_array($before)) {
                return null;
            }

            foreach ([...array_diff($before, $after), ...array_diff($after, $before)] as $symbol) {
                $symbols[strstr($symbol, '::', true)] = true;
            }
        }

        return array_map(strval(...), array_keys($symbols));
    }

    /**
     * @param list<string> $files
     * @param array<string, array{int, list<string>}> $jobs
     * @param array<string, list<CallRecord>> $recordsByFile
     * @param null|callable(string, array<string, mixed>): void $progress
     */
    private function indexVendorLeaves(ProjectIndex $index, Parser $parser, ComposerVendors $vendors, IndexCache $vendorCache, string $projectRoot, array $files, array $jobs, array $recordsByFile, ?string $target, ?callable $progress, ?string $dispatch, array $state, array $composerScopes, ThisCallSites $thisCalls, array &$writes): void
    {
        $groups = [];
        $variants = [];
        $hashes = [];

        foreach ($jobs as $file => $job) {
            $groups[$vendors->scope($file) ?? ''][$file] = $job;
        }

        $vendorTarget = $target === null ? null : substr($target, 0, strrpos($target, '@') ?: strlen($target));

        if ($vendorTarget !== null && !isset($index->methods[$vendorTarget]) && str_contains($vendorTarget, '::')) {
            foreach ($vendors->targetScopes() as $scope) {
                $groups[$scope] ??= [];
            }
        }

        $progress?->__invoke('message', ['message' => sprintf('Resolving calls in %d Composer scopes', count($groups))]);
        foreach ($groups as $scope => $group) {
            // The project MethodInfo objects stay shared so calls append to the same graph.
            $scoped = clone $index;
            $frontier = [];
            $bindings = $this->hydrateVendors($scoped, $parser, $vendors, $vendorCache, $projectRoot, $files, $frontier, 1, $scope === '' ? null : $vendorTarget, $progress, $scope, $group);
            $aliases = [];

            $classes = array_diff_key($scoped->classes, $index->classes);
            $methods = [];
            foreach ($classes as $class) {
                $hash = $hashes[$class->file] ??= hash_file('sha256', $class->file);

                if ($hash === false) {
                    throw new \RuntimeException(sprintf('Could not hash Composer source %s.', $class->file));
                }

                $variants[$class->name][$hash] ??= $class;
                foreach ($class->methods as $method) {
                    $aliases[$method->id] = $method->id . '@' . $hash;
                    $methods[$method->id] = $method;
                }
            }

            if ($classes !== []) {
                $index->vendorDispatch[$scope] = [$classes, $aliases];
            }

            $fingerprint = $dispatch === null ? null : $this->dispatchFingerprint(
                serialize([$dispatch, $bindings, $aliases, $composerScopes[$scope] ?? null]),
                $classes,
                $methods,
            );
            $this->applyPhpStanCalls($scoped, $group, $recordsByFile, $progress, $vendors, $bindings, true, $aliases, $fingerprint, $state, 'installation:' . $scope, $thisCalls, $writes);
        }

        $uniqueIds = [];
        foreach ($variants as $copies) {
            foreach ($copies as $hash => $class) {
                if (count($copies) === 1) {
                    $index->addClass($class);
                }

                foreach ($class->methods as $method) {
                    $variantId = $method->id . '@' . $hash;

                    if (count($copies) === 1) {
                        $index->addMethod($method);
                        $uniqueIds[$variantId] = $method->id;
                    } else {
                        $index->addMethod(new MethodInfo(
                            $variantId, $method->className, $method->name, $method->file, $method->line,
                            $method->infrastructure, $method->returnType, $method->abstract, true,
                        ));
                    }
                }
            }
        }

        foreach ($index->methods as $method) {
            foreach ($method->calls as $key => $call) {
                $callee = $uniqueIds[$call->callee] ?? $call->callee;
                $visualFrom = $uniqueIds[$call->visualFrom] ?? $call->visualFrom;

                if ($callee !== $call->callee || $visualFrom !== $call->visualFrom) {
                    $method->calls[$key] = new CallSite($call->caller, $callee, $call->label, $call->file, $call->line, $call->resolved, $visualFrom);
                }
            }
        }
    }

    /**
     * @param list<string> $projectFiles
     * @param list<CallRecord> $records
     * @param null|callable(string, array<string, mixed>): void $progress
     * @return array<string, string> Installed scope per hydrated file
     */
    private function hydrateVendors(ProjectIndex $index, Parser $parser, ComposerVendors $vendors, IndexCache $vendorCache, string $projectRoot, array $projectFiles, array &$records, int $depth, ?string $target, ?callable $progress, ?string $targetScope = null, array $seeds = []): array
    {
        $seen = [];
        $vendorScopes = [];
        $loaded = [];
        $analyzed = [];
        $byCaller = [];
        $frontier = $records;

        // A vendor target consumes the first vendor step, even with no project callers.
        if ($target !== null && !isset($index->methods[$target]) && str_contains($target, '::')) {
            [$class, $method] = explode('::', $target, 2);
            foreach ($targetScope === null ? $vendors->targetScopes() : [$targetScope] as $scope) {
                $this->loadVendorClass($index, $parser, $vendors, $vendorCache, $projectRoot, $scope, $class, $depth, $seen, $loaded, $vendorScopes);
            }

            if (($methodInfo = $index->classes[$class]->methods[strtolower($method)] ?? null)?->vendor) {
                $frontier[] = new CallRecord($methodInfo->id, $class, $method, '', $methodInfo->file, 0, static: true);
            }
        }

        if ($depth === 1) {
            foreach ($seeds as $file => [, $classes]) {
                $scope = $targetScope === '' ? null : ($targetScope ?? $vendors->scope($file));

                if ($scope === null) {
                    continue;
                }

                foreach ($classes as $class) {
                    $this->loadVendorClass($index, $parser, $vendors, $vendorCache, $projectRoot, $scope, $class, $depth, $seen, $loaded, $vendorScopes);
                }
            }

            return $vendorScopes;
        }

        for ($level = 1; $level <= $depth && $frontier !== []; ++$level) {
            foreach ($frontier as $record) {
                $scope = $targetScope === '' ? null : ($targetScope ?? $vendorScopes[$record->file] ?? $vendors->scope($record->file));

                if ($scope !== null && $record->calleeMethod !== '') {
                    $this->loadVendorClass($index, $parser, $vendors, $vendorCache, $projectRoot, $scope, $record->calleeClass, $depth, $seen, $loaded, $vendorScopes);
                }
            }

            if ($level === $depth) {
                break;
            }

            $reached = [];
            $toAnalyze = [];
            foreach ($frontier as $record) {
                $scope = $vendorScopes[$record->file] ?? $vendors->scope($record->file);

                if ($scope === null || $record->calleeMethod === '') {
                    continue;
                }

                $ids = $record->static
                    ? array_filter([$index->resolveDirectMethod($record->calleeClass, $record->calleeMethod)])
                    : $index->resolveMethods($record->calleeClass, $record->calleeMethod);
                foreach ($ids as $id) {
                    $method = $index->methods[$id];

                    if (!$method->vendor || isset($reached[$id]) || !$this->matchesVendor($method, $vendors, $scope, $vendorScopes)) {
                        continue;
                    }

                    $reached[$id] = true;

                    if (!isset($analyzed[$method->file])) {
                        $toAnalyze[$method->file] = true;
                    }
                }
            }

            if ($toAnalyze !== []) {
                $index->fileCache?->disconnect();
                $vendorCache->commit();
                $vendorCache->disconnect();
                $result = (new PhpStanCallCollector($vendorCache->baseDirectory()))->collect(
                    $projectRoot,
                    array_merge($projectFiles, array_keys($vendorScopes)),
                    array_keys($toAnalyze),
                    $this->propertyTypes($index),
                    $progress,
                    $index->services,
                    workers: $this->workers,
                );
                $vendorCache->begin();
                $analyzed += $toAnalyze;
                $index->addAncestry($result['ancestry']);
                foreach ($result['calls'] as $record) {
                    $byCaller[$record->caller][] = $record;
                }
            }

            $frontier = [];
            foreach (array_keys($reached) as $id) {
                foreach ($byCaller[$id] ?? [] as $record) {
                    $frontier[] = $record;
                    $records[] = $record;
                }
                unset($byCaller[$id]);
            }
        }

        return $vendorScopes;
    }

    /**
     * @param array<string, array<string, true>> $seen
     * @param array<string, true> $loaded
     * @param array<string, string> $vendorScopes
     */
    private function loadVendorClass(ProjectIndex $index, Parser $parser, ComposerVendors $vendors, IndexCache $vendorCache, string $projectRoot, string $scope, string $class, int $depth, array &$seen, array &$loaded, array &$vendorScopes): void
    {
        while (!isset($seen[$scope][$class])) {
            $seen[$scope][$class] = true;
            $path = $vendors->classFile($class, $scope);

            if ($path !== null && !isset($loaded[$path])) {
                $loaded[$path] = true;
                foreach ($this->vendorClasses($parser, $vendorCache, $path, $projectRoot) as $info) {
                    $existing = $index->classes[$info->name] ?? null;

                    // shortcut: byte-identical declaration copies are interchangeable at depth one. Analyzing bodies needs installation-specific IDs.
                    if ($existing === null) {
                        $index->addClass($info);
                        foreach ($info->methods as $method) {
                            $index->addMethod($method);
                        }
                        $vendorScopes[$path] = $scope;
                    } elseif ($existing->file !== $path && ($depth > 1 || !$vendors->sameSource($existing->file, $path))) {
                        $this->vendorConflict($info->name, $existing->file, $path);
                    }
                }
            }

            if ($path !== null && $depth > 1 && isset($vendorScopes[$path]) && $vendorScopes[$path] !== $scope) {
                $this->vendorConflict($class, $vendorScopes[$path], $scope);
            }

            $class = $index->classes[$class]->parent ?? null;

            if ($class === null) {
                break;
            }
        }
    }

    /** @param array{classes: list<ClassInfo>, methods: list<MethodInfo>} $entry */
    private function restoreDeclarations(ProjectIndex $index, array $entry): void
    {
        foreach ($entry['classes'] as $class) {
            $index->addClass($class);
        }
        foreach ($entry['methods'] as $method) {
            $index->addMethod($method);
        }
    }

    /** @return list<ClassInfo> */
    private function vendorClasses(Parser $parser, IndexCache $cache, string $path, string $projectRoot): array
    {
        $hash = $cache->enabled() ? $cache->hash($path) : '';
        $entry = $cache->get($path, $hash);
        $candidate = new ProjectIndex();

        if ($entry !== null) {
            $this->restoreDeclarations($candidate, $entry);

            return $entry['classes'];
        }

        $stmts = $this->parseFile($parser, $path);

        if ($stmts === null) {
            return [];
        }

        $entry = $this->collectDeclarations($candidate, $stmts, $path, $projectRoot, vendor: true);
        $cache->put($path, $hash, $entry['classes'], $entry['methods'], []);

        return $entry['classes'];
    }

    private function vendorConflict(string $class, string $first, string $second): never
    {
        throw new \RuntimeException(sprintf('Ambiguous Composer class %s in %s and %s. Select one installation with --vendor-dir or use --project for one application.', $class, $first, $second));
    }

    /** @param array<string, string> $scopes */
    private function matchesVendor(MethodInfo $method, ComposerVendors $vendors, ?string $scope, array $scopes, bool $shareIdentical = false): bool
    {
        if ($scope === null || $method->className === null) {
            return false;
        }

        if (($scopes[$method->file] ?? null) === $scope) {
            return true;
        }

        $path = $vendors->classFile($method->className, $scope);

        return $path !== null && ($path === $method->file || ($shareIdentical && $vendors->sameSource($path, $method->file)));
    }

    /** @return array<string, array<string, string>> */
    private function propertyTypes(ProjectIndex $index): array
    {
        $types = [];
        foreach ($index->classes as $name => $class) {
            if ($class->properties !== []) {
                $types[$name] = $class->properties;
            }
        }

        return $types;
    }

    /**
     * @param array<string, array{int, list<string>}> $jobs
     * @param array<string, list<CallRecord>> $recordsByFile
     * @param null|callable(string, array<string, mixed>): void $progress
     * @param array<string, string> $vendorScopes
     * @param array<string, string> $vendorAliases
     */
    private function applyPhpStanCalls(
        ProjectIndex $index,
        array $jobs,
        array $recordsByFile,
        ?callable $progress,
        ComposerVendors $vendors,
        array $vendorScopes,
        bool $shareIdentical,
        array $vendorAliases,
        ?string $fingerprint,
        array $state,
        string $scope,
        ThisCallSites $thisCalls,
        array &$writes,
    ): void {
        $cache = $index->fileCache;
        $previous = $fingerprint === null ? [] : $cache->resolvedCalls($scope, $fingerprint);
        $methodResolutionCache = [];
        $visualResolutionCache = [];
        $thisTargets = [];
        $updated = [];
        $reused = 0;
        $total = array_sum(array_column($jobs, 0));
        $progress?->__invoke('start', ['phase' => 'Resolving PHPStan calls', 'total' => $total]);
        foreach ($jobs as $file => [$count]) {
            $generation = $state[$file]['generation'] ?? null;
            $version = $generation ?? (isset($state[$file]) ? 'legacy:' . $state[$file]['hash'] : null);
            $entry = $previous[$file] ?? null;
            $rows = null;

            if ($version !== null && $version !== '' && $entry !== null && $entry['generation'] === $version && hash('xxh128', $entry['payload']) === $entry['checksum']) {
                $rows = json_decode($entry['payload'], true);
            }

            if (is_array($rows)) {
                ++$reused;
                $progress?->__invoke('advance', ['count' => $count]);
            } else {
                $records = $recordsByFile[$file] ?? $cache->calls($file, $state[$file]['hash'], $generation);
                $rows = [];

                foreach ($this->resolveCallRows($index, $records, $progress, $vendors, $vendorScopes, $shareIdentical, $vendorAliases, $methodResolutionCache, $visualResolutionCache, $thisCalls, $thisTargets) as [$offset, $callee, $visualFrom]) {
                    $record = $records[$offset];
                    $rows[] = [$record->caller, $callee, $record->label, $record->line, $visualFrom];
                }

                if ($fingerprint !== null && $version !== null && $version !== '') {
                    $updated[$file] = [$generation, $rows];
                }
            }

            foreach ($rows as [$caller, $callee, $label, $line, $visualFrom]) {
                $index->methods[$caller]->calls[] = new CallSite($caller, $callee, $label, $file, $line, true, $visualFrom);
            }
        }
        $progress?->__invoke('finish', ['phase' => 'Resolving PHPStan calls']);

        if ($updated !== []) {
            $writes[$scope] = [$fingerprint, $updated];
        }

        if ($fingerprint !== null && $jobs !== []) {
            $progress?->__invoke('message', ['message' => sprintf('Resolved calls cache: %d/%d files reused', $reused, count($jobs))]);
        }
    }

    /**
     * @param list<CallRecord> $records
     * @param array<string, list<string>> $methodResolutionCache
     * @param array<string, string|null> $visualResolutionCache
     * @param array<string, list<string>> $thisTargets
     * @return \Generator<array{int, string, ?string}>
     */
    private function resolveCallRows(ProjectIndex $index, array $records, ?callable $progress, ComposerVendors $vendors, array $vendorScopes, bool $shareIdentical, array $vendorAliases, array &$methodResolutionCache, array &$visualResolutionCache, ThisCallSites $thisCalls, array &$thisTargets): \Generator
    {
        foreach ($records as $offset => $record) {
            if (!isset($index->methods[$record->caller])) {
                $progress?->__invoke('advance');
                continue;
            }

            if ($record->calleeMethod === '') {
                $callee = PhpName::functionId($record->calleeClass);
                if (!isset($index->methods[$callee])) {
                    $progress?->__invoke('advance');
                    continue;
                }

                yield [$offset, $callee, null];
                $progress?->__invoke('advance');
                continue;
            }

            $resolutionKey = ($record->static ? 'static ' : '') . $record->calleeClass . '::' . strtolower($record->calleeMethod);
            $callees = $methodResolutionCache[$resolutionKey] ??= ($record->static
                ? array_filter([$index->resolveDirectMethod($record->calleeClass, $record->calleeMethod)])
                : $index->resolveMethods($record->calleeClass, $record->calleeMethod));
            $caller = $index->methods[$record->caller];

            if (!$record->static && $caller->className === $record->calleeClass && count($callees) === 1) {
                $base = $index->methods[$callees[0]];
                $key = $caller->id . '>' . $base->id;
                $candidates = $thisTargets[$key] ??= $index->inheritedThisTargets($caller, $base, $thisCalls);

                if (count($candidates) > 1 && $thisCalls->usesThis($caller, $record->calleeMethod, $record->line)) {
                    $callees = $candidates;
                }
            }

            // Narrow a polymorphic fan-out to the implementor(s) whose signature
            // actually accepts this call site's arguments. Kept conservative: if
            // the filter would eliminate every candidate (e.g. our signature data
            // is incomplete), fall back to the full set rather than drop the edge.
            if (!$record->static && $record->argCount !== null && count($callees) > 1) {
                $filtered = array_values(array_filter(
                    $callees,
                    static fn (string $id): bool => $index->signatureAccepts($id, $record->argCount, $record->argTypes),
                ));
                if ($filtered !== []) {
                    $callees = $filtered;
                }
            }

            foreach ($callees as $callee) {
                $calleeInfo = $index->methods[$callee];

                if ($calleeInfo->vendor && !$this->matchesVendor($calleeInfo, $vendors, $vendorScopes[$record->file] ?? $vendors->scope($record->file), $vendorScopes, $shareIdentical)) {
                    continue;
                }

                $visualFrom = null;
                if ($record->visualFromClass !== null && $record->visualFromMethod !== null) {
                    $visualKey = $record->visualFromClass . '::' . strtolower($record->visualFromMethod);
                    $visualFrom = $visualResolutionCache[$visualKey] ??= $index->resolveMethod($record->visualFromClass, $record->visualFromMethod);
                }

                yield [
                    $offset,
                    $vendorAliases[$callee] ?? $callee,
                    $vendorAliases[$visualFrom] ?? $visualFrom,
                ];
            }
            $progress?->__invoke('advance');
        }
    }

    /**
     * @param object $parser
     * @return list<Stmt>|null
     */
    private function parseFile(object $parser, string $file, ?FileSymbols $symbols = null): ?array
    {
        $source = @file_get_contents($file);
        if ($source === false) {
            return null;
        }

        try {
            $stmts = $parser->parse($source);
            if ($stmts === null) {
                return null;
            }

            $traverser = new NodeTraverser($symbols ?? new NameResolver(options: self::NAME_RESOLUTION));

            return $traverser->traverse($stmts);
        } catch (Error) {
            return null;
        }
    }

    /**
     * @param list<Stmt> $stmts
     * @return array{classes: list<ClassInfo>, methods: list<MethodInfo>}
     */
    private function collectDeclarations(ProjectIndex $index, array $stmts, string $file, string $projectRoot, bool $vendor = false): array
    {
        /** @var list<ClassInfo> $collectedClasses */
        $collectedClasses = [];
        /** @var list<MethodInfo> $collectedMethods */
        $collectedMethods = [];
        $proxyFacts = [];
        $finder = new NodeFinder();
        foreach ($this->namespaceBlocks($stmts) as [$namespace, $blockStmts, $aliases]) {
        foreach ($finder->findInstanceOf($blockStmts, Stmt\ClassLike::class) as $classNode) {
            if (!$classNode instanceof Stmt\Class_ && !$classNode instanceof Stmt\Interface_ && !$classNode instanceof Stmt\Trait_) {
                continue;
            }

            $className = $this->namespacedName($classNode, $namespace);
            if ($className === null) {
                continue;
            }

            if (!$vendor && $classNode instanceof Stmt\Class_ && ($facts = ProxyCallSites::inspect($classNode, $className, $finder)) !== null) {
                $proxyFacts[] = $facts;
            }

            $parent = $classNode instanceof Stmt\Class_ && $classNode->extends instanceof Name
                ? ltrim($classNode->extends->toString(), '\\')
                : null;
            $classInfo = new ClassInfo(
                $className,
                $file,
                $classNode->getStartLine(),
                $parent,
                $classNode instanceof Stmt\Interface_ || $classNode instanceof Stmt\Trait_ || ($classNode instanceof Stmt\Class_ && $classNode->isAbstract()),
            );
            if ($classNode instanceof Stmt\Class_) {
                foreach ($classNode->implements as $interface) {
                    $classInfo->interfaces[] = ltrim($interface->toString(), '\\');
                }
            }
            $index->addClass($classInfo);
            $collectedClasses[] = $classInfo;

            foreach ($classNode->stmts as $member) {
                if ($member instanceof Stmt\Property) {
                    $type = PhpName::typeToString($member->type, $className) ?? $this->docVarType($member->getDocComment()?->getText(), $className, $aliases);
                    if ($type === null || PhpName::isBuiltin($type)) {
                        continue;
                    }

                    foreach ($member->props as $prop) {
                        $classInfo->properties[$prop->name->toString()] = $type;
                    }
                }

                if ($member instanceof Stmt\ClassMethod) {
                    if (strtolower($member->name->toString()) === '__construct') {
                        $this->collectConstructorProperties($classInfo, $member, $className);
                    }

                    $methodName = $member->name->toString();
                    $methodInfo = new MethodInfo(
                        PhpName::methodId($className, $methodName),
                        $className,
                        $methodName,
                        $file,
                        $member->getStartLine(),
                        $vendor || $this->isInfrastructure($className, $file, $projectRoot),
                        PhpName::typeToString($member->returnType, $className),
                        $member->stmts === null,
                        $vendor,
                    );
                    $this->applyParameterSignature($methodInfo, $member->params, $className);
                    $index->addMethod($methodInfo);
                    $collectedMethods[] = $methodInfo;
                }
            }
        }

        foreach ($finder->findInstanceOf($blockStmts, Stmt\Function_::class) as $functionNode) {
            $functionName = $this->namespacedName($functionNode, $namespace);
            if ($functionName === null) {
                continue;
            }

            $functionInfo = new MethodInfo(
                PhpName::functionId($functionName),
                null,
                $functionName,
                $file,
                $functionNode->getStartLine(),
                $vendor || $this->isInfrastructure($functionName, $file, $projectRoot),
                PhpName::typeToString($functionNode->returnType),
                vendor: $vendor,
            );
            $index->addMethod($functionInfo);
            $collectedMethods[] = $functionInfo;
        }
        }

        if (!$vendor) {
            $index->proxyFacts[$file] = ProxyCallSites::compact($proxyFacts);
        }

        return ['classes' => $collectedClasses, 'methods' => $collectedMethods];
    }

    /** @param list<Stmt> $stmts */
    private function collectCalls(ProjectIndex $index, array $stmts, string $file): void
    {
        $finder = new NodeFinder();
        foreach ($this->namespaceBlocks($stmts) as [$namespace, $blockStmts, $aliases]) {
        foreach ($finder->findInstanceOf($blockStmts, Stmt\ClassLike::class) as $classNode) {
            if (!$classNode instanceof Stmt\Class_ && !$classNode instanceof Stmt\Interface_ && !$classNode instanceof Stmt\Trait_) {
                continue;
            }

            $className = $this->namespacedName($classNode, $namespace);
            if ($className === null) {
                continue;
            }

            foreach ($classNode->stmts as $member) {
                if (!$member instanceof Stmt\ClassMethod) {
                    continue;
                }

                $callerId = PhpName::methodId($className, $member->name->toString());
                $method = $index->methods[$callerId] ?? null;
                if ($method === null) {
                    continue;
                }

                $scope = MethodScope::fromMethod($className, $member, $index, $aliases);
                foreach ($this->findCalls($index, $scope, $member->stmts ?? [], $file, $callerId) as $call) {
                    $method->calls[] = $call;
                }
            }
        }

        foreach ($finder->findInstanceOf($blockStmts, Stmt\Function_::class) as $functionNode) {
            $functionName = $this->namespacedName($functionNode, $namespace);
            if ($functionName === null) {
                continue;
            }

            $callerId = PhpName::functionId($functionName);
            $method = $index->methods[$callerId] ?? null;
            if ($method === null) {
                continue;
            }

            $scope = new MethodScope(null, $aliases);
            foreach ($this->findCalls($index, $scope, $functionNode->stmts, $file, $callerId) as $call) {
                $method->calls[] = $call;
            }
        }
        }
    }

    /**
     * @param list<Stmt> $stmts
     * @return list<CallSite>
     */
    private function findCalls(ProjectIndex $index, MethodScope $scope, array $stmts, string $file, string $callerId): array
    {
        $calls = [];
        $nodes = (new NodeFinder())->find($stmts, static fn (Node $node): bool => $node instanceof Expr || $node instanceof Stmt\Expression);

        foreach ($nodes as $node) {
            $scope->learnInlineVarDoc($node->getDocComment());

            if ($node instanceof Stmt\Expression) {
                continue;
            }

            if ($node instanceof Expr\Assign) {
                $scope->learnAssignment($node, $index);
                continue;
            }

            if ($node instanceof Expr\Instanceof_) {
                $scope->learnInstanceof($node);
                continue;
            }

            if ($node instanceof Expr\New_) {
                $className = $this->classNameFromExpr($node->class);
                if ($className !== null && isset($index->classes[$className])) {
                    $ctor = $index->resolveMethod($className, '__construct');
                    if ($ctor !== null) {
                        $calls[] = new CallSite($callerId, $ctor, 'new ' . $className, $file, $node->getStartLine());
                    }
                }
                continue;
            }

            if ($node instanceof Expr\StaticCall) {
                $className = $this->classNameFromExpr($node->class, $scope->className);
                $methodName = $this->methodNameFromExpr($node->name);
                if ($className !== null && $methodName !== null) {
                    $callees = $index->resolveMethods($className, $methodName) ?: [PhpName::methodId($className, $methodName)];
                    foreach ($callees as $callee) {
                        $calls[] = new CallSite($callerId, $callee, $className . '::' . $methodName, $file, $node->getStartLine(), isset($index->methods[$callee]));
                    }
                }
                continue;
            }

            if ($node instanceof Expr\MethodCall) {
                $methodName = $this->methodNameFromExpr($node->name);
                $className = $methodName !== null ? $scope->typeOf($node->var, $index) : null;
                if ($className !== null && $methodName !== null) {
                    $callees = $index->resolveMethods($className, $methodName) ?: [PhpName::methodId($className, $methodName)];
                    $visualFrom = $scope->visualCallerFor($node->var, $index);
                    foreach ($callees as $callee) {
                        $calls[] = new CallSite($callerId, $callee, $methodName, $file, $node->getStartLine(), isset($index->methods[$callee]), $visualFrom);
                    }
                }
                continue;
            }

            if ($node instanceof Expr\FuncCall && $node->name instanceof Name) {
                $functionName = ltrim($node->name->toString(), '\\');
                $callee = PhpName::functionId($functionName);
                $calls[] = new CallSite($callerId, $callee, $functionName . '()', $file, $node->getStartLine(), isset($index->methods[$callee]));
            }
        }

        return $calls;
    }

    /**
     * @param list<Stmt> $stmts
     * @return list<array{0: string, 1: list<Stmt>, 2: array<string, string>}>
     */
    private function namespaceBlocks(array $stmts): array
    {
        $blocks = [];
        $global = [];

        foreach ($stmts as $stmt) {
            if ($stmt instanceof Stmt\Namespace_) {
                $blocks[] = [
                    $stmt->name instanceof Name ? ltrim($stmt->name->toString(), '\\') : '',
                    $stmt->stmts,
                    $this->aliases($stmt->stmts),
                ];
                continue;
            }

            $global[] = $stmt;
        }

        if ($global !== []) {
            array_unshift($blocks, ['', $global, $this->aliases($global)]);
        }

        return $blocks;
    }

    /**
     * @param list<Stmt> $stmts
     * @return array<string, string>
     */
    private function aliases(array $stmts): array
    {
        $aliases = [];
        foreach ($stmts as $stmt) {
            if ($stmt instanceof Stmt\Use_) {
                foreach ($stmt->uses as $use) {
                    $name = ltrim($use->name->toString(), '\\');
                    $alias = $use->alias?->toString() ?? substr($name, (int) strrpos('\\' . $name, '\\'));
                    $aliases[$alias] = $name;
                }
                continue;
            }

            if ($stmt instanceof Stmt\GroupUse) {
                $prefix = ltrim($stmt->prefix->toString(), '\\');
                foreach ($stmt->uses as $use) {
                    $suffix = ltrim($use->name->toString(), '\\');
                    $name = $prefix . '\\' . $suffix;
                    $alias = $use->alias?->toString() ?? substr($suffix, (int) strrpos('\\' . $suffix, '\\'));
                    $aliases[$alias] = $name;
                }
            }
        }

        return $aliases;
    }

    private function namespacedName(Node $node, string $namespace = ''): ?string
    {
        $name = $node->getAttribute('namespacedName');
        if ($name instanceof Name) {
            return ltrim($name->toString(), '\\');
        }

        if (!property_exists($node, 'name') || !$node->name instanceof Node\Identifier) {
            return null;
        }

        $shortName = $node->name->toString();

        return $namespace === '' ? $shortName : $namespace . '\\' . $shortName;
    }

    private function classNameFromExpr(Node|string $node, ?string $self = null): ?string
    {
        if ($node instanceof Name) {
            return PhpName::typeToString($node, $self);
        }

        return is_string($node) ? ltrim($node, '\\') : null;
    }

    private function methodNameFromExpr(Node|string $node): ?string
    {
        if ($node instanceof Node\Identifier) {
            return $node->toString();
        }

        return is_string($node) ? $node : null;
    }

    /**
     * Record parameter types (FQCN, null for builtin/untyped), the minimum
     * required argument count, and whether the method is variadic — the raw
     * material {@see ProjectIndex::signatureAccepts} uses to decide whether a
     * given call site's arguments fit this method.
     *
     * @param array<int, Node\Param> $params
     */
    private function applyParameterSignature(MethodInfo $method, array $params, string $className): void
    {
        $optionalSeen = false;
        foreach ($params as $param) {
            $type = PhpName::typeToString($param->type, $className);
            $method->paramTypes[] = ($type === null || PhpName::isBuiltin($type)) ? null : $type;

            if ($param->variadic) {
                $method->variadic = true;
                break;
            }

            if ($param->default !== null) {
                $optionalSeen = true;
            }

            if (!$optionalSeen) {
                ++$method->minArgs;
            }
        }
    }

    private function collectConstructorProperties(ClassInfo $classInfo, Stmt\ClassMethod $constructor, string $className): void
    {
        $params = [];
        foreach ($constructor->params as $param) {
            if (!$param->var instanceof Expr\Variable || !is_string($param->var->name)) {
                continue;
            }

            $type = PhpName::typeToString($param->type, $className);
            if ($type === null || PhpName::isBuiltin($type)) {
                continue;
            }

            $params[$param->var->name] = $type;
            if ($param->flags !== 0) {
                $classInfo->properties[$param->var->name] = $type;
            }
        }

        $nodes = (new NodeFinder())->findInstanceOf($constructor->stmts ?? [], Expr\Assign::class);
        foreach ($nodes as $assign) {
            if (!$assign->var instanceof Expr\PropertyFetch) {
                continue;
            }

            $receiver = $assign->var->var;
            $property = $assign->var->name;
            if (!$receiver instanceof Expr\Variable || $receiver->name !== 'this' || !$property instanceof Node\Identifier) {
                continue;
            }

            $type = null;
            if ($assign->expr instanceof Expr\Variable && is_string($assign->expr->name)) {
                $type = $params[$assign->expr->name] ?? null;
            }

            if ($assign->expr instanceof Expr\New_ && $assign->expr->class instanceof Name) {
                $type = PhpName::typeToString($assign->expr->class, $className);
            }

            if ($type !== null && !PhpName::isBuiltin($type)) {
                $classInfo->properties[$property->toString()] = $type;
            }
        }
    }

    /** @param array<string, string> $aliases */
    private function docVarType(?string $doc, string $self, array $aliases): ?string
    {
        if ($doc === null || !preg_match('/@var\s+([\\\\\w]+)/', $doc, $match)) {
            return null;
        }

        $type = ltrim($match[1], '\\');
        if (!str_contains($type, '\\')) {
            $type = $aliases[$type] ?? $type;
        }

        return PhpName::typeToString($type, $self);
    }

    private function isInfrastructure(string $name, string $file, string $projectRoot): bool
    {
        $relative = str_starts_with($file, $projectRoot) ? substr($file, strlen($projectRoot) + 1) : $file;
        if (str_starts_with($relative, 'vendor/')) {
            return true;
        }

        return str_starts_with($name, 'Symfony\\')
            || str_starts_with($name, 'Doctrine\\')
            || str_starts_with($name, 'Psr\\')
            || str_starts_with($name, 'PHPUnit\\');
    }
}
