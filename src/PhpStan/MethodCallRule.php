<?php

declare(strict_types=1);

namespace PhpCallGraph\PhpStan;

use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Type\ObjectType;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\StaticCall;

/** @implements Rule<MethodCall> */
final class MethodCallRule implements Rule
{
    /**
     * @param array<string, array<string, string>> $propertyTypesByClass
     * @param array<string, string> $services
     */
    public function __construct(
        private readonly array $propertyTypesByClass = [],
        private readonly array $services = [],
    ) {
    }

    public function getNodeType(): string
    {
        return MethodCall::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        if (!$node instanceof MethodCall || !$node->name instanceof Node\Identifier) {
            return [];
        }

        $caller = CallerId::fromScope($scope);
        if ($caller === null) {
            return [];
        }

        $method = $node->name->toString();
        [$visualFromClass, $visualFromMethod] = $this->visualPredecessor($node->var, $scope);
        [$argCount, $argTypes] = $this->arguments($node->args, $scope);

        $classes = TypeClassNames::get($scope->getType($node->var));
        if ($classes === []) {
            $fallback = $this->propertyTypeFromConstructor($node->var, $scope)
                ?? $this->serviceType($node->var, $scope);
            if ($fallback !== null) {
                $classes[] = $fallback;
            }
        }

        foreach ($classes as $class) {
            CallStorage::add(new CallRecord(
                $caller,
                $class,
                $method,
                $method,
                $scope->getFile(),
                $node->getStartLine(),
                $visualFromClass,
                $visualFromMethod,
                argCount: $argCount,
                argTypes: $argTypes,
            ));
        }

        return [];
    }

    private function serviceType(Expr $receiver, Scope $scope): ?string
    {
        if ($this->services === [] || !$receiver instanceof MethodCall
            || !$receiver->name instanceof Node\Identifier || strcasecmp($receiver->name->toString(), 'get') !== 0
        ) {
            return null;
        }

        $argument = $receiver->args[0] ?? null;
        if (!$argument instanceof Node\Arg || $argument->unpack || $argument->name !== null
            || !$argument->value instanceof Node\Scalar\String_
        ) {
            return null;
        }

        $class = $this->services[$argument->value->value] ?? null;
        $container = new ObjectType('Symfony\Component\DependencyInjection\ContainerInterface');

        return $class !== null && $container->isSuperTypeOf($scope->getType($receiver->var))->yes() ? $class : null;
    }

    /**
     * PHPStan can legitimately expose an untyped property as mixed even when
     * it is assigned from a typed constructor parameter. ProjectIndexer has
     * already collected that local, unambiguous assignment; use it only for
     * `$this->property` as a fallback when PHPStan cannot provide a type.
     */
    private function propertyTypeFromConstructor(Expr $receiver, Scope $scope): ?string
    {
        if (!$receiver instanceof Expr\PropertyFetch || !$receiver->name instanceof Node\Identifier) {
            return null;
        }

        if (!$receiver->var instanceof Expr\Variable || $receiver->var->name !== 'this') {
            return null;
        }

        $class = $scope->getClassReflection()?->getName();
        if ($class === null) {
            return null;
        }

        return $this->propertyTypesByClass[$class][$receiver->name->toString()] ?? null;
    }

    /**
     * Positional argument shape for signature-based fan-out narrowing. Bails out
     * (returns a null count) on spread, named, or first-class-callable argument
     * lists, where positions can't be matched to parameters reliably.
     *
     * @param array<Node\Arg|Node\VariadicPlaceholder> $args
     * @return array{0: int|null, 1: list<list<string>>}
     */
    private function arguments(array $args, Scope $scope): array
    {
        $types = [];
        foreach ($args as $arg) {
            if (!$arg instanceof Node\Arg || $arg->unpack || $arg->name !== null) {
                return [null, []];
            }

            $types[] = TypeClassNames::get($scope->getType($arg->value));
        }

        return [count($args), $types];
    }

    /**
     * When the receiver of this call is itself a call (a fluent chain such as
     * a()->b()->c()), the visual predecessor of this call is that inner call,
     * so the chain renders linearly instead of every hop forking off a single
     * root node. The lexical caller (real graph edge) is left untouched.
     *
     * @return array{0: string|null, 1: string|null} [visualFromClass, visualFromMethod]
     */
    private function visualPredecessor(Expr $receiver, Scope $scope): array
    {
        if ($receiver instanceof New_ && $receiver->class instanceof Node\Name) {
            return [$scope->resolveName($receiver->class), '__construct'];
        }

        if ($receiver instanceof MethodCall && $receiver->name instanceof Node\Identifier) {
            $classes = TypeClassNames::get($scope->getType($receiver->var));

            return [$classes[0] ?? null, $receiver->name->toString()];
        }

        if ($receiver instanceof StaticCall && $receiver->name instanceof Node\Identifier && $receiver->class instanceof Node\Name) {
            return [$scope->resolveName($receiver->class), $receiver->name->toString()];
        }

        return [null, null];
    }
}
