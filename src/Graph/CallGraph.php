<?php

declare(strict_types=1);

namespace PhpCallGraph\Graph;

use PhpCallGraph\Analysis\MethodInfo;

final class CallGraph
{
    /** @var array<string, MethodInfo> */
    public array $nodes = [];

    /** @var array<string, list<GraphEdge>> */
    public array $out = [];

    /** @var array<string, list<GraphEdge>> */
    public array $in = [];

    public function addNode(MethodInfo $method): void
    {
        $this->nodes[$method->id] = $method;
        $this->out[$method->id] ??= [];
        $this->in[$method->id] ??= [];
    }

    public function addEdge(GraphEdge $edge): void
    {
        $this->out[$edge->from] ??= [];
        $this->in[$edge->to] ??= [];
        $this->out[$edge->from][] = $edge;
        $this->in[$edge->to][] = $edge;
    }
}
