<?php

declare(strict_types=1);

namespace PhpCallGraph\Trace;

use PhpCallGraph\Support\PhpName;

final class TraceReader
{
    public const EVIDENCE_HEADER = "PHP Call Graph evidence v2\n";
    private const LEGACY_HEADER = "PHP Call Graph evidence v1\n";

    /** @var array<string, string|false> */
    private array $digests = [];

    public static function evidenceVersion(string $path): ?int
    {
        $compressed = str_ends_with($path, '.gz') && function_exists('gzopen');
        $stream = is_file($path) ? ($compressed ? @gzopen($path, 'rb') : @fopen($path, 'rb')) : false;

        if ($stream === false) {
            return null;
        }

        try {
            $length = strlen(self::EVIDENCE_HEADER) + 1;
            $header = $compressed ? gzgets($stream, $length) : fgets($stream, $length);

            return match ($header) {
                self::EVIDENCE_HEADER => 2,
                self::LEGACY_HEADER => 1,
                default => null,
            };
        } finally {
            $compressed ? gzclose($stream) : fclose($stream);
        }
    }

    public function sourceDigest(string $path): string|false
    {
        if (!array_key_exists($path, $this->digests)) {
            $this->digests[$path] = self::validEvidencePath($path) && !str_contains($path, '://') && is_file($path)
                ? @hash_file('sha256', $path) : false;
        }

        return $this->digests[$path];
    }

    /** Check the source table of an uncompressed snapshot without reading its calls. */
    public function hasCurrentSources(string $path): bool
    {
        $stream = is_file($path) ? @fopen($path, 'rb') : false;

        if ($stream === false) {
            return false;
        }

        try {
            if (fgets($stream, strlen(self::EVIDENCE_HEADER) + 1) !== self::EVIDENCE_HEADER) {
                return false;
            }

            foreach (self::parseDigests(fgets($stream), $path) as $file => $digest) {
                if ($this->sourceDigest($file) !== $digest) {
                    return false;
                }
            }

            return true;
        } catch (\RuntimeException) {
            return false;
        } finally {
            fclose($stream);
        }
    }

    /**
     * @param array<string, string> $symbols
     * @return \Generator<array{string, string, string, int, int}>
     */
    public function calls(string $path, array $symbols, ?string $traceRoot, ?string $projectRoot): \Generator
    {
        $compressed = str_ends_with($path, '.gz');
        if ($compressed && !function_exists('gzopen')) {
            throw new \RuntimeException('Reading compressed Xdebug traces requires ext-zlib.');
        }

        $stream = is_file($path) ? ($compressed ? @gzopen($path, 'rb') : @fopen($path, 'rb')) : false;
        if ($stream === false) {
            throw new \RuntimeException(sprintf('Cannot read Xdebug trace: %s', $path));
        }

        $tracePrefix = $traceRoot === null ? null : rtrim($traceRoot, '/\\') . '/';
        $projectPrefix = $projectRoot === null ? null : rtrim($projectRoot, '/\\') . '/';
        $format = false;
        $inside = false;
        $complete = false;
        $stack = [];

        try {
            $read = static fn () => $compressed ? gzgets($stream) : fgets($stream);
            $line = $read();
            if ($line === self::EVIDENCE_HEADER || $line === self::LEGACY_HEADER) {
                yield from $this->evidenceCalls($read, $path, $symbols, $tracePrefix, $projectPrefix, $line === self::LEGACY_HEADER);

                return;
            }

            for (; $line !== false; $line = $read()) {
                if (str_starts_with($line, 'File format: ')) {
                    $format = in_array(trim(substr($line, 13)), ['2', '3', '4'], true);
                } elseif (str_starts_with($line, 'TRACE START ') && $format && !$inside) {
                    $stack = [];
                    $inside = true;
                } elseif (str_starts_with($line, 'TRACE END ') && $inside) {
                    $complete = true;
                    $inside = false;
                } elseif ($inside) {
                    $fields = explode("\t", rtrim($line, "\r\n"), 11);
                    if ($fields[0] === '') {
                        continue; // Xdebug's final time/memory totals.
                    }
                    if (!isset($fields[2]) || !ctype_digit($fields[0]) || !ctype_digit($fields[1])) {
                        throw new \RuntimeException(sprintf('Invalid Xdebug record in %s', $path));
                    }

                    [$level, $frame, $event] = $fields;
                    $depth = (int) $level;
                    if ($event !== '0' && ($event !== '1' || ($stack[$depth][0] ?? null) !== $frame)) {
                        continue; // Return-value or assignment records.
                    }
                    // A trace can start inside a stack. Keep missing or unknown frames as boundaries.
                    for ($stale = array_key_last($stack); $stale !== null && $stale >= $depth; $stale = array_key_last($stack)) {
                        unset($stack[$stale]);
                    }
                    if ($event === '1') {
                        continue;
                    }
                    if (!isset($fields[9]) || !ctype_digit($fields[9])) {
                        throw new \RuntimeException(sprintf('Incomplete Xdebug call in %s', $path));
                    }

                    $name = ltrim(str_replace('->', '::', $fields[5]), '\\');
                    $id = str_contains($name, '::') || str_ends_with($name, '()') ? $name : PhpName::functionId($name);
                    $callee = $symbols[strtolower($id)] ?? null;
                    $caller = $stack[$depth - 1][1] ?? null;
                    $stack[$depth] = [$frame, $callee];
                    if ($caller !== null && $callee !== null) {
                        yield [$caller, $callee, self::mapPath($fields[8], $tracePrefix, $projectPrefix), (int) $fields[9], 1];
                    }
                }
            }
        } finally {
            $compressed ? gzclose($stream) : fclose($stream);
        }

        if (!$format || !$complete || $inside) {
            throw new \RuntimeException(sprintf('Expected a complete Xdebug computerized trace (trace_format=1): %s', $path));
        }
    }

