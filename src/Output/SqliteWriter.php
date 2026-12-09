<?php

declare(strict_types=1);

namespace PhpCallGraph\Output;

use PDO;
use PhpCallGraph\Analysis\ComposerVendors;
use PhpCallGraph\Analysis\ProjectIndex;
use PhpCallGraph\Graph\CallGraph;
use PhpCallGraph\Graph\GraphEdge;
use PhpCallGraph\Symfony\CompiledContainer;
use RuntimeException;

final class SqliteWriter
{
    /** @param array<string, array{string, CompiledContainer}> $apps */
    public function write(string $file, CallGraph $graph, ProjectIndex $index, ComposerVendors $vendors, string $projectRoot, array $apps): void
    {
        $directory = realpath(dirname($file));

        if ($directory === false || !is_writable($directory)) {
            throw new RuntimeException('The graph output directory is not writable.');
        }

        $temporary = @tempnam($directory, '.call-graph-');

        if ($temporary === false || dirname($temporary) !== $directory) {
            if ($temporary !== false) {
                unlink($temporary);
            }

            throw new RuntimeException('Could not create a temporary SQLite graph in the output directory.');
        }

        try {
            $db = new PDO('sqlite:' . $temporary);
            $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            $db->exec('PRAGMA foreign_keys = ON');
            $db->beginTransaction();
            $this->populate($db, $graph, $index, $vendors, $projectRoot, $apps);
            $db->commit();
            $db = null;

            if (!@rename($temporary, $file)) {
                throw new RuntimeException('Could not publish the SQLite graph.');
            }
        } finally {
            $db = null;

            if (is_file($temporary)) {
                unlink($temporary);
            }
        }
    }

    /** @param array<string, array{string, CompiledContainer}> $apps */
    private function populate(PDO $db, CallGraph $graph, ProjectIndex $index, ComposerVendors $vendors, string $projectRoot, array $apps): void
    {
        $db->exec(<<<'SQL'
            CREATE TABLE methods(id INTEGER PRIMARY KEY, name TEXT NOT NULL UNIQUE, file TEXT NOT NULL, line INTEGER NOT NULL, vendor INTEGER NOT NULL, infra INTEGER NOT NULL);
            CREATE TABLE calls(src INTEGER NOT NULL REFERENCES methods(id), dst INTEGER NOT NULL REFERENCES methods(id), file TEXT NOT NULL, line INTEGER NOT NULL, evidence TEXT NOT NULL, hits INTEGER NOT NULL);
            CREATE TABLE async(app TEXT NOT NULL, src INTEGER NOT NULL REFERENCES methods(id), dst INTEGER NOT NULL REFERENCES methods(id), file TEXT NOT NULL, line INTEGER NOT NULL, route TEXT, queue TEXT);
            CREATE TABLE apps(app TEXT PRIMARY KEY) WITHOUT ROWID;
            CREATE TABLE entries(app TEXT NOT NULL, method INTEGER NOT NULL REFERENCES methods(id), kind TEXT NOT NULL, label TEXT NOT NULL, PRIMARY KEY(app, method, kind, label)) WITHOUT ROWID;
            CREATE TABLE excluded(app TEXT NOT NULL, src INTEGER NOT NULL REFERENCES methods(id), dst INTEGER NOT NULL REFERENCES methods(id), file TEXT NOT NULL, line INTEGER NOT NULL, PRIMARY KEY(app, src, dst, file, line)) WITHOUT ROWID;
            CREATE TABLE unavailable(app TEXT NOT NULL, method INTEGER NOT NULL REFERENCES methods(id), PRIMARY KEY(app, method)) WITHOUT ROWID;
            SQL);
        $projectPrefix = rtrim($projectRoot, '/') . '/';
        $relative = static fn (string $path): string => str_starts_with($path, $projectPrefix) ? substr($path, strlen($projectPrefix)) : $path;
        $insertMethod = $db->prepare('INSERT INTO methods VALUES (?, ?, ?, ?, ?, ?)');
        $ids = [];
        foreach ($graph->nodes as $id => $node) {
            $number = count($ids) + 1;
            $ids[$id] = $number;
            $insertMethod->execute([$number, $id, $relative($node->file), $node->line, (int) $node->vendor, (int) $node->infrastructure]);
        }

        $insertCall = $db->prepare('INSERT INTO calls VALUES (?, ?, ?, ?, ?, ?)');
        $insertAsync = $db->prepare('INSERT INTO async VALUES (?, ?, ?, ?, ?, ?, ?)');
        $globalAsync = [];
        foreach ($graph->out as $edges) {
            foreach ($edges as $edge) {
                $location = [$ids[$edge->from], $ids[$edge->to], $relative($edge->file), $edge->line];

                if ($edge->kind === 'async') {
                    $insertAsync->execute(['', ...$location, $edge->route, $edge->queue]);
                    $globalAsync[GraphEdge::callSiteKey($edge->from, $edge->to, $edge->file, $edge->line)] = true;
                } else {
                    $insertCall->execute([...$location, $edge->evidence, $edge->hits]);
                }
            }
        }
        $db->exec('CREATE INDEX outgoing ON calls(src, dst); CREATE INDEX incoming ON calls(dst, src)');

        $insertApp = $db->prepare('INSERT INTO apps VALUES (?)');
        $insertEntry = $db->prepare('INSERT OR IGNORE INTO entries VALUES (?, ?, ?, ?)');
        $exclude = $db->prepare(<<<'SQL'
            INSERT OR IGNORE INTO excluded
            SELECT ?, src, dst, file, line FROM calls
            WHERE src = ? AND dst = ? AND file = ? AND line = ? AND evidence = 'static'
            SQL);
        $unavailable = $db->prepare('INSERT INTO unavailable VALUES (?, ?)');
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
            $insertApp->execute([$app]);
            $scope = $vendors->scope($xmlFile, useOverride: false);

            if ($scope !== null && $vendors->hasAutoloadMap($scope)) {
                foreach ($autoloaded as $class) {
                    if ($vendors->autoloadFile($class->name, $scope) === $class->file) {
                        continue;
                    }

                    foreach ($class->methods as $method) {
                        if (!$method->vendor) {
                            $unavailable->execute([$app, $ids[$method->id]]);
                        }
                    }
                }
            }

            foreach ($container->entries($index) as $entry) {
                $insertEntry->execute([$app, $ids[$entry['method']], $entry['kind'], $entry['label']]);
            }

            $async = [];
            foreach ($container->asyncEdges($index) as $edge) {
                $location = [$ids[$edge->from], $ids[$edge->to], $relative($edge->file), $edge->line];
                $site = GraphEdge::callSiteKey($edge->from, $edge->to, $edge->file, $edge->line);

                if (isset($globalAsync[$site]) || isset($async[$edge->key()])) {
                    continue;
                }

                $async[$edge->key()] = true;
                $insertAsync->execute([$app, ...$location, $edge->route, $edge->queue]);
                $exclude->execute([$app, ...$location]);
            }

            foreach ($container->bindings($index) as $binding) {
                $candidates = [];
                foreach ($graph->out[$binding['caller']] ?? [] as $edge) {
                    if ($edge->file === $binding['file'] && $edge->line === $binding['line']
                        && strcasecmp($graph->nodes[$edge->to]->name, $binding['method']) === 0) {
                        $candidates[$edge->to] = true;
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
        $db->exec('CREATE INDEX async_out ON async(app, src); CREATE INDEX async_in ON async(app, dst)');
    }
}
