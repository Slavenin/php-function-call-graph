<?php

declare(strict_types=1);

use PhpCallGraph\Web\GraphReader;

require dirname(__DIR__) . '/vendor/autoload.php';

function expect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$file = tempnam(sys_get_temp_dir(), 'pcg-web-');
$db = new PDO('sqlite:' . $file);

try {
    $db->exec(<<<'SQL'
CREATE TABLE methods(id INTEGER PRIMARY KEY, name TEXT UNIQUE, file TEXT, line INT, vendor INT, infra INT);
CREATE TABLE calls(src INT, dst INT, file TEXT, line INT, evidence TEXT, hits INT);
CREATE TABLE async(app TEXT, src INT, dst INT, file TEXT, line INT, route TEXT, queue TEXT);
CREATE TABLE apps(app TEXT PRIMARY KEY);
CREATE TABLE entries(app TEXT, method INT, kind TEXT, label TEXT);
CREATE TABLE excluded(app TEXT, src INT, dst INT, file TEXT, line INT);
CREATE TABLE unavailable(app TEXT, method INT, PRIMARY KEY(app, method));
INSERT INTO apps VALUES ('alpha'), ('beta');
INSERT INTO methods VALUES
 (1, 'Alpha\Command::execute', 'Alpha.php', 1, 0, 0),
 (2, 'Shared\Handler::__invoke', 'Handler.php', 1, 0, 0),
 (3, 'Shared\Service::work', 'Work.php', 1, 0, 0),
 (4, 'Beta\Controller::run', 'Beta.php', 1, 0, 0),
 (5, 'Shared\Alternate::run', 'Alternate.php', 1, 0, 0),
 (6, 'Vendor\Clock::now', 'vendor/Clock.php', 1, 1, 0),
 (7, 'Vendor\Driver::now', 'vendor/Driver.php', 1, 1, 0),
 (8, 'Shared\Listener::run', 'Listener.php', 1, 0, 0),
 (9, 'Shared\Isolated::run', 'Isolated.php', 1, 0, 0);
INSERT INTO calls VALUES
 (1,2,'Alpha.php',7,'static',0), (2,3,'Handler.php',8,'static',0), (3,2,'Work.php',9,'static',0),
 (1,5,'Alpha.php',7,'confirmed',3), (4,3,'Beta.php',20,'static',0), (3,6,'Work.php',10,'static',0),
 (6,7,'vendor/Clock.php',11,'static',0);
INSERT INTO async VALUES
 ('alpha',1,2,'Alpha.php',7,'alpha-publish','alpha-consume'),
 ('beta',4,2,'Beta.php',7,'beta-publish','beta-consume'),
 ('',8,2,'Listener.php',12,'shared-publish','shared-consume');
INSERT INTO entries VALUES
 ('alpha',1,'command','dispatch'), ('alpha',2,'queue','alpha-consume'),
 ('alpha',4,'controller','inapplicable'), ('beta',4,'controller','foreign'),
 ('',8,'listener','shared'), ('',8,'listener','shared');
INSERT INTO excluded VALUES ('alpha',1,2,'Alpha.php',7), ('alpha',1,5,'Alpha.php',7);
INSERT INTO unavailable VALUES ('alpha',4);
SQL);

    $reader = new GraphReader($file, 'alpha');
    expect($reader->apps() === ['alpha', 'beta'], 'Both application overlays can be selected.');
    expect($reader->defaultDepth() === -1, 'Indexes without settings default to unlimited depth.');
    expect($reader->search('beta') === [], 'Search excludes methods inapplicable to this app.');
    expect(array_column($reader->search('\\sHaReD\\hAnDlEr'), 'id') === [2], 'Name lookup is case-insensitive.');
    expect($reader->search('%') === [], 'Search treats wildcard characters literally.');
    $reader->assertTargetName(3, 'Shared\Service::work');
    try {
        $reader->assertTargetName(3, 'Shared\Service::stale');
        throw new RuntimeException('A stale target name must not silently select a different method.');
    } catch (DomainException) {
    }

    $entries = $reader->entries(3, 20);
    expect(!$entries['truncated'], 'The reverse walk finishes across a cycle.');
    expect(array_column($entries['entries'], 'id') === [2, 1, 8], 'Entry search finds the queue, producer and shared listener once.');
    expect(array_column($entries['entries'], 'distance') === [1, 2, 2], 'Entry distances count the async transition as one step.');
    $limited = $reader->entries(3, 1);
    expect($limited['truncated'] && array_column($limited['entries'], 'id') === [2], 'A depth limit reports unsearched upstream branches.');
    expect(!$reader->entries(9, 0)['truncated'], 'An isolated method does not give a false truncation notice.');

    $path = $reader->path(1, 3, 20);
    expect($path['found'] && array_keys($path['slice']->nodes) === ['Alpha\Command::execute', 'Shared\Handler::__invoke', 'Shared\Service::work'],
        'Shortest path lists methods in caller-to-callee order and reaches the target.');
    expect($path['slice']->edges[0]->route === 'alpha-publish' && $path['slice']->edges[0]->queue === 'alpha-consume',
        'The app-specific async route replaces its inferred static counterpart.');
    expect(!$reader->path(3, 1, 20)['found'], 'A reverse path cannot follow edges against their direction.');
    expect(!$reader->path(9, 3, 20)['found'], 'An unrelated method has no path to the target.');
    expect($reader->path(1, 3, 1)['truncated'], 'A path outside the search depth yields an explicit limit.');
    expect(count($reader->path(9, 9, 0)['slice']->nodes) === 1, 'A method reaches itself in zero steps.');

    $db->exec(<<<'SQL'
WITH RECURSIVE hops(n) AS (SELECT 110 UNION ALL SELECT n + 1 FROM hops WHERE n < 190)
INSERT INTO methods SELECT n, 'hop' || n, 'Chain.php', n, 0, 0 FROM hops;
INSERT INTO calls SELECT id, id + 1, file, line, 'static', 0 FROM methods WHERE id BETWEEN 110 AND 189;
INSERT INTO calls VALUES (190, 145, 'Chain.php', 190, 'static', 0);
INSERT INTO entries VALUES ('alpha', 110, 'command', 'long-path');
SQL);
    expect(!$reader->path(110, 190, 32)['found'], 'A finite depth stops before a long path.');
    expect(count($reader->path(110, 190, -1)['slice']->edges) === 80, 'Unlimited depth reaches the end of the chain.');
    $unlimited = $reader->overview(190, -1);
    expect(!$unlimited['truncated'] && count($unlimited['highlighted']) === 80,
        'Unlimited overview highlights the full entry path and finishes across a cycle.');

    $neighbors = $reader->neighbors(1, 1);
    expect(count($neighbors['slice']->edges) === 2, 'Neighbor slice has the async route and the confirmed direct call.');
    expect(array_values(array_filter($neighbors['slice']->edges, static fn ($edge) => $edge->evidence === 'confirmed'))[0]->hits === 3,
        'An overlay cannot hide a confirmed call.');
    expect(!$reader->path(3, 7, 20)['found'], 'Two consecutive vendor methods exceed the first layer.');
    expect($reader->path(3, 6, 20)['found'], 'A path can reach the first vendor layer.');
    $noVendor = new GraphReader($file, 'alpha', false);
    expect($noVendor->search('vendor') === [] && count($noVendor->neighbors(3, 1)['slice']->nodes) === 2,
        'Disabling vendor changes both search and traversal.');

    $shared = new GraphReader($file);
    expect($shared->uniqueAppForMethod(4) === 'beta', 'A method available in exactly one app selects that app.');
    expect($shared->uniqueAppForMethod(3) === null, 'A method shared by several apps has no unique app.');
    expect($shared->uniqueAppForMethod(100) === null, 'A method missing from the index has no app.');
    expect($shared->path(1, 3, 20)['slice']->edges[0]->kind === 'call', 'The shared view retains the inferred static call.');
    expect((new GraphReader($file, 'beta'))->path(4, 2, 20)['slice']->edges[0]->route === 'beta-publish',
        'Switching apps selects its own queue.');
    try {
        $reader->path(4, 3, 20);
        throw new RuntimeException('A caller outside the selected app should be rejected.');
    } catch (OutOfBoundsException) {
    }

    $db->exec(<<<'SQL'
INSERT INTO methods VALUES
 (10, 'Alpha\Command::stage', 'Alpha.php', 20, 0, 0),
 (11, 'Shared\Intermediate::forward', 'Intermediate.php', 1, 0, 0),
 (12, 'Shared\Internal::cycle', 'Internal.php', 1, 0, 0);
INSERT INTO calls VALUES
 (1,10,'Alpha.php',14,'static',0), (10,11,'Alpha.php',22,'static',0), (11,3,'Intermediate.php',12,'static',0),
 (2,2,'Handler.php',20,'static',0), (3,12,'Work.php',14,'static',0), (12,3,'Internal.php',12,'static',0);
SQL);
    $pairs = static function (array $graph): array {
        $paths = [];
        foreach ($graph['highlighted'] as $offset) {
            $edge = $graph['slice']->edges[$offset];
            $paths[] = [$edge->from, $edge->to, $edge->route];
        }
        sort($paths);

        return $paths;
    };
    $overview = $reader->overview(3, 8);
    $expected = [
        ['Alpha\Command::execute', 'Alpha\Command::stage', null],
        ['Alpha\Command::execute', 'Shared\Handler::__invoke', 'alpha-publish'],
        ['Alpha\Command::stage', 'Shared\Intermediate::forward', null],
        ['Shared\Intermediate::forward', 'Shared\Service::work', null],
        ['Shared\Handler::__invoke', 'Shared\Service::work', null],
        ['Shared\Listener::run', 'Shared\Handler::__invoke', 'shared-publish'],
    ];
    sort($expected);
    expect($pairs($overview) === $expected, 'Both routes of different lengths are highlighted, including the async route.');
    expect(count($overview['slice']->edges) > count($overview['highlighted']), 'An overview keeps call context outside the routes.');
    expect(isset($overview['slice']->nodes['Shared\Internal::cycle'], $overview['slice']->nodes['Vendor\Clock::now'])
        && !isset($overview['slice']->nodes['Beta\Controller::run']),
        'The context includes the target cycle and outgoing vendor, while excluding foreign methods.');
    expect(count($reader->overview(3, 2)['highlighted']) === 3, 'Routes outside the depth budget stay unhighlighted.');
    expect(!isset($noVendor->overview(3, 8)['slice']->nodes['Vendor\Clock::now']), 'Overview honors the vendor filter.');
    $withoutEntries = $reader->overview(12, 0);
    expect($withoutEntries['entries'] === [] && $withoutEntries['highlighted'] === [] && count($withoutEntries['slice']->nodes) === 1,
        'A target without visible entries still has an overview.');

    $db->exec(<<<'SQL'
INSERT INTO methods VALUES
 (13, 'Shared\Bridge::forward', 'Bridge.php', 1, 0, 0), (14, 'Shared\Split::run', 'Split.php', 1, 0, 0);
INSERT INTO async VALUES
 ('alpha',14,13,'Split.php',2,'split','alpha'), ('beta',13,3,'Bridge.php',2,'split','beta'),
 ('beta',8,3,'Listener.php',8,'shortcut','beta');
INSERT INTO entries VALUES ('alpha',14,'controller','split'), ('beta',8,'listener','alias'), ('beta',8,'listener','shared'),
 ('',9,'command','unavailable');
INSERT INTO unavailable VALUES ('alpha',9), ('beta',9);
SQL);
    $all = $shared->overview(3, 8);
    expect($all['entries'] === $shared->entries(3, 8)['entries'], 'The overview and entry search merge the same routes.');
    $listenerEntries = array_values(array_filter($all['entries'], static fn (array $entry): bool => $entry['id'] === 8));
    expect(array_column($listenerEntries, 'label') === ['alias', 'shared']
        && array_column($listenerEntries, 'apps') === [['beta'], ['alpha', 'beta']]
        && array_column($listenerEntries, 'distance') === [1, 1], 'Labels remain distinct, app names are unique and distance is the minimum.');
    expect(!isset($all['slice']->nodes['Shared\Split::run']) && !in_array('split', array_column($all['entries'], 'label'), true),
        'An entry cannot combine async edges from two apps.');
    [$alphaScope, $betaScope] = $all['scopes'];
    $alphaPaths = $pairs(['slice' => $all['slice'], 'highlighted' => $alphaScope['highlighted']]);
    $betaPaths = $pairs(['slice' => $all['slice'], 'highlighted' => $betaScope['highlighted']]);
    expect($alphaScope['app'] === 'alpha' && $betaScope['app'] === 'beta' && $alphaPaths === $expected
        && in_array(['Shared\Listener::run', 'Shared\Service::work', 'shortcut'], $betaPaths, true),
        'Highlight indices retain the original app routes and their queues.');
    expect(!in_array(['Alpha\Command::execute', 'Shared\Handler::__invoke', null], $pairs($all), true),
        'An excluded static call stays contextual when another app has no applicable entry.');
    expect($shared->overview(9, 8)['entries'] === [] && $shared->entries(9, 8)['entries'] === [],
        'A target unavailable in all apps keeps a generic graph without entry points.');

    $db->exec('DELETE FROM apps');
    expect($shared->uniqueAppForMethod(4) === null, 'A project without app contexts keeps the general graph.');

    echo "Web graph checks passed.\n";
} finally {
    unlink($file);
}
