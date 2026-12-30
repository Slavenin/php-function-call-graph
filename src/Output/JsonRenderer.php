<?php

declare(strict_types=1);

namespace PhpCallGraph\Output;

use PhpCallGraph\Graph\GraphSlice;

final class JsonRenderer
{
    public function render(GraphSlice $slice): string
    {
        return json_encode($this->toArray($slice), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG
            | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR) . "\n";
    }

    public function toArray(GraphSlice $slice): array
    {
        return [
            'target' => $slice->target,
            'nodes' => array_map(static fn ($node): array => [
                'id' => $node->id,
                'label' => $node->id,
                'file' => $node->file,
                'line' => $node->line,
                'infrastructure' => $node->infrastructure,
                'vendor' => $node->vendor,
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
                'evidence' => $edge->evidence,
                'hits' => $edge->hits,
                'kind' => $edge->kind,
                'route' => $edge->route,
                'queue' => $edge->queue,
            ] + ($edge->transport === null ? [] : ['transport' => $edge->transport]), $slice->edges),
        ];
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
