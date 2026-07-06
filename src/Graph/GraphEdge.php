<?php

declare(strict_types=1);

namespace PhpCallGraph\Graph;

final readonly class GraphEdge
{
    public function __construct(
        public string $from,
        public string $to,
        public string $label,
        public string $file,
        public int $line,
        public bool $resolved = true,
        public ?string $visualFrom = null,
    ) {
    }
}
