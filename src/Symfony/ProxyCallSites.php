<?php

declare(strict_types=1);

namespace PhpCallGraph\Symfony;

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
    /**
     * @param array<string, list<array<int|string, string>>> $definitions
     * @return list<array{string, int, string, string, ?string}>|null
     */
    public static function read(string $file, array $definitions, int &$ambiguous): ?array
    {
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
        $sites = [];
        foreach ($finder->findInstanceOf($nodes, Stmt\Class_::class) as $class) {
            $name = ($class->namespacedName ?? null)?->toString() ?? '';
            if (!isset($definitions[$name])) {
                continue;
            }
            $bindings = self::properties($class, $definitions[$name], $finder, $ambiguous);
            if ($bindings === []) {
                continue;
            }
            foreach ($class->getMethods() as $method) {
                $countByLocation = [];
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
                    if ($property === null || !isset($bindings[$property]) || !$call->name instanceof Node\Identifier || $call->isFirstClassCallable()) {
                        continue;
                    }
                    $identifier = $call->name->toString();
                    $line = $call->getStartLine();
                    if ($countByLocation[$line . ':' . strtolower($identifier)] !== 1) {
                        ++$ambiguous;
                        continue;
                    }
                    $sites[] = [PhpName::methodId($name, $method->name->toString()), $line, $identifier, $bindings[$property], self::dispatchedMessage($call)];
                }
            }
        }

        return $sites;
    }

    private static function dispatchedMessage(Expr\MethodCall $call): ?string
    {
        if (strcasecmp($call->name->toString(), 'dispatch') !== 0) {
            return null;
        }
        $args = $call->getArgs();
        $message = $args[0]->value ?? null;

        if (count($args) !== 1 || $args[0]->unpack || !$message instanceof Expr\New_) {
            return null;
        }

        if ($message->class instanceof Node\Name && $message->class->toString() === 'Symfony\Component\Messenger\Envelope') {
            $args = $message->getArgs();
            $stamps = $args[1]->value ?? null;

            if (count($args) > 2 || !isset($args[0]) || $args[0]->unpack ||
                ($stamps !== null && (!$stamps instanceof Expr\Array_ || $stamps->items !== []))) {
                return null;
            }
            $message = $args[0]->value;
        }

        // shortcut: dynamic messages and explicit stamps need type/stamp evidence at dispatch.
        return $message instanceof Expr\New_ && $message->class instanceof Node\Name\FullyQualified
            ? $message->class->toString()
            : null;
    }

    /**
     * @param list<array<int|string, string>> $definitions
     * @return array<string, string>
     */
    private static function properties(Stmt\Class_ $class, array $definitions, NodeFinder $finder, int &$ambiguous): array
    {
        $constructor = $class->getMethod('__construct');
        if ($constructor === null) {
            return [];
        }
        $params = [];
        $bindings = [];
        $initialAssignments = [];
        foreach ($constructor->params as $position => $param) {
            if (!$param->var instanceof Expr\Variable || !is_string($param->var->name)) {
                continue;
            }
            $name = $param->var->name;
            $prefixes = [];
            foreach ($definitions as $definition) {
                $prefixes[$definition[$position] ?? $definition['$' . $name] ?? ''] = true;
            }
            if (count($prefixes) > 1) {
                ++$ambiguous;
            } elseif (!isset($prefixes[''])) {
                $params[$name] = array_key_first($prefixes);
                if ($param->isPromoted()) {
                    $bindings[$name] = $params[$name];
                }
            }
        }
        if ($params === []) {
            return [];
        }

        // A reassigned constructor parameter cannot prove what was stored in a property.
        foreach ($finder->find($constructor->stmts ?? [], self::isAssignment(...)) as $assignment) {
            if ($assignment->var instanceof Expr\Variable && is_string($assignment->var->name)) {
                unset($params[$assignment->var->name]);
            }
        }
        foreach ($constructor->stmts ?? [] as $stmt) {
            if (!$stmt instanceof Stmt\Expression || !$stmt->expr instanceof Expr\Assign) {
                continue;
            }
            $assignment = $stmt->expr;
            $property = self::property($assignment->var);
            $source = $assignment->expr;
            if ($property !== null && $source instanceof Expr\Variable && is_string($source->name) && isset($params[$source->name])) {
                if (!isset($bindings[$property])) {
                    $bindings[$property] = $params[$source->name];
                    $initialAssignments[$property] = $assignment;
                }
            }
        }
        foreach ($finder->find($class->stmts, self::isAssignment(...)) as $assignment) {
            $property = self::property($assignment->var);
            if ($property !== null && $assignment !== ($initialAssignments[$property] ?? null)) {
                unset($bindings[$property]);
            }
        }

        return $bindings;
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
