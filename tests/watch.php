<?php

declare(strict_types=1);

use PhpCallGraph\Output\SqliteWriter;

require dirname(__DIR__) . '/vendor/autoload.php';

function expect(bool $passed, string $message): void
{
    if (!$passed) {
        throw new RuntimeException($message);
    }
}

$workspace = sys_get_temp_dir() . '/call-graph-watch-' . bin2hex(random_bytes(6));
$project = $workspace . '/project';
$out = $workspace . '/graph.sqlite';
$log = $workspace . '/watch.log';
$compiler = $project . '/compiled.xml';
$compiled = '<container><services/></container>';
mkdir($project . '/tests', 0700, true);
file_put_contents($compiler, $compiled);
file_put_contents($project . '/Source.php', '<?php function sourceBefore(): void { callee(); } function callee(): void {}');
file_put_contents($project . '/tests/Extra.php', '<?php function onlyTests(): void {}');
file_put_contents($project . '/tests/run.php', '<?php touch(' . var_export($workspace . '/ran-tests', true) . ');');
file_put_contents($project . '/call-graph.yaml', <<<'YAML'
format: sqlite
watch:
  interval: 1
progress: false
app_containers:
  app: compiled.xml
tests:
  enabled: true
  command: [php, tests/run.php]
save_evidence: never.pcg
YAML);
mkdir($out . '.evidence', 0700);
file_put_contents($out . '.evidence/stale.pcg', 'This stored snapshot must not be loaded');
$scans = $workspace . '/scans';
mkdir($workspace . '/bin', 0700);
file_put_contents($workspace . '/bin/fdfind', <<<'SH'
#!/bin/sh
set -eu
if [ "${PHP_CALL_GRAPH_WATCH_WORKER:-}" = 1 ]; then
    printf 'scan\n' >> "$PCG_SCAN_LOG"
fi
exec /usr/bin/fdfind "$@"
SH);
chmod($workspace . '/bin/fdfind', 0700);
$lock = SqliteWriter::acquire($out);

$command = [PHP_BINARY, dirname(__DIR__) . '/bin/php-call-graph', '--project=' . $project, '--out=' . $out];
$environment = ['PATH' => $workspace . '/bin:' . getenv('PATH'), 'PCG_SCAN_LOG' => $scans] + getenv();
$process = proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => ['file', $log, 'wb'], 2 => ['redirect', 1]], $pipes, env_vars: $environment);
expect(is_resource($process), 'Could not start the watch CLI');

$wait = static function (callable $condition, string $message) use ($process, $log): void {
    $deadline = microtime(true) + 15;
    do {
        clearstatcache(true);

        if ($condition()) {
            return;
        }

        if (!proc_get_status($process)['running']) {
            break;
        }

        usleep(100_000);
    } while (microtime(true) < $deadline);

    throw new RuntimeException($message . "\n" . file_get_contents($log));
};

$hasMethod = static function (string $method) use ($out): bool {
    if (!is_file($out)) {
        return false;
    }

    $database = new PDO('sqlite:' . $out);
    $statement = $database->prepare('SELECT count(*) FROM methods WHERE name = ?');
    $statement->execute([$method . '()']);

    return (int) $statement->fetchColumn() === 1;
};

try {
    $wait(fn () => str_contains(file_get_contents($log), 'Another process'), 'Watch did not back off while the SQLite writer lock was held');
    expect(!is_file($out), 'The watcher must not publish while another process holds the lock');
    unset($lock);
    $wait(fn () => $hasMethod('sourceBefore'), 'Watch did not publish its initial index');
    expect(file($scans) === ["scan\n", "scan\n"], 'Watch must reuse the first discovery for analysis and discover again before publishing');
    expect((int) (new PDO('sqlite:' . $out))->query('SELECT count(*) FROM calls')->fetchColumn() === 1, 'Watch must index the source call');
    expect(!$hasMethod('onlyTests'), 'The initial index must follow the configured input scope');
    $inode = fileinode($out);
    usleep(1_200_000);
    clearstatcache(true);
    expect(fileinode($out) === $inode, 'Idle watch must not replace the index');

    file_put_contents($compiler, '<broken');
    $wait(fn () => str_contains(file_get_contents($log), 'Could not read the Symfony container XML'), 'Watch did not report the broken container');
    expect(fileinode($out) === $inode && $hasMethod('sourceBefore'), 'A bad container must leave the published index intact');

    file_put_contents($project . '/Source.php', '<?php function sourceAfter(): void { callee(); } function callee(): void {}');
    file_put_contents($compiler, $compiled);
    $wait(fn () => $hasMethod('sourceAfter'), 'Watch did not recover after the container was repaired');
    expect(!$hasMethod('sourceBefore'), 'Watch must remove a method absent from the current source');

    file_put_contents($project . '/call-graph.local.yaml', "include_tests: true\n");
    $wait(fn () => $hasMethod('onlyTests'), 'Watch did not reload a newly created local YAML overlay');
    expect(!is_file($workspace . '/ran-tests') && !is_file($project . '/never.pcg'), 'Watch must not run configured tests or create evidence');

    proc_terminate($process, SIGTERM);
    $wait(fn () => !proc_get_status($process)['running'], 'Watch did not stop after SIGTERM');
    expect(str_contains(file_get_contents($log), 'Interrupted by signal 15'), 'The watcher must handle SIGTERM');
} finally {
    $status = proc_get_status($process);

    if ($status['running']) {
        proc_terminate($process, SIGKILL);
    }

    proc_close($process);
    $entries = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($workspace, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($entries as $entry) {
        $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
    }
    rmdir($workspace);
}

echo "Watch mode checks passed.\n";
