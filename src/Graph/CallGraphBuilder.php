<?php

declare(strict_types=1);

namespace PhpCallGraph\Graph;

use PhpCallGraph\Analysis\ProjectIndex;

final class CallGraphBuilder
{
    public function build(ProjectIndex $index): CallGraph
    {
        $graph = new CallGraph();

        foreach ($index->methods as $method) {
            $graph->addNode($method);
        }

        foreach ($index->methods as $method) {
            foreach ($method->calls as $call) {
                if (!isset($graph->nodes[$call->callee])) {
                    continue;
                }

                $graph->addEdge(new GraphEdge(
                    $call->caller,
                    $call->callee,
                    $call->label,
                    $call->file,
                    $call->line,
                    $call->resolved,
                    $call->visualFrom,
                ));
            }
        }

        return $graph;
    }
}
