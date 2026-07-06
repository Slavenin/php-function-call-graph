<?php

declare(strict_types=1);

namespace PhpCallGraph\Analysis;

use PhpCallGraph\Support\PhpName;
use PhpParser\Comment\Doc;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;

final class MethodScope
{
    /** @var array<string, string> */
    private array $variables = [];

    /** @var array<string, string> */
    private array $properties = [];

    /** @var array<string, string> */
    private array $variableConstructors = [];

    /** @param array<string, string> $aliases */
    public function __construct(public readonly ?string $className, private readonly array $aliases = [])
    {
        if ($className !== null) {
            $this->variables['this'] = $className;
        }
    }

    /** @param array<string, string> $aliases */
    public static function fromMethod(string $className, Stmt\ClassMethod $method, ProjectIndex $index, array $aliases = []): self
    {
        $scope = new self($className, $aliases);
        $scope->properties = $index->classes[$className]->properties ?? [];

        foreach ($method->params as $param) {
            if (!$param->var instanceof Expr\Variable || !is_string($param->var->name)) {
                continue;
            }

            $type = PhpName::typeToString($param->type, $className);
            if ($type !== null && !PhpName::isBuiltin($type)) {
                $scope->variables[$param->var->name] = $type;
            }
        }

        $scope->learnDocBlock($method->getDocComment());

        return $scope;
    }

    public function learnAssignment(Expr\Assign $assign, ProjectIndex $index): void
    {
        if ($assign->var instanceof Expr\PropertyFetch) {
            $property = $assign->var->name instanceof Node\Identifier ? $assign->var->name->toString() : null;
            $target = $assign->var->var instanceof Expr\Variable && $assign->var->var->name === 'this'
                ? $this->className
                : null;
            $type = $this->typeFromExpression($assign->expr, $index);
            if ($property !== null && $target === $this->className && $type !== null && !PhpName::isBuiltin($type)) {
                $this->properties[$property] = $type;
            }

            return;
        }

        if (!$assign->var instanceof Expr\Variable || !is_string($assign->var->name)) {
            return;
        }

        $type = $this->typeFromExpression($assign->expr, $index);
        if ($type !== null && !PhpName::isBuiltin($type)) {
            $this->variables[$assign->var->name] = $type;
        }

        if ($assign->expr instanceof Expr\New_ && $type !== null) {
            $constructor = $index->resolveMethod($type, '__construct');
            if ($constructor !== null) {
                $this->variableConstructors[$assign->var->name] = $constructor;
            }
        }
    }

    public function learnInstanceof(Expr\Instanceof_ $instanceof): void
    {
        if (!$instanceof->expr instanceof Expr\Variable || !is_string($instanceof->expr->name) || !$instanceof->class instanceof Node\Name) {
            return;
        }

        $type = PhpName::typeToString($instanceof->class, $this->className);
        if ($type !== null && !PhpName::isBuiltin($type)) {
            $this->variables[$instanceof->expr->name] = $type;
        }
    }

    public function learnInlineVarDoc(?Doc $doc): void
    {
        if ($doc === null) {
            return;
        }

        if (!preg_match_all('/@var\s+([\\\\\w]+)\s+\$(\w+)/', $doc->getText(), $matches, PREG_SET_ORDER)) {
            return;
        }

        foreach ($matches as $match) {
            $type = $this->resolveDocType($match[1]);
            if (!PhpName::isBuiltin($type)) {
                $this->variables[$match[2]] = $type;
            }
        }
    }

    public function typeOf(Expr $expr, ProjectIndex $index): ?string
    {
        if ($expr instanceof Expr\New_) {
            return $expr->class instanceof Node\Name ? PhpName::typeToString($expr->class, $this->className) : null;
        }

        if ($expr instanceof Expr\Variable && is_string($expr->name)) {
            return $this->variables[$expr->name] ?? null;
        }

        if ($expr instanceof Expr\PropertyFetch) {
            $targetType = $this->typeOf($expr->var, $index);
            $property = $expr->name instanceof Node\Identifier ? $expr->name->toString() : null;
            if ($targetType === null || $property === null) {
                return null;
            }

            if ($targetType === $this->className) {
                return $this->properties[$property] ?? $index->resolvePropertyType($targetType, $property);
            }

            return $index->resolvePropertyType($targetType, $property);
        }

        if ($expr instanceof Expr\MethodCall) {
            $receiver = $this->typeOf($expr->var, $index);
            $method = $expr->name instanceof Node\Identifier ? $expr->name->toString() : null;
            if ($method === 'get') {
                $serviceType = $this->typeFromContainerGet($expr, $index);
                if ($serviceType !== null) {
                    return $serviceType;
                }
            }

            if ($receiver === null || $method === null) {
                return null;
            }

            $methodId = $index->resolveMethod($receiver, $method);
            $methodInfo = $methodId !== null ? $index->methods[$methodId] ?? null : null;
            if ($methodInfo !== null && $methodInfo->returnType !== null && !PhpName::isBuiltin($methodInfo->returnType)) {
                return $methodInfo->returnType;
            }
        }

        return null;
    }

    public function visualCallerFor(Expr $expr, ProjectIndex $index): ?string
    {
        if ($expr instanceof Expr\Variable && is_string($expr->name)) {
            return $this->variableConstructors[$expr->name] ?? null;
        }

        if ($expr instanceof Expr\New_ && $expr->class instanceof Node\Name) {
            $type = PhpName::typeToString($expr->class, $this->className);

            return $type !== null ? $index->resolveMethod($type, '__construct') : null;
        }

        return null;
    }

    private function typeFromExpression(Expr $expr, ProjectIndex $index): ?string
    {
        if ($expr instanceof Expr\New_) {
            return $expr->class instanceof Node\Name ? PhpName::typeToString($expr->class, $this->className) : null;
        }

        if ($expr instanceof Expr\Variable && is_string($expr->name)) {
            return $this->variables[$expr->name] ?? null;
        }

        if ($expr instanceof Expr\MethodCall) {
            return $this->typeOf($expr, $index);
        }

        return null;
    }

    private function typeFromContainerGet(Expr\MethodCall $call, ProjectIndex $index): ?string
    {
        $arg = $call->args[0]->value ?? null;
        if ($arg instanceof Node\Scalar\String_) {
            return $index->services[$arg->value] ?? (str_contains($arg->value, '\\') ? ltrim($arg->value, '\\') : null);
        }

        if ($arg instanceof Expr\ClassConstFetch && $arg->class instanceof Node\Name) {
            return PhpName::typeToString($arg->class, $this->className);
        }

        return null;
    }

    private function learnDocBlock(?Doc $doc): void
    {
        if ($doc === null) {
            return;
        }

        if (!preg_match_all('/@param\s+([\\\\\w]+)\s+\$(\w+)/', $doc->getText(), $matches, PREG_SET_ORDER)) {
            return;
        }

        foreach ($matches as $match) {
            $type = $this->resolveDocType($match[1]);
            if (!PhpName::isBuiltin($type)) {
                $this->variables[$match[2]] = $type;
            }
        }
    }

    private function resolveDocType(string $type): string
    {
        $type = ltrim($type, '\\');
        if (str_contains($type, '\\')) {
            return $type;
        }

        return $this->aliases[$type] ?? $type;
    }
}
