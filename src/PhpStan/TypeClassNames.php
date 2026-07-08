<?php

declare(strict_types=1);

namespace PhpCallGraph\PhpStan;

use PHPStan\Type\IntersectionType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeWithClassName;
use PHPStan\Type\UnionType;

final class TypeClassNames
{
    /** @return list<string> */
    public static function get(Type $type): array
    {
        if ($type instanceof TypeWithClassName) {
            return [$type->getClassName()];
        }

        if ($type instanceof UnionType || $type instanceof IntersectionType) {
            $classes = [];
            foreach ($type->getTypes() as $inner) {
                foreach (self::get($inner) as $class) {
                    $classes[$class] = true;
                }
            }

            return array_keys($classes);
        }

        $objectClassNames = method_exists($type, 'getObjectClassNames') ? $type->getObjectClassNames() : [];
        if ($objectClassNames !== []) {
            return array_values(array_unique($objectClassNames));
        }

        return [];
    }
}
