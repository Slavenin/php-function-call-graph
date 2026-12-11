<?php

declare(strict_types=1);

use PhpCallGraph\Console\WatchInputs;

require dirname(__DIR__) . '/vendor/autoload.php';

function expectSame(bool $same, string $previous, string $current, string $reason): void
{
    if (($previous === $current) !== $same) {
        throw new RuntimeException($reason);
    }
}

$workspace = sys_get_temp_dir() . '/call-graph-watch-' . bin2hex(random_bytes(6));
$root = "$workspace/project with spaces";
mkdir("$root/src", 0700, true);
mkdir("$root/config", 0700);
mkdir("$root/var/cache", 0700, true);
$source = "$root/src/Main.php";
$serviceConfig = "$root/config/services.yaml";
$container = "$root/var/cache/TestContainer.xml";
$routes = "$root/var/cache/url_generating_routes.php";
$out = "$root/var/graph.php";

function git(string $path, string ...$arguments): void
{
    $process = proc_open(['git', '-C', $path, '-c', 'user.name=Watch Fixture', '-c', 'user.email=watch@example.test', ...$arguments],
        [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w']], $pipes);

    if ($process === false || proc_close($process) !== 0) {
        throw new RuntimeException('Git fixture command failed: ' . implode(' ', $arguments));
    }
}

try {
    file_put_contents($source, '<?php function source() { return 1; }');
    file_put_contents($serviceConfig, "services: {}\n");
    file_put_contents("$root/.gitignore", "/src/ignored.php\n/config/\n/var/\n/dependencies/\n");
    $watch = new WatchInputs($root, false, null, [$container], $out);
    $initial = $watch->fingerprint();

    file_put_contents($out, 'generated graph');
    file_put_contents("$root/var/cache/facts.json", 'cached values');
    expectSame(true, $initial, $watch->fingerprint(), 'Generated graph and cache must not invalidate their own inputs');

    file_put_contents("$root/src/ignored.php", '<?php function ignored() {}');
    $ignored = $watch->fingerprint();
    expectSame(false, $initial, $ignored, 'A PHP file must be visible outside Git');
    file_put_contents($serviceConfig, "services: { service: App\\Example }\n");
    $changedConfig = $watch->fingerprint();
    expectSame(false, $ignored, $changedConfig, 'Symfony YAML changes must invalidate the fingerprint');

    file_put_contents($container, '<container><services/></container>');
    $withContainer = $watch->fingerprint();
    expectSame(false, $changedConfig, $withContainer, 'A previously missing explicit container must become an input');
    file_put_contents($routes, '<?php return ["a"];');
    expectSame(false, $withContainer, $watch->fingerprint(), 'An explicit container must track its sibling routes');
    unlink($routes);
    expectSame(true, $withContainer, $watch->fingerprint(), 'Removing sibling routes must restore the missing-file identity');

    file_put_contents("$root/phpstan.neon", "includes:\n    - var/cache/extra.neon\n");
    $withoutInclude = $watch->fingerprint();
    file_put_contents("$root/var/cache/extra.neon", "parameters: {}\n");
    expectSame(false, $withoutInclude, $watch->fingerprint(), 'A newly generated PHPStan include must become an input');

    file_put_contents("$root/composer.json", '{"config":{"vendor-dir":"dependencies"}}');
    mkdir("$root/dependencies/composer", 0700, true);
    $withoutMap = $watch->fingerprint();
    file_put_contents("$root/dependencies/composer/autoload_classmap.php", '<?php return [];');
    expectSame(false, $withoutMap, $watch->fingerprint(), 'Composer maps in a custom vendor directory must become inputs');

    git($root, 'init', '-q', '-b', 'main');
    git($root, 'add', '.');
    git($root, 'commit', '-qm', 'Initial content');
    $base = $watch->fingerprint();
    git($root, 'switch', '-qc', 'feature');
    expectSame(true, $base, $watch->fingerprint(), 'A branch switch at the same commit needs no rebuild');
    file_put_contents($source, '<?php function source() { return 2; }');
    git($root, 'commit', '-qam', 'Change the PHP input');
    $feature = $watch->fingerprint();
    expectSame(false, $base, $feature, 'A new commit on the same branch must invalidate the fingerprint');
    git($root, 'switch', '-q', 'main');
    expectSame(true, $base, $watch->fingerprint(), 'Returning to an unchanged branch must restore the initial fingerprint');
    git($root, 'switch', '-q', '--detach', 'feature');
    expectSame(true, $feature, $watch->fingerprint(), 'Detached HEAD must retain the selected commit identity');
    git($root, 'update-ref', 'refs/remotes/origin/main', 'feature');
    expectSame(false, $feature, $watch->fingerprint(), 'Moving the comparison base must invalidate the fingerprint');
    git($root, 'update-ref', '-d', 'refs/remotes/origin/main');

    file_put_contents($source, '<?php function source() { return 3; }');
    $dirty = $watch->fingerprint();
    expectSame(false, $feature, $dirty, 'A snapshot must include a dirty PHP input');
    file_put_contents($source, '<?php function source() { return 4; }');
    expectSame(false, $dirty, $watch->fingerprint(), 'A snapshot must hash new content in a previously dirty file');
    git($root, 'restore', 'src/Main.php');
    expectSame(true, $feature, $watch->fingerprint(), 'Restoring the working file must restore the commit fingerprint');

    $new = "$root/src/new\nfile.php";
    file_put_contents($new, '<?php function untracked() {}');
    expectSame(false, $feature, $watch->fingerprint(), 'A snapshot must include an untracked PHP path containing newlines');
    unlink($new);
    expectSame(true, $feature, $watch->fingerprint(), 'Removing an untracked file must restore the commit fingerprint');

    $worktree = "$workspace/linked";
    git($root, 'worktree', 'add', '-q', $worktree, 'main');
    $linked = new WatchInputs($worktree, false, null, [], "$worktree/graph.sqlite");
    $linkedBase = $linked->fingerprint();
    git($worktree, 'switch', '-q', '--detach', 'feature');
    expectSame(false, $linkedBase, $linked->fingerprint(), 'Linked worktrees must follow their own HEAD');

    $path = getenv('PATH');
    mkdir("$workspace/bin", 0700);
    file_put_contents("$workspace/bin/fdfind", <<<'BASH'
#!/bin/sh
set -eu
git -C "$PCG_WATCH_ROOT" switch -q --detach main
exec /usr/bin/fdfind "$@"
BASH);
    chmod("$workspace/bin/fdfind", 0700);
    putenv("PATH=$workspace/bin:$path");
    putenv("PCG_WATCH_ROOT=$root");

    try {
        $watch->fingerprint();
        throw new LogicException('A scan that changed HEAD must be rejected');
    } catch (RuntimeException $error) {
        expectSame(true, 'Git references changed while checking graph inputs.', $error->getMessage(), 'The checkout must invalidate the ongoing scan');
    } finally {
        putenv("PATH=$path");
        putenv('PCG_WATCH_ROOT');
    }
} finally {
    $entries = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($workspace, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($entries as $entry) {
        $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
    }
    rmdir($workspace);
}

echo "Watch input checks passed.\n";
