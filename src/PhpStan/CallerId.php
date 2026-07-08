<?php

declare(strict_types=1);

namespace PhpCallGraph\PhpStan;

use PHPStan\Analyser\Scope;

final class CallerId
{
    public static function fromScope(Scope $scope): ?string
    {
        $class = $scope->getClassReflection()?->getName();
        $function = $scope->getFunctionName();

        if ($class !== null && $function !== null) {
            return $class . '::' . $function;
        }

        if ($function !== null) {
            return ltrim($function, '\\') . '()';
        }

        return null;
    }
}
