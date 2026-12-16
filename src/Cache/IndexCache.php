<?php

declare(strict_types=1);

namespace PhpCallGraph\Cache;

use PDO;
use PDOException;
use PDOStatement;
use PhpCallGraph\Analysis\ClassInfo;
use PhpCallGraph\Analysis\FileSymbols;
use PhpCallGraph\Analysis\MethodInfo;
use PhpCallGraph\PhpStan\CallRecord;

final class IndexCache
{
    private const LEGACY_VERSION = 7;

    private string $dir;
    private ?PDO $db = null;
    /** @var array<string, PDOStatement> */
    private array $statements = [];
    /** @var resource|null */
    private $lock = null;
    private int $loadedCalls = 0;

    public function __construct(
        string $projectRoot,
        private bool $enabled = true,
        string $signature = '',
        ?string $baseDir = null,
    ) {
        $base = $baseDir ?? (getenv('PHP_CALL_GRAPH_CACHE_DIR') ?: sys_get_temp_dir() . '/php-call-graph');
        $this->dir = rtrim($base, '/') . '/index-' . substr(sha1($projectRoot . '|' . self::LEGACY_VERSION . '|' . $signature), 0, 16);
    }

    public function directory(): string
    {
        return $this->dir;
    }

    public function baseDirectory(): ?string
    {
        return $this->enabled ? dirname($this->dir) : null;
    }

    public function enabled(): bool
    {
        return $this->enabled;
    }

    /** @param ?list<string> $files Null for the vendor declaration cache. */
    public function start(?array $files = null, ?self $legacy = null, array $legacyServices = []): void
    {
        if (!$this->enabled) {
            return;
        }

        if (!is_dir($this->dir) && !@mkdir($this->dir, 0777, true) && !is_dir($this->dir)) {
            $this->enabled = false;

            return;
        }

        $lock = @fopen($this->dir . '/.lock', 'c');

        if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
            if (is_resource($lock)) {
                fclose($lock);
            }
            $this->enabled = false;

            return;
        }
        $this->lock = $lock;

