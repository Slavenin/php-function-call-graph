<?php

declare(strict_types=1);

namespace PhpCallGraph\Console;

final class TestTraceRun
{
    private readonly string $directory;

    /** @var resource|null */
    private $process = null;

    public function __construct(bool $cleanupOnShutdown = true)
    {
        $this->directory = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR
            . 'php-call-graph-trace-' . bin2hex(random_bytes(12));
        if (!@mkdir($this->directory, 0700)) {
            throw new \RuntimeException('Cannot create a temporary directory for Xdebug traces.');
        }

        if ($cleanupOnShutdown) {
            register_shutdown_function($this->close(...));
        }
    }

    /** @param non-empty-list<string> $command */
    public function run(array $command, string $projectRoot): int
    {
        $this->start($command, $projectRoot);
        $status = proc_close($this->process);
        $this->process = null;

        return $status < 0 ? 1 : $status;
    }

    /**
     * @param non-empty-list<string> $command
     * @param array<string, string> $variables
     * @param array<string, string> $placeholders
     */
    public function start(
        array $command,
        string $directory,
        array $variables = [],
        array $placeholders = [],
        bool $compress = false,
    ): void
    {
        $outputDir = addcslashes($this->directory, "\"\\\$");
        $compression = (int) $compress;
        $ini = <<<INI
xdebug.start_with_request=yes
xdebug.trace_format=1
xdebug.trace_options=0
xdebug.trace_output_name=trace.%p.%u
xdebug.use_compression=$compression
xdebug.collect_params=0
xdebug.collect_return=0
xdebug.collect_assignments=0
xdebug.output_dir="$outputDir"
INI;
        if (@file_put_contents($this->directory . '/zz-call-graph.ini', $ini . "\n") !== strlen($ini) + 1) {
            throw new \RuntimeException('Cannot write the temporary Xdebug configuration.');
        }

        $placeholders['{trace_dir}'] = $this->directory;
        $command = array_map(static fn (string $argument): string => strtr($argument, $placeholders), $command);
        $variables = array_map(static fn (string $value): string => strtr($value, $placeholders), $variables);
        $environment = array_replace(getenv(), $variables);
        $scanDir = $environment['PHP_INI_SCAN_DIR'] ?? null;
        // An empty path segment loads the compiled-in scan directory. An explicitly empty setting disables it.
        $environment['PHP_INI_SCAN_DIR'] = ($scanDir === '' ? '' : ($scanDir ?? '') . PATH_SEPARATOR) . $this->directory;
        $environment['XDEBUG_MODE'] = 'trace';
        unset($environment['XDEBUG_CONFIG']);

        $this->process = @proc_open($command, [STDIN, STDOUT, STDERR], $pipes, $directory, $environment);
        if (!is_resource($this->process)) {
            throw new \RuntimeException('Cannot start the test command.');
        }
    }

    public function poll(): ?int
    {
        $status = proc_get_status($this->process);
        if ($status['running']) {
            return null;
        }
        $code = proc_close($this->process);
        $this->process = null;

        return $status['exitcode'] >= 0 ? $status['exitcode'] : ($code >= 0 ? $code : 1);
    }

    /** @return list<string> */
    public function files(): array
    {
        $files = [];
        foreach (new \FilesystemIterator($this->directory) as $entry) {
            if ($entry->isFile() && preg_match('/\.xt(?:\.gz)?$/D', $entry->getFilename())) {
                $files[] = $entry->getPathname();
            }
        }

        sort($files, SORT_STRING);

        return $files;
    }

    public function close(): void
    {
        if (is_resource($this->process)) {
            proc_terminate($this->process);
            for ($attempt = 0; $attempt < 20 && proc_get_status($this->process)['running']; ++$attempt) {
                usleep(50_000);
            }
            if (proc_get_status($this->process)['running']) {
                proc_terminate($this->process, 9);
            }
            proc_close($this->process);
            $this->process = null;
        }
        if (!is_dir($this->directory)) {
            return;
        }
        foreach (new \FilesystemIterator($this->directory) as $entry) {
            if ($entry->isFile() || $entry->isLink()) {
                @unlink($entry->getPathname());
            }
        }
        @rmdir($this->directory);
    }
}
