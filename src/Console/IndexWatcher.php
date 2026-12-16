<?php

declare(strict_types=1);

namespace PhpCallGraph\Console;

use PhpCallGraph\Analysis\ComposerVendors;
use PhpCallGraph\Analysis\ProjectFiles;
use PhpCallGraph\Cache\MetadataCache;
use RuntimeException;

final class IndexWatcher
{
    public const TEMPORARY_FAILURE = 75;
    public const DISABLED = 76;

    private ?int $signal = null;
    private float $nextConfigCheck = 0;
    /** @var array{fingerprint: string, vendors: ComposerVendors, files: ProjectFiles, configFiles: list<string>, phpHashes: ?array<string, string>} */
    public readonly array $snapshot;

    /** @param list<string> $configFiles */
    public function __construct(
        private readonly WatchInputs $inputs,
        private readonly array $configFiles,
        private readonly string $configFingerprint,
        MetadataCache $metadata,
        bool $useCache,
        private readonly ?int $configCheckInterval = null,
    ) {
        $stop = function (int $signal): void {
            $this->signal = $signal;
        };
        pcntl_async_signals(true);
        pcntl_signal(SIGINT, $stop, false);
        pcntl_signal(SIGTERM, $stop, false);
        $this->snapshot = $this->capture($metadata, $useCache);

        if ($configFingerprint !== self::configFingerprint($configFiles)) {
            throw new RuntimeException('Project configuration changed during setup. Retrying.', self::TEMPORARY_FAILURE);
        }
    }

    /**
     * @param array{enabled: bool, interval: int, branches: bool, local_changes: bool} $settings
     * @param list<string> $paths
     */
    public static function launch(string $root, array $settings, array $paths): never
    {
        if (!function_exists('pcntl_exec') || !is_executable('/bin/bash')) {
            throw new RuntimeException('Watch mode requires Bash and pcntl. Rebuild the CLI image with docker compose build php.');
        }

        pcntl_exec('/bin/bash', [
            dirname(__DIR__, 2) . '/bin/watch-index',
            $root,
            (string) $settings['interval'],
            $settings['branches'] ? '1' : '0',
            $settings['local_changes'] ? '1' : '0',
            (string) count($paths),
            ...$paths,
            PHP_BINARY,
            '-d', 'memory_limit=' . ini_get('memory_limit'),
            ...$_SERVER['argv'],
        ]);

        throw new RuntimeException('Could not start the Bash index watcher.');
    }

    /** @param list<string> $paths */
    public static function configFingerprint(array $paths): string
    {
        clearstatcache(true);
        $hashes = [];
        foreach ($paths as $path) {
            $hashes[$path] = is_file($path) ? @hash_file('sha256', $path) : false;
        }

        return hash('sha256', serialize($hashes));
    }

    public function checkpoint(): void
    {
        if ($this->signal !== null) {
            throw new WatchStopped(code: $this->signal);
        }

        if ($this->configCheckInterval !== null && ($now = microtime(true)) >= $this->nextConfigCheck) {
            $this->nextConfigCheck = $now + $this->configCheckInterval;

            if (self::configFingerprint($this->configFiles) !== $this->configFingerprint) {
                throw new RuntimeException('Project configuration changed during indexing. Retrying.', self::TEMPORARY_FAILURE);
            }
        }
    }

    public function beforePublish(): void
    {
        if ($this->capture()['fingerprint'] !== $this->snapshot['fingerprint']
            || self::configFingerprint($this->configFiles) !== $this->configFingerprint) {
            throw new RuntimeException('Project inputs changed during the build. Retrying.', self::TEMPORARY_FAILURE);
        }
    }

    /** @return array{fingerprint: string, vendors: ComposerVendors, files: ProjectFiles, configFiles: list<string>, phpHashes: ?array<string, string>} */
    private function capture(?MetadataCache $metadata = null, bool $includePhpHashes = false): array
    {
        $this->checkpoint();

        try {
            $snapshot = $this->inputs->capture($metadata, $includePhpHashes);
        } catch (RuntimeException $error) {
            throw new RuntimeException($error->getMessage(), self::TEMPORARY_FAILURE, $error);
        }

        $this->checkpoint();

        return $snapshot;
    }
}

final class WatchStopped extends \Exception
{
}
