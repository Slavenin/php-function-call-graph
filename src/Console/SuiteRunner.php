<?php

declare(strict_types=1);

namespace PhpCallGraph\Console;

use PhpCallGraph\Analysis\ProjectIndex;
use PhpCallGraph\Graph\CallGraphBuilder;
use PhpCallGraph\Trace\TraceReader;
use Symfony\Component\Console\Output\OutputInterface;

final class SuiteRunner
{
    /** @param array<string, mixed> $tests */
    public static function validate(array $tests): void
    {
        TestSuites::validate($tests, [
            'enabled' => 'bool',
            'command' => 'argv',
            'env' => 'env',
            'working_dir' => 'path',
            'trace_root' => 'string',
            'parallel' => 'parallel',
            'changed_only' => 'bool',
            'timeout' => 'count',
            'setup' => 'argv',
            'teardown' => 'argv',
            'suites' => 'suites',
            'discover' => 'paths',
            'watch' => 'paths',
            'partial' => 'bool',
            'publish_every' => 'count',
        ], 'tests');
        foreach ($tests['suites'] ?? [] as $name => $settings) {
            if (!is_string($name) || !preg_match('/^[a-zA-Z0-9][a-zA-Z0-9._-]{0,79}$/D', $name) || !is_array($settings)) {
                throw new \RuntimeException('Expected test suites with names of up to 80 letters, digits, dots, underscores or hyphens.');
            }
            TestSuites::validate($settings, [
                'directory' => 'path',
                'command' => 'argv',
                'env' => 'env',
                'trace_root' => 'string',
                'timeout' => 'count',
                'watch' => 'paths',
            ], 'tests.suites.' . $name);
        }
        if (($tests['publish_every'] ?? 0) > 0 && !($tests['partial'] ?? false)) {
            throw new \RuntimeException('tests.publish_every requires tests.partial: true.');
        }
    }

    /**
     * @param array<string, mixed> $tests
     * @param callable(): void $publish
     * @param callable(): void $assertGitUnchanged
     */
    public function run(
        array $tests,
        string $projectRoot,
        string $out,
        ProjectIndex $index,
        OutputInterface $output,
        callable $publish,
        callable $assertGitUnchanged,
    ): int {
        $suites = TestSuites::resolve($tests, $projectRoot);
        $evidence = $out . '.evidence';
        $state = $evidence . '/.suites';
        if (!is_dir($state) && !@mkdir($state, 0700, true) && !is_dir($state)) {
            throw new \RuntimeException(sprintf('Cannot create test suite state directory %s.', $state));
        }
        $lock = @fopen($state . '/lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
            if (is_resource($lock)) {
                fclose($lock);
            }
            throw new \RuntimeException(sprintf('Cannot lock test suites for index %s. Another trace run may be active.', $out));
        }

        try {
            $changedOnly = $tests['changed_only'] ?? false;
            $digest = $changedOnly ? TestSuites::projectDigest($index, $tests, $projectRoot) : '';
            $pending = [];
            $reader = new TraceReader();
            foreach ($suites as $file => $suite) {
                $fingerprint = $changedOnly ? TestSuites::fingerprint($suite, $projectRoot, $digest) : '';
                $snapshot = $evidence . '/' . $file;
                $marker = $state . '/' . $file . '.sha256';
                $saved = $changedOnly && is_file($marker) ? @file_get_contents($marker) : false;

                if ($saved !== false && str_starts_with($saved, $fingerprint . ' ')
                    && $reader->hasCurrentSources($snapshot) && $saved === self::snapshotMarker($snapshot, $fingerprint)) {
                    $output->writeln('Reuse traces for ' . $file, OutputInterface::OUTPUT_RAW);
                    continue;
                }
                if (file_exists($snapshot) || is_link($snapshot)) {
                    if (!self::isSnapshot($snapshot) || ($file !== 'run.pcg' && !is_file($marker))) {
                        throw new \RuntimeException(sprintf('Test suite would overwrite an unmanaged file %s.', $snapshot));
                    }
                }
                $pending[$file] = [$suite, $snapshot, $marker, $fingerprint];
            }
            $assertGitUnchanged();
            $removed = [];
            foreach (new \FilesystemIterator($state) as $entry) {
                if (!$entry->isFile() || !str_ends_with($entry->getFilename(), '.pcg.sha256')) {
                    continue;
                }
                $marker = $entry->getPathname();
                $file = $entry->getBasename('.sha256');
                if (!isset($suites[$file])) {
                    self::archiveSnapshot($evidence . '/' . $file, $marker . '.previous');
                    $removed[] = $marker;
                }
            }
            $result = 0;
            if ($pending === []) {
                $publish();
            } else {
                $result = $this->runPending($pending, $tests, $projectRoot, $index, $output, $publish, $assertGitUnchanged);
            }
            foreach ($result === 0 ? $removed : [] as $marker) {
                self::removeSnapshot($marker . '.previous');
                if (!@unlink($marker)) {
                    throw new \RuntimeException(sprintf('Cannot remove test suite state %s.', $marker));
                }
            }

            return $result;
        } finally {
            fclose($lock);
        }
    }

