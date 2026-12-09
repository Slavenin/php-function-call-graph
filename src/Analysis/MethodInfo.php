<?php

declare(strict_types=1);

namespace PhpCallGraph\Analysis;

final class MethodInfo
{
    /** @var CallSite[] */
    public array $calls = [];

    /**
     * Parameter types by position (FQCN, or null for a builtin/untyped param),
     * plus arity bounds. Used to narrow a virtual call's fan-out to the
     * implementor(s) whose signature actually accepts the arguments passed at
     * the call site — see {@see ProjectIndex::signatureAccepts}.
     *
     * @var list<string|null>
     */
    public array $paramTypes = [];

    public int $minArgs = 0;

    public bool $variadic = false;

    public function __construct(
        public readonly string $id,
        public readonly ?string $className,
        public readonly string $name,
        public readonly string $file,
        public readonly int $line,
        public readonly bool $infrastructure = false,
        public readonly ?string $returnType = null,
        public readonly bool $abstract = false,
        public readonly bool $vendor = false,
    ) {
    }
}
