<?php

declare(strict_types=1);

namespace PhpCallGraph\Analysis;

use PhpCallGraph\Support\PhpName;
use PhpParser\Error;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;
use Symfony\Component\Finder\Finder;

final class ProjectIndexer
{
    /**
     * @param array<string, string> $containerMap
     * @param null|callable(string, array<string, mixed>): void $progress
     */
    public function index(string $projectRoot, bool $includeVendor, array $containerMap, ?callable $progress = null, bool $includeTests = false): ProjectIndex
    {
        $index = new ProjectIndex($containerMap);
        $parser = (new ParserFactory())->createForHostVersion();
        $progress?->__invoke('message', ['message' => 'Discovering PHP files']);
        $files = $this->phpFiles($projectRoot, $includeVendor, $includeTests);
        $progress?->__invoke('message', ['message' => sprintf('Discovered %d PHP files', count($files))]);

        $progress?->__invoke('start', ['phase' => 'Pass 1/2: declarations', 'total' => count($files)]);
        foreach ($files as $file) {
            $stmts = $this->parseFile($parser, $file);
            if ($stmts === null) {
                $progress?->__invoke('advance', ['file' => $file]);
                continue;
            }

            $this->collectDeclarations($index, $stmts, $file, $projectRoot);
            unset($stmts);
            $progress?->__invoke('advance', ['file' => $file]);
        }
        $progress?->__invoke('finish', ['phase' => 'Pass 1/2: declarations']);

        $progress?->__invoke('start', ['phase' => 'Pass 2/2: calls', 'total' => count($files)]);
        foreach ($files as $file) {
            $stmts = $this->parseFile($parser, $file);
            if ($stmts === null) {
                $progress?->__invoke('advance', ['file' => $file]);
                continue;
            }

            $this->collectCalls($index, $stmts, $file);
            unset($stmts);
            $progress?->__invoke('advance', ['file' => $file]);
        }
        $progress?->__invoke('finish', ['phase' => 'Pass 2/2: calls']);

        return $index;
    }

    /** @return list<string> */
    private function phpFiles(string $projectRoot, bool $includeVendor, bool $includeTests): array
    {
        $finder = Finder::create()
            ->files()
            ->name('*.php')
            ->ignoreDotFiles(true)
            ->ignoreVCS(true)
            ->in($projectRoot);

        if (!$includeVendor) {
            $finder->exclude(['vendor']);
        }

        $finder
            ->exclude(['node_modules'])
            ->notPath('#(^|/)var/cache/#')
            ->notPath('#(^|/)var/log/#');

        if (!$includeTests) {
            $finder
                ->notPath('#(^|/)(tests?|Tests?)(/|$)#')
                ->notPath('#(^|/)spec(/|$)#')
                ->notPath('#(^|/)features(/|$)#');
        }

        $files = [];
        foreach ($finder as $file) {
            $files[] = $file->getRealPath() ?: $file->getPathname();
        }

        sort($files);

        return $files;
    }

    /**
     * @param object $parser
     * @return list<Stmt>|null
     */
    private function parseFile(object $parser, string $file): ?array
    {
        try {
            $stmts = $parser->parse((string) file_get_contents($file));
            if ($stmts === null) {
                return null;
            }

            $traverser = new NodeTraverser();
            $traverser->addVisitor(new NameResolver(null, [
                'preserveOriginalNames' => true,
                'replaceNodes' => true,
            ]));

            return $traverser->traverse($stmts);
        } catch (Error) {
            return null;
        }
    }

