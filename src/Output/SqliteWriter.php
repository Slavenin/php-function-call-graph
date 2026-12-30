<?php

declare(strict_types=1);

namespace PhpCallGraph\Output;

use PDO;
use PDOException;
use PhpCallGraph\Analysis\BranchDiff;
use PhpCallGraph\Analysis\ComposerVendors;
use PhpCallGraph\Analysis\MethodInfo;
use PhpCallGraph\Analysis\ProjectIndex;
use PhpCallGraph\Graph\CallGraph;
use PhpCallGraph\Graph\GraphEdge;
use PhpCallGraph\Symfony\CompiledContainer;
use RuntimeException;

final class SqliteWriter
{
    public const BUSY = 75;
    private const APPLICATION_ID = 0x50434731;
    private const SCHEMA_VERSION = 7;
    private const TABLES = [
        'methods' => 'CREATE TABLE methods(id INTEGER PRIMARY KEY, name TEXT NOT NULL UNIQUE, file TEXT NOT NULL, line INTEGER NOT NULL, vendor INTEGER NOT NULL, infra INTEGER NOT NULL)',
        'calls' => 'CREATE TABLE calls(src INTEGER NOT NULL REFERENCES methods(id), dst INTEGER NOT NULL REFERENCES methods(id), file TEXT NOT NULL, line INTEGER NOT NULL, evidence TEXT NOT NULL, hits INTEGER NOT NULL)',
        'call_groups' => 'CREATE TABLE call_groups(src INTEGER PRIMARY KEY REFERENCES methods(id), digest TEXT NOT NULL)',
        'async' => 'CREATE TABLE async(app TEXT NOT NULL, src INTEGER NOT NULL REFERENCES methods(id), dst INTEGER NOT NULL REFERENCES methods(id), file TEXT NOT NULL, line INTEGER NOT NULL, route TEXT, queue TEXT, transport TEXT)',
        'bus_calls' => 'CREATE TABLE bus_calls(app TEXT NOT NULL, src INTEGER NOT NULL REFERENCES methods(id), dst INTEGER NOT NULL REFERENCES methods(id), file TEXT NOT NULL, line INTEGER NOT NULL, PRIMARY KEY(app, src, dst, file, line)) WITHOUT ROWID',
        'apps' => 'CREATE TABLE apps(app TEXT PRIMARY KEY) WITHOUT ROWID',
        'settings' => 'CREATE TABLE settings(default_depth INTEGER NOT NULL CHECK(default_depth >= -1))',
        'app_warnings' => 'CREATE TABLE app_warnings(app TEXT NOT NULL, message TEXT NOT NULL, PRIMARY KEY(app, message)) WITHOUT ROWID',
        'entries' => 'CREATE TABLE entries(app TEXT NOT NULL, method INTEGER NOT NULL REFERENCES methods(id), kind TEXT NOT NULL, label TEXT NOT NULL, PRIMARY KEY(app, method, kind, label)) WITHOUT ROWID',
        'excluded' => 'CREATE TABLE excluded(app TEXT NOT NULL, src INTEGER NOT NULL REFERENCES methods(id), dst INTEGER NOT NULL REFERENCES methods(id), file TEXT NOT NULL, line INTEGER NOT NULL, PRIMARY KEY(app, src, dst, file, line)) WITHOUT ROWID',
        'unavailable' => 'CREATE TABLE unavailable(app TEXT NOT NULL, method INTEGER NOT NULL REFERENCES methods(id), PRIMARY KEY(app, method)) WITHOUT ROWID',
        'branch_diff' => 'CREATE TABLE branch_diff(status TEXT NOT NULL, base_ref TEXT NOT NULL, base TEXT NOT NULL, removed INTEGER NOT NULL)',
        'changed_methods' => 'CREATE TABLE changed_methods(method INTEGER PRIMARY KEY REFERENCES methods(id))',
        'diff_implements' => 'CREATE TABLE diff_implements(contract INTEGER NOT NULL REFERENCES changed_methods(method), implementation INTEGER NOT NULL REFERENCES methods(id), PRIMARY KEY(contract, implementation)) WITHOUT ROWID',
    ];
    private const INDEXES = [
        'outgoing' => 'CREATE INDEX outgoing ON calls(src, dst)',
        'incoming' => 'CREATE INDEX incoming ON calls(dst, src)',
        'async_out' => 'CREATE INDEX async_out ON async(app, src)',
        'async_in' => 'CREATE INDEX async_in ON async(app, dst)',
        'bus_calls_in' => 'CREATE INDEX bus_calls_in ON bus_calls(app, dst)',
    ];

