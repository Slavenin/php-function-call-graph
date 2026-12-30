<?php

declare(strict_types=1);

namespace PhpCallGraph\Analysis;

use PhpCallGraph\Cache\IndexCache;

final class ProjectIndex
{
    /** @var array<string, ClassInfo> */
    public array $classes = [];

    /** @var array<string, MethodInfo> */
    public array $methods = [];

    /** @var array<string, string> */
    public array $services = [];

    /** @var array<string, string|array{version: int, classes: list<array>}|list<array>|null> */
    public array $proxyFacts = [];

    /** @var array<string, array{array<string, ClassInfo>, array<string, string>}> */
    public array $vendorDispatch = [];

    /** @var array<string, array<string, true>>|null */
    private ?array $implementors = null;

    /** @param array<string, string> $services */
    public function __construct(array $services = [], public readonly ?IndexCache $fileCache = null)
    {
        $this->services = $services;
    }

    public function addClass(ClassInfo $class): void
    {
        $this->classes[$class->name] = $class;
        $this->implementors = null;
    }

    /** @param array<string, list<string>> $ancestry */
    public function addAncestry(array $ancestry): void
    {
        foreach ($ancestry as $class => $ancestors) {
            if (isset($this->classes[$class])) {
                $this->classes[$class]->ancestors = $ancestors;
            }
        }
        $this->implementors = null;
    }

    public function addMethod(MethodInfo $method): void
    {
        $this->methods[$method->id] = $method;

        if ($method->className !== null && isset($this->classes[$method->className])) {
            $this->classes[$method->className]->methods[strtolower($method->name)] = $method;
        }
    }

    public function resolveMethod(string $className, string $method): ?string
    {
        $methods = $this->resolveMethods($className, $method);

        return $methods[0] ?? null;
    }

    /**
     * Resolve a non-polymorphic dispatch (static::/self::/parent::/new) to the
     * single concrete method declared on the class or its nearest ancestor.
     * Unlike {@see resolveMethods} this never fans out to sibling implementors,
     * so e.g. `parent::__construct()` does not spray edges across every subclass.
     */
    public function resolveDirectMethod(string $className, string $method): ?string
    {
        $current = $className;
        $method = strtolower($method);
        while ($current !== '') {
            $info = $this->classes[$current] ?? null;
            if ($info === null) {
                return null;
            }

            $methodInfo = $info->methods[$method] ?? null;
            if ($methodInfo !== null) {
                return $methodInfo->abstract ? null : $methodInfo->id;
            }

            $current = $info->parent ?? '';
        }

        return null;
    }

    public function resolvePropertyType(string $className, string $property): ?string
    {
        $current = $className;
        while ($current !== '') {
            $info = $this->classes[$current] ?? null;
            if ($info === null) {
                return null;
            }

            if (isset($info->properties[$property])) {
                return $info->properties[$property];
            }

            $current = $info->parent ?? '';
        }

        return null;
    }

    /** @return list<string> */
    public function resolveMethods(string $className, string $method): array
    {
        $current = $className;
        $method = strtolower($method);
        while ($current !== '') {
            $info = $this->classes[$current] ?? null;
            if ($info === null) {
                return $this->resolveImplementorMethods($className, $method);
            }

            $methodInfo = $info->methods[$method] ?? null;
            if ($methodInfo !== null) {
                if (!$info->abstractContract) {
                    return [$methodInfo->id];
                }

                $implementors = $this->resolveImplementorMethods($className, $method);
                if ($implementors !== []) {
                    return $implementors;
                }

                return [$methodInfo->id];
            }

            $current = $info->parent ?? '';
        }

        return $this->resolveImplementorMethods($className, $method);
    }

    /** @return list<string> */
    public function inheritedThisTargets(MethodInfo $caller, MethodInfo $callee, ThisCallSites $source): array
    {
        $targets = [$callee->id];
        $class = $caller->className;

        if ($class === null || ($this->classes[$callee->className]->abstractContract ?? true)
            || $this->resolveDirectMethod($class, $callee->name) !== $callee->id) {
            return $targets;
        }

        foreach ($this->implementingClasses($class) as $child => $_) {
            $target = $this->resolveDirectMethod($child, $callee->name);

            if ($target === null || in_array($target, $targets, true)) {
                continue;
            }

            if (!$source->canOverride($callee)) {
                break;
            }

            if ($this->resolveDirectMethod($child, $caller->name) === $caller->id || $source->isPrivate($caller)) {
                $targets[] = $target;
            }
        }

        return $targets;
    }