    /** @param list<Stmt> $stmts */
    private function collectDeclarations(ProjectIndex $index, array $stmts, string $file, string $projectRoot): void
    {
        $finder = new NodeFinder();
        foreach ($this->namespaceBlocks($stmts) as [$namespace, $blockStmts, $aliases]) {
        foreach ($finder->findInstanceOf($blockStmts, Stmt\ClassLike::class) as $classNode) {
            if (!$classNode instanceof Stmt\Class_ && !$classNode instanceof Stmt\Interface_ && !$classNode instanceof Stmt\Trait_) {
                continue;
            }

            $className = $this->namespacedName($classNode, $namespace);
            if ($className === null) {
                continue;
            }

            $parent = $classNode instanceof Stmt\Class_ && $classNode->extends instanceof Name
                ? ltrim($classNode->extends->toString(), '\\')
                : null;
            $classInfo = new ClassInfo(
                $className,
                $file,
                $classNode->getStartLine(),
                $parent,
                $classNode instanceof Stmt\Interface_ || $classNode instanceof Stmt\Trait_ || ($classNode instanceof Stmt\Class_ && $classNode->isAbstract()),
            );
            if ($classNode instanceof Stmt\Class_) {
                foreach ($classNode->implements as $interface) {
                    $classInfo->interfaces[] = ltrim($interface->toString(), '\\');
                }
            }
            $index->addClass($classInfo);

            foreach ($classNode->stmts as $member) {
                if ($member instanceof Stmt\Property) {
                    $type = PhpName::typeToString($member->type, $className) ?? $this->docVarType($member->getDocComment()?->getText(), $className, $aliases);
                    if ($type === null || PhpName::isBuiltin($type)) {
                        continue;
                    }

                    foreach ($member->props as $prop) {
                        $classInfo->properties[$prop->name->toString()] = $type;
                    }
                }

                if ($member instanceof Stmt\ClassMethod) {
                    if (strtolower($member->name->toString()) === '__construct') {
                        $this->collectConstructorProperties($classInfo, $member, $className);
                    }

                    $methodName = $member->name->toString();
                    $index->addMethod(new MethodInfo(
                        PhpName::methodId($className, $methodName),
                        $className,
                        $methodName,
                        $file,
                        $member->getStartLine(),
                        $this->isInfrastructure($className, $file, $projectRoot),
                        PhpName::typeToString($member->returnType, $className),
                    ));
                }
            }
        }

        foreach ($finder->findInstanceOf($blockStmts, Stmt\Function_::class) as $functionNode) {
            $functionName = $this->namespacedName($functionNode, $namespace);
            if ($functionName === null) {
                continue;
            }

            $index->addMethod(new MethodInfo(
                PhpName::functionId($functionName),
                null,
                $functionName,
                $file,
                $functionNode->getStartLine(),
                $this->isInfrastructure($functionName, $file, $projectRoot),
                PhpName::typeToString($functionNode->returnType),
            ));
        }
        }
    }

    /** @param list<Stmt> $stmts */
    private function collectCalls(ProjectIndex $index, array $stmts, string $file): void
    {
        $finder = new NodeFinder();
        foreach ($this->namespaceBlocks($stmts) as [$namespace, $blockStmts, $aliases]) {
        foreach ($finder->findInstanceOf($blockStmts, Stmt\ClassLike::class) as $classNode) {
            if (!$classNode instanceof Stmt\Class_ && !$classNode instanceof Stmt\Interface_ && !$classNode instanceof Stmt\Trait_) {
                continue;
            }

            $className = $this->namespacedName($classNode, $namespace);
            if ($className === null) {
                continue;
            }

            foreach ($classNode->stmts as $member) {
                if (!$member instanceof Stmt\ClassMethod) {
                    continue;
                }

                $callerId = PhpName::methodId($className, $member->name->toString());
                $method = $index->methods[$callerId] ?? null;
                if ($method === null) {
                    continue;
                }

                $scope = MethodScope::fromMethod($className, $member, $index, $aliases);
                foreach ($this->findCalls($index, $scope, $member->stmts ?? [], $file, $callerId) as $call) {
                    $method->calls[] = $call;
                }
            }
        }

        foreach ($finder->findInstanceOf($blockStmts, Stmt\Function_::class) as $functionNode) {
            $functionName = $this->namespacedName($functionNode, $namespace);
            if ($functionName === null) {
                continue;
            }

            $callerId = PhpName::functionId($functionName);
            $method = $index->methods[$callerId] ?? null;
            if ($method === null) {
                continue;
            }

            $scope = new MethodScope(null, $aliases);
            foreach ($this->findCalls($index, $scope, $functionNode->stmts, $file, $callerId) as $call) {
                $method->calls[] = $call;
            }
        }
        }
    }

