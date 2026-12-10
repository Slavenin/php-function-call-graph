<?php

declare(strict_types=1);

use PhpCallGraph\Analysis\ProjectFiles;

require dirname(__DIR__) . '/vendor/autoload.php';

function expectPaths(array $expected, array $found, string $root): void
{
    $paths = array_map(static fn (string $path): string => substr($path, strlen($root) + 1), $found);
    sort($expected);

    if ($expected !== $paths) {
        throw new RuntimeException('Unexpected discovery paths: ' . json_encode($paths, JSON_THROW_ON_ERROR));
    }
}

$tmp = sys_get_temp_dir() . '/call-graph-discovery-' . bin2hex(random_bytes(6));
$root = "$tmp/project with spaces";
mkdir($root, 0700, true);
$path = getenv('PATH');

try {
    foreach ([
        "src/with\nnewline.php", 'src/ignored.php', 'src/upper.PHP', '.hidden/private.php', 'src/.hidden.php',
        'vendor/library.php', 'module/node_modules/generated.php', 'module/lib[deps]/library.php',
        'module/libd/source.php', 'module/var/cache/generated.php', 'var/log/generated.php',
        'tests/TestCase.php', 'spec/Fixture.php', 'features/Feature.php',
        'tests/Resources/config/services.yml', 'spec/Resources/config/services.yml',
        'src/Resources/config/dev/nested/Resources/services.yml', 'config/packages/dev/Resources/services.yml',
        'app/config/services.yml',
    ] as $file) {
        $directory = dirname("$root/$file");

        if (!is_dir($directory)) {
            mkdir($directory, 0700, true);
        }

        touch("$root/$file");
    }

    mkdir("$root/.git");
    file_put_contents("$root/.gitignore", "src/ignored.php\n");
    touch("$root/src/.linked.php");
    symlink("$root/src/.linked.php", "$root/src/link.php");
    symlink("$root/src/ignored.php", "$root/src/another-path.php");
    symlink("$root/vendor", "$root/src/linked-directory");
    mkdir("$root/src/fake.php");
    $vendor = ['module/lib[deps]'];
    $sources = ['module/libd/source.php', 'src/ignored.php', "src/with\nnewline.php", 'src/.linked.php'];
    $configs = ['app/config', 'config', 'spec/Resources', 'spec/Resources/config', 'src/Resources', 'src/Resources/config'];
    $regular = ProjectFiles::discover($root, false, $vendor);
    expectPaths($sources, $regular->php, $root);
    expectPaths($configs, $regular->serviceConfigDirectories, $root);
    $withTests = ProjectFiles::discover($root, true, $vendor);
    expectPaths([...$sources, 'tests/TestCase.php', 'features/Feature.php', 'spec/Fixture.php'], $withTests->php, $root);
    expectPaths([
        ...$configs, 'config/packages/dev/Resources', 'src/Resources/config/dev/nested/Resources',
        'tests/Resources', 'tests/Resources/config',
    ], $withTests->serviceConfigDirectories, $root);

    mkdir("$tmp/bin");
    file_put_contents("$tmp/bin/fdfind", "#!/bin/sh\nprintf '%s\\0' \"\$FAKE_FD_FILE\"\nprintf 'cannot read a directory' >&2\n");
    chmod("$tmp/bin/fdfind", 0700);
    putenv("PATH=$tmp/bin:$path");
    putenv("FAKE_FD_FILE=$root/src/ignored.php");
    $graph = "$tmp/graph.sqlite";
    file_put_contents($graph, 'previous graph');
    $command = [PHP_BINARY, dirname(__DIR__) . '/bin/php-call-graph', "--project=$root", '--format=sqlite', "--out=$graph"];
    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes);
    $message = stream_get_contents($pipes[1]);
    fclose($pipes[1]);

    if (proc_close($process) === 0 || !str_contains($message, 'cannot read a directory') || file_get_contents($graph) !== 'previous graph') {
        throw new RuntimeException('Partial fdfind result must leave the previous graph intact: ' . $message);
    }
} finally {
    putenv($path === false ? 'PATH' : "PATH=$path");
    putenv('FAKE_FD_FILE');
    $paths = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($paths as $entry) {
        $entry->isDir() && !$entry->isLink() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
    }
    rmdir($tmp);
}

echo "File discovery checks passed.\n";
