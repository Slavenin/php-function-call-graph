<?php

declare(strict_types=1);

namespace PhpCallGraph\PhpStan;

use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PhpParser\Node;
use PhpParser\Node\Expr\FuncCall;

/** @implements Rule<FuncCall> */
final class FunctionCallRule implements Rule
{
    public function getNodeType(): string
    {
        return FuncCall::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        if (!$node instanceof FuncCall || !$node->name instanceof Node\Name) {
            return [];
        }

        $caller = CallerId::fromScope($scope);
        if ($caller === null) {
            return [];
        }

        $function = ltrim($scope->resolveName($node->name), '\\');
        CallStorage::add(new CallRecord($caller, $function, '', $function . '()', $scope->getFile(), $node->getStartLine()));

        return [];
    }
}
