<?php

declare(strict_types=1);

namespace PhpCallGraph\Analysis;

final readonly class CallSite
{
    public function __construct(
        public string $caller,
        public string $callee,
        public string $label,
        public string $file,
        public int $line,
        public bool $resolved = true,
        public ?string $visualFrom = null,
    ) {
    }
}
