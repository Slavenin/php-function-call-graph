<?php

declare(strict_types=1);

namespace PhpCallGraph\Support;

use PhpParser\Node;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\NullableType;
use PhpParser\Node\UnionType;

final class PhpName
{
    public static function typeToString(Node|string|null $type, ?string $self = null): ?string
    {
        if ($type instanceof NullableType) {
            return self::typeToString($type->type, $self);
        }

        if ($type instanceof UnionType) {
            foreach ($type->types as $inner) {
                $resolved = self::typeToString($inner, $self);
                if ($resolved !== null && !self::isBuiltin($resolved)) {
                    return $resolved;
                }
            }

            return self::typeToString($type->types[0] ?? null, $self);
        }

        if ($type instanceof Name) {
            $name = ltrim($type->toString(), '\\');

            return match (strtolower($name)) {
                'self', 'static' => $self,
                default => self::isBuiltin($name) ? strtolower($name) : $name,
            };
        }

        if ($type instanceof Identifier) {
            $name = $type->toString();

            return self::isBuiltin($name) ? strtolower($name) : $name;
        }

        return is_string($type) ? ltrim($type, '\\') : null;
    }

    public static function isBuiltin(string $name): bool
    {
        return in_array(strtolower($name), [
            'array',
            'bool',
            'callable',
            'false',
            'float',
            'int',
            'iterable',
            'mixed',
            'never',
            'null',
            'object',
            'self',
            'static',
            'string',
            'true',
            'void',
        ], true);
    }

    public static function methodId(string $className, string $method): string
    {
        return ltrim($className, '\\') . '::' . $method;
    }

    public static function functionId(string $functionName): string
    {
        return ltrim($functionName, '\\') . '()';
    }
}