    /**
     * @param array<string, array{array<string,mixed>, string, string, string}> $pending
     * @param array<string, mixed> $tests
     * @param callable(): void $publish
     * @param callable(): void $assertGitUnchanged
     */
    private function runPending(
        array $pending,
        array $tests,
        string $projectRoot,
        ProjectIndex $index,
        OutputInterface $output,
        callable $publish,
        callable $assertGitUnchanged,
    ): int {
        $active = [];
        $partial = $tests['partial'] ?? false;
        $batch = $tests['publish_every'] ?? 0;
        $limit = $tests['parallel'] ?? 1;
        $completed = 0;
        $published = false;
        $result = 0;
        $hookPath = realpath($projectRoot . '/' . ($tests['working_dir'] ?? '.'));
        if ($hookPath === false || !is_dir($hookPath)
            || ($hookPath !== $projectRoot && !str_starts_with($hookPath, rtrim($projectRoot, '/') . '/'))) {
            throw new \RuntimeException('tests.working_dir must be a directory inside the project.');
        }
        $cleaned = false;
        $cleanup = static function () use (&$active, &$cleaned, $tests, $hookPath, $projectRoot, $output): int {
            if ($cleaned) {
                return 0;
            }
            $cleaned = true;
            foreach ($active as [$run]) {
                $run->close();
            }
            $active = [];

            return self::hook('teardown', $tests, $hookPath, $projectRoot, $output);
        };
        register_shutdown_function($cleanup);
        $symbols = CallGraphBuilder::symbols($index);
        $builder = new CallGraphBuilder();
        try {
            $result = self::hook('setup', $tests, $hookPath, $projectRoot, $output);
            if ($result !== 0) {
                return $result;
            }
            $assertGitUnchanged();
            foreach ($pending as [, $snapshot, $marker]) {
                self::archiveSnapshot($snapshot, $marker . '.previous');
                self::writeMarker($marker, 'pending');
            }
            while ($pending !== [] || $active !== []) {
                while (count($active) < $limit && ($name = array_key_first($pending)) !== null) {
                    [$suite, $snapshot, $marker, $fingerprint] = $pending[$name];
                    unset($pending[$name]);
                    $run = new TestTraceRun(cleanupOnShutdown: false);
                    $output->writeln('Run test suite ' . $name, OutputInterface::OUTPUT_RAW);
                    try {
                        $run->start($suite['command'], $suite['path'], $suite['env'], [
                            '{project_dir}' => $projectRoot,
                            '{suite_dir}' => $suite['path'],
                            '{config}' => $suite['config'],
                        ], compress: true);
                        $active[$name] = [$run, $suite, $snapshot, $marker, $fingerprint, hrtime(true)];
                    } catch (\RuntimeException|\ValueError $error) {
                        $run->close();
                        $output->writeln($name . ' failed. ' . $error->getMessage(), OutputInterface::OUTPUT_RAW);
                        $result = $result ?: 1;
                    }
                }
                foreach ($active as $name => [$run, $suite, $snapshot, $marker, $fingerprint, $start]) {
                    $status = $run->poll();
                    // shortcut: the parent checks timeouts between imports, use a per-command timer if imports block too long.
                    if ($status === null && $suite['timeout'] > 0
                        && (hrtime(true) - $start) / 1e9 >= $suite['timeout']) {
                        $status = 124;
                    }
                    if ($status === null) {
                        continue;
                    }
                    $assertGitUnchanged();
                    try {
                        if ($status !== 0) {
                            $message = $status === 124 ? 'Trace run timed out.' : sprintf('Test command exited with status %d.', $status);
                            throw new \RuntimeException($message);
                        }
                        $traces = $run->files();
                        if ($traces === []) {
                            throw new \RuntimeException('No Xdebug traces were produced.');
                        }
                        $builder->compactTraces($traces, $symbols, $suite['trace_root'], $projectRoot, $snapshot, $assertGitUnchanged);
                        self::writeMarker($marker, self::snapshotMarker($snapshot, $fingerprint));
                        self::removeSnapshot($marker . '.previous');
                        ++$completed;
                        $output->writeln('Saved traces for ' . $name, OutputInterface::OUTPUT_RAW);
                    } catch (ProjectChanged $error) {
                        throw $error;
                    } catch (\RuntimeException|\JsonException $error) {
                        self::removeSnapshot($snapshot);
                        $output->writeln($name . ' failed. ' . $error->getMessage(), OutputInterface::OUTPUT_RAW);
                        $result = $result ?: ($status ?: 1);
                    } finally {
                        $run->close();
                        unset($active[$name]);
                    }
                    if ($batch > 0 && $completed >= $batch) {
                        $publish();
                        $completed = 0;
                        $published = true;
                    }
                }
                if ($active !== []) {
                    usleep(50_000);
                }
            }
        } finally {
            $teardownStatus = $cleanup();
            $result = $result ?: $teardownStatus;
        }
        if (($result === 0 || $partial) && (!$published || $completed > 0)) {
            $publish();
        }

        return $result;
    }