    private ?string $lockedFile = null;
    /** @var resource|null */
    private $lock = null;

    public static function acquire(string $file): self
    {
        $file = self::outputPath($file);
        $lockPath = self::lockPath($file);

        if (is_link($lockPath)) {
            throw new RuntimeException('The graph output or its writer lock points to a lock file.');
        }

        $lock = @fopen($lockPath, 'ce');

        if ($lock === false) {
            throw new RuntimeException('Could not open the SQLite writer lock.');
        }

        if (!flock($lock, LOCK_EX | LOCK_NB, $wouldBlock)) {
            fclose($lock);

            if ($wouldBlock !== 1) {
                throw new RuntimeException('Could not acquire the SQLite writer lock.');
            }

            throw new RuntimeException('Another process is writing this SQLite index. Retry after it completes.', self::BUSY);
        }

        $writer = new self();
        $writer->lockedFile = $file;
        $writer->lock = $lock;

        return $writer;
    }

    public static function isWriting(string $file): bool
    {
        $lockPath = self::lockPath($file);
        clearstatcache(true, $lockPath);

        if (is_link($lockPath) || !is_file($lockPath)) {
            return false;
        }

        $lock = @fopen($lockPath, 're');

        if ($lock === false) {
            return false;
        }

        $busy = !flock($lock, LOCK_SH | LOCK_NB, $wouldBlock) && $wouldBlock === 1;
        fclose($lock);

        return $busy;
    }

    private static function lockPath(string $file): string
    {
        return dirname($file) . '/.sqlite-writer-' . hash('sha256', basename($file)) . '.lock';
    }

    /**
     * A null graph exports the static calls from the index directly.
     * @param array<string, array{string, CompiledContainer}> $apps
     * @param null|callable(): void $beforePublish
     */
    public function write(
        string $file,
        ?CallGraph $graph,
        ProjectIndex $index,
        ComposerVendors $vendors,
        string $projectRoot,
        array $apps,
        ?callable $beforePublish = null,
        int $defaultDepth = -1,
    ): int {
        $file = self::outputPath($file);
        $writer = $this->lockedFile === null ? self::acquire($file) : $this;

        if ($writer->lockedFile !== $file) {
            throw new RuntimeException('The SQLite writer holds a lock for a different output.');
        }

        $directory = dirname($file);
        $temporary = false;
        try {
            $temporary = @tempnam($directory, '.call-graph-');

            if ($temporary === false || dirname($temporary) !== $directory) {
                throw new RuntimeException('Could not create a temporary SQLite graph in the output directory.');
            }

            $db = $this->copyGraph($file, $temporary);
            $incremental = $db !== null;

            if ($db === null) {
                $db = self::openDatabase($temporary);
            }

            $db->beginTransaction();
            $edgeCount = $this->populate($db, $graph, $index, $vendors, $projectRoot, $apps, $incremental, $defaultDepth);
            $db->commit();
            $db = null;

            if ($beforePublish !== null) {
                $beforePublish();
            }
            self::checkSidecars($file);

            if (!@rename($temporary, $file)) {
                throw new RuntimeException('Could not publish the SQLite graph.');
            }

            return $edgeCount;
        } finally {
            $db = null;

            if ($temporary !== false) {
                foreach ([$temporary, $temporary . '-journal', $temporary . '-wal', $temporary . '-shm'] as $path) {
                    if (is_file($path)) {
                        unlink($path);
                    }
                }
            }
        }
    }

