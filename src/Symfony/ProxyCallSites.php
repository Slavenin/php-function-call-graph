<?php

declare(strict_types=1);

namespace PhpCallGraph\Symfony;

use PhpCallGraph\Analysis\ProjectIndex;
use PhpCallGraph\Support\PhpName;
use PhpParser\Error;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;

final class ProxyCallSites
{
    private const VERSION = 4;

    /**
     * @param array<string, list<array<int|string, string>>> $definitions
     * @return list<array{string, int, string, string, array{type: string, exact: bool}|null, string|true|null, array{type: string, name: string}|null}>|null
     */
    public static function read(ProjectIndex $index, string $file, array $definitions, int &$ambiguous): ?array
    {
        $stored = $index->proxyFacts[$file] ?? null;
        $facts = is_string($stored) ? json_decode($stored, true) : $stored;

        if (($facts === null && (!array_key_exists($file, $index->proxyFacts) || $stored !== null))
            || (is_array($facts) && ($facts['version'] ?? null) !== self::VERSION && self::needsRefresh($facts, $definitions))) {
            $facts = self::load($index, $file);
        }

        if ($facts === null) {
            return null;
        }
        $index->proxyFacts[$file] = $facts;
        $sites = [];
        foreach ($facts['classes'] ?? $facts as [$name, $parameters, $properties, $calls]) {
            if (!isset($definitions[$name])) {
                continue;
            }

            $bindings = [];
            foreach ($parameters as $position => $parameter) {
                $targets = [];
                foreach ($definitions[$name] as $definition) {
                    $targets[$definition[$position] ?? $definition['$' . $parameter] ?? ''] = true;
                }

                if (count($targets) > 1) {
                    ++$ambiguous;
                } elseif (!isset($targets['']) && $targets !== []) {
                    $bindings[$parameter] = array_key_first($targets);
                }
            }

            foreach ($calls as $call) {
                [$caller, $line, $identifier, $property, $message, $conflict] = $call;
                [$parameter, $promoted] = $properties[$property];

                if (!isset($bindings[$parameter]) || ($promoted && isset($bindings[$property]))) {
                    continue;
                }

                if ($conflict) {
                    ++$ambiguous;
                    continue;
                }

                $sites[] = [$caller, $line, $identifier, $bindings[$parameter], $message, $call[6] ?? null, $call[7] ?? null];
            }
        }

        return $sites;
    }

    /** @param list<array> $facts */
    public static function compact(array $facts): string|array
    {
        $payload = ['version' => self::VERSION, 'classes' => $facts];
        $encoded = json_encode($payload);

        return $encoded === false ? $payload : $encoded;
    }

    private static function needsRefresh(array $facts, array $definitions): bool
    {
        foreach ($facts['classes'] ?? $facts as [$class, , , $calls]) {
            if (!isset($definitions[$class])) {
                continue;
            }
            foreach ($calls as [, , $identifier]) {
                if (in_array(strtolower($identifier), ['dispatch', 'publish'], true)) {
                    return true;
                }
            }
        }

        return false;
    }

    /** @return array{version: int, classes: list<array>}|null */
    private static function load(ProjectIndex $index, string $file): ?array
    {
        $index->proxyFacts[$file] = null;
        $source = @file_get_contents($file);

        if ($source === false) {
            return null;
        }

        try {
            $parser = (new ParserFactory())->createForHostVersion();
            $traverser = new NodeTraverser(new NameResolver());
            $nodes = $traverser->traverse($parser->parse($source) ?? []);
        } catch (Error) {
            return null;
        }

        $finder = new NodeFinder();
        $facts = [];
        foreach ($finder->findInstanceOf($nodes, Stmt\Class_::class) as $class) {
            $name = ($class->namespacedName ?? null)?->toString() ?? '';

            if ($name !== '' && ($record = self::inspect($class, $name, $finder)) !== null) {
                $facts[] = $record;
            }
        }
        $stored = $index->proxyFacts[$file] = self::compact($facts);

        if (is_string($stored)) {
            $index->fileCache?->putProxyFacts($file, sha1($source), $stored);
        }

        return ['version' => self::VERSION, 'classes' => $facts];
    }

