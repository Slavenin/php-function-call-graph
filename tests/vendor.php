<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use PhpCallGraph\Analysis\ProjectIndexer;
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
    $analyze = static fn (bool $includeVendor, int $depth = 1, ?string $directory = null, ?string $target = null)
        => $indexer->index($project, $includeVendor, [], cacheDir: $workspace . '/cache', vendorDepth: $depth, vendorDir: $directory, target: $target);
    $vendors = new \PhpCallGraph\Analysis\ComposerVendors($project, false);
    $services = (new ContainerMapLoader())->load($project, vendorExcludedPaths: $vendors->excludedPaths());
    expect(!isset($services['dependency_only']), 'Services within a custom Composer vendor directory must be excluded');

    $baseline = $analyze(false);
    expect(!isset($baseline->classes['VendorFixture\Outer']), 'Project indexing must skip both default and configured vendor directories');
    foreach ([1, 2] as $_) {
        $shallow = $analyze(true);
        $called = $shallow->methods['VendorFixture\Outer::called'] ?? null;
        $dependsOn = static fn (string $caller) => array_column($shallow->methods[$caller]->calls, 'callee');
        expect($called?->vendor === true && $called->calls === [], 'At depth one an identical dependency is represented by a leaf');
        expect($dependsOn('first\run()') === [$called->id] && $dependsOn('second\run()') === [$called->id], 'Each application must resolve calls through its own installation');
        expect(!isset($shallow->classes['VendorFixture\Second']) && !isset($shallow->classes['VendorFixture\Unused']), 'Depth one must not load other classes used by vendor bodies');
    }

    $deep = $analyze(true, 2, $first);
    expect(array_column($deep->methods['VendorFixture\Outer::called']->calls, 'callee') === ['VendorFixture\Second::called'], 'Depth two must resolve the call from the reached vendor method');
    expect(!isset($deep->classes['VendorFixture\Unused']), 'Calls from unreached methods in a reached file must not pull in more files');

    $target = $analyze(true, 2, $first, 'VendorFixture\Outer::unrelated');
    expect(isset($target->methods['VendorFixture\Unused::called']), 'A vendor target must seed analysis even without application callers');

    file_put_contents($second . '/Outer.php', $outer . "\n// A different installed copy\n");
    $split = $analyze(true);
    $firstId = 'VendorFixture\Outer::called@' . hash_file('sha256', $first . '/Outer.php');
    $secondId = 'VendorFixture\Outer::called@' . hash_file('sha256', $second . '/Outer.php');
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
} finally {
    $entries = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($workspace, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($entries as $entry) {
        $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
    }
    rmdir($workspace);
}

echo "Vendor indexing checks passed.\n";
