<?php

declare(strict_types=1);

namespace PhpCallGraph\Analysis;

final class ClassInfo
{
    /** @var array<string, string> */
    public array $properties = [];

    /** @var array<string, MethodInfo> */
    public array $methods = [];

    /** @var list<string> */
    public array $interfaces = [];

    public function __construct(
        public readonly string $name,
        public readonly string $file,
        public readonly int $line,
        public readonly ?string $parent = null,
        public readonly bool $abstractContract = false,
    ) {
    }
}