    /** @return array{string, array<int, string>, array<string, array{string, bool}>, list<array>}|null */
    public static function inspect(Stmt\Class_ $class, string $name, NodeFinder $finder): ?array
    {
        $constructor = $class->getMethod('__construct');

        if ($constructor === null || $constructor->params === []) {
            return null;
        }

        [$parameters, $properties] = self::constructorBindings($class, $constructor, $finder);
        $sites = [];
        foreach ($properties === [] ? [] : $class->getMethods() as $method) {
            $countByLocation = [];
            $localDispatches = null;
            $namedCalls = $finder->find($method->stmts ?? [], static fn (Node $node): bool =>
                $node instanceof Expr\MethodCall || $node instanceof Expr\NullsafeMethodCall || $node instanceof Expr\StaticCall);
            foreach ($namedCalls as $call) {
                if ($call->name instanceof Node\Identifier) {
                    $key = $call->getStartLine() . ':' . strtolower($call->name->toString());
                    $countByLocation[$key] = ($countByLocation[$key] ?? 0) + 1;
                }
            }
            foreach ($namedCalls as $call) {
                if (!$call instanceof Expr\MethodCall) {
                    continue;
                }

                $property = self::property($call->var);

                if ($property === null || !isset($properties[$property]) || !$call->name instanceof Node\Identifier || $call->isFirstClassCallable()) {
                    continue;
                }
                $identifier = $call->name->toString();
                $line = $call->getStartLine();
                $conflict = $countByLocation[$line . ':' . strtolower($identifier)] !== 1;
                $dispatch = null;

                if (!$conflict && strcasecmp($identifier, 'dispatch') === 0) {
                    $localDispatches ??= MessengerDispatch::localDispatches($method, $finder);
                    $dispatch = $localDispatches[spl_object_id($call)] ?? MessengerDispatch::dispatch($call);
                }
                $sites[] = [
                    PhpName::methodId($name, $method->name->toString()), $line, $identifier, $property,
                    $dispatch['message'] ?? null, $conflict,
                    !$conflict && strcasecmp($identifier, 'publish') === 0 ? self::routingKey($call) : null,
                    $dispatch['event'] ?? null,
                ];
            }
        }

        return [$name, $parameters, $properties, $sites];
    }

    /** A literal routing key, the producer default (true), or an unknown value (null). */
    private static function routingKey(Expr\MethodCall $call): string|true|null
    {
        $key = null;
        foreach ($call->getArgs() as $position => $arg) {
            if ($arg->unpack) {
                return null;
            }

            if ($arg->name?->toString() === 'routingKey' || ($arg->name === null && $position === 1)) {
                $key = $arg->value;
            }
        }

        return match (true) {
            $key === null, $key instanceof Expr\ConstFetch && $key->name->toLowerString() === 'null' => true,
            $key instanceof Node\Scalar\String_ => $key->value,
            default => null,
        };
    }

    /** @return array{array<int, string>, array<string, array{string, bool}>} */
    private static function constructorBindings(Stmt\Class_ $class, Stmt\ClassMethod $constructor, NodeFinder $finder): array
    {
        $params = [];
        $promoted = [];
        foreach ($constructor->params as $position => $param) {
            if (!$param->var instanceof Expr\Variable || !is_string($param->var->name)) {
                continue;
            }
            $params[$position] = $name = $param->var->name;

            if ($param->isPromoted()) {
                $promoted[$name] = true;
            }
        }
        $sources = array_fill_keys($params, true);

        // A reassigned constructor parameter cannot prove what was stored in a property.
        foreach ($finder->find($constructor->stmts ?? [], self::isAssignment(...)) as $assignment) {
            if ($assignment->var instanceof Expr\Variable && is_string($assignment->var->name)) {
                unset($sources[$assignment->var->name]);
            }
        }
        $writes = [];
        foreach ($finder->find($class->stmts, self::isAssignment(...)) as $assignment) {
            $property = self::property($assignment->var);

            if ($property !== null) {
                $writes[$property] = array_key_exists($property, $writes) ? null : $assignment;
            }
        }
        $properties = [];
        foreach ($promoted as $property => $_) {
            if (!array_key_exists($property, $writes)) {
                $properties[$property] = [$property, false];
            }
        }
        foreach ($constructor->stmts ?? [] as $stmt) {
            if (!$stmt instanceof Stmt\Expression || !$stmt->expr instanceof Expr\Assign) {
                continue;
            }
            $assignment = $stmt->expr;
            $property = self::property($assignment->var);
            $value = $assignment->expr;

            if ($property !== null && ($writes[$property] ?? null) === $assignment
                && $value instanceof Expr\Variable && is_string($value->name) && isset($sources[$value->name])) {
                // A wired promoted value followed by a write does not establish a stable binding.
                $properties[$property] = [$value->name, isset($promoted[$property])];
            }
        }

        return [$params, $properties];
    }

    private static function isAssignment(Node $node): bool
    {
        return $node instanceof Expr\Assign || $node instanceof Expr\AssignRef || $node instanceof Expr\AssignOp;
    }

    private static function property(Expr $expr): ?string
    {
        if (!$expr instanceof Expr\PropertyFetch || !$expr->var instanceof Expr\Variable || $expr->var->name !== 'this') {
            return null;
        }

        return $expr->name instanceof Node\Identifier ? $expr->name->toString() : null;
    }
}
