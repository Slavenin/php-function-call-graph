<?php

declare(strict_types=1);

namespace PhpCallGraph\Symfony;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;

final class MessengerDispatch
{
    private const ENVELOPE = 'Symfony\Component\Messenger\Envelope';
    private const DELAY = 'Symfony\Component\Messenger\Stamp\DelayStamp';

    /**
     * Keeps a message class or a safe stamp array for each known local. Branches
     * retain only facts that hold on every path. Other statements discard facts
     * for the variables they use, including arguments that could be references.
     *
     * @return array<int, array{message: array{type: string, exact: bool}|null, event: array{type: string, name: string}|null}>
     */
    public static function localDispatches(Stmt\ClassMethod $method, NodeFinder $finder): array
    {
        $body = $method->stmts ?? [];
        $locals = $messages = [];

        if ($finder->findFirstInstanceOf($body, Stmt\Goto_::class) !== null) {
            return [];
        }

        // Aliased variables have writes outside the tracked assignment.
        $aliases = $finder->find($body, static fn (Node $node): bool =>
            $node instanceof Expr\AssignRef || $node instanceof Stmt\Global_
            || $node instanceof Stmt\Static_ || $node instanceof Expr\Eval_
            || ($node instanceof Node\ClosureUse && $node->byRef));
        $blocked = [];
        foreach ($aliases as $alias) {
            if ($alias instanceof Expr\Eval_) {
                return [];
            }
            foreach ($finder->findInstanceOf($alias, Expr\Variable::class) as $variable) {
                if (!is_string($variable->name)) {
                    return [];
                }
                $blocked[$variable->name] = true;
            }
        }
        foreach ($method->params as $param) {
            $name = self::variable($param->var);

            if ($name !== null && $param->byRef) {
                $blocked[$name] = true;
            }

            if ($name !== null && !$param->variadic && $param->type instanceof Node\Name\FullyQualified) {
                $locals[$name] = ['type' => $param->type->toString(), 'exact' => false];
            }
        }
        self::walk($body, array_diff_key($locals, $blocked), $blocked, $finder, $messages);

        return $messages;
    }

    /** @return array{message: array{type: string, exact: bool}|null, event: array{type: string, name: string}|null} */
    public static function dispatch(Expr\MethodCall $call, array $locals = []): array
    {
        return ['message' => self::message($call, $locals), 'event' => self::event($call, $locals)];
    }

    /** @return array{type: string, exact: bool}|null */
    private static function message(Expr\MethodCall $call, array $locals): ?array
    {
        $args = self::arguments($call->getArgs());

        if ($args === null || (isset($args[1]) && !self::isStampArray($args[1], $locals))) {
            return null;
        }
        $message = $args[0];

        if (self::isNew($message, self::ENVELOPE)) {
            $envelope = self::arguments($message->getArgs());

            if ($envelope === null || (isset($envelope[1]) && !self::isStampArray($envelope[1], $locals))) {
                return null;
            }
            $message = $envelope[0];
        }
        $type = self::localValue($message, $locals);

        return is_array($type) && strcasecmp($type['type'], self::ENVELOPE) !== 0 ? $type : null;
    }

    /** @return array{type: string, name: string}|null */
    private static function event(Expr\MethodCall $call, array $locals): ?array
    {
        $args = self::arguments($call->getArgs(), ['event', 'eventName']);
        $value = $args === null ? null : self::localValue($args[0], $locals);

        if (!is_array($value) || !$value['exact']) {
            return null;
        }
        $type = $value['type'];
        $name = match (true) {
            !isset($args[1]), $args[1] instanceof Expr\ConstFetch && $args[1]->name->toLowerString() === 'null' => $type,
            $args[1] instanceof Node\Scalar\String_ => $args[1]->value,
            $args[1] instanceof Expr\ClassConstFetch && $args[1]->class instanceof Node\Name\FullyQualified
                && $args[1]->name instanceof Node\Identifier && $args[1]->name->toLowerString() === 'class' => $args[1]->class->toString(),
            default => '',
        };

        return $name === '' ? null : compact('type', 'name');
    }

