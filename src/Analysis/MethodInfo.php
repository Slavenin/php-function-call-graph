<?php

declare(strict_types=1);

namespace PhpCallGraph\Analysis;

final class MethodInfo
{
    /** @var CallSite[] */
    public array $calls = [];

    public function __construct(
        public readonly string $id,
        public readonly ?string $className,
        public readonly string $name,
        public readonly string $file,
        public readonly int $line,
        public readonly bool $infrastructure = false,
        public readonly ?string $returnType = null,
    ) {
    }
}
