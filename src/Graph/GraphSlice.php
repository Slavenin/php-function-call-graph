<?php

declare(strict_types=1);

namespace PhpCallGraph\Graph;

use PhpCallGraph\Analysis\MethodInfo;

final class GraphSlice
{
    /**
     * @param array<string, MethodInfo> $nodes
     * @param list<GraphEdge> $edges
     */
    public function __construct(
        public readonly string $target,
        public readonly array $nodes,
        public readonly array $edges,
    ) {
    }

    public static function around(CallGraph $graph, string $target, int $depth, bool $showInfrastructure): self
    {
        if (!isset($graph->nodes[$target])) {
            $target = self::findCaseInsensitive($graph, $target) ?? $target;
        }

        $nodeIds = [];
        $edgeKeys = [];
        $edges = [];

        if (!isset($graph->nodes[$target])) {
            return new self($target, [], []);
        }

        $nodeIds[$target] = true;
        self::walk($graph, $target, $depth, true, $showInfrastructure, $nodeIds, $edgeKeys, $edges);
        self::walk($graph, $target, $depth, false, $showInfrastructure, $nodeIds, $edgeKeys, $edges);

        $nodes = [];
        foreach (array_keys($nodeIds) as $nodeId) {
            if (isset($graph->nodes[$nodeId])) {
                $nodes[$nodeId] = $graph->nodes[$nodeId];
            }
        }

        return new self($target, $nodes, array_values($edges));
    }

    /**
     * @param array<string, true> $nodeIds
     * @param array<string, true> $edgeKeys
     * @param array<string, GraphEdge> $edges
     */
    private static function walk(
        CallGraph $graph,
        string $start,
        int $depth,
        bool $forward,
        bool $showInfrastructure,
        array &$nodeIds,
        array &$edgeKeys,
        array &$edges,
    ): void {
        $queue = new \SplQueue();
        $queue->enqueue([$start, 0]);
        $visited = [$start => true];

        while (!$queue->isEmpty()) {
            [$node, $level] = $queue->dequeue();
            if ($level >= $depth) {
                continue;
            }

            $nextEdges = $forward ? ($graph->out[$node] ?? []) : ($graph->in[$node] ?? []);
            foreach ($nextEdges as $edge) {
                $next = $forward ? $edge->to : $edge->from;
                $nextInfo = $graph->nodes[$next] ?? null;
                if ($nextInfo === null) {
                    continue;
                }

                $nodeIds[$next] = true;
                $key = $edge->from . "\0" . $edge->to . "\0" . $edge->line;
                if (!isset($edgeKeys[$key])) {
                    $edgeKeys[$key] = true;
                    $edges[$key] = $edge;
                }

                if ($nextInfo->infrastructure && !$showInfrastructure) {
                    continue;
                }

                if (!isset($visited[$next])) {
                    $visited[$next] = true;
                    $queue->enqueue([$next, $level + 1]);
                }
            }
        }
    }

    private static function findCaseInsensitive(CallGraph $graph, string $target): ?string
    {
        $targetLower = strtolower($target);
        foreach ($graph->nodes as $id => $_) {
            if (strtolower($id) === $targetLower) {
                return $id;
            }
        }

        return null;
    }
}
