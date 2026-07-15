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
        // Non-polymorphic dispatch (static:: / self:: / parent:: / new). Such
        // calls resolve to one concrete target and must NOT fan out to sibling
        // implementors the way virtual instance calls do.
        public bool $static = false,
        // Call-site argument shape, used to narrow a virtual call's fan-out to
        // implementors whose signature accepts these arguments. $argCount is
        // null when the arguments can't be matched positionally (spread/named/
        // first-class-callable), which disables the narrowing for this call.
        public ?int $argCount = null,
        // Per-position candidate class names of each argument (empty list at a
        // position means a scalar/unknown value that can't discriminate).
        /** @var list<list<string>> */
        public array $argTypes = [],
    ) {
    }
}
