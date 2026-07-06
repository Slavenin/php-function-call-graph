<?php

declare(strict_types=1);

namespace PhpCallGraph\Output;

use PhpCallGraph\Graph\GraphSlice;

final class DotRenderer
{
    public function render(GraphSlice $slice): string
    {
        $lines = ["digraph call_graph {", "  rankdir=LR;", "  node [shape=box, fontname=\"Arial\"];"];

        foreach ($slice->nodes as $node) {
            $color = $node->id === $slice->target ? '#d97706' : ($node->infrastructure ? '#94a3b8' : '#2563eb');
            $lines[] = sprintf('  "%s" [label="%s", color="%s"];', $this->escape($node->id), $this->escape($node->id), $color);
        }

        foreach ($slice->edges as $edge) {
            $lines[] = sprintf(
                '  "%s" -> "%s" [label="%s:%d"];',
                $this->escape($edge->from),
                $this->escape($edge->to),
                $this->escape(basename($edge->file)),
                $edge->line,
            );
        }

        $lines[] = "}";

        return implode("\n", $lines) . "\n";
    }

    private function escape(string $value): string
    {
        return str_replace(['\\', '"'], ['\\\\', '\\"'], $value);
    }
}
