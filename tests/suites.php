<?php

declare(strict_types=1);

use Symfony\Component\Yaml\Yaml;

require dirname(__DIR__) . '/vendor/autoload.php';

function expect(bool $passed, string $message, string $output = ''): void
{
    if (!$passed) {
        throw new RuntimeException($message . ($output === '' ? '' : "\n" . $output));
    }
}

$workspace = sys_get_temp_dir() . '/pcg-suites-' . bin2hex(random_bytes(6));
$root = $workspace . '/project';
$file = $root . '/graph.sqlite';
foreach (['project/tests/named', 'project/tests/found', 'tmp'] as $directory) {
    mkdir($workspace . '/' . $directory, 0700, true);
}
file_put_contents($root . '/Example.php', <<<'PHP'
    <?php
    final class SuiteExample
    {
        public static function run(): void { self::hit(); }
        private static function hit(): void {}
    }
    PHP);
file_put_contents($root . '/tests/fixture.php', <<<'PHP'
    <?php
    [$file, $traces, $directory, $config] = $argv;
    $root = dirname(__DIR__);
    if (getcwd() !== $directory || !is_dir($traces) || getenv('SETTING') !== 'value with spaces'
        || getenv('XDEBUG_MODE') !== 'trace'
        || (basename($directory) === 'found' && $config !== $directory . '/phpunit.xml.dist')) {
        exit(7);
    }
    if (is_file($root . '/barrier')) {
        touch($root . '/ready-' . basename($directory));
        $deadline = microtime(true) + 3;
        while (count(glob($root . '/ready-*')) < 2) {
            if (microtime(true) >= $deadline) {
                exit(8);
            }
            usleep(20_000);
        }
    }
    if (is_file('delay')) {
        sleep(8);
    }
    $count = (int) file_get_contents('count.txt');
    file_put_contents($root . '/run.log', basename($directory) . "\n", FILE_APPEND | LOCK_EX);
    if ($count === -2) {
        file_put_contents($traces . '/broken.xt', "File format: 4\nTRACE START [2026-01-01]\n");
        exit(0);
    }
    if ($count < 0) {
        exit(23);
    }
    require $root . '/Example.php';
    for ($i = 0; $i < $count; ++$i) {
        SuiteExample::run();
    }
    if (!extension_loaded('xdebug')) {
        $record = ['SuiteExample::run', 'SuiteExample::hit', $root . '/Example.php', 4, $count];
        file_put_contents($traces . '/synthetic.xt', "PHP Call Graph evidence v1\n" . json_encode($record) . "\n");
    }
    PHP);
file_put_contents($root . '/tests/found/phpunit.xml.dist', '<phpunit/>');
file_put_contents($root . '/tests/named/count.txt', '2');
file_put_contents($root . '/tests/found/count.txt', '3');

$php = version_compare(phpversion('xdebug') ?: '0', '3.3', '>=') ? [PHP_BINARY] : [PHP_BINARY, '-n'];
$settings = [
    'format' => 'sqlite',
    'progress' => false,
    'cache' => false,
    'tests' => [
        'enabled' => true,
        'changed_only' => true,
        'parallel' => 2,
        'env' => ['SETTING' => 'value with spaces'],
        'command' => [...$php, '{project_dir}/tests/fixture.php', '{trace_dir}', '{suite_dir}', '{config}'],
        'setup' => [PHP_BINARY, '-n', '-r', 'file_put_contents("hooks", "setup\n", FILE_APPEND);'],
        'teardown' => [PHP_BINARY, '-n', '-r', 'file_put_contents("hooks", "teardown\n", FILE_APPEND);'],
        'suites' => ['named' => ['directory' => 'tests/named', 'watch' => ['count.txt']]],
        'discover' => ['tests/*/phpunit.xml.dist', 'tests/found/phpunit.xml.dist'],
        'watch' => ['tests/found/count.txt'],
    ],
];

$run = static function (array $config, array $args = []) use ($root, $workspace): array {
    file_put_contents($root . '/call-graph.yaml', Yaml::dump($config, 8));
    $cmd = [PHP_BINARY, dirname(__DIR__) . '/bin/php-call-graph', '--config=call-graph.yaml', ...$args];
    $env = array_replace(getenv(), ['TMPDIR' => $workspace . '/tmp', 'XDEBUG_MODE' => 'off']);
    $process = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes, $root, $env);
    expect(is_resource($process), 'Cannot start call graph CLI.');
    $output = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $status = proc_close($process);
    expect(glob($workspace . '/tmp/php-call-graph-trace-*') === [], 'Temporary traces survived suite execution.');

    return [$status, $output];
};
$hits = static function () use ($file): int {
    $db = new PDO('sqlite:' . $file);

    return (int) $db->query("SELECT SUM(hits) FROM calls WHERE evidence = 'confirmed'")->fetchColumn();
};

