<?php

declare(strict_types=1);

namespace PhpCallGraph\Output;

use PhpCallGraph\Graph\GraphSlice;

final class JsonRenderer
{
    public function render(GraphSlice $slice): string
    {
        return json_encode([
            'target' => $slice->target,
            'nodes' => array_map(static fn ($node): array => [
                'id' => $node->id,
                'label' => $node->id,
                'file' => $node->file,
                'line' => $node->line,
                'infrastructure' => $node->infrastructure,
                'returnType' => $node->returnType,
            ], array_values($slice->nodes)),
            'edges' => array_map(static fn ($edge): array => [
                'from' => $edge->from,
                'visualFrom' => $edge->visualFrom,
                'to' => $edge->to,
                'label' => $edge->label,
                'direction' => self::direction($edge->from, $edge->to, $slice->target),
                'file' => $edge->file,
                'line' => $edge->line,
                'resolved' => $edge->resolved,
            ], $slice->edges),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
    }

    private static function direction(string $from, string $to, string $target): string
    {
        if ($to === $target) {
            return 'incoming';
        }

        if ($from === $target) {
            return 'outgoing';
        }

        return 'internal';
    }
}