    /** @param array<string, mixed> $tests */
    private static function hook(string $name, array $tests, string $cwd, string $project, OutputInterface $output): int
    {
        $command = $tests[$name] ?? [];
        if ($command === []) {
            return 0;
        }
        $output->writeln('Run tests.' . $name, OutputInterface::OUTPUT_RAW);
        $replace = static fn (string $arg): string => strtr($arg, ['{project_dir}' => $project, '{suite_dir}' => $cwd]);
        try {
            $process = @proc_open(
                array_map($replace, $command),
                [STDIN, STDOUT, STDERR],
                $pipes,
                $cwd,
                array_replace(getenv(), array_map($replace, $tests['env'] ?? [])),
            );
        } catch (\ValueError) {
            $process = false;
        }
        if (!is_resource($process)) {
            $output->writeln('Cannot start tests.' . $name, OutputInterface::OUTPUT_RAW);

            return 1;
        }
        $exit = proc_close($process);
        if ($exit !== 0) {
            $output->writeln(sprintf('tests.%s exited with status %d.', $name, $exit), OutputInterface::OUTPUT_RAW);
        }

        return $exit < 0 ? 1 : $exit;
    }

    private static function isSnapshot(string $path): bool
    {
        return TraceReader::evidenceVersion($path) !== null;
    }

    private static function removeSnapshot(string $path): void
    {
        if ((file_exists($path) || is_link($path)) && (!self::isSnapshot($path) || !@unlink($path))) {
            throw new \RuntimeException(sprintf('Cannot remove stale evidence snapshot %s.', $path));
        }
    }

    private static function archiveSnapshot(string $path, string $previous): void
    {
        if (file_exists($path) || is_link($path)) {
            if (!self::isSnapshot($path)
                || ((file_exists($previous) || is_link($previous)) && !self::isSnapshot($previous))
                || !@rename($path, $previous)) {
                throw new \RuntimeException(sprintf('Cannot preserve stale evidence snapshot %s.', $path));
            }
        }
    }

    private static function snapshotMarker(string $path, string $fingerprint): string
    {
        $digest = @hash_file('sha256', $path);
        if ($digest === false) {
            throw new \RuntimeException(sprintf('Cannot hash evidence snapshot %s.', $path));
        }

        return $fingerprint . ' ' . $digest;
    }

    private static function writeMarker(string $path, string $fingerprint): void
    {
        $temp = tempnam(dirname($path), '.state-');
        if ($temp === false) {
            throw new \RuntimeException(sprintf('Cannot save test suite state %s.', $path));
        }
        try {
            if (@file_put_contents($temp, $fingerprint) !== strlen($fingerprint) || !@rename($temp, $path)) {
                throw new \RuntimeException(sprintf('Cannot save test suite state %s.', $path));
            }
        } finally {
            if (is_file($temp)) {
                unlink($temp);
            }
        }
    }
}
