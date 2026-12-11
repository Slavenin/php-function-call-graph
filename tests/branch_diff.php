<?php

declare(strict_types=1);

use PhpCallGraph\Analysis\ClassInfo;
use PhpCallGraph\Analysis\ComposerVendors;
use PhpCallGraph\Analysis\MethodInfo;
use PhpCallGraph\Analysis\ProjectIndex;
use PhpCallGraph\Output\SqliteWriter;

require dirname(__DIR__) . '/vendor/autoload.php';

function git(string $directory, string ...$arguments): string
{
    $process = proc_open(['git', '-C', $directory, '-c', 'user.name=Fixture', '-c', 'user.email=fixture@example.test', ...$arguments],
        [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w']], $pipes);
    $output = stream_get_contents($pipes[1]);
    fclose($pipes[1]);

    if (proc_close($process) !== 0 || $output === false) {
        throw new RuntimeException('Git fixture command failed: ' . implode(' ', $arguments));
    }

    return trim($output);
}

$repo = sys_get_temp_dir() . '/call-graph-diff-' . bin2hex(random_bytes(6));
$project = "$repo/app";
mkdir($project, 0700, true);

try {
    $original = <<<'PHP'
    <?php
    namespace Example;
    class Service {
        public function committed() { return 1; }
        public function deletedLine() {
            echo 'old';
            return 2;
        }
        public function stable() { return 3; }
        public function removed() {}
    }
    PHP;
    file_put_contents("$project/Service.php", $original);
    file_put_contents("$project/Before.php", '<?php function portable() {}');
    file_put_contents("$project/ExcludedTest.php", '<?php function ignoredTest() {}');
    $contract = '<?php namespace Example; interface Calculator { public function getRate(): int; }';
    file_put_contents("$project/Calculator.php", $contract);
    file_put_contents("$project/Rates.php", <<<'PHP'
    <?php
    namespace Example;
    abstract class BaseRates { public function getRate(?int $region = null): int { return 1; } }
    class Rates extends BaseRates implements Calculator {}
    class Other { public function getRate(): int { return 2; } }
    PHP);
    git($repo, 'init', '-q', '-b', 'master');
    git($repo, 'add', '.');
    git($repo, 'commit', '-qm', 'Initial source');
    $base = git($repo, 'rev-parse', 'HEAD');

    git($repo, 'switch', '-qc', 'feature');
    $committed = str_replace('return 1;', 'return 11;', $original);
    file_put_contents("$project/Service.php", $committed);
    git($repo, 'commit', '-qam', 'Feature commit');

    git($repo, 'switch', '-q', 'master');
    file_put_contents("$project/Service.php", str_replace('return 3;', 'return 33;', $original));
    git($repo, 'commit', '-qam', 'Unrelated master commit');
    git($repo, 'switch', '-q', 'feature');

    file_put_contents("$project/Service.php", str_replace("    public function removed() {}\n", '', $committed));
    git($repo, 'add', 'app/Service.php');
    file_put_contents("$project/Service.php", str_replace("        echo 'old';\n", '', file_get_contents("$project/Service.php")));
    file_put_contents("$project/New\nFile.php", '<?php function added() {}');
    file_put_contents("$project/ExcludedTest.php", file_get_contents("$project/ExcludedTest.php") . "\n// An excluded file still has its declaration.");
    file_put_contents("$project/Calculator.php", str_replace('getRate()', 'getRate(?int $region = null)', $contract));
    git($repo, 'mv', 'app/Before.php', 'app/After.php');

    $index = new ProjectIndex();
    foreach (['committed', 'deletedLine', 'stable'] as $name) {
        $index->addMethod(new MethodInfo('Example\\Service::' . $name, 'Example\\Service', $name, "$project/Service.php", 1));
    }
    $index->addMethod(new MethodInfo('portable()', null, 'portable', "$project/After.php", 1));
    $index->addMethod(new MethodInfo('added()', null, 'added', "$project/New\nFile.php", 1));
    $index->addClass(new ClassInfo('Example\Calculator', "$project/Calculator.php", 1, abstractContract: true));
    $index->addClass(new ClassInfo('Example\BaseRates', "$project/Rates.php", 3, abstractContract: true));
    $rates = new ClassInfo('Example\Rates', "$project/Rates.php", 4, 'Example\BaseRates');
    $rates->interfaces = ['Example\Calculator'];
    $index->addClass($rates);
    $index->addClass(new ClassInfo('Example\Other', "$project/Rates.php", 5));
    $index->addMethod(new MethodInfo('Example\Calculator::getRate', 'Example\Calculator', 'getRate', "$project/Calculator.php", 1, abstract: true));
    $index->addMethod(new MethodInfo('Example\BaseRates::getRate', 'Example\BaseRates', 'getRate', "$project/Rates.php", 3));
    $index->addMethod(new MethodInfo('Example\Other::getRate', 'Example\Other', 'getRate', "$project/Rates.php", 5));
    $file = "$repo/graph.sqlite";
    $writer = new SqliteWriter();
    $vendors = new ComposerVendors($project, false);
    $writer->write($file, null, $index, $vendors, $project, []);
    $db = new PDO('sqlite:' . $file);
    $meta = $db->query('SELECT status, base_ref, base, removed FROM branch_diff')->fetch(PDO::FETCH_NUM);
    $names = $db->query('SELECT name FROM changed_methods JOIN methods ON method = id ORDER BY name')->fetchAll(PDO::FETCH_COLUMN);

    if ($meta !== ['ready', 'master', $base, 1] || $names !== ['Example\Calculator::getRate', 'Example\Service::committed', 'Example\Service::deletedLine', 'added()']) {
        throw new RuntimeException('Unexpected branch diff: ' . json_encode([$meta, $names], JSON_THROW_ON_ERROR));
    }
    $implementations = $db->query('SELECT c.name, i.name FROM diff_implements r JOIN methods c ON c.id = r.contract JOIN methods i ON i.id = r.implementation')->fetchAll(PDO::FETCH_NUM);

    if ($implementations !== [['Example\Calculator::getRate', 'Example\BaseRates::getRate']]) {
        throw new RuntimeException('The changed contract should link to the inherited implementation.');
    }

    git($repo, 'reset', '-q', 'HEAD', 'app/Service.php', 'app/Before.php', 'app/After.php');
    rename("$project/After.php", "$project/Before.php");
    unlink("$project/New\nFile.php");
    git($repo, 'restore', 'app/Service.php', 'app/ExcludedTest.php', 'app/Calculator.php');
    $writer->write($file, null, $index, $vendors, $project, []);
    $db = new PDO('sqlite:' . $file);
    $names = $db->query('SELECT name FROM changed_methods JOIN methods ON method = id')->fetchAll(PDO::FETCH_COLUMN);

    if ($names !== ['Example\\Service::committed'] || (int) $db->query('SELECT COUNT(*) FROM diff_implements')->fetchColumn() !== 0) {
        throw new RuntimeException('An incremental export retained stale working-tree changes.');
    }

    $vendorIndex = new ProjectIndex();
    $vendorContracts = [];

    foreach (['first', 'second'] as $scope) {
        $contractPath = "$project/$scope/vendor/Calculator.php";
        $ratesPath = "$project/$scope/vendor/Rates.php";
        $contractClass = new ClassInfo('Library\Calculator', $contractPath, 1, abstractContract: true);
        $ratesClass = new ClassInfo('Library\Rates', $ratesPath, 1);
        $ratesClass->interfaces = [$contractClass->name];
        $aliases = [];
        foreach ([$contractClass, $ratesClass] as $class) {
            $id = $class->name . '::getRate';
            $variant = $id . '@' . $scope;
            $class->methods['getrate'] = new MethodInfo($id, $class->name, 'getRate', $class->file, 1, abstract: $class->abstractContract, vendor: true);
            $vendorIndex->addMethod(new MethodInfo($variant, $class->name, 'getRate', $class->file, 1, abstract: $class->abstractContract, vendor: true));
            $aliases[$id] = $variant;
        }
        $vendorContracts[] = $vendorIndex->methods[$aliases['Library\Calculator::getRate']];
        $vendorIndex->vendorDispatch[$scope] = [[$contractClass->name => $contractClass, $ratesClass->name => $ratesClass], $aliases];
    }

    if ($vendorIndex->contractImplementations($vendorContracts, $vendors) !== [
        'Library\Calculator::getRate@first' => ['Library\Rates::getRate@first' => true],
        'Library\Calculator::getRate@second' => ['Library\Rates::getRate@second' => true],
    ]) {
        throw new RuntimeException('Vendor contracts and implementations should match within their Composer installation.');
    }
} finally {
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($repo, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($files as $entry) {
        $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
    }
    rmdir($repo);
}

echo "Branch diff checks passed.\n";
