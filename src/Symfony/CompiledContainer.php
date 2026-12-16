<?php

declare(strict_types=1);

namespace PhpCallGraph\Symfony;

use PhpCallGraph\Analysis\ProjectIndex;
use PhpCallGraph\Cache\MetadataCache;
use PhpCallGraph\Graph\GraphEdge;
use RuntimeException;

final class CompiledContainer
{
    private readonly array $data;
    /** @var list<string> */
    private array $diagnostics = [];

    public function __construct(string $xmlFile, ?MetadataCache $metadata = null)
    {
        $xml = @file_get_contents($xmlFile);

        if ($xml === false) {
            throw new RuntimeException('Could not read the Symfony container XML.');
        }

        $routesFile = dirname($xmlFile) . '/url_generating_routes.php';
        $routes = is_file($routesFile) ? @file_get_contents($routesFile) : false;
        $build = static fn (): array => CompiledContainerMetadata::extract($xml, $routes);
        $this->data = $metadata?->remember(
            'symfony-container',
            $xmlFile,
            'v2:' . hash('sha256', $xml) . ':' . ($routes === false ? 'missing' : hash('sha256', $routes)),
            $build,
        ) ?? $build();
    }

    /** @return array<string, string> */
    public function services(): array
    {
        return $this->data['services'];
    }

    /** @return iterable<GraphEdge> */
    public function asyncEdges(ProjectIndex $index): iterable
    {
        $this->diagnostics = [];
        yield from $this->messengerEdges($index);

        $unsupported = $this->data['unsupportedProxies'];
        if ($unsupported > 0) {
            $this->diagnostics[] = sprintf('Skipped %d unsupported .async definitions (wrapper, router, or transport).', $unsupported);
        }

        $files = $this->constructorFiles($index, $this->data['arguments']['proxy']);
        $consumers = $this->data['consumers'];
        $routes = [];
        $missing = 0;
        $ambiguous = 0;
        $unread = 0;
        foreach ($files as $file => $classes) {
            $sites = ProxyCallSites::read($index, $file, $classes, $ambiguous);
            if ($sites === null) {
                ++$unread;
                continue;
            }
            foreach ($sites as [$caller, $line, $method, $prefix]) {
                foreach ($index->methods[$caller]->calls ?? [] as $call) {
                    $target = $index->methods[$call->callee] ?? null;
                    if ($call->file !== $file || $call->line !== $line || $target === null || strcasecmp($target->name, $method) !== 0) {
                        continue;
                    }
                    $route = $prefix . $target->name;
                    if (!array_key_exists($route, $routes)) {
                        $id = 'old_sound_rabbit_mq.' . $route . '_consumer';
                        $routes[$route] = $consumers[$id] ?? null;
                        if ($routes[$route] === null) {
                            ++$missing;
                        }
                    }
                    $consumer = $routes[$route];
                    if ($consumer === null || $index->resolveDirectMethod($consumer['class'], $consumer['method']) !== $call->callee) {
                        continue;
                    }

                    yield new GraphEdge($caller, $call->callee, $call->label, $file, $line, kind: 'async', route: $route, queue: $consumer['queue']);
                }
            }
        }
        if ($missing > 0) {
            $this->diagnostics[] = sprintf('Skipped %d routes without a unique RabbitMQ consumer.', $missing);
        }
        if ($ambiguous > 0 || $unread > 0) {
            $this->diagnostics[] = sprintf('Skipped %d ambiguous proxy bindings or call sites and %d unreadable PHP files.', $ambiguous, $unread);
        }
    }

    /** @return list<string> */
    public function diagnostics(): array
    {
        return $this->diagnostics;
    }

    /**
     * @param array<string, list<array<int|string, string>>> $definitions
     * @param array<string, true>|null $only
     * @return array<string, array<string, list<array<int|string, string>>>>
     */
    private function constructorFiles(ProjectIndex $index, array $definitions, ?array $only = null): array
    {
        $files = [];
        foreach ($definitions as $class => $services) {
            if (isset($index->classes[$class]) && ($only === null || isset($only[$class]))) {
                $files[$index->classes[$class]->file][$class] = $services;
            }
        }

        return $files;
    }

