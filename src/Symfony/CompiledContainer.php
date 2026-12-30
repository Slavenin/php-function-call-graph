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

    public function __construct(?string $xmlFile, ?MetadataCache $metadata = null, private readonly array $rules = [])
    {
        if ($xmlFile === null) {
            $this->data = CompiledContainerMetadata::extract('<container><services/></container>', false);
            return;
        }
        $xml = @file_get_contents($xmlFile);

        if ($xml === false) {
            throw new RuntimeException('Could not read the Symfony container XML.');
        }

        $routesFile = dirname($xmlFile) . '/url_generating_routes.php';
        $routes = is_file($routesFile) ? @file_get_contents($routesFile) : false;
        $locators = $rules['sender_locators'] ?? [];
        $build = static fn (): array => CompiledContainerMetadata::extract($xml, $routes, $locators);
        $this->data = $metadata?->remember(
            'symfony-container',
            $xmlFile,
            'v5:' . hash('sha256', $xml) . ':' . ($routes === false ? 'missing' : hash('sha256', $routes))
                . ':' . hash('sha256', serialize($locators)),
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
        foreach ($this->edges($index) as $edge) {
            if ($edge->kind === 'async') {
                yield $edge;
            }
        }
    }

    /** @return iterable<GraphEdge> */
    public function edges(ProjectIndex $index): iterable
    {
        $this->diagnostics = [];
        $seen = [];
        $transports = [];
        $logical = iterator_to_array($this->logicalEdges($index, $transports, report: true), false);
        foreach ([$this->messengerEdges($index, $transports), $this->rabbitEdges($index), $this->proxyEdges($index),
                     $this->dispatcherEdges($index), $logical] as $edges) {
            foreach ($edges as $edge) {
                $key = $edge->key();

                if (!isset($seen[$key])) {
                    $seen[$key] = true;
                    yield $edge;
                }
            }
        }
    }

    /** @return iterable<GraphEdge> */
    private function proxyEdges(ProjectIndex $index): iterable
    {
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

    /** @return iterable<GraphEdge> */
    private function rabbitEdges(ProjectIndex $index): iterable
    {
        ['producers' => $producers, 'bindings' => $bindings] = $this->data['rabbit'];
        $files = $this->constructorFiles($index, $this->data['arguments']['rabbit']);
        $ambiguous = 0;
        $unread = 0;
        $seen = [];
        foreach ($files as $file => $definitions) {
            $sites = ProxyCallSites::read($index, $file, $definitions, $ambiguous);

            if ($sites === null) {
                ++$unread;
                continue;
            }
            foreach ($sites as [$caller, $line, $name, $id, , $key]) {
                if (strcasecmp($name, 'publish') !== 0 || !isset($index->methods[$caller])) {
                    continue;
                }
                $producer = $producers[$id];
                $route = $producer['route'];
                $type = $producer['type'];
                $binding = $type === 'fanout' ? '' : ($key === true ? $producer['key'] : $key);

                if ($binding === null) {
                    continue;
                }
                foreach ($bindings[$producer['connection']][$type][$route][$binding] ?? [] as $consumer) {
                    $handler = $index->resolveDirectMethod($consumer['class'], $consumer['method']);

                    if ($handler === null) {
                        continue;
                    }
                    $edge = new GraphEdge($caller, $handler, $name, $file, $line, kind: 'async', route: $route, queue: $consumer['queue']);
                    $site = $edge->key();

                    if (!isset($seen[$site])) {
                        $seen[$site] = true;
                        yield $edge;
                    }
                }
            }
        }

        if ($ambiguous > 0 || $unread > 0) {
            $this->diagnostics[] = sprintf('Skipped %d ambiguous RabbitMQ bindings or publish sites and %d unreadable PHP files.', $ambiguous, $unread);
        }
    }

    /** @return list<string> */
    public function diagnostics(): array
    {
        return $this->diagnostics;
    }

    /** @return list<string> */
    public function warnings(ProjectIndex $index): array
    {
        $warnings = [];
        foreach ($this->data['listeners'] as $events) {
            foreach ($events as $event => $listeners) {
                foreach ($listeners as [$class, $method]) {
                    if (!isset($index->classes[$class])) {
                        continue;
                    }
                    $listener = $index->resolveDirectMethod($class, $method);

                    if ($listener === null) {
                        $warnings['Missing listener method ' . $class . '::' . $method . ' in current sources.'] = true;
                        continue;
                    }
                    $type = ltrim((string) $event, '\\');

                    if (!$this->acceptsEvent($index, $listener, $type)) {
                        $param = $index->methods[$listener]->paramTypes[0];
                        $warnings[sprintf('%s expects %s, but the container registers it for %s.', $listener, $param, $type)] = true;
                    }
                }
            }
        }

        return array_keys($warnings);
    }

    private function acceptsEvent(ProjectIndex $index, string $listener, string $type): bool
    {
        $param = $index->methods[$listener]->paramTypes[0] ?? null;

        return $param === null || !isset($index->classes[$type], $index->classes[$param])
            || in_array($param, $this->messageTypes($index, $type), true);
    }

    /** @return iterable<GraphEdge> */
    private function dispatcherEdges(ProjectIndex $index): iterable
    {
        $ambiguous = 0;
        foreach ($this->constructorFiles($index, $this->data['arguments']['dispatcher']) as $file => $definitions) {
            foreach (ProxyCallSites::read($index, $file, $definitions, $ambiguous) ?? [] as [$caller, $line, , $id, , , $event]) {
                if ($event === null || !isset($index->methods[$caller])) {
                    continue;
                }
                foreach ($this->data['listeners'][$id][$event['name']] ?? [] as [$class, $method]) {
                    $target = $index->resolveDirectMethod($class, $method);

                    if ($target !== null && $this->acceptsEvent($index, $target, $event['type'])) {
                        yield new GraphEdge($caller, $target, $method, $file, $line);
                    }
                }
            }
        }
    }

    /** @return iterable<GraphEdge> */
    private function logicalEdges(ProjectIndex $index, array &$knownTransports, bool $report = false): iterable
    {
        foreach ($this->rules['transitions'] ?? [] as $rule) {
            ['from' => $from, 'to' => $to, 'route' => $route] = $rule;
            $source = $index->methods[$from] ?? null;

            if ($source === null || !isset($index->methods[$to])) {
                if ($report) {
                    $this->diagnostics[] = sprintf('Skipped transition %s because its source or target method is absent.', $route);
                }
                continue;
            }

            if (isset($rule['event']) && !$this->isRegisteredListener($index, $to, $rule['event'], $rule['dispatcher'] ?? null)) {
                if ($report) {
                    $this->diagnostics[] = sprintf('Skipped transition %s because the event does not identify a listener binding.', $route);
                }
                continue;
            }
            $queue = $rule['queue'] ?? null;
            $transport = null;

            if (isset($rule['sender'])) {
                $sender = $rule['sender'];
                $locator = $this->data['locators'][$sender] ?? null;
                $delivery = $locator === null ? null : $this->delivery(
                    $locator['bus'], $this->messageTypes($index, $locator['message']), $sender, $rule['key'],
                );

                if (($delivery['sender'] ?? null) !== $sender || count($delivery['transports']) !== 1) {
                    if ($report) {
                        $this->diagnostics[] = sprintf('Skipped transition %s because the sender does not resolve a transport.', $route);
                    }
                    continue;
                }
                $transport = $delivery['transports'][0];
                $queue = $this->data['transports'][$transport]['queue'];
                $knownTransports[$locator['bus']][$locator['message']][$transport] = true;
            }

            yield new GraphEdge($from, $to, $route, $source->file, $source->line,
                kind: 'async', route: $route, queue: $queue, transport: $transport);
        }
    }

    private function isRegisteredListener(ProjectIndex $index, string $target, string $event, ?string $dispatcher): bool
    {
        $matches = 0;
        $eventType = ltrim($event, '\\');

        if ($dispatcher !== null) {
            $dispatcher = $this->data['dispatcherAliases'][$dispatcher] ?? $dispatcher;
        }
        foreach ($this->data['listeners'] as $id => $events) {
            if ($dispatcher !== null && $dispatcher !== $id) {
                continue;
            }
            foreach ($events[$event] ?? [] as [$class, $method]) {
                if ($index->resolveDirectMethod($class, $method) === $target && $this->acceptsEvent($index, $target, $eventType)) {
                    ++$matches;
                    break;
                }
            }
        }

        return $matches === 1;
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
        $seen = [];
        foreach ($this->data['consumers'] as $consumer) {
            $method = $consumer === null ? null : $index->resolveDirectMethod($consumer['class'], $consumer['method']);

            if ($method !== null && !isset($seen['queue'][$method][$consumer['queue']])) {
                $seen['queue'][$method][$consumer['queue']] = true;
                yield ['method' => $method, 'kind' => 'queue', 'label' => $consumer['queue']];
            }
        }

        $senders = $this->data['senders'];
        $knownTransports = [];
        iterator_count($this->logicalEdges($index, $knownTransports));
        foreach ($this->data['handlers'] as $bus => $handlers) {
            $known = $knownTransports[$bus] ?? [];
            foreach (array_keys($senders + $handlers + $known) as $class) {
                $types = $this->messageTypes($index, $class);
                $transports = isset($this->data['buses'][$bus]) ? $this->delivery($bus, $types)['transports'] : $this->standardTransports($types);
                $transports = array_keys(array_fill_keys($transports, true) + ($known[$class] ?? []));
                foreach ($this->messageRoutes($index, $types, $bus, $transports) as [$method, $transport]) {
                    if (!isset($seen['queue'][$method][$transport])) {
                        $seen['queue'][$method][$transport] = true;
                        yield ['method' => $method, 'kind' => 'queue', 'label' => $transport];
                    }
                }
            }
        }

        foreach ($this->data['listeners'] as $events) {
            foreach ($events as $event => $listeners) {
                foreach ($listeners as [$class, $action]) {
                    $method = $index->resolveDirectMethod($class, $action);
                    $label = (string) $event;

                    if ($method !== null && !isset($seen['listener'][$method][$label])
                        && $this->acceptsEvent($index, $method, ltrim($label, '\\'))) {
                        $seen['listener'][$method][$label] = true;
                        yield ['method' => $method, 'kind' => 'listener', 'label' => $label];
                    }
                }
            }
        }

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
    private function messengerEdges(ProjectIndex $index, array $knownTransports): iterable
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
                $type = $message['type'];
                $types = $this->messageTypes($index, $type);
                $transports = array_fill_keys($this->delivery($bus, $types)['transports'], true)
                    + ($knownTransports[$bus][$type] ?? []);

                foreach ($this->messageRoutes($index, $types, $bus, array_keys($transports)) as [$handler, $transport, $queue]) {
                    yield new GraphEdge($caller, $handler, $type, $file, $line, kind: 'async', route: $transport, queue: $queue);
                }

                foreach ($this->synchronousHandlers($index, $type, $message['exact'], $bus) as $handler) {
                    yield new GraphEdge($caller, $handler, $index->methods[$handler]->name, $file, $line);
                }
            }
        }

        if ($ambiguous > 0 || $unread > 0) {
            $this->diagnostics[] = sprintf('Skipped %d ambiguous Messenger bus bindings or dispatch sites and %d unreadable PHP files.', $ambiguous, $unread);
        }
    }

    /** @return iterable<string> */
    private function synchronousHandlers(ProjectIndex $index, string $type, bool $exact, string $bus): iterable
    {
        $handlers = $this->data['handlers'][$bus] ?? [];
        $types = $this->messageTypes($index, $type);
        $candidates = [$type => $types];

        if (!$exact) {
            foreach ($handlers as $candidate => $_) {
                if (!isset($index->classes[$candidate]) || isset($candidates[$candidate])) {
                    continue;
                }
                $related = $this->messageTypes($index, $candidate);

                if (in_array($type, $related, true)) {
                    $candidates[$candidate] = $related;
                }
            }
        }
        $seen = [];
        foreach ($candidates as $related) {
            if (!$this->delivery($bus, $related)['handle']) {
                continue;
            }
            foreach ($related as $name) {
                foreach ($handlers[$name] ?? [] as $descriptor) {
                    $target = $index->resolveDirectMethod($descriptor['class'], $descriptor['method']);

                    if ($target !== null && !isset($seen[$target])) {
                        $seen[$target] = true;
                        yield $target;
                    }
                }
            }
        }
    }

    /** @param list<string> $types @return array{transports: list<string>, handle: bool, sender: ?string} */
    private function delivery(string $bus, array $types, ?string $sender = null, ?string $key = null): array
    {
        $none = ['transports' => [], 'handle' => false, 'sender' => null];
        foreach ($this->data['buses'][$bus] ?? [] as [$kind, $id]) {
            if ($id === null) {
                return $none;
            }

            if ($kind === 'handle') {
                return ['handle' => true] + $none;
            }

            if ($id === $this->data['standardLocator']) {
                if (array_intersect_key($this->data['senderTypes'], array_fill_keys($types, true)) !== []) {
                    return ['transports' => $this->standardTransports($types)] + $none;
                }
                continue;
            }
            $known = false;
            $continue = true;
            $match = [];
            foreach ($this->data['locators'] as $name => $locator) {
                if ($locator['bus'] !== $bus || $locator['id'] !== $id) {
                    continue;
                }
                $known = true;
                $continue = $continue && $locator['continue'];

                if ($locator['message'] === $types[0]) {
                    $match[$name] = $locator;
                }
            }

            if ($match !== []) {
                if ($key === null || count($match) !== 1 || !isset($match[$sender])) {
                    return $none;
                }
                $locator = $match[$sender];
                $transport = array_key_exists($key, $locator['map']) ? $locator['map'][$key] : $locator['fallback'];

                return $transport === null ? $none : ['transports' => [$transport], 'sender' => $sender] + $none;
            }

            if (!$known || !$continue) {
                return $none;
            }
        }

        return $none;
    }

    /** @return list<string> */
    private function standardTransports(array $types): array
    {
        $transports = [];
        $specificSender = false;
        foreach ($types as $type) {
            if ($type === '*' && $specificSender) {
                break;
            }
            $specificSender = $specificSender || isset($this->data['senderTypes'][$type]);
            foreach ($this->data['senders'][$type] ?? [] as $transport) {
                $transports[$transport] = true;
            }
        }

        return array_keys($transports);
    }

    /** @return list<string> */
    private function messageTypes(ProjectIndex $index, string $message): array
    {
        $class = $index->classes[$message] ?? null;

        return array_values(array_unique([$message, ...($class?->ancestors ?? []), ...($class?->interfaces ?? []), '*']));
    }

    /** @return iterable<array{string, string, ?string}> */
    private function messageRoutes(ProjectIndex $index, array $types, string $bus, array $transports): iterable
    {
        $byType = $this->data['handlers'][$bus] ?? [];
        $handlers = [];

        if ($transports === []) {
            return;
        }
        foreach ($types as $type) {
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
            foreach ($transports as $transport) {
                if (($handler['transport'] !== null && $handler['transport'] !== $transport) || isset($seen[$target][$transport])) {
                    continue;
                }
                $seen[$target][$transport] = true;
                yield [$target, $transport, $this->data['transports'][$transport]['queue'] ?? null];
            }
        }
    }
}