    /**
     * @param list<MethodInfo> $contracts
     * @return array<string, array<string, true>>
     */
    public function contractImplementations(array $contracts, ComposerVendors $vendors): array
    {
        $implementations = [];
        $record = function (ProjectIndex $dispatch, array $aliases, ?string $scope) use ($contracts, $vendors, &$implementations): void {
            foreach ($contracts as $contract) {
                $class = $contract->className;
                $original = $dispatch->classes[$class]->methods[strtolower($contract->name)] ?? null;

                if ($original === null) {
                    continue;
                }

                $contractId = isset($this->methods[$aliases[$original->id] ?? '']) ? $aliases[$original->id] : $original->id;

                if ($contractId !== $contract->id || ($scope === null && $contract->vendor && $this->vendorDispatch !== [])) {
                    continue;
                }

                foreach ($dispatch->resolveImplementorMethods($class, $contract->name) as $implementation) {
                    $method = $this->methods[$aliases[$implementation] ?? $implementation] ?? $this->methods[$implementation] ?? null;

                    if ($method === null || $method->abstract || $method->id === $contract->id
                        || ($scope === null && $method->vendor && $this->vendorDispatch !== [])) {
                        continue;
                    }

                    if ($scope !== null && !$method->vendor && $contract->vendor) {
                        $installation = $vendors->scope($method->file);

                        if ($installation !== null && $installation !== $scope) {
                            continue;
                        }
                    }
                    $implementations[$contract->id][$method->id] = true;
                }
            }
        };

        if ($contracts === []) {
            return [];
        }

        $record($this, [], null);

        if ($this->vendorDispatch !== []) {
            $projectClasses = $this->classes;
            foreach ($this->vendorDispatch as [$classes]) {
                $projectClasses = array_diff_key($projectClasses, $classes);
            }

            foreach ($this->vendorDispatch as $scope => [$classes, $aliases]) {
                $dispatch = new self();
                $dispatch->classes = $classes + $projectClasses;
                $record($dispatch, $aliases, $scope);
            }
        }

        return $implementations;
    }

    /** @return array<string, true> */
    private function implementingClasses(string $interfaceOrParent): array
    {
        if ($this->implementors === null) {
            $this->implementors = [];
            foreach ($this->classes as $class) {
                if ($class->abstractContract) {
                    continue;
                }
                foreach (array_merge($class->interfaces, $class->ancestors) as $ancestor) {
                    $this->implementors[$ancestor][$class->name] = true;
                }
                if ($class->parent !== null) {
                    $this->implementors[$class->parent][$class->name] = true;
                }
            }
        }

        return $this->implementors[$interfaceOrParent] ?? [];
    }

    /** @return list<string> */
    private function resolveImplementorMethods(string $interfaceOrParent, string $method): array
    {
        $resolved = [];
        foreach ($this->implementingClasses($interfaceOrParent) as $class => $_) {
            $id = $this->resolveDirectMethod($class, $method);
            if ($id !== null) {
                $resolved[$id] = true;
            }
        }

        return array_keys($resolved);
    }

    /**
     * Whether $methodId could accept a call with the given argument shape.
     * Conservative: returns true unless the signature is *definitely*
     * incompatible (wrong arity, or a positional argument whose known concrete
     * type can't be assigned to the corresponding parameter). Used to prune a
     * virtual call's implementor fan-out down to the reachable target(s).
     *
     * @param list<list<string>> $argTypes per-position candidate class names
     */
    public function signatureAccepts(string $methodId, int $argCount, array $argTypes): bool
    {
        $method = $this->methods[$methodId] ?? null;
        if ($method === null) {
            return true;
        }

        $max = $method->variadic ? PHP_INT_MAX : count($method->paramTypes);
        if ($argCount < $method->minArgs || $argCount > $max) {
            return false;
        }

        $lastIndex = count($method->paramTypes) - 1;
        foreach ($argTypes as $position => $classNames) {
            if ($classNames === []) {
                continue;
            }

            $paramType = $method->paramTypes[$position]
                ?? ($method->variadic && $lastIndex >= 0 ? $method->paramTypes[$lastIndex] : null);
            if ($paramType === null) {
                continue;
            }

            $compatible = false;
            foreach ($classNames as $argClass) {
                if ($this->isAssignable($argClass, $paramType)) {
                    $compatible = true;
                    break;
                }
            }

            if (!$compatible) {
                return false;
            }
        }

        return true;
    }

    private function isAssignable(string $argClass, string $paramType): bool
    {
        if (strcasecmp($argClass, $paramType) === 0) {
            return true;
        }

        $info = $this->classes[$argClass] ?? null;
        if ($info === null) {
            // Argument type not indexed (e.g. a vendor class we didn't scan):
            // we can't disprove assignability, so keep the edge.
            return true;
        }

        return in_array($paramType, $info->ancestors, true)
            || $info->parent === $paramType
            || in_array($paramType, $info->interfaces, true);
    }

    /** @return list<string> */
    public function similarMethods(string $target, int $limit = 10): array
    {
        $method = str_contains($target, '::') ? substr($target, strrpos($target, '::') + 2) : $target;
        $matches = [];

        foreach ($this->methods as $id => $candidate) {
            if ($candidate->className !== null && strcasecmp($candidate->name, $method) === 0) {
                $matches[] = $id;
            }
        }

        sort($matches);

        return array_slice($matches, 0, $limit);
    }
}
