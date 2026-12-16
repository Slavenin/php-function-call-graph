<?php

declare(strict_types=1);

namespace PhpCallGraph\Symfony;

use PhpParser\Node;
use PhpParser\Node\Expr;

final class ServiceLookup
{
    public static function literalId(Expr $receiver): ?string
    {
        if (!$receiver instanceof Expr\MethodCall || !$receiver->name instanceof Node\Identifier
            || strcasecmp($receiver->name->toString(), 'get') !== 0
        ) {
            return null;
        }

        $argument = $receiver->args[0] ?? null;

        return $argument instanceof Node\Arg && !$argument->unpack && $argument->name === null
            && $argument->value instanceof Node\Scalar\String_ ? $argument->value->value : null;
    }

    public static function referenceKey(string $id): string
    {
        return 'service:' . hash('xxh128', $id);
    }
}
