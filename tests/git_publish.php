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

$workspace = sys_get_temp_dir() . '/pcg-publish-' . bin2hex(random_bytes(6));
$root = $workspace . '/project';
$out = $workspace . '/graph.sqlite';
mkdir($root . '/tests', 0700, true);
mkdir($workspace . '/tmp', 0700);

$run = static function (array $command) use ($root, $workspace): array {
    $env = array_replace(getenv(), ['TMPDIR' => $workspace . '/tmp', 'XDEBUG_MODE' => 'off']);
    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes, $root, $env);
    expect(is_resource($process), 'Could not start fixture process.');
    $output = stream_get_contents($pipes[1]);
    fclose($pipes[1]);

    return [proc_close($process), $output];
};
$git = static function (string ...$arguments) use ($run): void {
    [$status, $output] = $run([
        'git', '-c', 'user.name=Call Graph Test', '-c', 'user.email=pcg@example.test',
        '-c', 'commit.gpgsign=false', ...$arguments,
    ]);
    expect($status === 0, 'Fixture Git command failed.', $output);
};
$pcg = [PHP_BINARY, dirname(__DIR__) . '/bin/php-call-graph', '--format=sqlite', '--no-cache', '--no-progress', '--out=' . $out];
$fixture = $root . '/tests/fixture.php';

try {
    $source = '<?php function publishSource(): void { publishTarget(); } function publishTarget(): void {}';
    file_put_contents($root . '/Source.php', $source);
    file_put_contents($fixture, <<<'PHP'
        <?php
        $dirs = explode(PATH_SEPARATOR, getenv('PHP_INI_SCAN_DIR'));
        $call = ['publishSource()', 'publishTarget()', dirname(__DIR__) . '/Source.php', 1, 2];
        file_put_contents(end($dirs) . '/synthetic.xt', "PHP Call Graph evidence v1\n" . json_encode($call) . "\n");
        if ($argv[1] === 'switch') {
            passthru('git switch --quiet other', $status);
            exit($status);
        }
        PHP);
    $git('init', '-q', '-b', 'main');
    $git('add', 'Source.php', 'tests/fixture.php');
    $git('commit', '-qm', 'Initial fixture');
    $git('switch', '-qc', 'other');
    file_put_contents($root . '/Source.php', $source . "\n");
    $git('commit', '-qam', 'Change the checkout');
    $git('switch', '-q', 'main');

    [$status, $output] = $run([...$pcg, '--run', '', '--', PHP_BINARY, '-n', $fixture, 'stay']);
    expect($status === 0, 'Fixture must publish an initial graph and snapshot.', $output);
    $published = hash_file('sha256', $out);
    $snapshot = $out . '.evidence/run.pcg';
    $initial = file_get_contents($snapshot);
    [$status, $output] = $run([...$pcg, '--run', '', '--', PHP_BINARY, '-n', $fixture, 'switch']);
    expect($status !== 0 && str_contains($output, 'Git references changed') && hash_file('sha256', $out) === $published
        && file_get_contents($snapshot) === $initial, 'A checkout during a test command must preserve the prior graph and snapshot.', $output);
    $git('switch', '-q', 'main');

    $settings = $root . '/suite.yaml';
    file_put_contents($settings, Yaml::dump([
        'tests' => [
            'enabled' => true,
            'partial' => true,
            'publish_every' => 1,
            'command' => [PHP_BINARY, '-n', $fixture, 'switch'],
            'suites' => ['switch' => []],
            'teardown' => [PHP_BINARY, '-n', '-r', 'touch("teardown");'],
        ],
    ], 8));
    [$status, $output] = $run([...$pcg, '--config=' . $settings]);
    expect($status !== 0 && str_contains($output, 'Git references changed') && hash_file('sha256', $out) === $published
        && !file_exists($out . '.evidence/suite-switch.pcg'), 'A checkout during a suite must prevent partial publication.', $output);
    expect(is_file($root . '/teardown') && glob($workspace . '/tmp/php-call-graph-trace-*') === [],
        'An aborted suite must still run teardown and clean its trace directory.', $output);
} finally {
    $entries = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($workspace, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($entries as $entry) {
        $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
    }
    rmdir($workspace);
}

echo "Git publication checks passed.\n";
