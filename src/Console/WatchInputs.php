<?php

declare(strict_types=1);

namespace PhpCallGraph\Console;

use PhpCallGraph\Analysis\BranchDiff;
use PhpCallGraph\Analysis\ComposerVendors;
use PhpCallGraph\Analysis\ProjectFiles;
use PhpCallGraph\Cache\MetadataCache;
use PhpCallGraph\PhpStan\PhpStanCallCollector;
use PhpCallGraph\Symfony\ContainerMapLoader;
use RuntimeException;

final class WatchInputs
{
    private readonly string $root;
    /** @var list<string> */
    private readonly array $extraFiles;
    private readonly string $out;

    /** @param list<string> $extraFiles */
    public function __construct(string $root, private readonly bool $includeTests, private readonly ?string $vendorDir, array $extraFiles, string $out)
    {
        $this->root = rtrim(realpath($root) ?: $root, '/') ?: '/';
        $this->out = self::absolute($out);
        $files = array_map(self::absolute(...), $extraFiles);

        foreach ($files as $file) {
            if (str_ends_with($file, '.xml')) {
                $files[] = dirname($file) . '/url_generating_routes.php';
            }
        }

        $this->extraFiles = $files;
    }

    public function fingerprint(): string
    {
        return $this->capture()['fingerprint'];
    }

    /**
     * @return array{fingerprint: string, vendors: ComposerVendors, files: ProjectFiles, configFiles: list<string>, phpHashes: ?array<string, string>}
     */
    public function capture(?MetadataCache $metadata = null, bool $includePhpHashes = false): array
    {
        clearstatcache(true);
        $git = $this->gitState();
        $vendors = new ComposerVendors($this->root, $this->includeTests, $this->vendorDir, $metadata);
        $excluded = $vendors->excludedPaths();
        $files = ProjectFiles::discover($this->root, $this->includeTests, $excluded);
        $configFiles = (new ContainerMapLoader())->configFiles($this->root, $files, $excluded);
        $inputs = array_fill_keys($files->php, true) + array_fill_keys([
            ...$this->extraFiles,
            ...$configFiles,
            ...$vendors->analysisInputs(),
            ...PhpStanCallCollector::analysisInputs($this->root),
        ], false);
        ksort($inputs, SORT_STRING);
        $phpHashes = $includePhpHashes ? [] : null;
        $digest = hash_init('sha256');
        hash_update($digest, ($git[1] ?? '') . "\0");
        hash_update($digest, implode("\0", $git[2] ?? []) . "\0");

        foreach ($inputs as $file => $php) {
            if ($file === $this->out) {
                continue;
            }

            // Use the cache's SHA-1 for project sources so the indexer can reuse it.
            $hash = $php ? @sha1_file($file) : (is_file($file) ? @hash_file('xxh128', $file) : false);

            if ($hash === false && ($php || file_exists($file))) {
                throw new RuntimeException('Could not read graph input ' . $file);
            }

            if ($php && $phpHashes !== null) {
                $phpHashes[$file] = $hash;
            }

            hash_update($digest, $file . "\0" . ($hash === false ? 'missing' : $hash) . "\0");
        }

        if ($git !== $this->gitState()) {
            throw new RuntimeException('Git references changed while checking graph inputs.');
        }

        return [
            'fingerprint' => hash_final($digest),
            'vendors' => $vendors,
            'files' => $files,
            'configFiles' => $configFiles,
            'phpHashes' => $phpHashes,
        ];
    }

    /** @return array{?string, ?string, ?array{string, string}} */
    private function gitState(): array
    {
        return [
            $this->git(['symbolic-ref', '--quiet', 'HEAD']),
            $this->git(['rev-parse', '--verify', '--quiet', 'HEAD']),
            (new BranchDiff($this->root))->baseRef(),
        ];
    }

    /** @param list<string> $arguments */
    private function git(array $arguments): ?string
    {
        $process = @proc_open([
            'git', '--no-optional-locks', '-C', $this->root, ...$arguments,
        ], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);

        if ($process === false) {
            return null;
        }

        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);

        if (proc_close($process) !== 0 || $output === false) {
            return null;
        }

        return str_ends_with($output, "\n") ? substr($output, 0, -1) : $output;
    }

    private static function absolute(string $path): string
    {
        $directory = dirname($path);

        return (realpath($directory) ?: (str_starts_with($directory, '/') ? $directory : getcwd() . '/' . $directory))
            . '/' . basename($path);
    }
}
