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

    public static function around(CallGraph $graph, string $target, int $depth, bool $showInfrastructure, int $vendorDepth = 1): self
    {
        if (!isset($graph->nodes[$target])) {
            $target = self::findCaseInsensitive($graph, $target) ?? $target;
        }

        $nodeIds = [];
        $edges = [];

        if (!isset($graph->nodes[$target])) {
            return new self($target, [], []);
        }

        $nodeIds[$target] = true;
        self::walk($graph, $target, $depth, true, $showInfrastructure, $vendorDepth, $nodeIds, $edges);
        self::walk($graph, $target, $depth, false, $showInfrastructure, $vendorDepth, $nodeIds, $edges);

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
     * @param array<string, GraphEdge> $edges
     */
    private static function walk(
        CallGraph $graph,
        string $start,
        int $depth,
        bool $forward,
        bool $showInfrastructure,
        int $vendorDepth,
        array &$nodeIds,
        array &$edges,
    ): void {
        $queue = new \SplQueue();
        $startVendorDepth = (int) $graph->nodes[$start]->vendor;
        $queue->enqueue([$start, 0, $startVendorDepth]);
        $fewestVendorSteps = [$start => $startVendorDepth];

        while (!$queue->isEmpty()) {
            [$node, $level, $vendorSteps] = $queue->dequeue();

            if ($depth !== -1 && $level >= $depth) {
                continue;
            }

            $nextEdges = $forward ? ($graph->out[$node] ?? []) : ($graph->in[$node] ?? []);
            foreach ($nextEdges as $edge) {
                $next = $forward ? $edge->to : $edge->from;
                $nextInfo = $graph->nodes[$next] ?? null;

                if ($nextInfo === null) {
                    continue;
                }

                $nextVendorSteps = $nextInfo->vendor ? $vendorSteps + 1 : 0;

                if ($nextVendorSteps > $vendorDepth) {
                    continue;
                }

                $nodeIds[$next] = true;
                $edges[$edge->key()] ??= $edge;

                if ($nextInfo->infrastructure && !$nextInfo->vendor && !$showInfrastructure) {
                    continue;
                }

                if ($nextVendorSteps < ($fewestVendorSteps[$next] ?? PHP_INT_MAX)) {
                    $fewestVendorSteps[$next] = $nextVendorSteps;
                    $queue->enqueue([$next, $level + 1, $nextVendorSteps]);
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