    /**
     * @param list<Stmt> $stmts
     * @return list<CallSite>
     */
    private function findCalls(ProjectIndex $index, MethodScope $scope, array $stmts, string $file, string $callerId): array
    {
        $calls = [];
        $nodes = (new NodeFinder())->find($stmts, static fn (Node $node): bool => $node instanceof Expr || $node instanceof Stmt\Expression);

        foreach ($nodes as $node) {
            $scope->learnInlineVarDoc($node->getDocComment());

            if ($node instanceof Stmt\Expression) {
                continue;
            }

            if ($node instanceof Expr\Assign) {
                $scope->learnAssignment($node, $index);
                continue;
            }

            if ($node instanceof Expr\Instanceof_) {
                $scope->learnInstanceof($node);
                continue;
            }

            if ($node instanceof Expr\New_) {
                $className = $this->classNameFromExpr($node->class);
                if ($className !== null && isset($index->classes[$className])) {
                    $ctor = $index->resolveMethod($className, '__construct');
                    if ($ctor !== null) {
                        $calls[] = new CallSite($callerId, $ctor, 'new ' . $className, $file, $node->getStartLine());
                    }
                }
                continue;
            }

            if ($node instanceof Expr\StaticCall) {
                $className = $this->classNameFromExpr($node->class, $scope->className);
                $methodName = $this->methodNameFromExpr($node->name);
                if ($className !== null && $methodName !== null) {
                    $callees = $index->resolveMethods($className, $methodName) ?: [PhpName::methodId($className, $methodName)];
                    foreach ($callees as $callee) {
                        $calls[] = new CallSite($callerId, $callee, $className . '::' . $methodName, $file, $node->getStartLine(), isset($index->methods[$callee]));
                    }
                }
                continue;
            }

            if ($node instanceof Expr\MethodCall) {
                $methodName = $this->methodNameFromExpr($node->name);
                $className = $methodName !== null ? $scope->typeOf($node->var, $index) : null;
                if ($className !== null && $methodName !== null) {
                    $callees = $index->resolveMethods($className, $methodName) ?: [PhpName::methodId($className, $methodName)];
                    $visualFrom = $scope->visualCallerFor($node->var, $index);
                    foreach ($callees as $callee) {
                        $calls[] = new CallSite($callerId, $callee, $methodName, $file, $node->getStartLine(), isset($index->methods[$callee]), $visualFrom);
                    }
                }
                continue;
            }

            if ($node instanceof Expr\FuncCall && $node->name instanceof Name) {
                $functionName = ltrim($node->name->toString(), '\\');
                $callee = PhpName::functionId($functionName);
                $calls[] = new CallSite($callerId, $callee, $functionName . '()', $file, $node->getStartLine(), isset($index->methods[$callee]));
            }
        }

        return $calls;
    }

    /**
     * @param list<Stmt> $stmts
     * @return list<array{0: string, 1: list<Stmt>, 2: array<string, string>}>
     */
    private function namespaceBlocks(array $stmts): array
    {
        $blocks = [];
        $global = [];

        foreach ($stmts as $stmt) {
            if ($stmt instanceof Stmt\Namespace_) {
                $blocks[] = [
                    $stmt->name instanceof Name ? ltrim($stmt->name->toString(), '\\') : '',
                    $stmt->stmts,
                    $this->aliases($stmt->stmts),
                ];
                continue;
            }

            $global[] = $stmt;
        }

        if ($global !== []) {
            array_unshift($blocks, ['', $global, $this->aliases($global)]);
        }

        return $blocks;
    }

