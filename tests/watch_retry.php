<?php

declare(strict_types=1);

$directory = sys_get_temp_dir() . '/pcg-retry-' . bin2hex(random_bytes(6));
mkdir($directory, 0700);
$calls = $directory . '/calls';
$log = $directory . '/watch.log';
$worker = 'file_put_contents($argv[1], "try\n", FILE_APPEND); exit(count(file($argv[1])) === 1 ? 1 : 0);';
$command = [
    'bash', dirname(__DIR__) . '/bin/watch-index', $directory, '1', '1', '1', '0',
    PHP_BINARY, '-n', '-r', $worker, $calls,
];
$process = proc_open($command, [1 => ['file', $log, 'wb'], 2 => ['redirect', 1]], $pipes, $directory);

try {
    if (!is_resource($process)) {
        throw new RuntimeException('Could not launch watch fixture.');
    }

    $deadline = microtime(true) + 10;

    while ((!is_file($calls) || count(file($calls)) < 2) && microtime(true) < $deadline) {
        usleep(100_000);
    }
    usleep(1_200_000);

    if (!is_file($calls) || count(file($calls)) !== 2 || !str_contains(file_get_contents($log), 'Retrying in 1 s.')) {
        throw new RuntimeException('A failed worker should retry unchanged inputs once and stop after success. ' . file_get_contents($log));
    }
} finally {
    if (is_resource($process)) {
        proc_terminate($process, SIGTERM);
        proc_close($process);
    }

    foreach (glob($directory . '/*') as $path) {
        unlink($path);
    }
    rmdir($directory);
}

echo "Watch retry checks passed.\n";
