<?php

declare(strict_types=1);

use PhpCallGraph\Analysis\ProjectIndexer;
use PhpCallGraph\Output\SqliteWriter;
use PhpCallGraph\PhpStan\ParallelFileAnalysis;
use PhpCallGraph\PhpStan\PhpStanCallCollector;

require dirname(__DIR__) . '/vendor/autoload.php';

function expectSame(mixed $expected, mixed $actual, string $reason): void
{
    if ($expected !== $actual) {
        throw new RuntimeException($reason);
    }
}

$project = sys_get_temp_dir() . '/call-graph-parallel-' . bin2hex(random_bytes(6));
mkdir($project, 0700);

try {
    file_put_contents($project . '/Base.php', '<?php namespace WorkerFixture; class Base { public function charge(): void {} }');
    file_put_contents($project . '/Client.php', '<?php namespace WorkerFixture; function bill(Child $child): void { $child->charge(); }');
    file_put_contents($project . '/ZZChild.php', '<?php namespace WorkerFixture; class Child extends Base {}');
    for ($i = 1; $i <= 32; ++$i) {
        file_put_contents("$project/Empty$i.php", "<?php namespace WorkerFixture; class Empty$i {}");
    }
    $files = glob($project . '/*.php');
    $collector = new PhpStanCallCollector();
    $serial = $collector->collect($project, $files, $files);
    $messages = [];
    $progress = static function (string $event, array $state = []) use (&$messages): void {
        if ($event === 'message') {
            $messages[] = $state['message'];
        }
    };
    $parallel = $collector->collect($project, $files, $files, progress: $progress, workers: 4);
    expectSame(true, in_array('PHPStan workers: 4', $messages, true), 'The parallel fixture must run on four workers.');
    expectSame($files, $parallel['completed'], 'Parallel completion order must match the input file order.');
    expectSame('charge', $parallel['calls'][0]->calleeMethod ?? null, 'A call receiving its type from another worker must be visible.');
    expectSame(true, in_array($project . '/ZZChild.php', $parallel['dependencies'][$project . '/Client.php'], true), 'A dependency on a file in a different worker block must be recorded.');
    expectSame(['WorkerFixture\\Base'], $parallel['ancestry']['WorkerFixture\\Child'], 'Parallel analysis must resolve ancestry across worker blocks.');
    expectSame(serialize($serial), serialize($parallel), 'Calls, ancestry and dependencies must equal serial analysis in the same order.');

    $messages = [];
    $collector->collect($project, $files, [$project . '/Client.php'], progress: $progress, workers: 4);
    expectSame([], $messages, 'A small batch should use the existing serial path.');
    $indexer = new ProjectIndexer(workers: 4);
    $indexer->index($project, false, [], $progress, cacheDir: $project . '/cache');
    $messages = [];
    $indexer->index($project, false, [], $progress, cacheDir: $project . '/cache');
    expectSame(true, in_array('Cache: 35/35 files reused, 0 to (re)analyze', $messages, true), 'A parallel analysis should fill the normal per-file cache.');

    $lock = SqliteWriter::acquire($project . '/graph.sqlite');
    $previous = pcntl_signal_get_handler(SIGTERM);
    $signal = null;
    pcntl_signal(SIGTERM, static function (int $received) use (&$signal): void {
        $signal = $received;
    });

    try {
        $startedWrite = $project . '/worker-ready';
        $analyse = static function (string $file) use ($startedWrite): array {
            $result = PhpStanCallCollector::emptyResult() + ['file' => $file, 'diagnostic' => null];

            if ($file === 'blocked') {
                $result['diagnostic'] = str_repeat('x', 8 * 1024 * 1024);
                touch($startedWrite);
            }

            return $result;
        };
        $stop = static function (string $event, array $state) use ($startedWrite): void {
            if ($event !== 'advance' || $state['file'] !== 'ready') {
                return;
            }

            $deadline = microtime(true) + 2;
            while (!is_file($startedWrite) && microtime(true) < $deadline) {
                clearstatcache(true, $startedWrite);
                usleep(1000);
            }
            expectSame(true, is_file($startedWrite), 'The sibling must prepare a result larger than the socket buffer.');
            posix_kill(getmypid(), SIGTERM);
        };

        try {
            (new ParallelFileAnalysis())->run([['ready'], ['blocked']], $analyse, $stop);
            throw new LogicException('A terminated worker pool returned a result.');
        } catch (RuntimeException $error) {
            expectSame('PHPStan analysis interrupted by signal 15.', $error->getMessage(), 'Termination must cleanly interrupt analysis.');
        }
        expectSame(SIGTERM, $signal, 'The previous signal handler must receive the interruption after cleanup.');
        expectSame(-1, pcntl_waitpid(-1, $status, WNOHANG), 'Termination must reap every worker.');
    } finally {
        pcntl_signal(SIGTERM, $previous);
    }

    unset($lock);
    SqliteWriter::acquire($project . '/graph.sqlite');

    try {
        (new ParallelFileAnalysis())->run([['file'], ['other']], static fn (): array => ['file' => 'wrong'], null);
        throw new LogicException('A malformed worker response was accepted.');
    } catch (RuntimeException $error) {
        expectSame('PHPStan worker returned an invalid result.', $error->getMessage(), 'Invalid data must abort parallel analysis.');
    }
    expectSame(-1, pcntl_waitpid(-1, $status, WNOHANG), 'Bad worker data must reap every worker.');
} finally {
    $entries = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($project, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );
    foreach ($entries as $entry) {
        $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
    }
    rmdir($project);
}

echo "Parallel PHPStan checks passed.\n";