    /** @return iterable<array{caller: string, file: string, line: int, method: string, target: string}> */
    public function bindings(ProjectIndex $index): iterable
    {
        $ambiguous = [];
        $classes = [];
        $constructed = [];
        foreach ($index->methods as $caller => $method) {
            if ($method->vendor) {
                continue;
            }
            $seen = [];
            foreach ($method->calls as $call) {
                $callee = $index->methods[$call->callee] ?? null;

                if ($callee === null || $call->file !== $method->file) {
                    continue;
                }

                if ($callee->className !== null && strcasecmp($callee->name, '__construct') === 0) {
                    $constructed[$callee->className] = true;
                    continue;
                }
                $key = $call->line . ':' . strtolower($callee->name);

                if ($method->className !== null && isset($seen[$key]) && $seen[$key] !== $call->callee) {
                    $classes[$method->className] = true;
                    $ambiguous[$caller][$key] = true;
                }
                $seen[$key] = $call->callee;
            }
        }

        $ignored = 0;
        $files = $this->constructorFiles($index, $this->data['arguments']['di'], array_diff_key($classes, $constructed));
        foreach ($files as $file => $definitions) {
            foreach (ProxyCallSites::read($index, $file, $definitions, $ignored) ?? [] as [$caller, $line, $method, $class]) {
                if (!isset($ambiguous[$caller][$line . ':' . strtolower($method)])) {
                    continue;
                }
                $target = $index->resolveDirectMethod($class, $method);

                if ($target === null) {
                    continue;
                }

                // Require that the wired target also occurs among the static candidates.
                foreach ($index->methods[$caller]->calls as $call) {
                    if ($call->file === $file && $call->line === $line && $call->callee === $target) {
                        yield compact('caller', 'file', 'line', 'method', 'target');
                        break;
                    }
                }
            }
        }
    }

    /** @return iterable<array{method: string, kind: string, label: string}> */
    public function entries(ProjectIndex $index): iterable
    {
        foreach ($this->data['consumers'] as $consumer) {
            $method = $consumer === null ? null : $index->resolveDirectMethod($consumer['class'], $consumer['method']);

            if ($method !== null) {
                yield ['method' => $method, 'kind' => 'queue', 'label' => $consumer['queue']];
            }
        }

        $senders = $this->data['senders'];
        foreach ($this->data['handlers'] as $bus => $handlers) {
            foreach (array_keys($senders + $handlers) as $class) {
                foreach ($this->messageRoutes($index, $class, $bus) as [$method, $transport]) {
                    yield ['method' => $method, 'kind' => 'queue', 'label' => $transport];
                }
            }
        }

        $seen = [];
        foreach ($this->data['taggedEntries'] as [$class, $action, $kind, $label]) {
            if (!isset($index->classes[$class])) {
                continue;
            }

            $method = $index->resolveDirectMethod($class, $action);

            if ($method === null && $kind === 'command') {
                $method = $index->resolveDirectMethod($class, '__invoke');
            }

            if ($method !== null && !isset($seen[$kind][$method][$label])) {
                $seen[$kind][$method][$label] = true;
                yield compact('method', 'kind', 'label');
            }
        }

        foreach ($this->data['controllers'] as [$class, $action, $kind, $label]) {
            $method = $index->resolveDirectMethod($class, $action);

            if ($method !== null) {
                yield compact('method', 'kind', 'label');
            }
        }
    }

    /** @return iterable<GraphEdge> */
    private function messengerEdges(ProjectIndex $index): iterable
    {
        $files = $this->constructorFiles($index, $this->data['arguments']['messenger']);
        $ambiguous = 0;
        $unread = 0;
        foreach ($files as $file => $definitions) {
            $sites = ProxyCallSites::read($index, $file, $definitions, $ambiguous);

            if ($sites === null) {
                ++$unread;
                continue;
            }
            foreach ($sites as [$caller, $line, , $bus, $message]) {
                if ($message === null || !isset($index->methods[$caller])) {
                    continue;
                }
                foreach ($this->messageRoutes($index, $message, $bus) as [$handler, $transport, $queue]) {
                    yield new GraphEdge($caller, $handler, $message, $file, $line, kind: 'async', route: $transport, queue: $queue);
                }
            }
        }

        if ($ambiguous > 0 || $unread > 0) {
            $this->diagnostics[] = sprintf('Skipped %d ambiguous Messenger bus bindings or dispatch sites and %d unreadable PHP files.', $ambiguous, $unread);
        }
    }

    /** @return iterable<array{string, string, ?string}> */
    private function messageRoutes(ProjectIndex $index, string $message, string $bus): iterable
    {
        $class = $index->classes[$message] ?? null;
        $types = array_unique([$message, ...($class?->ancestors ?? []), ...($class?->interfaces ?? []), '*']);
        $senders = $this->data['senders'];
        $byType = $this->data['handlers'][$bus] ?? [];
        $transports = $handlers = [];
        foreach ($types as $type) {
            foreach ($senders[$type] ?? [] as $transport) {
                $transports[$transport] = true;
            }
            foreach ($byType[$type] ?? [] as $handler) {
                $handlers[] = $handler;
            }
        }
        $seen = [];
        foreach ($handlers as $handler) {
            $target = $index->resolveDirectMethod($handler['class'], $handler['method']);

            if ($target === null) {
                continue;
            }
            foreach ($transports as $transport => $_) {
                if (($handler['transport'] !== null && $handler['transport'] !== $transport) || isset($seen[$target][$transport])) {
                    continue;
                }
                $seen[$target][$transport] = true;
                yield [$target, $transport, $this->data['transports'][$transport]['queue'] ?? null];
            }
        }
    }
}
