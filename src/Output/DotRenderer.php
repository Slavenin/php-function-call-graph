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
            $location = $edge->file === '' ? '' : basename($edge->file) . ':' . $edge->line . ' ';
            $label = $location . ($edge->kind === 'async' ? 'async: ' . $edge->route : $edge->evidence);
            if ($edge->queue !== null) {
                $label .= ' (queue: ' . $edge->queue . ')';
            }

            if ($edge->transport !== null) {
                $label .= ' (transport: ' . $edge->transport . ')';
            }
            if ($edge->hits > 0) {
                $label .= ' (' . $edge->hits . ')';
            }
            $lines[] = sprintf(
                '  "%s" -> "%s" [label="%s"%s];',
                $this->escape($edge->from),
                $this->escape($edge->to),
                $this->escape($label),
                $edge->kind === 'async' ? ', style=dashed' : '',
            );
        }

        $lines[] = "}";

        return implode("\n", $lines) . "\n";
    }

    private function escape(string $value): string
    {
        return str_replace(['\\', '"', "\r", "\n"], ['\\\\', '\\"', '\\r', '\\n'], $value);
    }
}
