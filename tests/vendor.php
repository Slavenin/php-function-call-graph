<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use PhpCallGraph\Analysis\ComposerVendors;
use PhpCallGraph\Analysis\ProjectIndexer;
use PhpCallGraph\Cache\IndexCache;
use PhpCallGraph\Cache\MetadataCache;
use PhpCallGraph\Output\SqliteWriter;
use PhpCallGraph\Symfony\ContainerMapLoader;

function expect(bool $passed, string $message): void
{
    if (!$passed) {
        throw new RuntimeException($message);
    }
}

$workspace = sys_get_temp_dir() . '/call-graph-vendor-' . bin2hex(random_bytes(6));
$project = $workspace . '/project';
$first = $project . '/first/vendor';
$second = $project . '/second/custom/packages';
$outer = <<<'PHP'
<?php
namespace VendorFixture;
final class Outer
{
    public static function called(): void { Second::called(); }
    public static function unrelated(): void { Unused::called(); }
}
PHP;

foreach (['first' => $first, 'second' => $second] as $app => $installation) {
    mkdir($installation . '/composer', 0700, true);
    file_put_contents($project . '/' . $app . '/App.php', '<?php namespace ' . $app . '; function run(): void { \VendorFixture\Outer::called(); }');
    file_put_contents($installation . '/composer/autoload_classmap.php', <<<'PHP'
<?php
$vendorDir = dirname(__DIR__);
throw new RuntimeException('The analyzer must not execute a project Composer map');
return ['VendorFixture\\Outer' => $vendorDir . '/Outer.php'];
PHP);
    file_put_contents($installation . '/composer/autoload_psr4.php', <<<'PHP'
<?php
$vendorDir = dirname(__DIR__);
return ['VendorFixture\\' => [$vendorDir]];
PHP);
    file_put_contents($installation . '/Outer.php', $outer);
    file_put_contents($installation . '/Second.php', '<?php namespace VendorFixture; final class Second { public static function called(): void {} }');
    file_put_contents($installation . '/Unused.php', '<?php namespace VendorFixture; final class Unused { public static function called(): void {} }');
}
file_put_contents($project . '/second/composer.json', '{"config":{"vendor-dir":"custom/packages"}}');
mkdir($second . '/Resources/config', 0700, true);
file_put_contents($second . '/Resources/config/services.xml', '<container><services><service id="dependency_only" class="VendorFixture\Unused" /></services></container>');