    private static function openDatabase(string $path): PDO
    {
        $db = new PDO('sqlite:' . $path);
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $db->exec('PRAGMA foreign_keys = ON; PRAGMA trusted_schema = OFF');

        return $db;
    }

    private function copyGraph(string $file, string $temporary): ?PDO
    {
        self::checkSidecars($file);

        if (is_link($file) || !is_file($file)) {
            return null;
        }

        if (@copy($file, $temporary)) {
            try {
                $db = self::openDatabase($temporary);

                if ($this->prepareIncremental($db)) {
                    return $db;
                }
            } catch (PDOException) {
                // A damaged or incompatible index can be replaced by a fresh export.
            }
        }

        $db = null;

        if (@file_put_contents($temporary, '') === false) {
            throw new RuntimeException('Could not reset the temporary SQLite graph.');
        }

        return null;
    }

    private function prepareIncremental(PDO $db): bool
    {
        $version = (int) $db->query('PRAGMA user_version')->fetchColumn();

        if ((int) $db->query('PRAGMA application_id')->fetchColumn() !== self::APPLICATION_ID
            || !in_array($version, [4, 5, 6, self::SCHEMA_VERSION], true)
            || $db->query('PRAGMA journal_mode')->fetchColumn() !== 'delete') {
            return false;
        }

        $schema = $db->query("SELECT type || ':' || name, sql FROM sqlite_schema WHERE sql IS NOT NULL")->fetchAll(PDO::FETCH_KEY_PAIR);
        $expected = [];
        foreach (self::TABLES as $name => $sql) {
            $expected['table:' . $name] = $sql;
        }
        foreach (self::INDEXES as $name => $sql) {
            $expected['index:' . $name] = $sql;
        }

        if ($version === 4) {
            unset($expected['table:bus_calls'], $expected['index:bus_calls_in']);
        }

        if ($version < 6) {
            unset($expected['table:app_warnings']);
            $expected['table:async'] = str_replace(', transport TEXT', '', $expected['table:async']);
        }

        if ($version < 7) {
            unset($expected['table:settings']);
        }

        if (array_diff_assoc($expected, $schema) !== [] || array_diff_key($schema, $expected) !== []
            || $db->query('PRAGMA quick_check(1)')->fetchColumn() !== 'ok') {
            return false;
        }

        if ($version === 4) {
            $db->exec(self::TABLES['bus_calls'] . ';' . self::INDEXES['bus_calls_in']);
        }

        if ($version < 6) {
            $db->exec('ALTER TABLE async ADD COLUMN transport TEXT; ' . self::TABLES['app_warnings']);
        }

        if ($version < 7) {
            $db->exec(self::TABLES['settings'] . '; PRAGMA user_version = ' . self::SCHEMA_VERSION);
        }

        return true;
    }

    private static function checkSidecars(string $file): void
    {
        foreach (['-journal', '-wal', '-shm'] as $suffix) {
            $path = $file . $suffix;
            clearstatcache(true, $path);

            if (file_exists($path) || is_link($path)) {
                throw new RuntimeException('Could not publish the SQLite graph while a SQLite journal or WAL sidecar exists.');
            }
        }
    }

    private static function outputPath(string $file): string
    {
        $directory = realpath(dirname($file));

        if ($directory === false || !is_writable($directory)) {
            throw new RuntimeException('The graph output directory is not writable.');
        }

        $name = basename($file);
        $pattern = '/^\.sqlite-writer-[a-f0-9]{64}\.lock$/D';

        if (preg_match($pattern, $name) === 1 || preg_match($pattern, basename(realpath($file) ?: $file)) === 1) {
            throw new RuntimeException('The graph output or its writer lock points to a lock file.');
        }

        return rtrim($directory, '/') . '/' . $name;
    }