    /** @param list<Stmt> $statements */
    private static function walk(array $statements, array $locals, array $blocked, NodeFinder $finder, array &$messages): array
    {
        foreach ($statements as $stmt) {
            if ($stmt instanceof Stmt\If_) {
                self::forgetUsedLocals($stmt->cond, $locals, $finder);
                $joined = self::walk($stmt->stmts, $locals, $blocked, $finder, $messages);
                foreach ($stmt->elseifs as $elseif) {
                    self::forgetUsedLocals($elseif->cond, $locals, $finder);
                    $branch = self::walk($elseif->stmts, $locals, $blocked, $finder, $messages);
                    $joined = self::join($joined, $branch);
                }
                $branch = self::walk($stmt->else?->stmts ?? [], $locals, $blocked, $finder, $messages);
                $locals = self::join($joined, $branch);
                continue;
            }

            if ($stmt instanceof Stmt\TryCatch) {
                self::walk($stmt->stmts, $locals, $blocked, $finder, $messages);
                foreach ($stmt->catches as $catch) {
                    self::walk($catch->stmts, [], $blocked, $finder, $messages);
                }
                self::walk($stmt->finally?->stmts ?? [], [], $blocked, $finder, $messages);
                self::forgetUsedLocals($stmt, $locals, $finder);
                continue;
            }
            $expr = $stmt instanceof Stmt\Expression || $stmt instanceof Stmt\Return_ ? $stmt->expr : null;
            $call = $expr instanceof Expr\Assign ? $expr->expr : $expr;

            if ($call instanceof Expr\MethodCall && $call->name instanceof Node\Identifier
                && strcasecmp($call->name->toString(), 'dispatch') === 0 && !$call->isFirstClassCallable()) {
                $messages[spl_object_id($call)] = self::dispatch($call, $locals);
            }

            if ($stmt instanceof Stmt\Expression && $expr instanceof Expr\Assign) {
                $target = self::variable($expr->var);
                $value = self::localValue($expr->expr, $locals);
                $array = $expr->var instanceof Expr\ArrayDimFetch && $expr->var->dim === null
                    ? self::variable($expr->var->var) : null;
                $keepsArray = $array !== null && ($locals[$array] ?? null) === true && self::isNew($expr->expr, self::DELAY);
                self::forgetUsedLocals($expr->expr, $locals, $finder);

                if ($target !== null) {
                    unset($locals[$target]);

                    if ($value !== null && !isset($blocked[$target])) {
                        $locals[$target] = $value;
                    }
                    continue;
                }

                if ($keepsArray && ($locals[$array] ?? null) === true) {
                    continue;
                }
            }
            self::forgetUsedLocals($stmt, $locals, $finder);
        }

        return $locals;
    }

    private static function join(array $left, array $right): array
    {
        return array_filter($left, static fn ($value, $name): bool => ($right[$name] ?? null) === $value, ARRAY_FILTER_USE_BOTH);
    }

    private static function forgetUsedLocals(Node $node, array &$locals, NodeFinder $finder): void
    {
        foreach ($finder->findInstanceOf($node, Expr\Variable::class) as $var) {
            if (!is_string($var->name)) {
                $locals = [];
                return;
            }
            unset($locals[$var->name]);
        }
    }

    private static function localValue(Expr $expr, array $locals): array|true|null
    {
        return match (true) {
            $expr instanceof Expr\New_ && $expr->class instanceof Node\Name\FullyQualified =>
                ['type' => $expr->class->toString(), 'exact' => true],
            $expr instanceof Expr\Array_ && self::isStampArray($expr, $locals) => true,
            ($name = self::variable($expr)) !== null => $locals[$name] ?? null,
            default => null,
        };
    }

    private static function isStampArray(Expr $value, array $locals): bool
    {
        if (!$value instanceof Expr\Array_) {
            return ($locals[self::variable($value) ?? ''] ?? null) === true;
        }
        foreach ($value->items as $item) {
            if ($item === null || $item->unpack || $item->byRef || $item->key !== null || !self::isNew($item->value, self::DELAY)) {
                return false;
            }
        }

        return true;
    }

    private static function isNew(Expr $expr, string $class): bool
    {
        return $expr instanceof Expr\New_ && $expr->class instanceof Node\Name\FullyQualified
            && strcasecmp($expr->class->toString(), $class) === 0 && !$expr->isFirstClassCallable();
    }

    private static function variable(Expr $expr): ?string
    {
        return $expr instanceof Expr\Variable && is_string($expr->name) ? $expr->name : null;
    }

    /** @return non-empty-list<Expr>|null */
    private static function arguments(array $args, array $names = ['message', 'stamps']): ?array
    {
        if ($args === [] || count($args) > 2) {
            return null;
        }
        $values = [];
        $named = false;
        foreach ($args as $arg) {
            if (!$arg instanceof Node\Arg || $arg->unpack || $arg->byRef) {
                return null;
            }
            $position = match ($arg->name?->toString()) {
                null => $named ? null : count($values),
                $names[0] => 0,
                $names[1] => 1,
                default => null,
            };

            if ($position === null || isset($values[$position])) {
                return null;
            }
            $named = $named || $arg->name !== null;
            $values[$position] = $arg->value;
        }
        ksort($values);

        return isset($values[0]) ? $values : null;
    }
}