try {
    $indexer = new ProjectIndexer();
    $resolved = [];
    $rechecked = [];
    $composerChanges = [];
    $progress = static function (string $event, array $context = []) use (&$resolved, &$rechecked, &$composerChanges): void {
        if ($event === 'current') {
            $rechecked[] = $context['file'];
        }

        if ($event === 'message' && str_starts_with($context['message'], 'Resolved calls cache: ')) {
            $resolved[] = $context['message'];
        }

        if ($event === 'message' && str_starts_with($context['message'], 'Composer inputs changed')) {
            $composerChanges[] = $context['message'];
        }
    };
    $analyze = static fn (bool $includeVendor, int $depth = 1, ?string $directory = null, ?string $target = null)
        => $indexer->index($project, $includeVendor, [], $progress, cacheDir: $workspace . '/cache', vendorDepth: $depth, vendorDir: $directory, target: $target);
    $vendors = new ComposerVendors($project, false);
    $services = (new ContainerMapLoader())->load($project, vendorExcludedPaths: $vendors->excludedPaths());
    expect(!isset($services['dependency_only']), 'Services within a custom Composer vendor directory must be excluded');

    $baseline = $analyze(false);
    expect(!isset($baseline->classes['VendorFixture\Outer']), 'Project indexing must skip both default and configured vendor directories');
    foreach ([0, 1] as $hits) {
        $resolved = [];
        $shallow = $analyze(true);
        $called = $shallow->methods['VendorFixture\Outer::called'] ?? null;
        $dependsOn = static fn (string $caller) => array_column($shallow->methods[$caller]->calls, 'callee');
        expect($called?->vendor === true && $called->calls === [], 'At depth one an identical dependency is represented by a leaf');
        expect($dependsOn('first\run()') === [$called->id] && $dependsOn('second\run()') === [$called->id], 'Each application must resolve calls through its own installation');
        expect(!isset($shallow->classes['VendorFixture\Second']) && !isset($shallow->classes['VendorFixture\Unused']), 'Depth one must not load other classes used by vendor bodies');
        expect($resolved === array_fill(0, 2, "Resolved calls cache: $hits/1 files reused"), 'Each installation warms its own resolution cache');
    }

    $nestedManifest = $project . '/second/composer.json';
    $manifest = file_get_contents($nestedManifest);
    file_put_contents($nestedManifest, '{"config":{"vendor-dir":"custom/packages"},"description":"changed"}');
    file_put_contents($project . '/second/composer.lock', '{}');
    $resolved = $rechecked = $composerChanges = [];
    $analyze(true);
    expect($rechecked === [], 'Changes to nested Composer manifests and locks reuse PHPStan results');
    expect($resolved === ['Resolved calls cache: 1/1 files reused', 'Resolved calls cache: 0/1 files reused'], 'Only the changed installation refreshes resolved calls');
    expect($composerChanges === ['Composer inputs changed for call resolution: ' . $second], 'Progress identifies the affected installation');
    file_put_contents($nestedManifest, $manifest);
    unlink($project . '/second/composer.lock');
    $analyze(true);

    $map = $second . '/composer/autoload_classmap.php';
    $mapSource = file_get_contents($map);
    file_put_contents($second . '/Replacement.php', str_replace('Second::called();', '', $outer));
    file_put_contents($map, str_replace('/Outer.php', '/Replacement.php', $mapSource));
    $resolved = $rechecked = [];
    $remapped = $analyze(true);
    expect($rechecked === [], 'Changes to a nested generated autoload map reuse PHPStan results');
    expect($resolved === ['Resolved calls cache: 1/1 files reused', 'Resolved calls cache: 0/1 files reused'], 'Remapping a dependency preserves the neighboring installation’s resolved targets');
    $remappedId = 'VendorFixture\Outer::called@' . hash_file('sha256', $second . '/Replacement.php');
    expect(array_column($remapped->methods['second\run()']->calls, 'callee') === [$remappedId], 'A warm cache follows the new classmap path');
    $coldRemapped = $indexer->index($project, true, [], useCache: false);
    foreach (['first\run()', 'second\run()'] as $entry) {
        expect($remapped->methods[$entry]->calls == $coldRemapped->methods[$entry]->calls, 'Remapped calls match a cache-free build');
    }
    file_put_contents($map, $mapSource);
    unlink($second . '/Replacement.php');
    $analyze(true);

    $appFile = $project . '/second/App.php';
    $appSource = file_get_contents($appFile);
    file_put_contents($appFile, str_replace('Outer::called()', 'Outer::unrelated()', $appSource));
    $resolved = [];
    $edited = $analyze(true);
    sort($resolved);
    expect($resolved === ['Resolved calls cache: 0/1 files reused', 'Resolved calls cache: 1/1 files reused'], 'An edit to one caller reuses the other installation’s resolved calls');
    expect(array_column($edited->methods['second\run()']->calls, 'callee') === ['VendorFixture\Outer::unrelated'], 'The changed caller targets the new method');
    file_put_contents($appFile, $appSource);

    $snapshots = glob($workspace . '/cache/index-*/index.sqlite');
    foreach ($snapshots as $snapshot) {
        $db = new PDO('sqlite:' . $snapshot);
        $db->exec("UPDATE resolved SET payload = replace(payload, '::called@', '::broken@')");
    }

    $resolved = [];
    $shallow = $analyze(true);
    expect($resolved === array_fill(0, 2, 'Resolved calls cache: 0/1 files reused'), 'A modified cache payload must be discarded');
    expect(array_column($shallow->methods['first\run()']->calls, 'callee') === ['VendorFixture\Outer::called'], 'A damaged snapshot cannot replace a call target');

    $deep = $analyze(true, 2, $first);
    expect(array_column($deep->methods['VendorFixture\Outer::called']->calls, 'callee') === ['VendorFixture\Second::called'], 'Depth two must resolve the call from the reached vendor method');
    expect(!isset($deep->classes['VendorFixture\Unused']), 'Calls from unreached methods in a reached file must not pull in more files');

    $target = $analyze(true, 2, $first, 'VendorFixture\Outer::unrelated');
    expect(isset($target->methods['VendorFixture\Unused::called']), 'A vendor target must seed analysis even without application callers');

    $shallow = $analyze(true);
    $writer = new SqliteWriter();
    $olderOutput = $workspace . '/older.sqlite';
    $newerOutput = $workspace . '/newer.sqlite';
    $writer->write($olderOutput, null, $shallow, $vendors, $project, []);
    $targetsInDb = static function (string $file): array {
        $db = new PDO('sqlite:' . $file);
        expect($db->query('PRAGMA foreign_key_check')->fetchAll() === [], 'Vendor calls must refer to existing methods');

        return $db->query('SELECT m.name FROM calls JOIN methods m ON m.id = dst JOIN methods caller ON caller.id = src ORDER BY caller.name')->fetchAll(PDO::FETCH_COLUMN);
    };
    $vendorCache = new IndexCache($project, true, 'vendor-declarations', $workspace . '/cache');
    $source = $second . '/Outer.php';
    $oldHash = $vendorCache->hash($source);
    expect($vendorCache->get($source, $oldHash) !== null, 'Reached vendor files must have cached declarations');
    file_put_contents($source, str_replace('function unrelated()', 'function replaced()', $outer));
    $uncached = $indexer->index($project, true, [], useCache: false, cacheDir: $workspace . '/cache', vendorDir: $second);
    expect(isset($uncached->methods['VendorFixture\Outer::replaced']), 'A cache-free run must see the changed dependency');
    expect($vendorCache->get($source, $oldHash) !== null, 'A cache-free run must leave the previous vendor entry intact');

    $resolved = [];
    $split = $analyze(true);
    sort($resolved);
    expect($resolved === ['Resolved calls cache: 0/1 files reused', 'Resolved calls cache: 1/1 files reused'], 'Changing one vendor copy preserves resolved calls in the unaffected installation');
    $firstId = 'VendorFixture\Outer::called@' . hash_file('sha256', $first . '/Outer.php');
    $secondId = 'VendorFixture\Outer::called@' . hash_file('sha256', $second . '/Outer.php');
    $changedId = 'VendorFixture\Outer::replaced@' . hash_file('sha256', $source);
    expect(isset($split->methods[$changedId]), 'Changing one installed copy must invalidate its cached methods');
    expect($vendorCache->get($source, $oldHash) === null, 'The changed file must replace its stale cache entry');
    expect($split->methods[$firstId]->file === $first . '/Outer.php', 'A conflicting class gets an ID derived from its source in the first installation');
    expect($split->methods[$secondId]->file === $second . '/Outer.php', 'The other installed source gets its own node');
    expect(array_column($split->methods['first\run()']->calls, 'callee') === [$firstId], 'The first caller must target its own installed version');
    expect(array_column($split->methods['second\run()']->calls, 'callee') === [$secondId], 'The second caller must target its own installed version');
    expect(!isset($split->methods['VendorFixture\Outer::called']), 'An ambiguous short ID must not select a version implicitly');
    expect($analyze(true, target: $secondId)->methods[$secondId]->vendor, 'An ID from the split graph is usable as a target');
    try {
        $analyze(true, 2);
        throw new LogicException('Conflicting installations were silently analyzed at depth two');
    } catch (RuntimeException $exception) {
        expect(str_contains($exception->getMessage(), 'Ambiguous Composer class VendorFixture\Outer') && str_contains($exception->getMessage(), '--vendor-dir'), 'Expected an actionable ambiguous installation error');
    }

    $writer->write($newerOutput, null, $split, $vendors, $project, []);
    expect($targetsInDb($newerOutput) === [$firstId, $secondId], 'Direct export preserves the two installed targets');
    expect($targetsInDb($olderOutput) === array_fill(0, 2, 'VendorFixture\Outer::called'), 'The other database still contains the original shared target');
    $writer->write($olderOutput, null, $analyze(true), $vendors, $project, []);
    expect($targetsInDb($olderOutput) === [$firstId, $secondId], 'A database with an older snapshot catches up using the warm shared cache');
    file_put_contents($source, $outer);
    $writer->write($olderOutput, null, $analyze(true), $vendors, $project, []);
    expect($targetsInDb($olderOutput) === array_fill(0, 2, 'VendorFixture\Outer::called'), 'Merging identical installations restores the shared target');

    $metadataBase = $workspace . '/map-cache';
    $metadata = new MetadataCache(true, $metadataBase);
    $outerFile = static fn (string $installation, MetadataCache $cache): ?string
        => (new ComposerVendors($project, false, metadata: $cache))->autoloadFile('VendorFixture\Outer', $installation);

    expect($outerFile($first, $metadata) === $first . '/Outer.php', 'A cold lookup must resolve the first map');
    expect($outerFile($second, $metadata) === $second . '/Outer.php', 'Identical maps must retain distinct __DIR__ values');
    $map = $first . '/composer/autoload_classmap.php';
    $source = file_get_contents($map);
    $entries = glob($metadataBase . '/metadata-*/*.json');
    $saved = array_map('file_get_contents', $entries);
    expect($entries !== [], 'Composer maps must be saved as JSON');
    $cached = $metadata->remember('composer-map', $map, hash('sha256', $source), static function (): never {
        throw new LogicException('A cached Composer map was rebuilt');
    });
    expect(isset($cached['VendorFixture\Outer']), 'The cached class map must contain the parsed class path');

    copy($first . '/Outer.php', $first . '/Other.php');
    $mtime = filemtime($map);
    file_put_contents($map, str_replace('/Outer.php', '/Other.php', $source));
    touch($map, $mtime);
    $noMetadata = new MetadataCache(false, $metadataBase);
    expect($outerFile($first, $noMetadata) === $first . '/Other.php', 'Disabled metadata cache must see the current map');
    expect(array_map('file_get_contents', $entries) === $saved, 'Disabled metadata cache must leave stored maps intact');
    expect($outerFile($first, $metadata) === $first . '/Other.php', 'A content change at the same mtime must invalidate the class map');

    foreach ($entries as $entry) {
        file_put_contents($entry, '{');
    }

    expect($outerFile($first, $metadata) === $first . '/Other.php', 'A corrupt metadata entry must fall back to parsing the map');
    $unwritable = new MetadataCache(true, $workspace . '/project/second/composer.json');
    expect($outerFile($first, $unwritable) === $first . '/Other.php', 'A cache location that cannot be written must allow lookup');

    $cliCache = $workspace . '/cli-cache';
    $command = [
        PHP_BINARY, dirname(__DIR__) . '/bin/php-call-graph', 'first\run()',
        '--project=' . $project, '--vendor-dir=' . $first, '--format=json',
        '--out=' . $workspace . '/graph.json', '--cache-dir=' . $cliCache, '--no-cache',
    ];
    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes);
    expect(is_resource($process), 'Could not start the cache-free CLI run');
    $message = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    expect(proc_close($process) === 0, 'Cache-free CLI run failed: ' . $message);
    expect(!file_exists($cliCache), '--no-cache must skip all cache writes, including Composer metadata');

    rename($second . '/composer', $second . '/.composer-disabled');
    $single = $analyze(true);
    expect(array_column($single->methods['first\run()']->calls, 'callee') === ['VendorFixture\Outer::called'], 'One installation retains the short vendor method ID');
    expect($single->methods['second\run()']->calls === [], 'Sources outside the sole installation do not gain vendor targets');
    file_put_contents($project . '/first/composer.lock', '{}');
    $resolved = $rechecked = [];
    $single = $analyze(true);
    sort($resolved);
    expect($resolved === ['Resolved calls cache: 0/1 files reused', 'Resolved calls cache: 1/1 files reused'], 'Changing the sole installation keeps the unscoped resolution warm');
    expect($rechecked === [], 'Changing the sole nested installation skips PHPStan');
    $target = $analyze(true, target: 'VendorFixture\Unused::called');
    expect($target->methods['VendorFixture\Unused::called']->calls === [], 'A shallow target can load a vendor leaf with no project callers');
    $coldSingle = $indexer->index($project, true, [], useCache: false);
    foreach (['first\run()', 'second\run()'] as $entry) {
        expect($single->methods[$entry]->calls == $coldSingle->methods[$entry]->calls, 'Single-installation calls match a cache-free build');
    }

    rename($second . '/.composer-disabled', $second . '/composer');
    file_put_contents($project . '/composer.json', '{"config":{"vendor-dir":"second/custom/packages"}}');
    $analyze(true, directory: $first);
    file_put_contents($second . '/composer/installed.json', '{"packages":[]}');
    $rechecked = [];
    $analyze(true, directory: $first);
    expect(count($rechecked) === 2, 'The root Composer installation invalidates PHPStan even with a vendor lookup override');
} finally {
    $entries = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($workspace, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($entries as $entry) {
        $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
    }
    rmdir($workspace);
}

echo "Vendor indexing checks passed.\n";
