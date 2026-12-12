<?php

declare(strict_types=1);

use PhpCallGraph\Console\AnalyzeCommand;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

require dirname(__DIR__) . '/vendor/autoload.php';

function expect(bool $passed, string $message): void
{
    if (!$passed) {
        throw new RuntimeException($message);
    }
}

$root = sys_get_temp_dir() . '/call-graph-sqlite-' . bin2hex(random_bytes(6));
$dbFile = $root . '/graph.sqlite';

try {
    foreach (['One', 'Two'] as $app) {
        mkdir($root . '/' . $app . '/vendor/composer', 0700, true);
        file_put_contents($root . '/' . $app . '/vendor/composer/autoload_classmap.php', sprintf(
            '<?php return [%s => __DIR__ . "/../../Handler.php"];',
            var_export($app . '\\Handler', true),
        ));
        file_put_contents($root . '/' . $app . '/Handler.php', '<?php namespace ' . $app . '; final class Handler implements \Shared\Job { public function process(): void {} }');
        $container = <<<XML
            <container xmlns="http://symfony.com/schema/dic/services"><services>
                <service id="runner" class="Shared\\Runner">
                    <tag name="console.command" command="fixture:run"/>
                    <argument type="service" id="job"/>
                </service>
                <service id="job" class="$app\\Handler"/>
            </services></container>
            XML;
        file_put_contents($root . '/' . $app . '/Container.xml', $container);
    }
    file_put_contents($root . '/Source.php', <<<'PHP'
        <?php
        namespace Shared;

        interface Job { public function process(): void; }
        final class Runner
        {
            public function __construct(private Job $job) {}
            public function execute(): void
            {
                $this->job->process();
            }
        }
        PHP);

    $run = static function (array $args) use ($root): array {
        $base = [PHP_BINARY, dirname(__DIR__) . '/bin/php-call-graph', '--format=sqlite', '--project=' . $root, '--no-cache', '--no-progress'];
        $process = proc_open([...$base, ...$args], [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes, $root);

        if (!is_resource($process)) {
            throw new RuntimeException('Could not start the indexer.');
        }

        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);

        return [proc_close($process), $output];
    };
    $options = ['--app-container=one=One/Container.xml', '--app-container=two=Two/Container.xml'];
    [$status, $output] = $run($options);
    expect($status === 0 && is_file($dbFile), 'SQLite export is usable without a target: ' . $output);
    expect(str_contains($output, 'Writing static calls directly to SQLite') && !str_contains($output, 'Building adjacency lists'), 'Static SQLite export skips adjacency lists.');

    $db = new PDO('sqlite:' . $dbFile);
    expect($db->query('PRAGMA quick_check')->fetchColumn() === 'ok', 'SQLite graph is valid');
    expect($db->query('SELECT from_method.name || " -> " || to_method.name FROM calls
        JOIN methods from_method ON from_method.id = src JOIN methods to_method ON to_method.id = dst
        WHERE from_method.name = \'Shared\Runner::execute\' ORDER BY to_method.name')->fetchAll(PDO::FETCH_COLUMN) === [
        'Shared\Runner::execute -> One\Handler::process',
        'Shared\Runner::execute -> Two\Handler::process',
    ], 'Shared static graph records both possibilities');
    expect($db->query('SELECT app || " " || name FROM unavailable JOIN methods ON methods.id = method ORDER BY app')->fetchAll(PDO::FETCH_COLUMN) === [
        'one Two\Handler::process',
        'two One\Handler::process',
    ], 'Each app sees its own Composer class and leaves the unmapped shared code visible');
    expect($db->query('SELECT app || " " || name FROM entries JOIN methods ON methods.id = method WHERE kind = "command" ORDER BY app')->fetchAll(PDO::FETCH_COLUMN) === [
        'one Shared\Runner::execute',
        'two Shared\Runner::execute',
    ], 'The same entry method is registered independently in each app');
    expect($db->query('SELECT app || " " || name FROM excluded JOIN methods ON methods.id = dst ORDER BY app')->fetchAll(PDO::FETCH_COLUMN) === [
        'one Two\Handler::process',
        'two One\Handler::process',
    ], 'A concrete DI receiver excludes only the competing candidate at that site');
    $line = (int) $db->query('SELECT c.line FROM calls c
        JOIN methods caller ON caller.id = c.src JOIN methods callee ON callee.id = c.dst
        WHERE caller.name = \'Shared\Runner::execute\' AND callee.name = \'One\Handler::process\'')->fetchColumn();

    $emptyEvidence = $root . '/empty.pcg';
    file_put_contents($emptyEvidence, "PHP Call Graph evidence v1\n");
    $comparisonFile = $root . '/comparison.sqlite';
    [$status, $output] = $run([...$options, '--trace=' . $emptyEvidence, '--out=' . $comparisonFile]);
    expect($status === 0 && str_contains($output, 'Building adjacency lists'), 'Explicit evidence uses the graph builder: ' . $output);
    $comparison = new PDO('sqlite:' . $comparisonFile);
    foreach (['methods', 'calls', 'async', 'apps', 'entries', 'excluded', 'unavailable', 'call_groups'] as $table) {
        expect($db->query("SELECT * FROM $table")->fetchAll(PDO::FETCH_NUM) === $comparison->query("SELECT * FROM $table")->fetchAll(PDO::FETCH_NUM), 'Direct export matches graph export in ' . $table);
    }
    $comparison = null;
    $db = null;

    $asyncMap = $root . '/async.json';
    file_put_contents($asyncMap, json_encode([[
        'from' => 'Shared\Runner::execute',
        'to' => 'One\Handler::process',
        'file' => 'Source.php',
        'line' => $line,
        'route' => 'manual',
    ]], JSON_THROW_ON_ERROR));
    [$status, $output] = $run([...$options, '--async-map=' . $asyncMap]);
    expect($status === 0 && str_contains($output, 'Building adjacency lists'), 'An explicit async map uses the graph builder: ' . $output);
    $db = new PDO('sqlite:' . $dbFile);
    expect($db->query("SELECT app, route FROM async")->fetchAll(PDO::FETCH_NUM) === [['', 'manual']], 'The explicit route is published.');
    expect((int) $db->query('SELECT count(*) FROM calls')->fetchColumn() === 1, 'The explicit route replaces only its matched static call.');
    $db = null;
    [$status, $output] = $run($options);
    expect($status === 0 && str_contains($output, 'Writing static calls directly to SQLite'), 'Removing the map restores direct export: ' . $output);
    $db = new PDO('sqlite:' . $dbFile);
    expect((int) $db->query('SELECT count(*) FROM async')->fetchColumn() === 0, 'Removing a map clears its old async edge.');
    expect((int) $db->query('SELECT count(*) FROM calls')->fetchColumn() === 2, 'Removing a map restores the replaced static call.');
    $db = null;

    $previousDirectory = getcwd();
    $previousGcSetting = gc_enabled();
    chdir($root);

    try {
        foreach ([[true, false], [true, true], [false, false]] as [$initiallyEnabled, $interrupt]) {
            $initiallyEnabled ? gc_enable() : gc_disable();
            $report = new class ($interrupt) extends BufferedOutput {
                public ?bool $duringAnalysis = null;
                public ?bool $duringExport = null;

                public function __construct(private readonly bool $interrupt)
                {
                    parent::__construct();
                }

                protected function doWrite(string $message, bool $newline): void
                {
                    if (str_starts_with($message, 'PHPStan pass: calls: 0/')) {
                        $this->duringAnalysis = gc_enabled();
                    }

                    if ($message === 'Writing SQLite graph and application metadata') {
                        $this->duringExport = gc_enabled();

                        if ($this->interrupt) {
                            throw new LogicException('fixture interrupted export');
                        }
                    }
                }
            };
            $arguments = new ArrayInput(['--format' => 'sqlite', '--project' => $root, '--out' => 'gc.sqlite', '--no-cache' => true]);

            try {
                expect((new AnalyzeCommand())->run($arguments, $report) === 0 && !$interrupt, 'The fixture export must succeed unless interrupted.');
            } catch (LogicException $error) {
                expect($interrupt && $error->getMessage() === 'fixture interrupted export', $error->getMessage());
            }

            expect($report->duringAnalysis === $initiallyEnabled && $report->duringExport === false, 'Cycle collection is deferred only after PHPStan.');
            expect(gc_enabled() === $initiallyEnabled, 'The command restores the caller’s cycle collection setting after success or failure.');
        }
    } finally {
        $previousGcSetting ? gc_enable() : gc_disable();
        chdir($previousDirectory);
    }

    $sourceFile = $root . '/Source.php';
    $callRecord = static fn (int $hits): string =>
        json_encode(['Shared\Runner::execute', 'One\Handler::process', $sourceFile, $line, $hits], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
    $legacy = static fn (int $hits): string => "PHP Call Graph evidence v1\n" . $callRecord($hits);
    $record = static fn (int $hits): string => "PHP Call Graph evidence v2\n"
        . json_encode([$sourceFile => hash_file('sha256', $sourceFile)], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n"
        . $callRecord($hits);
    $observations = static function () use ($dbFile): array {
        $db = new PDO('sqlite:' . $dbFile);

        return $db->query("SELECT evidence, hits FROM calls WHERE evidence <> 'static' ORDER BY evidence")->fetchAll(PDO::FETCH_NUM);
    };
    $evidence = $dbFile . '.evidence';
    $suite = $evidence . '/first.pcg';
    $raw = $root . '/input.pcg';
    file_put_contents($raw, $legacy(2));
    [$status, $output] = $run([...$options, '--trace=' . $raw, '--save-evidence=' . $suite]);
    expect($status === 0 && file_get_contents($suite) === $record(2), 'A named snapshot can create the evidence directory: ' . $output);
    file_put_contents($evidence . '/second.pcg', $record(3));
    $legacySnapshot = $evidence . '/legacy.pcg';
    file_put_contents($legacySnapshot, $legacy(13));
    foreach ([[], ['--trace=./graph.sqlite.evidence/first.pcg', '--trace-root=' . dirname($root)]] as $args) {
        [$status, $output] = $run([...$options, ...$args]);
        expect($status === 0 && str_contains($output, 'Skipping legacy evidence') && $observations() === [['confirmed', 5]], 'Rebuilds import both current snapshots once and skip legacy evidence: ' . $output);
    }
    [$status, $output] = $run([...$options, '--trace=' . $legacySnapshot]);
    expect($status === 0 && str_contains($output, 'Importing legacy evidence') && $observations() === [['confirmed', 18]],
        'Explicit imports still permit legacy snapshots with a warning: ' . $output);
    unlink($legacySnapshot);

    file_put_contents($raw, $record(7));
    [$status, $output] = $run([...$options, '--trace=' . $raw, '--trace=' . $evidence . '/second.pcg', '--save-evidence=' . $suite]);
    expect($status === 0 && $observations() === [['confirmed', 10]], 'A new suite run replaces that suite while keeping other suites: ' . $output);
    expect(file_get_contents($suite) === $record(7), 'The replacement snapshot contains the new run alone');

    $testCommand = [PHP_BINARY, '-n', '-r', <<<'PHP'
        $dirs = explode(PATH_SEPARATOR, getenv('PHP_INI_SCAN_DIR'));
        exit(file_put_contents(end($dirs) . '/synthetic.xt', $argv[1]) === false ? 1 : 0);
        PHP,
    ];
    [$status, $output] = $run([...$options, '--run', '', '--', ...$testCommand, $record(11)]);
    expect($status === 0 && $observations() === [['confirmed', 21]], 'SQLite --run saves observations by default: ' . $output);
    expect(file_get_contents($evidence . '/run.pcg') === $record(11), 'The default snapshot contains only this test run');

    $source = file_get_contents($sourceFile);
    file_put_contents($sourceFile, str_replace('<?php', "<?php\n", $source));
    [$status, $output] = $run($options);
    expect($status === 0 && $observations() === [], 'Snapshot hits for old call lines must not survive as runtime edges: ' . $output);
    file_put_contents($sourceFile, $source);

    [$status, $output] = $run([$options[0]]);
    expect($status === 0 && $observations() === [['confirmed', 21]], 'Changing application contexts keeps recorded calls: ' . $output);
    $db = new PDO('sqlite:' . $dbFile);
    foreach (['apps', 'entries', 'excluded', 'unavailable'] as $table) {
        expect($db->query("SELECT count(*) FROM $table WHERE app = 'two'")->fetchColumn() === 0, 'Removing an application clears its data from ' . $table);
    }
    $db = null;

    $handler = $root . '/Two/Handler.php';
    $handlerSource = file_get_contents($handler);
    unlink($handler);
    [$status, $output] = $run([$options[0]]);
    expect($status === 0, 'Removing a method unavailable to the remaining application must succeed: ' . $output);
    $db = new PDO('sqlite:' . $dbFile);
    expect($db->query('SELECT count(*) FROM unavailable')->fetchColumn() === 0, 'No unavailable IDs survive the removed method');
    expect($db->query('PRAGMA foreign_key_check')->fetchAll() === [], 'Unavailable IDs respect method references');
    $db = null;
    file_put_contents($handler, $handlerSource);

    $originalDb = hash_file('sha256', $dbFile);
    file_put_contents($raw, $record(13));
    file_put_contents($evidence . '/broken.pcg', $record(1) . "broken\n");
    [$status, $output] = $run([...$options, '--trace=' . $raw, '--save-evidence=' . $suite]);
    expect($status !== 0 && str_contains($output, 'Invalid evidence'), 'A malformed saved snapshot fails the rebuild: ' . $output);
    expect(file_get_contents($suite) === $record(7) && hash_file('sha256', $dbFile) === $originalDb, 'Failed rebuild preserves the previous snapshot and database');

    rename($evidence, $root . '/saved-evidence');
    [$status, $output] = $run($options);
    expect($status === 0 && str_contains($output, 'Writing static calls directly to SQLite') && $observations() === [], 'Returning to direct export clears evidence from the published calls: ' . $output);

    mkdir($root . '/existing');
    file_put_contents($root . '/existing/keep', 'preserve');
    [$status, $output] = $run([...$options, '--out=existing']);
    expect($status !== 0 && str_contains($output, 'Could not publish the SQLite graph'), 'An invalid destination fails at publication');
    expect(file_get_contents($root . '/existing/keep') === 'preserve' && glob($root . '/.call-graph-*') === [], 'Failed publication preserves the old destination and removes the temporary database');

    [$status, $output] = $run(['--app-container=one=One/Container.xml', '--out=One/Container.xml']);
    expect($status !== 0 && str_contains($output, 'distinct from all inputs'), 'An export cannot overwrite its container XML');
} finally {
    $entries = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($entries as $entry) {
        $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
    }
    rmdir($root);
}

echo "SQLite export checks passed.\n";
