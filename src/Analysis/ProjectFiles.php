<?php

declare(strict_types=1);

namespace PhpCallGraph\Analysis;

use RuntimeException;

final class ProjectFiles
{
    /**
     * @param list<string> $php
     * @param list<string> $serviceConfigDirectories
     */
    private function __construct(
        public readonly array $php,
        public readonly array $serviceConfigDirectories,
    ) {
    }

    /** @param list<string> $vendorExcludedPaths */
    public static function discover(string $root, bool $includeTests, array $vendorExcludedPaths): self
    {
        $root = realpath($root) ?: $root;
        $prefix = rtrim($root, '/') . '/';
        $excluded = ['vendor', 'node_modules', '_svn', 'CVS', '_darcs', '**/var/cache', '**/var/log'];

        if (!$includeTests) {
            array_push($excluded, 'test', 'tests', 'Test', 'Tests');
        }

        foreach ($vendorExcludedPaths as $path) {
            $glob = addcslashes($path, '\\*?[]{}!# ');
            $excluded[] = str_contains($path, '/') ? '**/' . $glob : $glob;
        }

        $command = ['fdfind', '--no-ignore', '--case-sensitive', '--print0', '--absolute-path', '--full-path',
            '--color', 'never', '--show-errors'];
        foreach (array_unique($excluded) as $pattern) {
            array_push($command, '--exclude', $pattern . '/');
        }
        array_push($command, '--', '(\.php|/Resources(/config)?)$', $root);

        $php = [];
        $directories = [];
        foreach (self::run($command) as $found) {
            $path = rtrim($found, '/');
            $relative = substr($path, strlen($prefix));

            if (str_ends_with($path, '.php')) {
                if (($includeTests || !preg_match('#(^|/)(spec|features)/#', $relative)) && is_file($path)) {
                    $php[realpath($path) ?: $path] = true;
                }
            } elseif (is_dir($path) && ($includeTests || !preg_match(
                '#(^|/)(src/Resources/config/(test|tests|dev|phpunit)|(config|app/config)/(packages/)?(test|tests|dev))(/|$)#',
                $relative,
            ))) {
                $directories[] = $path;
            }
        }

        foreach (['app/config', 'config'] as $directory) {
            foreach ($vendorExcludedPaths as $vendor) {
                if (str_starts_with($directory . '/', $vendor . '/')) {
                    continue 2;
                }
            }

            if (is_dir($prefix . $directory)) {
                $directories[] = $prefix . $directory;
            }
        }

        $php = array_keys($php);
        sort($php);
        sort($directories);

        return new self($php, array_values(array_unique($directories)));
    }

    /**
     * @param list<string> $command
     * @return list<string>
     */
    private static function run(array $command): array
    {
        $stderr = tmpfile();

        if ($stderr === false) {
            throw new RuntimeException('Cannot open a temporary file for fdfind diagnostics.');
        }

        try {
            $process = @proc_open($command, [1 => ['pipe', 'w'], 2 => $stderr], $pipes);

            if ($process === false) {
                throw new RuntimeException('Cannot start fdfind. Rebuild the CLI image with docker compose build php.');
            }

            $stdout = stream_get_contents($pipes[1]);
            fclose($pipes[1]);
            $status = proc_close($process);
            rewind($stderr);
            $errors = stream_get_contents($stderr);

            if ($status !== 0 || $errors !== '' || $stdout === false || ($stdout !== '' && !str_ends_with($stdout, "\0"))) {
                throw new RuntimeException(sprintf(
                    'fdfind failed (exit %d). %s',
                    $status,
                    $status === 127 || $errors === ''
                        ? 'Check the scan directory and rebuild the CLI image with docker compose build php.'
                        : trim((string) $errors),
                ));
            }

            return $stdout === '' ? [] : explode("\0", substr($stdout, 0, -1));
        } finally {
            fclose($stderr);
        }
    }
}
