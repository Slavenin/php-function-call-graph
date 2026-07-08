<?php

declare(strict_types=1);

namespace PhpCallGraph\PhpStan;

final readonly class CallRecord
{
    public function __construct(
        public string $caller,
        public string $calleeClass,
        public string $calleeMethod,
        public string $label,
        public string $file,
        public int $line,
        public ?string $visualFromClass = null,
        public ?string $visualFromMethod = null,
    ) {
    }
}
