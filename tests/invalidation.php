<?php

declare(strict_types=1);

use PhpCallGraph\Analysis\ProjectIndex;
use PhpCallGraph\Analysis\ProjectIndexer;
use PhpCallGraph\Analysis\ComposerVendors;
use PhpCallGraph\Cache\IndexCache;
use PhpCallGraph\PhpStan\PhpStanCallCollector;

require dirname(__DIR__) . '/vendor/autoload.php';

function expectSame(mixed $expected, mixed $actual, string $reason): void
{
    if ($expected !== $actual) {
        throw new RuntimeException($reason . ': expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
}

$project = sys_get_temp_dir() . '/call-graph-invalidation-' . bin2hex(random_bytes(6));
mkdir($project, 0700);
$cacheDir = $project . '/cache';
$factory = $project . '/Factory.php';
$caller = $project . '/UsesFactory.php';
$first = '<?php namespace Fixture; class Factory { public function make(): First { return new First(); } }';
$other = str_replace('First', 'Other', $first);
file_put_contents($factory, $first);
file_put_contents($caller, '<?php namespace Fixture; class UsesFactory { public function run(): void { (new ProxyFactory())->make()->save(); } }');
file_put_contents($project . '/ProxyFactory.php', '<?php namespace Fixture; class ProxyFactory extends Factory {}');
file_put_contents($project . '/Targets.php', '<?php namespace Fixture; class First { public function save(): void {} } class Other { public function save(): void {} }');
file_put_contents($project . '/Unrelated.php', '<?php namespace Fixture; class Unrelated { public function run(): void { $this->make(); } public function make(): void {} }');
file_put_contents($project . '/FutureFactory.php', <<<'PHP'
    <?php
    namespace Fixture;
    use Fixture\Integration\future as Alias;
    class FutureFactory {
        /** @return Alias */
        public function make() { throw new \LogicException(); }
    }
    PHP);
file_put_contents($project . '/UsesFuture.php', '<?php namespace Fixture; function usesFuture(FutureFactory $factory): void { $factory->make()->produce()->save(); }');
file_put_contents($project . '/GlobalProvider.php', '<?php function provide(): Fixture\First { return new Fixture\First(); }');
file_put_contents($project . '/UsesProvider.php', '<?php namespace Fixture; function usesProvider(): void { provide()->save(); }');
file_put_contents($project . '/composer.json', '{"name":"fixture/invalidation"}');

$build = static function (bool $useCache = true, bool $commit = true, array $services = []) use ($project, $cacheDir): array {
    $files = [];
    $rawLoads = null;
    $messages = [];
    $indexer = new ProjectIndexer(guardedBuild: true);
    $index = $indexer->index(
        $project,
        false,
        $services,
        static function (string $event, array $context = []) use (&$files, &$rawLoads, &$messages): void {
            if ($event === 'current') {
                $files[] = basename($context['file']);
            }

            if ($event === 'message' && preg_match('/^Raw PHPStan cache: (\d+) files loaded$/', $context['message'], $matches)) {
                $rawLoads = (int) $matches[1];
            }

            if ($event === 'message') {
                $messages[] = $context['message'];
            }
        },
        useCache: $useCache,
        cacheDir: $cacheDir,
    );

    if ($commit) {
        $indexer->commitState();
    }

    return [$index, $files, $rawLoads, $messages];
};
$snapshot = static fn (string $path): string => (new PDO('sqlite:' . $path))->query('SELECT payload FROM snapshot WHERE id = 1')->fetchColumn();
$emitLegacy = static function (string $path, bool $withState) use ($snapshot): void {
    $db = new PDO('sqlite:' . $path);
    $state = json_decode($snapshot($path), true, flags: JSON_THROW_ON_ERROR);
    $deps = $db->prepare('SELECT input FROM dependencies WHERE file = ?');
    $dir = dirname($path);
    foreach ($db->query('SELECT files.*, raw_calls.payload FROM files LEFT JOIN raw_calls ON raw_calls.file = files.id') as $file) {
        [$classes, $methods] = json_decode($file['declarations'], true, flags: JSON_THROW_ON_ERROR);
        $entry = [
            'hash' => $file['hash'],
            'classes' => $classes,
            'methods' => $methods,
            'calls' => json_decode(isset($file['payload']) ? gzinflate($file['payload']) : '[]', true, flags: JSON_THROW_ON_ERROR),
        ];

        if ($withState) {
            $deps->execute([$file['id']]);
            $entry['dependencies'] = $deps->fetchAll(PDO::FETCH_COLUMN);
            $entry['generation'] = $file['generation'];
        }
        file_put_contents($dir . '/' . sha1($file['path']) . '.json', json_encode($entry, JSON_THROW_ON_ERROR));
    }

    if ($withState) {
        foreach ($state['files'] as &$fileState) {
            if (is_array($fileState['symbols'])) {
                $fileState['symbols'] = hash('sha256', implode("\0", $fileState['symbols']));
            }
        }
        unset($fileState);
        file_put_contents($dir . '/inputs.json', json_encode($state, JSON_THROW_ON_ERROR));
    }
    unset($deps, $db);
    unlink($path);
};
$saveCalls = static function (ProjectIndex $index, string $caller = 'Fixture\UsesFactory::run'): array {
    return array_values(array_filter(
        array_column($index->methods[$caller]->calls, 'callee'),
        static fn (string $name): bool => str_ends_with($name, '::save'),
    ));
};
$allCalls = static function (ProjectIndex $index): array {
    $methods = [];
    foreach ($index->methods as $id => $method) {
        $calls = array_column($method->calls, 'callee');
        sort($calls);
        $methods[$id] = $calls;
    }
    ksort($methods);

    return $methods;
};
$verifySymbolChange = static function (array $expected, string $caller, string $file, string $change) use ($build, $saveCalls, $allCalls): void {
    [$index, $rechecked] = $build();
    expectSame($expected, $saveCalls($index, $caller), $change . ' updates downstream calls');
    expectSame($allCalls($build(false)[0]), $allCalls($index), $change . ' matches clean analysis');
    expectSame(true, in_array($file, $rechecked, true), $change . ' rechecks the affected file');
    expectSame(false, in_array('Unrelated.php', $rechecked, true), $change . ' leaves the unrelated make() caller cached');
};

try {
    [$index] = $build();
    expectSame(['Fixture\First::save'], $saveCalls($index), 'Inherited return type seeds the caller edge');
    [, $rechecked, $rawLoads] = $build();
    expectSame([], $rechecked, 'A new indexer skips PHPStan on the same input using the disk cache');
    expectSame(0, $rawLoads, 'A warm index restores resolved calls without reading raw PHPStan records');
    $dbPath = glob($cacheDir . '/index-*/index.sqlite')[0];

    $committed = $snapshot($dbPath);
    $lock = fopen(dirname($dbPath) . '/.lock', 'c');
    expectSame(true, flock($lock, LOCK_EX | LOCK_NB), 'The completed build releases its cache lock while the graph is still in use');
    try {
        file_put_contents($factory, $other);
        [$uncached, , $rawLoads] = $build();
        expectSame(null, $rawLoads, 'A build with a busy cache falls back to fresh analysis');
        expectSame(['Fixture\Other::save'], $saveCalls($uncached), 'A busy cache cannot prevent a correct build');
        expectSame($committed, $snapshot($dbPath), 'A build without the lock leaves the shared snapshot intact');
    } finally {
        fclose($lock);
        file_put_contents($factory, $first);
    }

    file_put_contents($factory, $other);
    [$changed, $rechecked] = $build();
    expectSame(['Fixture\Other::save'], $saveCalls($changed), 'A changed return type invalidates an unchanged caller');
    expectSame(['Fixture\First::save'], $saveCalls($index), 'Rebuilding leaves previously returned graph objects intact');
    expectSame(true, in_array('UsesFactory.php', $rechecked, true), 'PHPStan rechecks the affected caller');
    expectSame(false, in_array('Unrelated.php', $rechecked, true), 'PHPStan skips unrelated files');
    expectSame($allCalls($build(false)[0]), $allCalls($changed), 'A partial analysis matches a clean analysis');

    file_put_contents($factory, $first);
    expectSame(['Fixture\First::save'], $saveCalls($build()[0]), 'Returning to an earlier revision restores its edge');
    $firstState = $snapshot($dbPath);
    file_put_contents($factory, '<?php namespace Fixture; class Factory {}');
    $build(commit: false);
    expectSame($firstState, $snapshot($dbPath), 'Rejecting a build must leave the published cache state unchanged');
    file_put_contents($factory, $first);
    expectSame(['Fixture\First::save'], $saveCalls($build()[0]), 'Entries from an interrupted publication cannot override the prior snapshot');

    unlink($factory);
    [$removed, $rechecked] = $build();
    expectSame([], $saveCalls($removed), 'Deleting a dependency removes its previously inferred edge');
    expectSame(false, in_array('Unrelated.php', $rechecked, true), 'Deleting a dependency leaves unrelated files cached');
    expectSame($allCalls($build(false)[0]), $allCalls($removed), 'Deleting a dependency matches a clean analysis');
    file_put_contents($factory, $other);
    expectSame(['Fixture\Other::save'], $saveCalls($build()[0]), 'Restoring a missing symbol resolves the previously unknown target');

    file_put_contents($project . '/composer.json', '{"name":"fixture/invalidation","description":"changed"}');
    expectSame(true, in_array('Unrelated.php', $build()[1], true), 'A Composer input change invalidates all call analysis');
    file_put_contents($project . '/phpstan.neon', "includes:\n    - config.neon\n");
    file_put_contents($project . '/config.neon', "parameters:\n    reportUnmatchedIgnoredErrors: false\n");
    $build();
    file_put_contents($project . '/config.neon', "parameters:\n    reportUnmatchedIgnoredErrors: true\n");
    expectSame(true, in_array('Unrelated.php', $build()[1], true), 'An included PHPStan configuration change invalidates call analysis');

    $emitLegacy($dbPath, false);
    expectSame([], $build()[1], 'A stable legacy version 7 cache can be loaded without PHPStan');
    expectSame(0, $build()[2], 'A legacy entry can reuse resolved calls by content hash before the first edit');
    file_put_contents($factory, $first);
    expectSame(['Fixture\First::save'], $saveCalls($build()[0]), 'Legacy call records with unknown dependencies are invalidated after changes');

    $withoutMake = '<?php namespace Fixture; class Factory {}';
    foreach ([
        'Removing a method' => [$withoutMake, []],
        'Adding a method' => [$first, ['Fixture\First::save']],
        'Renaming a method' => [str_replace('make()', 'replacement()', $first), []],
        'Restoring the original method' => [$first, ['Fixture\First::save']],
    ] as $change => [$source, $expected]) {
        file_put_contents($factory, $source);
        $verifySymbolChange($expected, 'Fixture\UsesFactory::run', 'UsesFactory.php', $change);
    }

    expectSame([], $saveCalls($build()[0], 'Fixture\usesFuture()'), 'The aliased return type starts unresolved');
    $future = $project . '/Future.php';
    $futureSource = '<?php namespace Fixture\Integration; class Future { public function produce(): \Fixture\Other { return new \Fixture\Other(); } }';
    file_put_contents($future, $futureSource);
    $verifySymbolChange(['Fixture\Other::save'], 'Fixture\usesFuture()', 'UsesFuture.php', 'Adding the aliased return type');
    unlink($future);
    $verifySymbolChange([], 'Fixture\usesFuture()', 'UsesFuture.php', 'Deleting the aliased return type');

    expectSame(['Fixture\First::save'], $saveCalls($build()[0], 'Fixture\usesProvider()'), 'Unqualified calls initially use the global function');
    $provider = $project . '/Provider.php';
    file_put_contents($provider, '<?php namespace Fixture; function provide(): Other { return new Other(); }');
    $verifySymbolChange(['Fixture\Other::save'], 'Fixture\usesProvider()', 'UsesProvider.php', 'Adding the namespaced function');
    unlink($provider);
    $verifySymbolChange(['Fixture\First::save'], 'Fixture\usesProvider()', 'UsesProvider.php', 'Deleting the namespaced function');

    $emitLegacy($dbPath, true);
    expectSame([], $build()[1], 'A warm cache with fingerprints and no symbol references does not require PHPStan');
    file_put_contents($future, $futureSource);
    [$fromLegacy] = $build();
    expectSame(['Fixture\Other::save'], $saveCalls($fromLegacy, 'Fixture\usesFuture()'), 'An older cache still discovers a newly added aliased type');
    expectSame($allCalls($build(false)[0]), $allCalls($fromLegacy), 'Migrating an older manifest matches clean analysis');

    file_put_contents($project . '/Contract.php', '<?php namespace Fixture; interface Contract { public function work(): void; } class Worker implements Contract { public function work(): void {} }');
    file_put_contents($project . '/Dispatch.php', '<?php namespace Fixture; function dispatch(Contract $target): void { $target->work(); }');
    $targets = static fn (ProjectIndex $index): array => array_column($index->methods['Fixture\dispatch()']->calls, 'callee');
    expectSame(['Fixture\Worker::work'], $targets($build()[0]), 'The original contract dispatches to its single implementation');
    $otherWorker = $project . '/OtherWorker.php';
    file_put_contents($otherWorker, '<?php namespace Fixture; class OtherWorker implements Contract { public function work(): void {} }');
    [$updated, $rechecked] = $build();
    expectSame(false, in_array('Dispatch.php', $rechecked, true), 'Adding an implementor keeps the original PHPStan call record');
    expectSame(['Fixture\Worker::work', 'Fixture\OtherWorker::work'], $targets($updated), 'Adding an implementor changes the original call’s targets');
    expectSame($allCalls($build(false)[0]), $allCalls($updated), 'Resolving cached calls after dispatch changes matches a clean build');

    file_put_contents($project . '/ContainerInterface.php', '<?php namespace Symfony\Component\DependencyInjection; interface ContainerInterface { public function get(string $id): ?object; }');
    $serviceCall = '<?php namespace Fixture; use Symfony\Component\DependencyInjection\ContainerInterface; function %s(ContainerInterface $container): void { %s; }';
    file_put_contents($project . '/UsesService.php', sprintf($serviceCall, 'usesService', '$container->GET("orders.Handler")->save()'));
    file_put_contents($project . '/UsesServiceCaller.php', sprintf($serviceCall, 'usesServiceCaller', 'usesService($container)'));
    file_put_contents($project . '/UsesOtherService.php', sprintf($serviceCall, 'usesOtherService', '$container->get("orders.handler")->save()'));
    file_put_contents($project . '/UsesNamedService.php', sprintf($serviceCall, 'usesNamedService', '$container->get(id: "orders.Handler")->save()'));
    $otherService = ['orders.handler' => 'Fixture\Other'];
    $firstService = $otherService + ['orders.Handler' => 'Fixture\First'];
    $changedService = $otherService + ['orders.Handler' => 'Fixture\Other'];
    $baseline = $build(services: $firstService)[0];
    expectSame(['Fixture\First::save'], $saveCalls($baseline, 'Fixture\usesService()'), 'An unchanged literal lookup initially follows the original service');

    // Rewrite the snapshot as the SQLite format keyed by the full map from the previous release.
    $legacyMap = $firstService;
    ksort($legacyMap);
    $legacy = new IndexCache($project, true, ':' . sha1(serialize($legacyMap)), $cacheDir);
    mkdir($legacy->directory());
    $legacyDb = $legacy->directory() . '/index.sqlite';
    $oldFiles = array_unique([...PhpStanCallCollector::analysisInputs($project), ...(new ComposerVendors($project, false))->analysisInputs()]);
    sort($oldFiles, SORT_STRING);
    $oldFingerprint = hash_init('sha256');
    hash_update($oldFingerprint, serialize([PHP_VERSION, Composer\InstalledVersions::getReference('phpstan/phpstan'), null]));
    foreach ($oldFiles as $file) {
        hash_update($oldFingerprint, serialize([$file, is_file($file) ? hash_file('sha256', $file) : null]));
    }
    rename($dbPath, $legacyDb);
    $oldState = json_decode($snapshot($legacyDb), true, flags: JSON_THROW_ON_ERROR);
    $oldState = ['environment' => hash_final($oldFingerprint), 'files' => $oldState['files']];
    $legacyConnection = new PDO('sqlite:' . $legacyDb);
    $legacyConnection->prepare('UPDATE snapshot SET payload = ? WHERE id = 1')->execute([json_encode($oldState, JSON_THROW_ON_ERROR)]);
    $legacyConnection->exec("DELETE FROM refs WHERE symbol LIKE 'service:%'");
    unset($legacyConnection);
    $originalSnapshot = $snapshot($legacyDb);

    [, $rechecked] = $build(commit: false, services: $firstService);
    expectSame([], $rechecked, 'An exact old SQLite snapshot migrates without rerunning PHPStan');
    expectSame($originalSnapshot, $snapshot($legacyDb), 'Migration leaves the original SQLite snapshot available');
    $verifyService = static function (array $services, array $expected, bool $commit = true) use ($build, $saveCalls, $allCalls): void {
        [$index, $rechecked, , $messages] = $build(commit: $commit, services: $services);
        sort($rechecked);
        expectSame(['UsesService.php', 'UsesServiceCaller.php'], $rechecked, 'Service-only changes recheck the matching literal lookup and its dependent');
        expectSame($expected, $saveCalls($index, 'Fixture\usesService()'), 'The unchanged caller follows the current service binding');
        expectSame($allCalls($build(false, services: $services)[0]), $allCalls($index), 'Incremental service resolution matches a clean analysis');
        expectSame(true, in_array('Cache invalidation: 1 Symfony service IDs changed, 1 referencing files plus dependents', $messages, true), 'Progress reports service invalidation');
    };
    $verifyService($changedService, ['Fixture\Other::save']);
    $beforeRejection = $snapshot($dbPath);
    $verifyService($otherService, [], false);
    expectSame($beforeRejection, $snapshot($dbPath), 'Rejecting a changed service map leaves the previous snapshot and references published');
    expectSame([], $build(services: $changedService)[1], 'A rejected map leaves a warm build for the previous map');
    $verifyService($otherService, []);
    $partial = new PDO('sqlite:' . $dbPath);
    $partial->exec('PRAGMA foreign_keys = ON');
    $partial->prepare('DELETE FROM files WHERE path = ?')->execute([$project . '/UsesService.php']);
    unset($partial);
    $verifyService($firstService, ['Fixture\First::save']);
    expectSame([], $build(services: array_reverse($firstService, true))[1], 'Map order does not invalidate service callers');

    // JSON-only caches can also live at the legacy map-specific path, with no lock file yet.
    $emitLegacy($legacyDb, true);
    unlink($legacy->directory() . '/.lock');
    unlink($dbPath);
    [, $rechecked] = $build(services: $firstService);
    expectSame([], $rechecked, 'A version 7 JSON snapshot under the original signature still migrates without PHPStan');
    expectSame(true, is_file($legacy->directory() . '/inputs.json'), 'Version 7 migration leaves source JSON available');

    file_put_contents($caller, '<?php function unfinished(');

    try {
        $build();
        throw new LogicException('A guarded rebuild accepted a syntax error');
    } catch (RuntimeException $error) {
        expectSame(true, str_contains($error->getMessage(), $caller), 'Syntax errors interrupt the rebuild with the source path');
    }
} finally {
    $entries = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($project, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($entries as $entry) {
        $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
    }
    rmdir($project);
}

echo "Cache invalidation checks passed.\n";
