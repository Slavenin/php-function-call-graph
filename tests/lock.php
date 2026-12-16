<?php

declare(strict_types=1);

use PhpCallGraph\Analysis\ComposerVendors;
use PhpCallGraph\Analysis\ProjectIndex;
use PhpCallGraph\Graph\CallGraph;
use PhpCallGraph\Output\SqliteWriter;

require dirname(__DIR__) . '/vendor/autoload.php';

function expect(bool $passed, string $reason): void
{
    if (!$passed) {
        throw new RuntimeException($reason);
    }
}

function expectFailure(callable $run, string $message): void
{
    try {
        $run();
    } catch (RuntimeException $error) {
        expect(str_contains($error->getMessage(), $message), $error->getMessage());

        return;
    }

    throw new RuntimeException('Expected to fail with ' . $message);
}

$root = sys_get_temp_dir() . '/call-graph-lock-' . bin2hex(random_bytes(6));
mkdir($root, 0700);
$out = $root . '/graph.sqlite';
$other = $root . '/other.sqlite';
$cli = [PHP_BINARY, dirname(__DIR__) . '/bin/php-call-graph', "--project=$root", '--format=sqlite', '--no-cache', '--no-progress'];
$first = null;
$pipes = [];

$run = static function (string $file) use ($cli): array {
    $process = proc_open([...$cli, "--out=$file"], [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $output);
    expect(is_resource($process), 'Could not start the competing indexer.');
    $text = stream_get_contents($output[1]);
    fclose($output[1]);

    return [proc_close($process), $text];
};

$readStatus = static function (string $file): array {
    $script = <<<'PHP'
$_SERVER['REQUEST_METHOD'] = 'GET';
$_GET = ['action' => 'status'];
putenv('PHP_CALL_GRAPH_DB=' . $argv[1]);
require $argv[2];
PHP;
    $process = proc_open([PHP_BINARY, '-r', $script, $file, dirname(__DIR__) . '/public/api.php'], [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $output);
    expect(is_resource($process), 'Could not query the index status.');
    $json = stream_get_contents($output[1]);
    fclose($output[1]);
    expect(proc_close($process) === 0, 'Status request failed: ' . $json);

    return json_decode($json, true, flags: JSON_THROW_ON_ERROR);
};

try {
    expect($readStatus($out) === ['building' => false, 'version' => null], 'A missing index must have no version.');
    expect(iterator_count(new FilesystemIterator($root)) === 0, 'Probing status must leave the directory untouched.');
    $writer = SqliteWriter::acquire($out);
    expect($readStatus($out) === ['building' => true, 'version' => null], 'A first build must be reported before a database exists.');
    unset($writer);

    file_put_contents($root . '/Source.php', '<?php function source() {}');
    $vendors = new ComposerVendors($root, false);
    $args = [new CallGraph(), new ProjectIndex(), $vendors, $root, []];
    (new SqliteWriter())->write($out, ...$args);
    $writer = SqliteWriter::acquire($out);
    $writer->write($root . '/./graph.sqlite', ...$args);
    expect(SqliteWriter::isWriting($out) && !SqliteWriter::isWriting($other), 'Only the requested output lock should be probed.');
    expectFailure(static fn () => $writer->write($other, ...$args), 'different output');
    expectFailure(static fn () => (new SqliteWriter())->write($out, ...$args), 'Another process is writing');

    $script = 'fwrite(STDOUT, "lock-ready\n"); fgets(STDIN); exit(73);';
    $child = proc_open([PHP_BINARY, '-n', '-r', $script], [0 => ['pipe', 'r'], 1 => ['pipe', 'w']], $childPipes);
    expect(is_resource($child), 'Could not start the child process.');

    try {
        stream_set_timeout($childPipes[1], 20);
        expect(fgets($childPipes[1]) === "lock-ready\n", 'The child process did not start.');
        unset($writer);
        (new SqliteWriter())->write($out, ...$args);
    } finally {
        fclose($childPipes[0]);
        fclose($childPipes[1]);
        proc_close($child);
    }

    $before = hash_file('sha256', $out);
    $published = $readStatus($out);
    expect(!$published['building'] && is_string($published['version']), 'An unlocked index must report its version.');
    $first = proc_open(
        [...$cli, "--out=$out", '--run', '', '--', PHP_BINARY, '-n', '-r', $script],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]],
        $pipes,
    );
    expect(is_resource($first), 'Could not start the first indexer.');
    stream_set_timeout($pipes[1], 20);
    $startup = '';
    while (($line = fgets($pipes[1])) !== false && trim($line) !== 'lock-ready') {
        $startup .= $line;
    }
    expect($line !== false, 'The first indexer did not reach its test command: ' . $startup);
    expect($readStatus($out) === ['building' => true, 'version' => $published['version']], 'An in-progress build must preserve the previous version.');

    [$status, $output] = $run($out);
    expect($status !== 0 && str_contains($output, 'Another process is writing'), 'The competing writer must report contention: ' . $output);
    expect(!str_contains($output, 'Indexing '), 'The competing process started analysis before checking the lock: ' . $output);

    [$status, $output] = $run($other);
    expect($status === 0 && is_file($other), 'A different output must allow a concurrent writer: ' . $output);
    expect(hash_file('sha256', $out) === $before, 'The previous graph must stay visible while the first writer is still working.');

    fclose($pipes[0]);
    fclose($pipes[1]);
    expect(proc_close($first) === 73, 'The first indexer must pass through the test command exit status.');
    $first = null;
    expect($readStatus($out) === $published, 'A failed build must release the lock without changing the version.');

    [$status, $output] = $run($out);
    expect($status === 0 && is_file($out), 'A subsequent writer must acquire the lock after the first exits: ' . $output);
    $updated = $readStatus($out);
    expect(!$updated['building'] && $updated['version'] !== $published['version'], 'Replacing the index must change the version.');
} finally {
    foreach ($pipes as $pipe) {
        if (is_resource($pipe)) {
            fclose($pipe);
        }
    }

    if (is_resource($first)) {
        proc_terminate($first);
        proc_close($first);
    }

    foreach (new FilesystemIterator($root) as $entry) {
        unlink($entry->getPathname());
    }
    rmdir($root);
}

echo "SQLite writer lock checks passed.\n";
