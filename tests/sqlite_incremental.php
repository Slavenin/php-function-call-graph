<?php

declare(strict_types=1);

use PhpCallGraph\Analysis\CallSite;
use PhpCallGraph\Analysis\ComposerVendors;
use PhpCallGraph\Analysis\MethodInfo;
use PhpCallGraph\Analysis\ProjectIndex;
use PhpCallGraph\Graph\CallGraph;
use PhpCallGraph\Graph\GraphEdge;
use PhpCallGraph\Output\SqliteWriter;

require dirname(__DIR__) . '/vendor/autoload.php';

function expect(bool $passed, string $message): void
{
    if (!$passed) {
        throw new RuntimeException($message);
    }
}

$root = sys_get_temp_dir() . '/call-graph-sqlite-incremental-' . bin2hex(random_bytes(6));
mkdir($root, 0700, true);
$output = $root . '/graph.sqlite';
$fresh = $root . '/fresh.sqlite';
$writer = new SqliteWriter();
$vendors = new ComposerVendors($root, false);
$index = new ProjectIndex();
$write = static function (string $file, CallGraph $graph, ?callable $beforePublish = null) use ($writer, $index, $vendors, $root): void {
    $writer->write($file, $graph, $index, $vendors, $root, [], $beforePublish);
};
$makeGraph = static function (bool $changed) use ($root): CallGraph {
    $graph = new CallGraph();
    $file = $root . '/Fixture.php';
    $names = $changed ? ['caller()', 'new()', 'stable()', 'steady()'] : ['old()', 'stable()', 'caller()', 'steady()'];
    foreach ($names as $name) {
        $graph->addNode(new MethodInfo($name, null, $name, $file, $changed && $name === 'caller()' ? 16 : 3));
    }
    if ($changed) {
        $graph->addEdge(new GraphEdge('steady()', 'stable()', '', $file, 2));
    }

    $graph->addEdge(new GraphEdge('caller()', 'stable()', '', $file, 8, evidence: $changed ? 'confirmed' : 'static', hits: $changed ? 4 : 0));
    $graph->addEdge(new GraphEdge('caller()', $changed ? 'new()' : 'old()', '', $file, 8));
    $graph->addEdge(new GraphEdge('stable()', $changed ? 'new()' : 'old()', '', $file, 9, kind: 'async', route: 'send'));

    if ($changed) {
        $graph->addEdge(new GraphEdge('caller()', 'new()', '', $file, 8));
    } else {
        $graph->addEdge(new GraphEdge('old()', 'stable()', '', $file, 11));
        $graph->addEdge(new GraphEdge('stable()', 'caller()', '', $file, 12));
        $graph->addEdge(new GraphEdge('steady()', 'stable()', '', $file, 2));
    }

    return $graph;
};
$snapshot = static function (PDO $db): array {
    $queries = [
        'SELECT name, file, line, vendor, infra FROM methods ORDER BY name',
        'SELECT a.name, b.name, e.file, e.line, evidence, hits FROM calls e JOIN methods a ON a.id = src JOIN methods b ON b.id = dst ORDER BY 1, 2, 3, 4, 5, 6',
        'SELECT app, a.name, b.name, e.file, e.line, route, queue FROM async e JOIN methods a ON a.id = src JOIN methods b ON b.id = dst ORDER BY 1, 2, 3, 4, 5, 6, 7',
    ];

    return array_map(static fn (string $query): array => $db->query($query)->fetchAll(PDO::FETCH_NUM), $queries);
};
$open = static fn (string $file): PDO => new PDO('sqlite:' . $file);