    /** @param array<string, array{string, CompiledContainer}> $apps */
    private function populate(PDO $db, ?CallGraph $graph, ProjectIndex $index, ComposerVendors $vendors, string $projectRoot, array $apps, bool $incremental, int $defaultDepth): int
    {
        if ($incremental) {
            $db->exec('DELETE FROM async; DELETE FROM bus_calls; DELETE FROM excluded; DELETE FROM entries; DELETE FROM app_warnings; DELETE FROM apps; DELETE FROM diff_implements; DELETE FROM changed_methods; DELETE FROM branch_diff');
            $db->exec('DELETE FROM settings');
        } else {
            $db->exec(implode(';', self::TABLES));
            $db->exec('PRAGMA application_id = ' . self::APPLICATION_ID . '; PRAGMA user_version = ' . self::SCHEMA_VERSION);
        }
        $db->prepare('INSERT INTO settings (default_depth) VALUES (?)')->execute([$defaultDepth]);

        $projectPrefix = rtrim($projectRoot, '/') . '/';
        $relative = static fn (string $path): string => str_starts_with($path, $projectPrefix) ? substr($path, strlen($projectPrefix)) : $path;
        $nodes = $graph?->nodes ?? $index->methods;
        [$ids, $removed] = $this->writeMethods($db, $nodes, $relative, $incremental);

        $diff = (new BranchDiff($projectRoot))->capture($nodes);
        $db->prepare('INSERT INTO branch_diff VALUES (?, ?, ?, ?)')->execute([$diff['status'], $diff['baseRef'], $diff['base'], $diff['removed']]);
        $insertChanged = $db->prepare('INSERT INTO changed_methods VALUES (?)');
        $contracts = [];

        foreach ($diff['methods'] as $name) {
            $insertChanged->execute([$ids[$name]]);
            $method = $nodes[$name];

            if ($method->abstract && $method->className !== null) {
                $contracts[] = $method;
            }
        }

        $insertImplementation = $db->prepare('INSERT INTO diff_implements VALUES (?, ?)');

        foreach ($index->contractImplementations($contracts, $vendors) as $contract => $implementations) {
            foreach ($implementations as $implementation => $_) {
                if (isset($ids[$implementation])) {
                    $insertImplementation->execute([$ids[$contract], $ids[$implementation]]);
                }
            }
        }

        $insertCall = $db->prepare('INSERT INTO calls VALUES (?, ?, ?, ?, ?, ?)');
        $deleteCalls = $incremental ? $db->prepare('DELETE FROM calls WHERE src = ?') : null;
        $previousGroups = $incremental ? $db->query('SELECT src, digest FROM call_groups')->fetchAll(PDO::FETCH_KEY_PAIR) : [];
        $putGroup = $db->prepare('INSERT OR REPLACE INTO call_groups VALUES (?, ?)');
        $deleteGroup = $incremental ? $db->prepare('DELETE FROM call_groups WHERE src = ?') : null;
        $insertAsync = $db->prepare('INSERT INTO async VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
        $globalAsync = [];
        $edgeCount = 0;
        foreach ($graph?->out ?? $nodes as $caller => $outgoing) {
            $calls = [];

            if ($outgoing instanceof MethodInfo) {
                $src = $ids[$caller];
                foreach ($outgoing->calls as $site) {
                    if (isset($ids[$site->callee])) {
                        $calls[] = [$src, $ids[$site->callee], $relative($site->file), $site->line, 'static', 0];
                    }
                }
                $edgeCount += count($calls);
            } else {
                $edgeCount += count($outgoing);
                foreach ($outgoing as $edge) {
                    $location = [$ids[$edge->from], $ids[$edge->to], $relative($edge->file), $edge->line];

                    if ($edge->kind === 'async') {
                        $insertAsync->execute(['', ...$location, $edge->route, $edge->queue, $edge->transport]);
                        $globalAsync[GraphEdge::callSiteKey($edge->from, $edge->to, $edge->file, $edge->line)] = true;
                    } else {
                        $calls[] = [...$location, $edge->evidence, $edge->hits];
                    }
                }
            }

            if ($calls === []) {
                continue;
            }

            $src = $ids[$caller];
            $previous = $previousGroups[$src] ?? null;
            unset($previousGroups[$src]);

            $digest = hash('xxh128', serialize($calls));

            if ($digest === $previous) {
                continue;
            }

            if ($previous !== null) {
                $deleteCalls->execute([$src]);
            }

            foreach ($calls as $call) {
                $insertCall->execute($call);
            }
            $putGroup->execute([$src, $digest]);
        }

        foreach ($previousGroups as $src => $_) {
            $deleteCalls->execute([$src]);
            $deleteGroup->execute([$src]);
        }

        if (!$incremental) {
            $db->exec(self::INDEXES['outgoing'] . ';' . self::INDEXES['incoming']);
        }

        $insertApp = $db->prepare('INSERT INTO apps VALUES (?)');
        $insertWarning = $db->prepare('INSERT INTO app_warnings VALUES (?, ?)');
        $insertEntry = $db->prepare('INSERT OR IGNORE INTO entries VALUES (?, ?, ?, ?)');
        $insertBusCall = $db->prepare(<<<'SQL'
            INSERT OR IGNORE INTO bus_calls
            SELECT :app, :src, :dst, :file, :line
            WHERE NOT EXISTS (SELECT 1 FROM calls WHERE src = :src AND dst = :dst AND file = :file AND line = :line)
            SQL);
        $exclude = $db->prepare(<<<'SQL'
            INSERT OR IGNORE INTO excluded
            SELECT ?, src, dst, file, line FROM calls
            WHERE src = ? AND dst = ? AND file = ? AND line = ? AND evidence = 'static'
            SQL);
        $unavailable = $db->prepare('INSERT INTO unavailable VALUES (?, ?)');
        $previousUnavailable = [];

        if ($incremental) {
            $rows = $db->query('SELECT app, method FROM unavailable');
            $rows->setFetchMode(PDO::FETCH_NUM);
            foreach ($rows as [$app, $method]) {
                $previousUnavailable[$app][$method] = true;
            }
        }

        $autoloaded = [];

        if ($apps !== []) {
            foreach ($index->classes as $class) {
                $scope = $vendors->scope($class->file, useOverride: false);

                if ($scope !== null && $vendors->autoloadFile($class->name, $scope) === $class->file) {
                    $autoloaded[$class->name] = $class;
                }
            }
        }

        foreach ($apps as $app => [$xmlFile, $container]) {
            if ($app !== '') {
                $insertApp->execute([$app]);
            }
            foreach ($container->warnings($index) as $warning) {
                $insertWarning->execute([$app, $warning]);
            }
            $scope = $app === '' ? null : $vendors->scope($xmlFile, useOverride: false);

            if ($scope !== null && $vendors->hasAutoloadMap($scope)) {
                foreach ($autoloaded as $class) {
                    if ($vendors->autoloadFile($class->name, $scope) === $class->file) {
                        continue;
                    }

                    foreach ($class->methods as $method) {
                        if ($method->vendor) {
                            continue;
                        }

                        $id = $ids[$method->id];

                        if (isset($previousUnavailable[$app][$id])) {
                            unset($previousUnavailable[$app][$id]);
                        } else {
                            $unavailable->execute([$app, $id]);
                        }
                    }
                }
            }

            foreach ($container->entries($index) as $entry) {
                $insertEntry->execute([$app, $ids[$entry['method']], $entry['kind'], $entry['label']]);
            }

            $async = [];
            foreach ($container->edges($index) as $edge) {
                $location = [$ids[$edge->from], $ids[$edge->to], $relative($edge->file), $edge->line];
                $site = GraphEdge::callSiteKey($edge->from, $edge->to, $edge->file, $edge->line);

                if (isset($globalAsync[$site]) || isset($async[$edge->key()])) {
                    continue;
                }

                if ($edge->kind === 'call') {
                    $insertBusCall->execute(array_combine(['app', 'src', 'dst', 'file', 'line'], [$app, ...$location]));
                    continue;
                }

                $async[$edge->key()] = true;
                $insertAsync->execute([$app, ...$location, $edge->route, $edge->queue, $edge->transport]);
                $exclude->execute([$app, ...$location]);
            }

            foreach ($container->bindings($index) as $binding) {
                $candidates = [];
                $caller = $binding['caller'];
                $outgoing = $graph === null ? ($nodes[$caller]->calls ?? []) : ($graph->out[$caller] ?? []);
                foreach ($outgoing as $edge) {
                    $target = $graph === null ? $edge->callee : $edge->to;

                    if ($edge->file === $binding['file'] && $edge->line === $binding['line']
                        && isset($nodes[$target]) && strcasecmp($nodes[$target]->name, $binding['method']) === 0) {
                        $candidates[$target] = true;
                    }
                }

                if (!isset($candidates[$binding['target']])) {
                    continue;
                }

                unset($candidates[$binding['target']]);
                foreach ($candidates as $target => $_) {
                    $exclude->execute([$app, $ids[$binding['caller']], $ids[$target], $relative($binding['file']), $binding['line']]);
                }
            }
        }

        if ($incremental) {
            $deleteUnavailable = $db->prepare('DELETE FROM unavailable WHERE app = ? AND method = ?');
            foreach ($previousUnavailable as $app => $methods) {
                foreach ($methods as $method => $_) {
                    $deleteUnavailable->execute([(string) $app, $method]);
                }
            }
            $deleteMethod = $db->prepare('DELETE FROM methods WHERE id = ?');
            foreach ($removed as $id) {
                $deleteMethod->execute([$id]);
            }
        } else {
            $db->exec(implode(';', [self::INDEXES['async_out'], self::INDEXES['async_in'], self::INDEXES['bus_calls_in']]));
        }

        return $edgeCount;
    }

    /**
     * @param array<string, MethodInfo> $nodes
     * @return array{array<string, int>, list<int>}
     */
    private function writeMethods(PDO $db, array $nodes, callable $relative, bool $incremental): array
    {
        $next = 0;
        $ids = [];
        $removed = [];

        if ($incremental) {
            $changed = [];
            $rows = $db->query('SELECT id, name, file, line, vendor, infra FROM methods ORDER BY id');
            $rows->setFetchMode(PDO::FETCH_NUM);
            foreach ($rows as [$id, $name, $file, $line, $vendor, $infra]) {
                $next = $id;
                $node = $nodes[$name] ?? null;

                if ($node === null) {
                    $removed[] = $id;
                    continue;
                }

                $ids[$name] = $id;

                if ($file !== $relative($node->file) || $line !== $node->line || $vendor !== (int) $node->vendor || $infra !== (int) $node->infrastructure) {
                    $changed[] = $node;
                }
            }

            $update = $db->prepare('UPDATE methods SET file = ?, line = ?, vendor = ?, infra = ? WHERE id = ?');
            foreach ($changed as $node) {
                $update->execute([$relative($node->file), $node->line, (int) $node->vendor, (int) $node->infrastructure, $ids[$node->id]]);
            }
        }

        $insert = $db->prepare('INSERT INTO methods VALUES (?, ?, ?, ?, ?, ?)');
        foreach ($nodes as $name => $node) {
            if (!isset($ids[$name])) {
                $ids[$name] = ++$next;
                $insert->execute([$next, $name, $relative($node->file), $node->line, (int) $node->vendor, (int) $node->infrastructure]);
            }
        }

        return [$ids, $removed];
    }
}
