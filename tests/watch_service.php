<?php

declare(strict_types=1);

$workspace = sys_get_temp_dir() . '/pcg-watch-service-' . bin2hex(random_bytes(6));
$project = $workspace . '/project';
$out = $workspace . '/graph.sqlite';
$log = $workspace . '/watch.log';
$config = $workspace . '/call-graph.yaml';
$overlay = $workspace . '/call-graph.local.yaml';
mkdir($project, 0700, true);
file_put_contents($project . '/Source.php', '<?php function source(): void { callee(); } function callee(): void {}');

$command = [
    PHP_BINARY, dirname(__DIR__) . '/bin/php-call-graph',
    '--no-run', '--no-progress', '--no-cache', '--out=' . $out,
];
$environment = [
    'PHP_CALL_GRAPH_WATCH_SERVICE' => '1',
    'PHP_CALL_GRAPH_PROJECT_DIR' => $project,
    'PHP_CALL_GRAPH_PROJECT_TARGET' => $project,
] + getenv();
$launch = static function (array $overrides = []) use ($command, $log, $workspace, $environment) {
    $process = proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => ['file', $log, 'wb'], 2 => ['redirect', 1]], $pipes, $workspace, $overrides + $environment);

    if (!is_resource($process)) {
        throw new RuntimeException('Could not launch the watch service.');
    }

    return $process;
};
$assert = static function (bool $passed, string $message) use ($log): void {
    if (!$passed) {
        throw new RuntimeException($message . "\n" . file_get_contents($log));
    }
};
$wait = static function (callable $condition, string $message) use ($log): mixed {
    $deadline = microtime(true) + 15;
    do {
        clearstatcache(true);
        $result = $condition();

        if ($result !== null) {
            return $result;
        }

        usleep(100_000);
    } while (microtime(true) < $deadline);

    throw new RuntimeException($message . "\n" . file_get_contents($log));
};
$waitForExit = static fn ($process): int => $wait(static function () use ($process): ?int {
    $status = proc_get_status($process);

    return $status['running'] ? null : $status['exitcode'];
}, 'Watch service did not exit.');
$disabledMount = ['PHP_CALL_GRAPH_PROJECT_DIR' => ''];
$process = null;

try {
    $process = $launch($disabledMount);
    $assert($waitForExit($process) === 0 && !is_file($out), 'Missing YAML must disable the Compose watcher.');
    proc_close($process);

    file_put_contents($config, "project: nonexistent\nformat: sqlite\nwatch: false\n");
    $process = $launch($disabledMount);
    $assert($waitForExit($process) === 0 && !is_file($out), 'A disabled watcher must exit before checking the project.');
    proc_close($process);

    file_put_contents($config, "project: project\nformat: sqlite\nwatch: {enabled: true, interval: 1}\n");
    $process = $launch($disabledMount);
    $assert($waitForExit($process) !== 0 && !is_file($out), 'An enabled watcher must require a project mount.');
    proc_close($process);

    $process = $launch();
    $wait(static fn () => is_file($out) ? true : null, 'The service did not publish its first graph.');
    $inode = fileinode($out);
    file_put_contents($overlay, "watch: {enabled: false}\n");
    $assert($waitForExit($process) === 0, 'Disabling the running watcher must stop the service with status 0.');
    $assert(fileinode($out) === $inode, 'Disabling the watcher must preserve the published graph.');
} finally {
    if (is_resource($process)) {
        proc_terminate($process, SIGTERM);
        proc_close($process);
    }

    $entries = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($workspace, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($entries as $entry) {
        $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
    }
    rmdir($workspace);
}

echo "Compose watch service checks passed.\n";
