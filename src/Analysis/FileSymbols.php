<?php

declare(strict_types=1);

namespace PhpCallGraph\Analysis;

use PhpCallGraph\Symfony\ServiceLookup;
use PhpParser\Node;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt;
use PhpParser\NodeVisitor\NameResolver;

final class FileSymbols extends NameResolver
{
    private const NAME = '[a-z_\x80-\xff][a-z0-9_\x80-\xff]*(?:\\\\[a-z_\x80-\xff][a-z0-9_\x80-\xff]*)*';

    /** @var array<string, list<string>> */
    private array $declarations = [];
    /** @var array<string, true> */
    private array $references = [];

    public function enterNode(Node $node): null
    {
        parent::enterNode($node);

        if ($node instanceof Stmt\ClassLike && $node->namespacedName !== null) {
            $this->classDeclarations($node);
        } elseif ($node instanceof Stmt\Function_) {
            $name = $node->namespacedName->toString();
            $this->declarations[self::referenceKey($name)][] = $name . '::function';
        } elseif ($node instanceof Stmt\Const_) {
            foreach ($node->consts as $constant) {
                $name = $constant->namespacedName->toString();
                $this->declarations[self::referenceKey($name)][] = $name . '::constant';
            }
        } elseif ($node instanceof Name) {
            $this->reference($node->toString());
            $localName = $node->getAttribute('namespacedName');

            if ($localName instanceof Name) {
                // Unqualified functions and constants may bind in the current namespace or globally.
                $this->reference($localName->toString());
            }
        } elseif ($node instanceof String_ && preg_match('~\A\\\\?(' . self::NAME . ')(?:::[a-z_][a-z0-9_]*)?\z~i', $node->value, $match)) {
            $this->reference($match[1]);
        }

        $service = self::serviceReference($node);

        if ($service !== null) {
            $this->references[$service] = true;
        }

        $doc = $node->getDocComment();
        $tags = $doc === null ? false : strpbrk($doc->getText(), '@');

        if ($tags !== false && preg_match_all('~(?<![a-z0-9_@$])\\\\?' . self::NAME . '~i', $tags, $matches)) {
            foreach ($matches[0] as $name) {
                $this->reference(str_starts_with($name, '\\')
                    ? substr($name, 1)
                    : $this->getNameContext()->getResolvedClassName(new Name($name))->toString());
            }
        }

        return null;
    }

    /** @return list<string> */
    public function declarations(): array
    {
        $declarations = [];
        foreach ($this->declarations as $owner => $members) {
            sort($members, SORT_STRING);
            $declarations[] = $owner . '::' . hash('xxh128', implode("\0", $members));
        }
        sort($declarations, SORT_STRING);

        return $declarations;
    }

    public function references(): string
    {
        return implode("\n", array_keys($this->references));
    }

    public static function referenceKey(string $name): string
    {
        return hash('xxh64', strtolower($name));
    }

    public static function serviceReference(Node $node): ?string
    {
        if (!$node instanceof MethodCall || !$node->name instanceof Identifier || ($id = ServiceLookup::literalId($node->var)) === null) {
            return null;
        }

        return ServiceLookup::referenceKey($id);
    }

    private function reference(string $name): void
    {
        $this->references[self::referenceKey($name)] = true;
    }

    private function classDeclarations(Stmt\ClassLike $node): void
    {
        $name = $node->namespacedName->toString();
        $owner = self::referenceKey($name);
        $this->declarations[$owner][] = $name . '::' . $node->getType();

        foreach ($node->stmts as $member) {
            if ($member instanceof Stmt\ClassMethod) {
                $name = $member->name->toString();
                $this->declarations[$owner][] = 'method:' . $name;

                if (strcasecmp($name, '__construct') === 0) {
                    foreach ($member->params as $param) {
                        if ($param->isPromoted() && $param->var instanceof Node\Expr\Variable && is_string($param->var->name)) {
                            $this->declarations[$owner][] = 'property:' . $param->var->name;
                        }
                    }
                }
            } elseif ($member instanceof Stmt\EnumCase) {
                $this->declarations[$owner][] = 'enum-case:' . $member->name;
            } elseif ($member instanceof Stmt\ClassConst || $member instanceof Stmt\Property) {
                foreach ($member instanceof Stmt\ClassConst ? $member->consts : $member->props as $declaration) {
                    $this->declarations[$owner][] = $member->getType() . ':' . $declaration->name;
                }
            }
        }
    }
}
