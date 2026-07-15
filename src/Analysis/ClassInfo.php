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

    /**
     * Full transitive ancestry (parent classes + implemented interfaces, at any
     * depth) as reported by PHPStan, which — unlike the php-parser declaration
     * pass — sees vendor types. Lets {@see ProjectIndex::resolveImplementorMethods}
     * link an interface call to a concrete project implementor even when the
     * `implements` clause lives on an un-indexed vendor base class.
     *
     * @var list<string>
     */
    public array $ancestors = [];

    public function __construct(
        public readonly string $name,
        public readonly string $file,
        public readonly int $line,
        public readonly ?string $parent = null,
        public readonly bool $abstractContract = false,
    ) {
    }
}
