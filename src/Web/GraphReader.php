<?php

declare(strict_types=1);

namespace PhpCallGraph\Web;

use DomainException;
use OutOfBoundsException;
use PDO;
use PhpCallGraph\Analysis\MethodInfo;
use PhpCallGraph\Graph\GraphEdge;
use PhpCallGraph\Graph\GraphSlice;
use RuntimeException;

final class GraphReader
{
    private const BATCH = 250;
    private const SEARCH_LIMIT = 20;
    private const ENTRY_LIMIT = 150;
    private const WALK_LIMIT = 20000;
    private const SLICE_LIMIT = 250;
    private const EDGE_LIMIT = 1000;
    private const OVERVIEW_NODES = 2000;
    private const OVERVIEW_EDGES = 6000;

    private readonly PDO $db;
    private readonly bool $hasBusCalls;
    private readonly bool $hasWarnings;
    private readonly bool $hasSettings;
    private readonly bool $hasTransport;

    public function __construct(string $file, private readonly string $app = '', private readonly bool $vendor = true)
    {
        if (!is_file($file) || !is_readable($file)) {
            throw new RuntimeException('Graph database is unavailable.');
        }

        $this->db = new PDO('sqlite:' . $file, options: [PDO::SQLITE_ATTR_OPEN_FLAGS => PDO::SQLITE_OPEN_READONLY]);
        $tables = $this->db->query("SELECT name FROM sqlite_schema WHERE type = 'table' AND name IN ('bus_calls', 'app_warnings', 'settings')")->fetchAll(PDO::FETCH_COLUMN);
        $this->hasBusCalls = in_array('bus_calls', $tables, true);
        $this->hasWarnings = in_array('app_warnings', $tables, true);
        $this->hasSettings = in_array('settings', $tables, true);
        $this->hasTransport = (bool) $this->db->query("SELECT 1 FROM pragma_table_info('async') WHERE name = 'transport'")->fetchColumn();

        if ($app !== '' && !in_array($app, $this->apps(), true)) {
            throw new OutOfBoundsException('Приложение отсутствует в индексе.');
        }
    }

    /** @return list<string> */
    public function apps(): array
    {
        return $this->db->query("SELECT app FROM apps WHERE app <> '' ORDER BY app")->fetchAll(PDO::FETCH_COLUMN);
    }

    /** @return list<array{app: string, message: string}> */
    public function warnings(): array
    {
        return $this->hasWarnings ? $this->db->query('SELECT app, message FROM app_warnings ORDER BY app, message')->fetchAll(PDO::FETCH_ASSOC) : [];
    }

    public function defaultDepth(): int
    {
        $value = $this->hasSettings ? $this->db->query('SELECT default_depth FROM settings')->fetchColumn() : false;

        return $value === false ? -1 : (int) $value;
    }

    public function uniqueAppForMethod(int $id): ?string
    {
        $stmt = $this->db->prepare(<<<'SQL'
            SELECT a.app FROM apps a
            WHERE a.app <> ''
              AND EXISTS (SELECT 1 FROM methods m WHERE m.id = :method)
              AND NOT EXISTS (SELECT 1 FROM unavailable u WHERE u.app = a.app AND u.method = :method)
            LIMIT 2
            SQL);
        $stmt->execute(['method' => $id]);
        $apps = $stmt->fetchAll(PDO::FETCH_COLUMN);

        return count($apps) === 1 ? $apps[0] : null;
    }

    public function assertTargetName(int $target, string $name): void
    {
        if ($this->method($target)['name'] !== $name) {
            throw new DomainException('Индекс обновился. Найдите метод заново.');
        }
    }

