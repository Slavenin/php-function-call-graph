<?php

declare(strict_types=1);

namespace PhpCallGraph\Cache;

final class MetadataCache
{
    private const VERSION = 1;
    private readonly string $directory;

    public function __construct(
        private readonly bool $enabled,
        ?string $baseDir = null,
    ) {
        $base = $baseDir ?? (getenv('PHP_CALL_GRAPH_CACHE_DIR') ?: sys_get_temp_dir() . '/php-call-graph');
        $this->directory = rtrim($base, '/') . '/metadata-v' . self::VERSION;
    }

    /**
     * @template T of array
     * @param callable(): T $build
     * @return T
     */
    public function remember(string $kind, string $path, string $fingerprint, callable $build): array
    {
        if (!$this->enabled) {
            return $build();
        }

        $file = $this->directory . '/' . hash('sha256', $kind . "\0" . $path) . '.json';
        $raw = @file_get_contents($file);
        $entry = $raw === false ? null : json_decode($raw, true);

        if (is_array($entry) && ($entry['fingerprint'] ?? null) === $fingerprint && is_array($entry['value'] ?? null)) {
            return $entry['value'];
        }

        $value = $build();
        $data = json_encode(['fingerprint' => $fingerprint, 'value' => $value]);

        if ($data !== false) {
            $this->write($file, $data);
        }

        return $value;
    }

    private function write(string $file, string $data): void
    {
        if (!is_dir($this->directory) && !@mkdir($this->directory, 0700, true) && !is_dir($this->directory)) {
            return;
        }

        $directory = realpath($this->directory);
        $temporary = $directory === false ? false : @tempnam($directory, '.metadata-');

        if ($temporary === false) {
            return;
        }

        try {
            if (dirname($temporary) === $directory && @file_put_contents($temporary, $data) === strlen($data)) {
                @rename($temporary, $file);
            }
        } finally {
            @unlink($temporary);
        }
    }
}