try {
    touch($root . '/barrier');
    [$status, $output] = $run($settings);
    expect($status === 0 && $hits() === 5, 'The two suites run concurrently and overlapping discovery patterns import one snapshot.', $output);
    unlink($root . '/barrier');
    expect(file_get_contents($root . '/hooks') === "setup\nteardown\n", 'Setup and teardown run once per batch.', $output);

    [$status, $output] = $run($settings);
    expect($status === 0 && $hits() === 5 && substr_count($output, 'Reuse traces for ') === 2, 'The next build reuses snapshots without adding hits.', $output);
    expect(file_get_contents($root . '/hooks') === "setup\nteardown\n", 'A cache hit needs no setup or teardown.');

    $snapshot = $file . '.evidence/suite-named.pcg';
    $marker = dirname($snapshot) . '/.suites/suite-named.pcg.sha256';
    [$fingerprint] = explode(' ', file_get_contents($marker), 2);
    file_put_contents($snapshot, "PHP Call Graph evidence v1\n");
    file_put_contents($marker, $fingerprint . ' ' . hash_file('sha256', $snapshot));
    [$status, $output] = $run($settings);
    expect($status === 0 && $hits() === 5 && str_contains($output, 'Run test suite suite-named.pcg')
        && str_contains($output, 'Reuse traces for suite-discovered-'), 'A matching legacy snapshot must rerun its suite.', $output);

    [$header, $digests, $calls] = explode("\n", file_get_contents($snapshot), 3);
    $sources = json_decode($digests, true, flags: JSON_THROW_ON_ERROR);
    $sources[$workspace . '/removed-source.php'] = hash('sha256', '');
    file_put_contents($snapshot, $header . "\n" . json_encode($sources, JSON_THROW_ON_ERROR) . "\n" . $calls);
    file_put_contents($marker, $fingerprint . ' ' . hash_file('sha256', $snapshot));
    [$status, $output] = $run($settings);
    expect($status === 0 && $hits() === 5 && str_contains($output, 'Run test suite suite-named.pcg')
        && str_contains($output, 'Reuse traces for suite-discovered-'), 'A missing source should invalidate the suite even when its marker matches.', $output);

    $original = hash_file('sha256', $file);
    file_put_contents($root . '/tests/named/count.txt', '-1');
    [$status, $output] = $run($settings);
    expect($status === 23 && hash_file('sha256', $file) === $original, 'A failed retry must preserve the published SQLite database.', $output);
    expect(!is_file($snapshot) && is_file(dirname($snapshot) . '/.suites/suite-named.pcg.sha256.previous'), 'A failed suite keeps its last snapshot outside automatic imports.', $output);

    file_put_contents($root . '/tests/named/count.txt', '-2');
    [$status, $output] = $run($settings);
    expect($status === 1 && hash_file('sha256', $file) === $original && str_contains($output, 'complete Xdebug'), 'A suite with a truncated trace cannot publish, even if its command returns success.', $output);

    file_put_contents($root . '/tests/named/count.txt', '7');
    [$status, $output] = $run($settings);
    expect($status === 0 && $hits() === 10 && substr_count($output, 'Run test suite ') === 1, 'Only the changed suite reruns and its new hits replace old hits.', $output);
    expect(is_file($snapshot) && !is_file(dirname($snapshot) . '/.suites/suite-named.pcg.sha256.previous'), 'Successful replacement clears the previous snapshot.');

    $settings['tests']['discover'] = [];
    $settings['tests']['partial'] = true;
    $settings['tests']['publish_every'] = 1;
    file_put_contents($root . '/tests/named/count.txt', '4');
    [$status, $output] = $run($settings);
    expect($status === 0 && $hits() === 4 && substr_count($output, 'Written ') === 1, 'The removed suite stops contributing and the last batch is published once.', $output);

    $settings['tests']['timeout'] = 1;
    $settings['tests']['suites']['named']['watch'][] = 'delay';
    file_put_contents($root . '/tests/named/delay', '');
    [$status, $output] = $run($settings);
    expect($status === 124 && $hits() === 0 && str_contains($output, 'Trace run timed out'), 'Partial publication omits the timed-out suite.', $output);

    $history = file_get_contents($root . '/run.log');
    expect(substr_count($history, "found\n") === 1 && substr_count($history, "named\n") === 7, 'Only changed, stale, legacy or failed suites execute again.');
} finally {
    $entries = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($workspace, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($entries as $entry) {
        $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
    }
    rmdir($workspace);
}

echo "Test suite tracing checks passed.\n";
