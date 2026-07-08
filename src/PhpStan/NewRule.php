<?php

declare(strict_types=1);

namespace PhpCallGraph\PhpStan;

use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PhpParser\Node;
use PhpParser\Node\Expr\New_;

/** @implements Rule<New_> */
final class NewRule implements Rule
{
    public function getNodeType(): string
    {
        return New_::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        if (!$node instanceof New_ || !$node->class instanceof Node\Name) {
            return [];
        }

        $caller = CallerId::fromScope($scope);
        if ($caller === null) {
            return [];
        }

        $class = $scope->resolveName($node->class);
        CallStorage::add(new CallRecord($caller, $class, '__construct', 'new ' . $class, $scope->getFile(), $node->getStartLine(), static: true));

        return [];
    }
}