try {
    $write($output, $makeGraph(false));
    $db = $open($output);
    $oldRows = $snapshot($db);
    $oldIds = $db->query('SELECT name, id FROM methods')->fetchAll(PDO::FETCH_KEY_PAIR);
    $steadyCall = 'SELECT rowid FROM calls WHERE src = ' . $oldIds['steady()'];
    $steadyRow = $db->query($steadyCall)->fetchColumn();
    $write($fresh, $makeGraph(true));
    $expected = $snapshot($open($fresh));
    $checked = false;
    $write($output, $makeGraph(true), static function () use (&$checked, $open, $snapshot, $output, $oldRows): void {
        expect($snapshot($open($output)) === $oldRows, 'Readers before publication still see the previous graph.');
        $checked = true;
    });
    expect($checked, 'Incremental publication must call the guard.');
    expect($snapshot($db) === $oldRows, 'A reader holding the previous SQLite file keeps a coherent snapshot.');
    $db = $open($output);
    expect($snapshot($db) === $expected, 'The changed methods, calls and queues must match a clean export.');
    expect($db->query($steadyCall)->fetchColumn() === $steadyRow, 'An unchanged group keeps its existing call row.');
    expect($db->query('PRAGMA foreign_key_check')->fetchAll() === [], 'No dangling edges may survive deletion.');
    $ids = $db->query('SELECT name, id FROM methods')->fetchAll(PDO::FETCH_KEY_PAIR);
    expect($ids['stable()'] === $oldIds['stable()'] && $ids['caller()'] === $oldIds['caller()'], 'Surviving methods keep their IDs.');
    expect($ids['new()'] > max($oldIds), 'A newly added method gets an unused ID.');

    $published = hash_file('sha256', $output);
    try {
        $writer->write($output, null, $index, $vendors, $root, [], static fn () => throw new RuntimeException('fixture guard rejected'));
        throw new LogicException('A rejected build must propagate its error.');
    } catch (RuntimeException $error) {
        expect($error->getMessage() === 'fixture guard rejected', $error->getMessage());
    }
    expect(hash_file('sha256', $output) === $published, 'A rejected update leaves the live database intact.');
    expect(glob($root . '/.call-graph-*') === [], 'Rejected updates must clean their temporary files.');

    $db->exec("CREATE TRIGGER sqliteXforeign AFTER INSERT ON calls BEGIN DELETE FROM calls; END");
    $db = null;
    $write($output, $makeGraph(true));
    $db = $open($output);
    expect($snapshot($db) === $expected, 'A database with an unexpected trigger is rebuilt.');
    expect($db->query("SELECT count(*) FROM sqlite_schema WHERE type = 'trigger'")->fetchColumn() === 0, 'Foreign triggers are discarded.');
    $db->exec('PRAGMA user_version = 0');
    $db = null;
    $write($output, $makeGraph(true));
    expect($snapshot($open($output)) === $expected, 'Old schema versions remain valid export destinations.');
    file_put_contents($output, 'corrupt sqlite');
    $write($output, $makeGraph(true));
    expect($snapshot($open($output)) === $expected, 'A damaged index is replaced by a clean export.');

    $published = hash_file('sha256', $output);
    touch($output . '-wal');
    try {
        $write($output, $makeGraph(false));
        throw new LogicException('A live WAL sidecar must block export.');
    } catch (RuntimeException $error) {
        expect(str_contains($error->getMessage(), 'sidecar'), $error->getMessage());
    }
    expect(hash_file('sha256', $output) === $published, 'A journal sidecar must preserve the live index.');

    $staticOutput = $root . '/static.sqlite';
    $file = $root . '/Fixture.php';
    $caller = new MethodInfo('caller()', null, 'caller', $file, 3);
    $callee = new MethodInfo('callee()', null, 'callee', $file, 13);
    $index->addMethod($caller);
    $index->addMethod($callee);
    $caller->calls = [
        new CallSite($caller->id, $callee->id, 'callee()', $file, 8),
        new CallSite($caller->id, $callee->id, 'callee()', $file, 8),
        new CallSite($caller->id, 'missing()', 'missing()', $file, 9),
        new CallSite($caller->id, $callee->id, 'callee()', $file, 10),
    ];
    expect($writer->write($staticOutput, null, $index, $vendors, $root, []) === 3, 'The direct count includes duplicate call sites and ignores missing targets.');
    $sites = $open($staticOutput)->query('SELECT file, line FROM calls ORDER BY rowid')->fetchAll(PDO::FETCH_NUM);
    expect($sites === [['Fixture.php', 8], ['Fixture.php', 8], ['Fixture.php', 10]], 'The direct writer preserves site order and duplicates.');

    $legacyIndex = new ProjectIndex();
    $legacyIndex->addMethod(new MethodInfo('retained()', null, 'retained()', $file, 3));
    foreach ([4, 5, 6] as $version) {
        $legacy = $root . '/legacy-' . $version . '.sqlite';
        $writer->write($legacy, null, $legacyIndex, $vendors, $root, []);
        $db = $open($legacy);
        $db->exec('DROP TABLE settings; UPDATE methods SET id = 121; PRAGMA user_version = ' . $version);

        if ($version < 6) {
            $db->exec('DROP TABLE app_warnings; ALTER TABLE async DROP COLUMN transport');
        }

        if ($version === 4) {
            $db->exec('DROP TABLE bus_calls');
        }
        $db = null;
        $writer->write($legacy, null, $legacyIndex, $vendors, $root, [], static function () use ($open, $legacy, $version): void {
            expect((int) $open($legacy)->query('PRAGMA user_version')->fetchColumn() === $version,
                'The published database is unchanged during migration.');
        }, defaultDepth: 17);
        $db = $open($legacy);
        expect((int) $db->query('SELECT id FROM methods')->fetchColumn() === 121, 'Migration preserves method IDs.');
        expect((int) $db->query('PRAGMA user_version')->fetchColumn() === 7, 'The replacement publishes schema v7.');
        expect((int) $db->query('SELECT default_depth FROM settings')->fetchColumn() === 17, 'Migration publishes the configured depth.');
        expect((int) $db->query('SELECT count(*) FROM bus_calls')->fetchColumn() === 0, 'Migration installs the scoped call table.');
    }
} finally {
    foreach (new FilesystemIterator($root) as $entry) {
        unlink($entry->getPathname());
    }
    rmdir($root);
}

echo "Incremental SQLite export checks passed.\n";
