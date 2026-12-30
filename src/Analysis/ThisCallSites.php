<?php

declare(strict_types=1);

namespace PhpCallGraph\Analysis;

use PhpCallGraph\Cache\MetadataCache;
use PhpCallGraph\Support\PhpName;
use PhpParser\Error;
use PhpParser\Node\Expr;
use PhpParser\Node\Identifier;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\Parser;

final class ThisCallSites
{
    /** @var array<string, array<string, array{private: bool, virtual: bool, calls: array<string, bool>}>> */
    private array $files = [];

    /** @param array<string, array{hash: string}> $state */
    public function __construct(
        private readonly Parser $parser,
        private readonly MetadataCache $cache,
        private readonly array $state,
    ) {
    }

    public function isPrivate(MethodInfo $method): bool
    {
        $this->load($method->file);

        return $this->files[$method->file][$method->id]['private'] ?? false;
    }

    public function canOverride(MethodInfo $method): bool
    {
        $this->load($method->file);

        return $this->files[$method->file][$method->id]['virtual'] ?? false;
    }

    public function usesThis(MethodInfo $caller, string $method, int $line): bool
    {
        $this->load($caller->file);

        return $this->files[$caller->file][$caller->id]['calls'][$line . ':' . strtolower($method)] ?? false;
    }

    private function load(string $file): void
    {
        if (isset($this->files[$file])) {
            return;
        }
        $hash = $this->state[$file]['hash'] ?? '';
        $this->files[$file] = $hash === '' ? $this->scan($file)
            : $this->cache->remember('this-call-sites-v1', $file, $hash, fn (): array => $this->scan($file, $hash));
    }

    /** @return array<string, array{private: bool, virtual: bool, calls: array<string, bool>}> */
    private function scan(string $file, string $expectedHash = ''): array
    {
        $source = @file_get_contents($file);

        if ($expectedHash !== '' && ($source === false || sha1($source) !== $expectedHash)) {
            throw new \RuntimeException('PHP source changed while resolving calls: ' . $file);
        }

        if ($source === false) {
            return [];
        }

        try {
            $nodes = $this->parser->parse($source) ?? [];
            $nodes = (new NodeTraverser(new NameResolver()))->traverse($nodes);
        } catch (Error) {
            return [];
        }

        $finder = new NodeFinder();
        $methods = [];
        foreach ($finder->findInstanceOf($nodes, Stmt\Class_::class) as $class) {
            if ($class->namespacedName === null) {
                continue;
            }

            foreach ($class->getMethods() as $method) {
                $calls = [];
                foreach ($finder->find($method->stmts ?? [], static fn ($node): bool => $node instanceof Expr\MethodCall || $node instanceof Expr\NullsafeMethodCall) as $node) {
                    if (!$node->name instanceof Identifier) {
                        continue;
                    }
                    $key = $node->getStartLine() . ':' . strtolower($node->name->toString());
                    $isThis = $node->var instanceof Expr\Variable && $node->var->name === 'this';
                    // A cached PHPStan record has a line but no column.
                    $calls[$key] = ($calls[$key] ?? true) && $isThis;
                }
                $id = PhpName::methodId($class->namespacedName->toString(), $method->name->toString());
                $methods[$id] = [
                    'private' => $method->isPrivate(),
                    'virtual' => !$class->isFinal() && !$method->isPrivate() && !$method->isFinal() && !$method->isStatic(),
                    'calls' => $calls,
                ];
            }
        }

        return $methods;
    }
}