        try {
            $db = $this->database();
            $version = $db->query('PRAGMA user_version')->fetchColumn();

            if ($version === 0) {
                $legacyLock = $legacy === null ? false : @fopen($legacy->dir . '/.lock', 'c');
                $source = null;
                $attached = false;

                if ($legacyLock !== false && flock($legacyLock, LOCK_SH | LOCK_NB)) {
                    $source = $legacy->dir;

                    if (is_file($source . '/index.sqlite')) {
                        $db->exec('ATTACH DATABASE ' . $db->quote($source . '/index.sqlite') . ' AS legacy');
                        $attached = true;
                    }
                }

                $db->beginTransaction();
                $db->exec(<<<'SQL'
                    CREATE TABLE files (
                        id INTEGER PRIMARY KEY,
                        path TEXT UNIQUE NOT NULL,
                        hash TEXT NOT NULL,
                        generation TEXT,
                        declarations TEXT NOT NULL,
                        proxyFacts TEXT,
                        seeds TEXT NOT NULL,
                        call_count INTEGER NOT NULL,
                        unknown_deps INTEGER NOT NULL,
                        unknown_refs INTEGER NOT NULL
                    );
                    CREATE TABLE raw_calls (file INTEGER PRIMARY KEY REFERENCES files(id) ON DELETE CASCADE, payload BLOB NOT NULL);
                    CREATE INDEX unknown_deps ON files(path) WHERE unknown_deps = 1;
                    CREATE INDEX unknown_refs ON files(path) WHERE unknown_refs = 1;
                    CREATE TABLE dependencies (input TEXT NOT NULL, file INTEGER NOT NULL REFERENCES files(id) ON DELETE CASCADE, PRIMARY KEY(input, file)) WITHOUT ROWID;
                    CREATE INDEX dependencies_file ON dependencies(file);
                    CREATE TABLE refs (symbol TEXT NOT NULL, file INTEGER NOT NULL REFERENCES files(id) ON DELETE CASCADE, PRIMARY KEY(symbol, file)) WITHOUT ROWID;
                    CREATE INDEX refs_file ON refs(file);
                    CREATE TABLE resolved (
                        file INTEGER NOT NULL REFERENCES files(id) ON DELETE CASCADE,
                        scope TEXT NOT NULL, fingerprint TEXT NOT NULL, generation TEXT NOT NULL,
                        payload TEXT NOT NULL, checksum TEXT NOT NULL,
                        PRIMARY KEY(file, scope)
                    ) WITHOUT ROWID;
                    CREATE INDEX resolved_scope ON resolved(scope, fingerprint);
                    CREATE TABLE snapshot (id INTEGER PRIMARY KEY, payload TEXT NOT NULL);
                    PRAGMA user_version = 2;
                    SQL);
                if ($attached && $db->query('PRAGMA legacy.user_version')->fetchColumn() === 2) {
                    foreach (['files', 'raw_calls', 'dependencies', 'refs', 'resolved', 'snapshot'] as $table) {
                        $db->exec("INSERT INTO main.$table SELECT * FROM legacy.$table");
                    }
                    $this->putLegacyServices($legacyServices);
                } else {
                    $this->importLegacy($files, $source ?? $this->dir, $legacyServices);
                }
                $db->commit();

                if ($attached) {
                    $db->exec('DETACH DATABASE legacy');
                }
            } elseif ($version !== 2) {
                throw new PDOException('Unsupported index cache schema');
            }
        } catch (PDOException|\JsonException) {
            $this->finish();
            $this->enabled = false;
        } finally {
            if (isset($legacyLock) && is_resource($legacyLock)) {
                fclose($legacyLock);
            }
        }
    }

    /** Release PDO statements before forking PHPStan workers. */
    public function disconnect(): void
    {
        $this->statements = [];
        $this->db = null;
    }

    public function finish(): void
    {
        $this->disconnect();

        if ($this->lock !== null) {
            fclose($this->lock);
            $this->lock = null;
        }
    }

    private function database(): PDO
    {
        if ($this->db === null) {
            $this->db = new PDO('sqlite:' . $this->dir . '/index.sqlite');
            $this->db->exec('PRAGMA foreign_keys = ON; PRAGMA busy_timeout = 0');
        }

        return $this->db;
    }

    private function query(string $sql, array $parameters): PDOStatement
    {
        $statement = $this->statements[$sql] ??= $this->database()->prepare($sql);
        $statement->execute($parameters);

        return $statement;
    }

    public function begin(): void
    {
        if ($this->enabled) {
            $this->database()->beginTransaction();
        }
    }

    public function commit(): void
    {
        if ($this->db?->inTransaction()) {
            $this->db->commit();
        }
    }

    public function hash(string $file): string
    {
        return (string) (@sha1_file($file) ?: '');
    }

    /**
     * Paths are scanned in the same order as ProjectFiles.
     * @return \Generator<array<string, mixed>>
     */
    public function declarations(): \Generator
    {
        if ($this->enabled) {
            $rows = $this->database()->query('SELECT * FROM files ORDER BY path COLLATE BINARY');

            while ($row = $rows->fetch(PDO::FETCH_ASSOC)) {
                yield $row;
            }
        }
    }

    /** @return ?array{classes: list<ClassInfo>, methods: list<MethodInfo>, proxyFacts: ?string, seeds: list<string>, callCount: int} */
    public function restore(array $row): ?array
    {
        $data = json_decode($row['declarations'], true);

        if (!is_array($data)) {
            return null;
        }

        return [
            'classes' => array_map($this->classFromArray(...), $data[0]),
            'methods' => array_map($this->methodFromArray(...), $data[1]),
            'proxyFacts' => $row['proxyFacts'],
            'seeds' => json_decode($row['seeds'], true, flags: JSON_THROW_ON_ERROR),
            'callCount' => $row['call_count'],
        ];
    }

    public function get(string $file, string $hash, ?string $generation = null): ?array
    {
        if (!$this->enabled || $hash === '' || !is_file($this->dir . '/index.sqlite')) {
            return null;
        }

        $statement = $this->query('SELECT * FROM files WHERE path = ? AND hash = ? AND generation IS ?', [$file, $hash, $generation]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        $statement->closeCursor();

        return $row === false ? null : $this->restore($row);
    }

    /** @return list<CallRecord> */
    public function calls(string $file, string $hash, ?string $generation): array
    {
        $statement = $this->query(
            'SELECT payload FROM raw_calls JOIN files ON raw_calls.file = files.id WHERE path = ? AND hash = ? AND generation IS ?',
            [$file, $hash, $generation],
        );
        $raw = $statement->fetchColumn();
        $statement->closeCursor();

        if ($raw === false) {
            throw new PDOException('Missing stored PHPStan calls for ' . $file);
        }
        $json = @gzinflate($raw);

        if ($json === false) {
            throw new PDOException('Could not decode stored PHPStan calls for ' . $file);
        }
        ++$this->loadedCalls;

        return array_map($this->callFromArray(...), json_decode($json, true, flags: JSON_THROW_ON_ERROR));
    }

    public function loadedCalls(): int
    {
        return $this->loadedCalls;
    }

    /**
     * @param list<ClassInfo> $classes
     * @param list<MethodInfo> $methods
     * @param list<CallRecord> $calls
     */
    public function put(
        string $file,
        string $hash,
        array $classes,
        array $methods,
        array $calls,
        ?string $proxyFacts = null,
        ?array $dependencies = null,
        ?string $generation = null,
        ?string $references = null,
    ): void {
        if (!$this->enabled || $hash === '') {
            return;
        }

        $this->writeFile(
            $file,
            $hash,
            array_map($this->classToArray(...), $classes),
            array_map($this->methodToArray(...), $methods),
            array_map($this->callToArray(...), $calls),
            $proxyFacts,
            $dependencies,
            $generation,
            $references,
        );
    }

    private function writeFile(
        string $file,
        string $hash,
        array $classes,
        array $methods,
        array $calls,
        ?string $proxyFacts,
        ?array $dependencies,
        ?string $generation,
        ?string $references,
    ): void {
        $seeds = [];
        $symbols = $references === null || $references === '' ? [] : array_fill_keys(explode("\n", $references), true);
        foreach ($calls as $call) {
            $symbols[FileSymbols::referenceKey($call['calleeClass'])] = true;

            if ($call['calleeMethod'] !== '') {
                $seeds[$call['calleeClass']] = true;
            }
        }
        $declarations = json_encode([$classes, $methods], JSON_THROW_ON_ERROR);
        $payload = $calls === [] ? null : gzdeflate(json_encode($calls, JSON_THROW_ON_ERROR), 1);

        if ($payload === false) {
            throw new PDOException('Could not encode PHPStan calls for ' . $file);
        }
        // Cascades clear reverse edges and previously resolved targets for this file.
        $this->forget($file);
        $this->query('INSERT INTO files(path, hash, generation, declarations, proxyFacts, seeds, call_count, unknown_deps, unknown_refs) VALUES(?, ?, ?, ?, ?, ?, ?, ?, ?)', [
            $file, $hash, $generation, $declarations, $proxyFacts, json_encode(array_keys($seeds), JSON_THROW_ON_ERROR),
            count($calls), $dependencies === null ? 1 : 0, $references === null ? 1 : 0,
        ]);
        $id = (int) $this->database()->lastInsertId();

        if ($payload !== null) {
            $this->query('INSERT INTO raw_calls VALUES(?, CAST(? AS BLOB))', [$id, $payload]);
        }
        foreach ($dependencies ?? [] as $input) {
            $this->query('INSERT OR IGNORE INTO dependencies VALUES(?, ?)', [$input, $id]);
        }
        foreach ($symbols as $symbol => $_) {
            $this->query('INSERT INTO refs VALUES(?, ?)', [(string) $symbol, $id]);
        }
    }

    public function forget(string $file): void
    {
        $this->query('DELETE FROM files WHERE path = ?', [$file]);
    }

    public function putProxyFacts(string $file, string $hash, string $facts): void
    {
        if (!$this->enabled || !is_file($this->dir . '/index.sqlite')) {
            return;
        }

        try {
            $this->query('UPDATE files SET proxyFacts = ? WHERE path = ? AND hash = ?', [$facts, $file, $hash]);

            if ($this->lock === null) {
                $this->disconnect();
            }
        } catch (PDOException) {
            // These facts can always be extracted again from the current source.
        }
    }

    public function state(): ?array
    {
        if (!$this->enabled) {
            return null;
        }
        $raw = $this->database()->query('SELECT payload FROM snapshot WHERE id = 1')->fetchColumn();

        return $raw === false ? null : json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
    }

    public function hasDeletedLegacyEntries(): bool
    {
        return $this->enabled && $this->database()->query('SELECT 1 FROM snapshot WHERE id = 2')->fetchColumn() !== false;
    }

    public function putState(array $state): void
    {
        $raw = json_encode($state, JSON_THROW_ON_ERROR);
        $this->query('INSERT OR REPLACE INTO snapshot VALUES(1, ?)', [$raw]);
        $this->database()->exec('DELETE FROM snapshot WHERE id IN (2, 3)');
    }

    public function legacyServices(): ?array
    {
        $raw = $this->database()->query('SELECT payload FROM snapshot WHERE id = 3')->fetchColumn();

        return $raw === false ? null : json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
    }

    private function putLegacyServices(array $services): void
    {
        $this->query('INSERT OR REPLACE INTO snapshot VALUES(3, ?)', [json_encode($services, JSON_THROW_ON_ERROR)]);
    }

    /** @param list<string> $references */
    public function addReferences(string $file, array $references): void
    {
        foreach ($references as $reference) {
            $this->query('INSERT OR IGNORE INTO refs SELECT ?, id FROM files WHERE path = ?', [$reference, $file]);
        }
    }

    /** @return array<string, true> */
    public function symbolUsers(array $symbols, bool $includeUnknown = true): array
    {
        if ($symbols === []) {
            return [];
        }

        $sql = 'SELECT files.path FROM json_each(?) j JOIN refs ON symbol = j.value JOIN files ON files.id = refs.file';

        if ($includeUnknown) {
            $sql .= ' UNION SELECT path FROM files WHERE unknown_refs = 1';
        }

        return array_fill_keys($this->query($sql, [json_encode($symbols, JSON_THROW_ON_ERROR)])->fetchAll(PDO::FETCH_COLUMN), true);
    }

    /** @return array<string, true> */
    public function dependentFiles(array $files): array
    {
        if ($files === []) {
            return [];
        }

        return array_fill_keys($this->query(<<<'SQL'
            WITH RECURSIVE changed(path) AS (
                SELECT value FROM json_each(?)
                UNION SELECT path FROM files WHERE unknown_deps = 1
                UNION SELECT files.path FROM changed JOIN dependencies ON input = changed.path JOIN files ON files.id = dependencies.file
            )
            SELECT path FROM changed
            SQL, [json_encode($files, JSON_THROW_ON_ERROR)])->fetchAll(PDO::FETCH_COLUMN), true);
    }

    /** @return array<string, array{generation: string, payload: string, checksum: string}> */
    public function resolvedCalls(string $scope, string $fingerprint): array
    {
        return $this->query(
            'SELECT path, resolved.generation, payload, checksum FROM resolved JOIN files ON files.id = resolved.file WHERE scope = ? AND fingerprint = ?',
            [$scope, $fingerprint],
        )->fetchAll(PDO::FETCH_ASSOC | PDO::FETCH_UNIQUE);
    }

    public function putResolvedCalls(string $scope, string $fingerprint, array $files): void
    {
        foreach ($files as $path => [$generation, $rows]) {
            $payload = json_encode($rows, JSON_THROW_ON_ERROR);
            $this->query(
                'INSERT OR REPLACE INTO resolved SELECT id, ?, ?, coalesce(generation, \'legacy:\' || hash), ?, ? FROM files WHERE path = ? AND generation IS ?',
                [$scope, $fingerprint, $payload, hash('xxh128', $payload), $path, $generation],
            );
        }
    }

    /** @param ?list<string> $files */
    private function importLegacy(?array $files, string $source, array $services): void
    {
        $snapshot = $this->legacyState($source);
        $previous = $snapshot['files'] ?? null;
        $paths = $files === null ? [] : array_combine(array_map('sha1', $files), $files);
        $entries = [];
        foreach (glob($source . '/*.json', GLOB_NOSORT) ?: [] as $entry) {
            $key = basename($entry, '.json');

            if (preg_match('/^[a-f0-9]{40}$/D', $key)) {
                $entries[$key] = $entry;
            }
        }

        if ($files !== null) {
            if ($previous === null && array_diff_key($entries, $paths) !== []) {
                $this->database()->exec("INSERT INTO snapshot VALUES(2, '')");
            }
            $entries = array_intersect_key($paths, $entries);
            foreach ($entries as $key => $_) {
                $entries[$key] = $source . '/' . $key . '.json';
            }
        }
        foreach ($entries as $key => $entry) {
            $row = $this->legacyJson($entry);
            $file = $paths[$key] ?? $row['classes'][0]['file'] ?? $row['methods'][0]['file'] ?? null;

            if (!is_string($file) || sha1($file) !== $key || !is_string($row['hash'] ?? null)
                || !is_array($row['classes'] ?? null) || !is_array($row['methods'] ?? null) || !is_array($row['calls'] ?? null)) {
                continue;
            }

            if ($previous !== null && (($previous[$file]['hash'] ?? null) !== $row['hash']
                || ($previous[$file]['generation'] ?? null) !== ($row['generation'] ?? null))) {
                continue;
            }

            $this->writeFile(
                $file, $row['hash'], $row['classes'], $row['methods'], $row['calls'],
                $row['proxyFacts'] ?? null, $row['dependencies'] ?? null, $row['generation'] ?? null, $row['references'] ?? null,
            );
        }

        if ($previous !== null) {
            $services = $snapshot['services'] ?? $services;
            unset($snapshot['services']);
            $this->putState($snapshot);
        }

        if ($entries !== [] || $previous !== null) {
            $this->putLegacyServices($services);
        }
    }

    private function legacyJson(string $path): ?array
    {
        $raw = @file_get_contents($path);
        $data = $raw === false ? null : json_decode($raw, true);

        return is_array($data) ? $data : null;
    }

    private function legacyState(string $source): ?array
    {
        $data = $this->legacyJson($source . '/inputs.json');

        if (!is_string($data['environment'] ?? null) || !is_array($data['files'] ?? null)) {
            return null;
        }

        foreach ($data['files'] as $entry) {
            if (!is_array($entry) || !is_string($entry['hash'] ?? null) || !array_key_exists('symbols', $entry)
                || !array_key_exists('generation', $entry)
                || ($entry['generation'] !== null && !is_string($entry['generation']))) {
                return null;
            }
            $symbols = $entry['symbols'];

            if (is_array($symbols)) {
                foreach ($symbols as $symbol) {
                    if (!is_string($symbol) || !str_contains($symbol, '::')) {
                        return null;
                    }
                }
            } elseif ($symbols !== null && !is_string($symbols)) {
                return null;
            }
        }

        return $data;
    }

    /** @return array<string, mixed> */
    private function classToArray(ClassInfo $class): array
    {
        return [
            'name' => $class->name,
            'file' => $class->file,
            'line' => $class->line,
            'parent' => $class->parent,
            'abstractContract' => $class->abstractContract,
            'interfaces' => $class->interfaces,
            'ancestors' => $class->ancestors,
            'properties' => $class->properties,
        ];
    }

    /** @param array<string, mixed> $data */
    private function classFromArray(array $data): ClassInfo
    {
        $class = new ClassInfo(
            (string) $data['name'],
            (string) $data['file'],
            (int) $data['line'],
            $data['parent'] !== null ? (string) $data['parent'] : null,
            (bool) $data['abstractContract'],
        );
        /** @var list<string> $interfaces */
        $interfaces = $data['interfaces'] ?? [];
        $class->interfaces = $interfaces;
        /** @var list<string> $ancestors */
        $ancestors = $data['ancestors'] ?? [];
        $class->ancestors = $ancestors;
        /** @var array<string, string> $properties */
        $properties = $data['properties'] ?? [];
        $class->properties = $properties;

        return $class;
    }

    /** @return array<string, mixed> */
    private function methodToArray(MethodInfo $method): array
    {
        return [
            'id' => $method->id,
            'className' => $method->className,
            'name' => $method->name,
            'file' => $method->file,
            'line' => $method->line,
            'infrastructure' => $method->infrastructure,
            'vendor' => $method->vendor,
            'returnType' => $method->returnType,
            'abstract' => $method->abstract,
            'paramTypes' => $method->paramTypes,
            'minArgs' => $method->minArgs,
            'variadic' => $method->variadic,
        ];
    }

    /** @param array<string, mixed> $data */
    private function methodFromArray(array $data): MethodInfo
    {
        $method = new MethodInfo(
            (string) $data['id'],
            $data['className'] !== null ? (string) $data['className'] : null,
            (string) $data['name'],
            (string) $data['file'],
            (int) $data['line'],
            (bool) $data['infrastructure'],
            $data['returnType'] !== null ? (string) $data['returnType'] : null,
            (bool) $data['abstract'],
            (bool) ($data['vendor'] ?? false),
        );
        /** @var list<string|null> $paramTypes */
        $paramTypes = $data['paramTypes'] ?? [];
        $method->paramTypes = $paramTypes;
        $method->minArgs = (int) ($data['minArgs'] ?? 0);
        $method->variadic = (bool) ($data['variadic'] ?? false);

        return $method;
    }

    /** @return array<string, mixed> */
    private function callToArray(CallRecord $record): array
    {
        return [
            'caller' => $record->caller,
            'calleeClass' => $record->calleeClass,
            'calleeMethod' => $record->calleeMethod,
            'label' => $record->label,
            'file' => $record->file,
            'line' => $record->line,
            'visualFromClass' => $record->visualFromClass,
            'visualFromMethod' => $record->visualFromMethod,
            'static' => $record->static,
            'argCount' => $record->argCount,
            'argTypes' => $record->argTypes,
        ];
    }

    /** @param array<string, mixed> $data */
    private function callFromArray(array $data): CallRecord
    {
        return new CallRecord(
            (string) $data['caller'],
            (string) $data['calleeClass'],
            (string) $data['calleeMethod'],
            (string) $data['label'],
            (string) $data['file'],
            (int) $data['line'],
            $data['visualFromClass'] !== null ? (string) $data['visualFromClass'] : null,
            $data['visualFromMethod'] !== null ? (string) $data['visualFromMethod'] : null,
            (bool) ($data['static'] ?? false),
            isset($data['argCount']) ? (int) $data['argCount'] : null,
            $this->argTypesFromArray($data['argTypes'] ?? []),
        );
    }

    /**
     * @param mixed $raw
     * @return list<list<string>>
     */
    private function argTypesFromArray($raw): array
    {
        if (!is_array($raw)) {
            return [];
        }

        $positions = [];
        foreach ($raw as $classNames) {
            $positions[] = array_values(array_map(strval(...), is_array($classNames) ? $classNames : []));
        }

        return $positions;
    }
}