    /** @return list<array<string, mixed>> */
    public function search(string $term): array
    {
        $term = ltrim(trim($term), '\\');

        if ($term === '') {
            return [];
        }

        $allowed = $this->allowed('m');
        $stmt = $this->db->prepare(
            'SELECT m.* FROM methods m WHERE ' . $allowed . '
             AND instr(lower(m.name), lower(:term)) > 0
             ORDER BY CASE WHEN m.name = :term COLLATE NOCASE THEN 0
                           WHEN instr(lower(m.name), lower(:term)) = 1 THEN 1 ELSE 2 END,
                      length(m.name), m.name
             LIMIT ' . self::SEARCH_LIMIT,
        );
        $stmt->execute(['app' => $this->app, 'term' => $term]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return array{entries: list<array<string, mixed>>, truncated: bool} */
    public function entries(int $target, int $depth): array
    {
        $this->method($target);
        $apps = $this->app === '' ? $this->apps() : [];

        if ($apps === []) {
            [$distance, , $truncated] = $this->walk($target, $depth, reverse: true);
            $entries = $this->entriesWithin($distance);
        } else {
            $entries = [];
            $truncated = false;
            foreach ($this->availableApps($target) as $app) {
                [$distance, , $limited] = $this->walk($target, $depth, reverse: true, app: $app);
                self::mergeEntries($entries, $this->entriesWithin($distance, $app), $app);
                $truncated = $truncated || $limited;
            }
            $entries = self::sortEntries(array_values($entries));
        }

        return [
            'entries' => array_slice($entries, 0, self::ENTRY_LIMIT),
            'truncated' => $truncated || count($entries) > self::ENTRY_LIMIT,
        ];
    }

    /** @param array<int, int> $distance */
    private function entriesWithin(array $distance, ?string $app = null): array
    {
        $entries = [];
        foreach (array_chunk(array_keys($distance), self::BATCH) as $ids) {
            $stmt = $this->db->prepare(
                "SELECT DISTINCT m.id, m.name, m.vendor, e.kind, e.label FROM entries e JOIN methods m ON m.id = e.method
                 WHERE e.app IN ('', ?) AND e.method IN (" . self::placeholders($ids) . ')',
            );
            $stmt->execute([$app ?? $this->app, ...$ids]);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $entry) {
                $entries[] = $entry + ['distance' => $distance[$entry['id']]];
            }
        }
        return self::sortEntries($entries);
    }

    private static function sortEntries(array $entries): array
    {
        usort($entries, static fn (array $a, array $b): int =>
            [$a['distance'], $a['name'], $a['kind'], $a['label']] <=> [$b['distance'], $b['name'], $b['kind'], $b['label']],
        );

        return $entries;
    }

    private static function mergeEntries(array &$merged, array $entries, string $app): void
    {
        foreach ($entries as $entry) {
            $key = serialize([$entry['id'], $entry['kind'], $entry['label']]);
            $merged[$key] ??= $entry + ['apps' => []];
            $merged[$key]['distance'] = min($merged[$key]['distance'], $entry['distance']);
            $merged[$key]['apps'][] = $app;
        }
    }

    /** @return list<string> */
    private function availableApps(int $target): array
    {
        $stmt = $this->db->prepare("SELECT a.app FROM apps a WHERE a.app <> '' AND NOT EXISTS (
            SELECT 1 FROM unavailable u WHERE u.app = a.app AND u.method = ?
        ) ORDER BY a.app");
        $stmt->execute([$target]);

        return $stmt->fetchAll(PDO::FETCH_COLUMN);
    }

    /** @return array{slice: GraphSlice, truncated: bool, found: bool} */
    public function path(int $start, int $target, int $depth): array
    {
        $this->method($start);
        $targetNode = $this->method($target);
        [, $next, $truncated] = $this->walk($target, $depth, reverse: true, stop: $start);

        if ($start !== $target && !isset($next[$start])) {
            return ['slice' => new GraphSlice($targetNode['name'], [], []), 'truncated' => $truncated, 'found' => false];
        }

        $ids = [$start];
        $edges = [];
        for ($id = $start; $id !== $target; $id = $next[$id]['dst']) {
            $edges[] = $next[$id];
            $ids[] = $next[$id]['dst'];
        }

        return ['slice' => $this->slice($targetNode['name'], $ids, $edges), 'truncated' => false, 'found' => true];
    }

    /** @return array{slice: GraphSlice, truncated: bool, found: bool} */
    public function neighbors(int $target, int $depth): array
    {
        $targetNode = $this->method($target);
        $ids = [$target => true];
        $edges = [];
        $truncated = false;
        foreach ([false, true] as $reverse) {
            [, , $limited, $rows] = $this->walk($target, $depth, reverse: $reverse, collect: true);
            $fits = self::appendEdges($ids, $edges, $rows, self::SLICE_LIMIT, self::EDGE_LIMIT);
            $truncated = $truncated || $limited || !$fits;
        }

        return ['slice' => $this->slice($targetNode['name'], array_keys($ids), $edges), 'truncated' => $truncated, 'found' => true];
    }

    /** @return array{slice: GraphSlice, entries: list<array>, highlighted: list<int>, truncated: bool, found: bool, scopes?: list<array>} */
    public function overview(int $target, int $depth): array
    {
        $targetNode = $this->method($target);
        $apps = $this->app === '' ? $this->apps() : [];
        $available = $apps === [] ? [] : $this->availableApps($target);

        if ($available !== []) {
            return $this->allOverview($target, $depth, $targetNode['name'], $available);
        }

        [$toTarget, , $reverseLimited, $incoming] = $this->walk(
            $target, $depth, reverse: true, collect: true, nodeLimit: self::OVERVIEW_NODES, edgeLimit: self::OVERVIEW_EDGES,
        );
        [, , $forwardLimited, $outgoing] = $this->walk(
            $target, $depth, reverse: false, collect: true, nodeLimit: self::OVERVIEW_NODES, edgeLimit: self::OVERVIEW_EDGES,
        );
        $entries = $apps === [] ? $this->entriesWithin($toTarget) : [];
        $ids = array_fill_keys(array_keys($toTarget), true);
        $edges = $incoming;
        $fits = self::appendEdges($ids, $edges, $outgoing, self::OVERVIEW_NODES, self::OVERVIEW_EDGES);
        return [
            'slice' => $this->slice($targetNode['name'], array_keys($ids), $edges),
            'entries' => $entries,
            'highlighted' => self::highlight($entries, $incoming, $edges, $target, $toTarget, $depth),
            'truncated' => $reverseLimited || $forwardLimited || !$fits,
            'found' => true,
        ];
    }

    private function allOverview(int $target, int $depth, string $name, array $apps): array
    {
        $ids = [$target => true];
        $edges = $entries = $byApp = [];
        $truncated = false;
        foreach ($apps as $app) {
            [, , $limited, $incoming] = $this->walk(
                $target, $depth, reverse: true, collect: true, nodeLimit: self::OVERVIEW_NODES, edgeLimit: self::OVERVIEW_EDGES, app: $app,
            );
            [$distance, $retained, $clipped] = self::retainPaths($target, $incoming, true, $ids, $edges);
            $localEntries = $this->entriesWithin($distance, $app);
            self::mergeEntries($entries, $localEntries, $app);
            $byApp[$app] = [$retained, self::highlight($localEntries, $retained, $retained, $target, $distance, $depth)];
            $truncated = $truncated || $limited || $clipped;
        }
        foreach ([true, false] as $reverse) {
            [, , $limited, $context] = $this->walk(
                $target, $depth, reverse: $reverse, collect: true, nodeLimit: self::OVERVIEW_NODES, edgeLimit: self::OVERVIEW_EDGES,
            );
            $fits = self::appendEdges($ids, $edges, $context, self::OVERVIEW_NODES, self::OVERVIEW_EDGES);
            $truncated = $truncated || $limited || !$fits;
        }

        $indices = array_flip(array_keys($edges));
        $highlighted = $scopes = [];
        foreach ($byApp as $app => [$incoming, $local]) {
            [, , , $outgoing] = $this->walk(
                $target, $depth, reverse: false, collect: true, nodeLimit: self::OVERVIEW_NODES, edgeLimit: self::OVERVIEW_EDGES, app: (string) $app,
            );
            [, $retained] = self::retainPaths($target, array_intersect_key($outgoing, $edges), false);
            $keys = array_keys($incoming);
            $local = array_map(static fn (int $offset): int => $indices[$keys[$offset]], $local);
            $highlighted += array_fill_keys($local, true);
            $members = array_values(array_intersect_key($indices, $incoming + $retained));
            sort($local, SORT_NUMERIC);
            $scopes[] = ['app' => (string) $app, 'edges' => $members, 'highlighted' => $local];
        }
        $highlighted = array_keys($highlighted);
        sort($highlighted, SORT_NUMERIC);

        return [
            'slice' => $this->slice($name, array_keys($ids), $edges),
            'entries' => self::sortEntries(array_values($entries)),
            'highlighted' => $highlighted,
            'scopes' => $scopes,
            'truncated' => $truncated,
            'found' => true,
        ];
    }

    private static function retainPaths(int $target, array $rows, bool $reverse, ?array &$ids = null, ?array &$edges = null): array
    {
        $distance = [$target => 0];
        $retained = [];
        $clipped = false;
        foreach ($rows as $key => $edge) {
            [$method, $neighbor] = $reverse ? [$edge['src'], $edge['dst']] : [$edge['dst'], $edge['src']];

            if (!isset($distance[$neighbor]) || ($ids !== null && !self::appendEdges($ids, $edges, [$key => $edge], self::OVERVIEW_NODES, self::OVERVIEW_EDGES))) {
                $clipped = true;
                continue;
            }

            $distance[$method] ??= $distance[$neighbor] + 1;
            $retained[$key] = $edge;
        }

        return [$distance, $retained, $clipped];
    }

    private static function highlight(array $entries, array $incoming, array $edges, int $target, array $toTarget, int $depth): array
    {
        $fromEntry = self::distancesFromEntries($entries, $incoming, $target, $depth);
        $highlighted = [];
        $offset = 0;
        foreach ($edges as $key => $edge) {
            [$src, $dst] = [$edge['src'], $edge['dst']];

            if (isset($incoming[$key], $fromEntry[$src], $toTarget[$dst]) && $src !== $target && $src !== $dst
                && ($depth === -1 || $fromEntry[$src] + 1 + $toTarget[$dst] <= $depth)) {
                $highlighted[] = $offset;
            }
            ++$offset;
        }

        return $highlighted;
    }

    /** @return array<int, int> */
    private static function distancesFromEntries(array $entries, array $incoming, int $target, int $depth): array
    {
        $next = [];
        foreach ($incoming as $edge) {
            $next[$edge['src']][$edge['dst']] = true;
        }
        $seen = array_fill_keys(array_column($entries, 'id'), 0);
        $queue = new \SplQueue();
        foreach (array_keys($seen) as $id) {
            $queue->enqueue($id);
        }
        while (!$queue->isEmpty()) {
            $id = $queue->dequeue();

            if ($id === $target || ($depth !== -1 && $seen[$id] >= $depth)) {
                continue;
            }
            foreach ($next[$id] ?? [] as $dst => $_) {
                if (!isset($seen[$dst])) {
                    $seen[$dst] = $seen[$id] + 1;
                    $queue->enqueue($dst);
                }
            }
        }

        return $seen;
    }

    private static function appendEdges(array &$ids, array &$edges, array $rows, int $nodeLimit, int $edgeLimit): bool
    {
        $fits = true;
        foreach ($rows as $key => $row) {
            if (isset($edges[$key])) {
                continue;
            }
            $new = array_diff_key([$row['src'] => true, $row['dst'] => true], $ids);

            if (count($ids) + count($new) > $nodeLimit || count($edges) >= $edgeLimit) {
                $fits = false;
                continue;
            }

            $ids += $new;
            $edges[$key] = $row;
        }

        return $fits;
    }

    /**
     * @return array{array<int, int>, array<int, array>, bool, array<string, array>}
     */
    private function walk(
        int $target,
        int $depth,
        bool $reverse,
        ?int $stop = null,
        bool $collect = false,
        ?int $nodeLimit = null,
        int $edgeLimit = self::EDGE_LIMIT,
        ?string $app = null,
    ): array {
        $seen = [$target => 0];
        $frontier = [$target];
        $next = $edges = [];
        $truncated = false;
        $endpoint = $reverse ? 'src' : 'dst';
        $nodeLimit ??= $collect ? self::SLICE_LIMIT : self::WALK_LIMIT;

        if ($stop === $target) {
            return [$seen, $next, false, $edges];
        }

        for ($level = 0; $frontier !== []; ++$level) {
            $following = [];
            foreach (array_chunk($frontier, self::BATCH) as $batch) {
                foreach ($this->incident($batch, $reverse, $app ?? $this->app) as $edge) {
                    $id = $edge[$endpoint];

                    if ($level === $depth) {
                        if (!isset($seen[$id])) {
                            $truncated = true;
                            break 3;
                        }
                        continue;
                    }

                    if (!isset($seen[$id])) {
                        if (count($seen) === $nodeLimit) {
                            return [$seen, $next, true, $edges];
                        }
                        $seen[$id] = $level + 1;
                        $next[$id] = $edge;

                        if ($id === $stop) {
                            return [$seen, $next, false, $edges];
                        }
                        $following[] = $id;
                    }

                    if ($collect) {
                        $edges[self::edgeKey($edge)] ??= $edge;

                        if (count($edges) === $edgeLimit) {
                            return [$seen, $next, true, $edges];
                        }
                    }
                }
            }
            $frontier = $following;
        }

        return [$seen, $next, $truncated, $edges];
    }

    /** @param list<int> $ids */
    private function incident(array $ids, bool $reverse, string $app): iterable
    {
        [$from, $to] = $reverse ? ['dst', 'src'] : ['src', 'dst'];
        $params = ['app' => $app];
        $marks = [];
        foreach ($ids as $index => $id) {
            $params['m' . $index] = $id;
            $marks[] = ':m' . $index;
        }
        $marks = implode(',', $marks);
        $allowed = $this->allowed('next');
        $adjacency = "JOIN methods next ON next.id = e.$to JOIN methods current ON current.id = e.$from";
        $connected = "e.$from IN ($marks) AND $allowed AND (next.vendor = 0 OR current.vendor = 0)";
        $busCalls = $this->hasBusCalls ? "UNION ALL
             SELECT e.src, e.dst, e.file, e.line, 'static', 0, 'call', NULL, NULL, NULL
             FROM bus_calls e $adjacency WHERE e.app IN ('', :app) AND $connected" : '';
        $transport = $this->hasTransport ? 'e.transport' : 'NULL';
        $stmt = $this->db->prepare(
            "SELECT e.src AS src, e.dst AS dst, e.file AS file, e.line AS line, e.evidence, e.hits,
                    'call' AS kind, NULL AS route, NULL AS queue, NULL AS transport
             FROM calls e $adjacency
             WHERE $connected AND (e.evidence <> 'static' OR NOT EXISTS (
               SELECT 1 FROM excluded x WHERE x.app IN ('', :app) AND x.src = e.src AND x.dst = e.dst
               AND x.file = e.file AND x.line = e.line
             ))
             UNION ALL
             SELECT e.src, e.dst, e.file, e.line, 'static', 0, 'async', e.route, e.queue, $transport
             FROM async e $adjacency WHERE e.app IN ('', :app) AND $connected
             $busCalls
             ORDER BY src, dst, line, file, route",
        );
        $stmt->execute($params);
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            yield $row;
        }
    }

    private function method(int $id): array
    {
        $stmt = $this->db->prepare('SELECT m.* FROM methods m WHERE m.id = :id AND ' . $this->allowed('m'));
        $stmt->execute(['id' => $id, 'app' => $this->app]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($row === false) {
            throw new OutOfBoundsException('Метод отсутствует в выбранном графе.');
        }

        return $row;
    }

    /** @param list<int> $ids */
    private function slice(string $target, array $ids, array $rows): GraphSlice
    {
        $methods = [];
        foreach (array_chunk($ids, self::BATCH) as $batch) {
            $stmt = $this->db->prepare('SELECT * FROM methods WHERE id IN (' . self::placeholders($batch) . ')');
            $stmt->execute($batch);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $methods[$row['id']] = $row;
            }
        }
        return self::sliceFromRows($target, array_map(static fn (int $id): array => $methods[$id], $ids), $rows);
    }

    /** @param list<array> $methods Ordered method rows with numeric ids. */
    public static function sliceFromRows(string $target, array $methods, array $rows): GraphSlice
    {
        $nodes = [];
        $names = [];
        foreach ($methods as $row) {
            $names[$row['id']] = $row['name'];
            $split = explode('::', $row['name'], 2);
            $name = count($split) === 2 ? $split[1] : $split[0];
            $nodes[$row['name']] = new MethodInfo(
                $row['name'],
                count($split) === 2 ? $split[0] : null,
                $name,
                $row['file'],
                $row['line'],
                (bool) $row['infra'],
                vendor: (bool) $row['vendor'],
            );
        }
        $edges = [];
        foreach ($rows as $row) {
            $from = $names[$row['src']] ?? null;
            $to = $names[$row['dst']] ?? null;

            if ($from === null || $to === null) {
                throw new RuntimeException('A graph edge refers to an absent method.');
            }

            $edges[] = new GraphEdge(
                $from,
                $to,
                $row['route'] ?? $nodes[$to]->name,
                $row['file'],
                $row['line'],
                evidence: $row['evidence'],
                hits: $row['hits'],
                kind: $row['kind'],
                route: $row['route'],
                queue: $row['queue'],
                transport: $row['transport'] ?? null,
            );
        }

        return new GraphSlice($target, $nodes, $edges);
    }

    private function allowed(string $alias): string
    {
        return "(:app = '' OR NOT EXISTS (SELECT 1 FROM unavailable u WHERE u.app = :app AND u.method = $alias.id))"
            . ($this->vendor ? '' : " AND $alias.vendor = 0");
    }

    /** @param list<int> $ids */
    private static function placeholders(array $ids): string
    {
        return implode(',', array_fill(0, count($ids), '?'));
    }

    private static function edgeKey(array $edge): string
    {
        return serialize($edge);
    }
}
