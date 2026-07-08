<?php

declare(strict_types=1);

namespace PhpCallGraph\Analysis;

final class ProjectIndex
{
    /** @var array<string, ClassInfo> */
    public array $classes = [];

    /** @var array<string, MethodInfo> */
    public array $methods = [];

    /** @var array<string, string> */
    public array $services = [];

    /** @param array<string, string> $services */
    public function __construct(array $services = [])
    {
        $this->services = $services;
    }

    public function addClass(ClassInfo $class): void
    {
        $this->classes[$class->name] = $class;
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
        while ($current !== '') {
            $info = $this->classes[$current] ?? null;
            if ($info === null) {
                return null;
            }

            $methodInfo = $info->methods[strtolower($method)] ?? null;
            if ($methodInfo !== null) {
                return $methodInfo->id;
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
        while ($current !== '') {
            $info = $this->classes[$current] ?? null;
            if ($info === null) {
                return $this->resolveImplementorMethods($className, $method);
            }

            $methodInfo = $info->methods[strtolower($method)] ?? null;
            if ($methodInfo !== null) {
                $implementors = $this->resolveImplementorMethods($className, $method);

                return $implementors !== [] && $info->abstractContract ? $implementors : [$methodInfo->id];
            }

            $current = $info->parent ?? '';
        }

        return $this->resolveImplementorMethods($className, $method);
    }

    /** @return list<string> */
    private function resolveImplementorMethods(string $interfaceOrParent, string $method): array
    {
        $resolved = [];
        foreach ($this->classes as $class) {
            if (!in_array($interfaceOrParent, $class->interfaces, true) && $class->parent !== $interfaceOrParent) {
                continue;
            }

            $methodInfo = $class->methods[strtolower($method)] ?? null;
            if ($methodInfo !== null) {
                $resolved[] = $methodInfo->id;
            }
        }

        return $resolved;
    }

    /** @return list<string> */
    public function similarMethods(string $target, int $limit = 10): array
    {
        $method = str_contains($target, '::') ? substr($target, strrpos($target, '::') + 2) : $target;
        $matches = [];

        foreach (array_keys($this->methods) as $id) {
            if (str_ends_with(strtolower($id), '::' . strtolower($method))) {
                $matches[] = $id;
            }
        }

        sort($matches);

        return array_slice($matches, 0, $limit);
    }
}
