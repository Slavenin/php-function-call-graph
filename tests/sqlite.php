<?php

declare(strict_types=1);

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
    $db = null;

    $record = static fn (int $hits): string => "PHP Call Graph evidence v1\n"
        . json_encode(['Shared\Runner::execute', 'One\Handler::process', $root . '/Source.php', $line, $hits], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
    $observations = static function () use ($dbFile): array {
        $db = new PDO('sqlite:' . $dbFile);

        return $db->query("SELECT evidence, hits FROM calls WHERE evidence <> 'static' ORDER BY evidence")->fetchAll(PDO::FETCH_NUM);
    };
    $evidence = $dbFile . '.evidence';
    $suite = $evidence . '/first.pcg';
    $raw = $root . '/input.pcg';
    file_put_contents($raw, $record(2));
    [$status, $output] = $run([...$options, '--trace=' . $raw, '--save-evidence=' . $suite]);
    expect($status === 0 && file_get_contents($suite) === $record(2), 'A named snapshot can create the evidence directory: ' . $output);
    file_put_contents($evidence . '/second.pcg', $record(3));
    foreach ([[], ['--trace=./graph.sqlite.evidence/first.pcg', '--trace-root=' . dirname($root)]] as $args) {
        [$status, $output] = $run([...$options, ...$args]);
        expect($status === 0 && $observations() === [['confirmed', 5]], 'Rebuilds import both suites once at their saved paths: ' . $output);
    }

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

    $originalDb = hash_file('sha256', $dbFile);
    file_put_contents($raw, $record(13));
    file_put_contents($evidence . '/broken.pcg', $record(1) . "broken\n");
    [$status, $output] = $run([...$options, '--trace=' . $raw, '--save-evidence=' . $suite]);
    expect($status !== 0 && str_contains($output, 'Invalid evidence'), 'A malformed saved snapshot fails the rebuild: ' . $output);
    expect(file_get_contents($suite) === $record(7) && hash_file('sha256', $dbFile) === $originalDb, 'Failed rebuild preserves the previous snapshot and database');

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
