<?php

declare(strict_types=1);

namespace PhpCallGraph\Cache;

use PhpCallGraph\Analysis\ClassInfo;
use PhpCallGraph\Analysis\MethodInfo;
use PhpCallGraph\PhpStan\CallRecord;

/**
 * Per-file, content-hash keyed cache of a file's contribution to the project
 * index: its declarations (classes/methods) and the call records extracted from
 * it. Declarations are a pure function of the file's bytes. Call records depend
 * on PHPStan's cross-file type inference, so a change to another file's return
 * types can leave a cached caller's edges stale until that caller is itself
 * re-analyzed — run with --no-cache to force a full rebuild.
 */
final class IndexCache
{
    private const VERSION = 7;

    private string $dir;

    public function __construct(string $projectRoot, private readonly bool $enabled = true, string $signature = '', ?string $baseDir = null)
    {
        $base = $baseDir
            ?? (getenv('PHP_CALL_GRAPH_CACHE_DIR') ?: sys_get_temp_dir() . '/php-call-graph');
        $this->dir = rtrim($base, '/') . '/index-' . substr(sha1($projectRoot . '|' . self::VERSION . '|' . $signature), 0, 16);
        if ($this->enabled && !is_dir($this->dir)) {
            @mkdir($this->dir, 0777, true);
        }
    }

    public function directory(): string
    {
        return $this->dir;
    }

    public function enabled(): bool
    {
        return $this->enabled;
    }

    public function hash(string $file): string
    {
        return (string) (@sha1_file($file) ?: '');
    }

    /**
     * @return array{classes: list<ClassInfo>, methods: list<MethodInfo>, calls: list<CallRecord>}|null
     */
    public function get(string $file, string $hash): ?array
    {
        if (!$this->enabled || $hash === '') {
            return null;
        }

        $raw = @file_get_contents($this->pathFor($file));
        if ($raw === false) {
            return null;
        }

        $data = json_decode($raw, true);
        if (!is_array($data) || ($data['hash'] ?? null) !== $hash) {
            return null;
        }

        return [
            'classes' => array_map($this->classFromArray(...), $data['classes'] ?? []),
            'methods' => array_map($this->methodFromArray(...), $data['methods'] ?? []),
            'calls' => array_map($this->callFromArray(...), $data['calls'] ?? []),
        ];
    }

    /**
     * @param list<ClassInfo> $classes
     * @param list<MethodInfo> $methods
     * @param list<CallRecord> $calls
     */
    public function put(string $file, string $hash, array $classes, array $methods, array $calls): void
    {
        if (!$this->enabled || $hash === '') {
            return;
        }

        $data = [
            'hash' => $hash,
            'classes' => array_map($this->classToArray(...), $classes),
            'methods' => array_map($this->methodToArray(...), $methods),
            'calls' => array_map($this->callToArray(...), $calls),
        ];

        @file_put_contents($this->pathFor($file), (string) json_encode($data), LOCK_EX);
    }

    private function pathFor(string $file): string
    {
        return $this->dir . '/' . sha1($file) . '.json';
    }

    /** @return array<string, mixed> */
    private function classToArray(ClassInfo $class): array
    {
        return [
            'name' => $class->name,
            'file' => $class->file,
            'line' => $class->line,
            'parent' => $class->parent,
            'abstractContract' => $class->abstractContract,
            'interfaces' => $class->interfaces,
            'ancestors' => $class->ancestors,
            'properties' => $class->properties,
        ];
    }

    /** @param array<string, mixed> $data */
    private function classFromArray(array $data): ClassInfo
    {
        $class = new ClassInfo(
            (string) $data['name'],
            (string) $data['file'],
            (int) $data['line'],
            $data['parent'] !== null ? (string) $data['parent'] : null,
            (bool) $data['abstractContract'],
        );
        /** @var list<string> $interfaces */
        $interfaces = $data['interfaces'] ?? [];
        $class->interfaces = $interfaces;
        /** @var list<string> $ancestors */
        $ancestors = $data['ancestors'] ?? [];
        $class->ancestors = $ancestors;
        /** @var array<string, string> $properties */
        $properties = $data['properties'] ?? [];
        $class->properties = $properties;

        return $class;
    }

    /** @return array<string, mixed> */
    private function methodToArray(MethodInfo $method): array
    {
        return [
            'id' => $method->id,
            'className' => $method->className,
            'name' => $method->name,
            'file' => $method->file,
            'line' => $method->line,
            'infrastructure' => $method->infrastructure,
            'vendor' => $method->vendor,
            'returnType' => $method->returnType,
            'abstract' => $method->abstract,
            'paramTypes' => $method->paramTypes,
            'minArgs' => $method->minArgs,
            'variadic' => $method->variadic,
        ];
    }

    /** @param array<string, mixed> $data */
    private function methodFromArray(array $data): MethodInfo
    {
        $method = new MethodInfo(
            (string) $data['id'],
            $data['className'] !== null ? (string) $data['className'] : null,
            (string) $data['name'],
            (string) $data['file'],
            (int) $data['line'],
            (bool) $data['infrastructure'],
            $data['returnType'] !== null ? (string) $data['returnType'] : null,
            (bool) $data['abstract'],
            (bool) ($data['vendor'] ?? false),
        );
        /** @var list<string|null> $paramTypes */
        $paramTypes = $data['paramTypes'] ?? [];
        $method->paramTypes = $paramTypes;
        $method->minArgs = (int) ($data['minArgs'] ?? 0);
        $method->variadic = (bool) ($data['variadic'] ?? false);

        return $method;
    }

    /** @return array<string, mixed> */
    private function callToArray(CallRecord $record): array
    {
        return [
            'caller' => $record->caller,
            'calleeClass' => $record->calleeClass,
            'calleeMethod' => $record->calleeMethod,
            'label' => $record->label,
            'file' => $record->file,
            'line' => $record->line,
            'visualFromClass' => $record->visualFromClass,
            'visualFromMethod' => $record->visualFromMethod,
            'static' => $record->static,
            'argCount' => $record->argCount,
            'argTypes' => $record->argTypes,
        ];
    }

    /** @param array<string, mixed> $data */
    private function callFromArray(array $data): CallRecord
    {
        return new CallRecord(
            (string) $data['caller'],
            (string) $data['calleeClass'],
            (string) $data['calleeMethod'],
            (string) $data['label'],
            (string) $data['file'],
            (int) $data['line'],
            $data['visualFromClass'] !== null ? (string) $data['visualFromClass'] : null,
            $data['visualFromMethod'] !== null ? (string) $data['visualFromMethod'] : null,
            (bool) ($data['static'] ?? false),
            isset($data['argCount']) ? (int) $data['argCount'] : null,
            $this->argTypesFromArray($data['argTypes'] ?? []),
        );
    }

    /**
     * @param mixed $raw
     * @return list<list<string>>
     */
    private function argTypesFromArray($raw): array
    {
        if (!is_array($raw)) {
            return [];
        }

        $positions = [];
        foreach ($raw as $classNames) {
            $positions[] = array_values(array_map(strval(...), is_array($classNames) ? $classNames : []));
        }

        return $positions;
    }
}