    /** @return \Generator<array{string, string, string, int, int}> */
    private function evidenceCalls(
        callable $read,
        string $path,
        array $symbols,
        ?string $tracePrefix,
        ?string $projectPrefix,
        bool $legacy,
    ): \Generator
    {
        $digests = $legacy ? [] : self::parseDigests($read(), $path);

        while (($line = $read()) !== false) {
            [$from, $to, $file, $row, $hits] = self::parseEvidence(self::decodeEvidence($line, $path), $path);

            if (!$legacy && !isset($digests[$file])) {
                throw new \RuntimeException(sprintf('Missing evidence source digest in %s', $path));
            }

            $caller = $symbols[strtolower($from)] ?? null;
            $callee = $symbols[strtolower($to)] ?? null;

            if ($caller === null || $callee === null) {
                continue;
            }

            $mapped = self::mapPath($file, $tracePrefix, $projectPrefix);

            if ($legacy || $this->sourceDigest($mapped) === $digests[$file]) {
                yield [$caller, $callee, $mapped, $row, $hits];
            }
        }
    }

    /** @return array<string, string> */
    private static function parseDigests(string|false $line, string $path): array
    {
        $table = $line === false ? null : self::decodeEvidence($line, $path);

        if (!$table instanceof \stdClass) {
            throw new \RuntimeException(sprintf('Missing evidence source table in %s', $path));
        }

        $digests = get_object_vars($table);

        foreach ($digests as $file => $digest) {
            if (!self::validEvidencePath($file) || !is_string($digest) || !preg_match('/^[0-9a-f]{64}$/D', $digest)) {
                throw new \RuntimeException(sprintf('Invalid source digest in %s', $path));
            }
        }

        return $digests;
    }

    private static function decodeEvidence(string $line, string $path): mixed
    {
        try {
            return json_decode($line, false, 8, JSON_THROW_ON_ERROR);
        } catch (\JsonException $error) {
            throw new \RuntimeException(sprintf('Invalid evidence in %s: %s', $path, $error->getMessage()), previous: $error);
        }
    }

    /** @return array{string, string, string, int, int} */
    private static function parseEvidence(mixed $record, string $path): array
    {
        if (
            !is_array($record) || count($record) !== 5
            || !is_string($record[0]) || !is_string($record[1]) || !self::validEvidencePath($record[2])
            || !is_int($record[3]) || $record[3] < 0 || !is_int($record[4]) || $record[4] < 1
        ) {
            throw new \RuntimeException(sprintf('Invalid evidence record in %s', $path));
        }

        return $record;
    }

    private static function validEvidencePath(mixed $file): bool
    {
        return is_string($file) && $file !== '' && !str_contains($file, "\0");
    }

    private static function mapPath(string $file, ?string $tracePrefix, ?string $projectPrefix): string
    {
        if ($tracePrefix !== null && $projectPrefix !== null && str_starts_with($file, $tracePrefix)) {
            return $projectPrefix . substr($file, strlen($tracePrefix));
        }

        return $file;
    }
}