    /**
     * @param list<Stmt> $stmts
     * @return array<string, string>
     */
    private function aliases(array $stmts): array
    {
        $aliases = [];
        foreach ($stmts as $stmt) {
            if ($stmt instanceof Stmt\Use_) {
                foreach ($stmt->uses as $use) {
                    $name = ltrim($use->name->toString(), '\\');
                    $alias = $use->alias?->toString() ?? substr($name, (int) strrpos('\\' . $name, '\\'));
                    $aliases[$alias] = $name;
                }
                continue;
            }

            if ($stmt instanceof Stmt\GroupUse) {
                $prefix = ltrim($stmt->prefix->toString(), '\\');
                foreach ($stmt->uses as $use) {
                    $suffix = ltrim($use->name->toString(), '\\');
                    $name = $prefix . '\\' . $suffix;
                    $alias = $use->alias?->toString() ?? substr($suffix, (int) strrpos('\\' . $suffix, '\\'));
                    $aliases[$alias] = $name;
                }
            }
        }

        return $aliases;
    }

    private function namespacedName(Node $node, string $namespace = ''): ?string
    {
        $name = $node->getAttribute('namespacedName');
        if ($name instanceof Name) {
            return ltrim($name->toString(), '\\');
        }

        if (!property_exists($node, 'name') || !$node->name instanceof Node\Identifier) {
            return null;
        }

        $shortName = $node->name->toString();

        return $namespace === '' ? $shortName : $namespace . '\\' . $shortName;
    }

    private function classNameFromExpr(Node|string $node, ?string $self = null): ?string
    {
        if ($node instanceof Name) {
            return PhpName::typeToString($node, $self);
        }

        return is_string($node) ? ltrim($node, '\\') : null;
    }

    private function methodNameFromExpr(Node|string $node): ?string
    {
        if ($node instanceof Node\Identifier) {
            return $node->toString();
        }

        return is_string($node) ? $node : null;
    }

    private function collectConstructorProperties(ClassInfo $classInfo, Stmt\ClassMethod $constructor, string $className): void
    {
        $params = [];
        foreach ($constructor->params as $param) {
            if (!$param->var instanceof Expr\Variable || !is_string($param->var->name)) {
                continue;
            }

            $type = PhpName::typeToString($param->type, $className);
            if ($type === null || PhpName::isBuiltin($type)) {
                continue;
            }

            $params[$param->var->name] = $type;
            if ($param->flags !== 0) {
                $classInfo->properties[$param->var->name] = $type;
            }
        }

        $nodes = (new NodeFinder())->findInstanceOf($constructor->stmts ?? [], Expr\Assign::class);
        foreach ($nodes as $assign) {
            if (!$assign->var instanceof Expr\PropertyFetch) {
                continue;
            }

            $receiver = $assign->var->var;
            $property = $assign->var->name;
            if (!$receiver instanceof Expr\Variable || $receiver->name !== 'this' || !$property instanceof Node\Identifier) {
                continue;
            }

            $type = null;
            if ($assign->expr instanceof Expr\Variable && is_string($assign->expr->name)) {
                $type = $params[$assign->expr->name] ?? null;
            }

            if ($assign->expr instanceof Expr\New_ && $assign->expr->class instanceof Name) {
                $type = PhpName::typeToString($assign->expr->class, $className);
            }

            if ($type !== null && !PhpName::isBuiltin($type)) {
                $classInfo->properties[$property->toString()] = $type;
            }
        }
    }

    /** @param array<string, string> $aliases */
    private function docVarType(?string $doc, string $self, array $aliases): ?string
    {
        if ($doc === null || !preg_match('/@var\s+([\\\\\w]+)/', $doc, $match)) {
            return null;
        }

        $type = ltrim($match[1], '\\');
        if (!str_contains($type, '\\')) {
            $type = $aliases[$type] ?? $type;
        }

        return PhpName::typeToString($type, $self);
    }

    private function isInfrastructure(string $name, string $file, string $projectRoot): bool
    {
        $relative = str_starts_with($file, $projectRoot) ? substr($file, strlen($projectRoot) + 1) : $file;
        if (str_starts_with($relative, 'vendor/')) {
            return true;
        }

        return str_starts_with($name, 'Symfony\\')
            || str_starts_with($name, 'Doctrine\\')
            || str_starts_with($name, 'Psr\\')
            || str_starts_with($name, 'PHPUnit\\');
    }
}
