<?php

declare(strict_types=1);

namespace PhpCallGraph\PhpStan;

final class CallStorage
{
    /** @var CallRecord[] */
    private static array $calls = [];

    public static function reset(): void
    {
        self::$calls = [];
    }

    public static function add(CallRecord $record): void
    {
        self::$calls[] = $record;
    }

    /** @return CallRecord[] */
    public static function all(): array
    {
        return self::$calls;
    }
}
