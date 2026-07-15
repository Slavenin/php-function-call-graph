<?php

declare(strict_types=1);

namespace PhpCallGraph\PhpStan;

/**
 * Collects, during the PHPStan pass, each analyzed class's full transitive
 * ancestry (parents + interfaces, including vendor types). Mirrors
 * {@see CallStorage}: {@see ClassAncestryRule} pushes into it while
 * {@see PhpStanCallCollector} drains it.
 */
final class AncestryStorage
{
    /** @var array<string, list<string>> */
    private static array $ancestry = [];

    public static function reset(): void
    {
        self::$ancestry = [];
    }

    /** @param list<string> $ancestors */
    public static function add(string $class, array $ancestors): void
    {
        self::$ancestry[$class] = $ancestors;
    }

    /** @return array<string, list<string>> */
    public static function all(): array
    {
        return self::$ancestry;
    }
}
