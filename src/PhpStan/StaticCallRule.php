<?php

declare(strict_types=1);

namespace PhpCallGraph\PhpStan;

use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PhpParser\Node;
use PhpParser\Node\Expr\StaticCall;

/** @implements Rule<StaticCall> */
final class StaticCallRule implements Rule
{
    public function getNodeType(): string
    {
        return StaticCall::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        if (!$node instanceof StaticCall || !$node->name instanceof Node\Identifier || !$node->class instanceof Node\Name) {
            return [];
        }

        $caller = CallerId::fromScope($scope);
        if ($caller === null) {
            return [];
        }

        $class = $scope->resolveName($node->class);
        $method = $node->name->toString();
        CallStorage::add(new CallRecord($caller, $class, $method, $class . '::' . $method, $scope->getFile(), $node->getStartLine(), static: true));

        return [];
    }
}
