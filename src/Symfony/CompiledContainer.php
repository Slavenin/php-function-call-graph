<?php

declare(strict_types=1);

namespace PhpCallGraph\Symfony;

use PhpCallGraph\Analysis\ProjectIndex;
use PhpCallGraph\Graph\GraphEdge;
use PhpParser\Error;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt\Return_;
use PhpParser\ParserFactory;
use RuntimeException;
use SimpleXMLElement;

final class CompiledContainer
{
    private const COLLECTION = '\DeploymentInfo\ResourcesCollections\OldSoundConsumersCollection';
    private const WRAPPER = '\RemoteTransportBundle\Client\ServiceWrapper';
    private const ROUTER = '\RemoteTransportBundle\Client\Transport\Router\SimpleRouter';
    private const TRANSPORT = '\RemoteTransportRabbitMqBridgeBundle\Client\Transport\Async';
    private const CALLBACK = '\RemoteTransportRabbitMqBridgeBundle\Server\Transport\AsyncCallback';
    private const MESSAGE_BUS = 'Symfony\Component\Messenger\MessageBus';
    private const SEND_MESSAGE = 'Symfony\Component\Messenger\Middleware\SendMessageMiddleware';
    private const HANDLER_DESCRIPTOR = 'Symfony\Component\Messenger\Handler\HandlerDescriptor';

    private readonly SimpleXMLElement $xml;
    private readonly string $namespace;
    /** @var array<string, SimpleXMLElement|null> */
    private array $definitions = [];
    /** @var list<string> */
    private array $diagnostics = [];
    /** @var list<SimpleXMLElement>|null */
    private ?array $serviceNodes = null;
    /** @var array<string, list<string>>|null */
    private ?array $senders = null;
    /** @var array<string, array<string, list<array{class: string, method: string, transport: ?string}>>>|null */
    private ?array $handlers = null;
    /** @var array<string, array{queue: ?string}|null> */
    private array $transports = [];

    public function __construct(private readonly string $xmlFile)
    {
        if (!function_exists('simplexml_load_file')) {
            throw new RuntimeException('The SimpleXML extension is required to read a compiled container.');
        }
        $xml = @simplexml_load_file($xmlFile, SimpleXMLElement::class, LIBXML_NONET);
        if ($xml === false || $xml->getName() !== 'container' || $xml->xpath('./*[local-name()="services"]') === []) {
            throw new RuntimeException('Could not read the Symfony container XML.');
        }
        $this->xml = $xml;
        $this->namespace = array_values($xml->getNamespaces(false))[0] ?? '';

        foreach ($this->children($this->children($xml)->services)->service as $definition) {
            $id = $this->attribute($definition, 'id');
            if ($id !== '') {
                $this->definitions[$id] = array_key_exists($id, $this->definitions) ? null : $definition;
            }
        }
    }

    /** @return array<string, string> */
    public function services(): array
    {
        $services = [];
        foreach ($this->definitions as $id => $_) {
            $class = $this->className($this->definition((string) $id));
            if ($class !== '') {
                $services[$id] = $class;
            }
        }

        return $services;
    }

    /** @return iterable<GraphEdge> */
    public function asyncEdges(ProjectIndex $index): iterable
    {
        $this->diagnostics = [];
        yield from $this->messengerEdges($index);

        $proxies = [];
        $unsupported = 0;
        foreach ($this->definitions as $id => $service) {
            if ($service === null || !str_ends_with((string) $id, '.async')) {
                continue;
            }
            $prefix = $this->proxyRoutePrefix($service);
            $wrapper = $this->definition($id . '.async');
            $wrapsService = $wrapper !== null && $this->className($wrapper) === $this->className($service)
                && $this->proxyRoutePrefix($wrapper) !== null;

            if ($prefix === null && !$wrapsService) {
                ++$unsupported;
            } elseif ($prefix !== null) {
                $proxies[$id] = $prefix;
            }
        }
        if ($unsupported > 0) {
            $this->diagnostics[] = sprintf('Skipped %d unsupported .async definitions (wrapper, router, or transport).', $unsupported);
        }
        if ($proxies === []) {
            return;
        }

        $files = $this->constructorFiles($index, fn (?SimpleXMLElement $service): string => $proxies[$this->attribute($service, 'id')] ?? '');
        $consumers = $this->collectionConsumers();
        $routes = [];
        $missing = 0;
        $ambiguous = 0;
        $unread = 0;
        foreach ($files as $file => $classes) {
            $sites = ProxyCallSites::read($file, $classes, $ambiguous);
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
                        $routes[$route] = $consumers === null ? $this->consumer($id) : ($consumers[$id] ?? null);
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
     * @param callable(?SimpleXMLElement): string $binding
     * @param array<string, true>|null $only
     * @return array<string, array<string, list<array<int|string, string>>>>
     */
    private function constructorFiles(ProjectIndex $index, callable $binding, ?array $only = null): array
    {
        // Keep all instances, including inline services, while resolving each property.
        $definitions = [];
        foreach ($this->serviceNodes ??= $this->xml->xpath('//*[local-name()="service"][@class]') ?: [] as $service) {
            $class = $this->className($service);

            if (!isset($index->classes[$class]) || ($only !== null && !isset($only[$class])) || $this->attribute($service, 'abstract') === 'true') {
                continue;
            }
            $args = [];
            $children = $this->children($service);

            if ($children->factory->count() === 0) {
                $position = 0;
                foreach ($children->argument as $arg) {
                    $key = $this->attribute($arg, 'key');
                    $args[$key === '' ? $position : $key] = $binding($this->argumentService($arg));
                    ++$position;
                }
            }
            $definitions[$class][] = $args;
        }

        $files = [];
        foreach ($definitions as $class => $services) {
            foreach ($services as $args) {
                if (array_filter($args, static fn (string $arg): bool => $arg !== '') !== []) {
                    $files[$index->classes[$class]->file][$class] = $services;
                    break;
                }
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
        $files = $this->constructorFiles($index, function (?SimpleXMLElement $service): string {
            if ($service === null || $this->children($service)->factory->count() !== 0 || $this->attribute($service, 'abstract') === 'true') {
                return '';
            }

            return $this->className($service);
        }, array_diff_key($classes, $constructed));
        foreach ($files as $file => $definitions) {
            foreach (ProxyCallSites::read($file, $definitions, $ignored) ?? [] as [$caller, $line, $method, $class]) {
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
        $consumers = $this->collectionConsumers();

        if ($consumers === null) {
            $consumers = [];
            foreach (array_keys($this->definitions) as $id) {
                if (str_starts_with((string) $id, 'old_sound_rabbit_mq.') && str_ends_with((string) $id, '_consumer')) {
                    $consumers[$id] = $this->consumer((string) $id);
                }
            }
        }
        foreach ($consumers as $consumer) {
            $method = $consumer === null ? null : $index->resolveDirectMethod($consumer['class'], $consumer['method']);

            if ($method !== null) {
                yield ['method' => $method, 'kind' => 'queue', 'label' => $consumer['queue']];
            }
        }

        $senders = $this->messengerSenders();
        foreach ($this->messengerHandlers() as $bus => $handlers) {
            foreach (array_keys($senders + $handlers) as $class) {
                foreach ($this->messageRoutes($index, $class, $bus) as [$method, $transport]) {
                    yield ['method' => $method, 'kind' => 'queue', 'label' => $transport];
                }
            }
        }

        foreach ($this->definitions as $id => $service) {
            $class = $this->className($service);

            if ($service === null || !isset($index->classes[$class]) || $this->attribute($service, 'abstract') === 'true') {
                continue;
            }
            $commands = [];
            foreach ($this->children($service)->tag as $tag) {
                $name = $this->attribute($tag, 'name');

                if ($name === 'console.command') {
                    $commands[$this->attribute($tag, 'command')] = true;
                } elseif ($name === 'kernel.event_listener') {
                    $event = $this->attribute($tag, 'event');
                    $method = $index->resolveDirectMethod($class, $this->attribute($tag, 'method'));

                    if ($event !== '' && $method !== null) {
                        yield ['method' => $method, 'kind' => 'listener', 'label' => $event];
                    }
                }
            }

            if ($commands !== []) {
                unset($commands['']);
                $method = $index->resolveDirectMethod($class, 'execute') ?? $index->resolveDirectMethod($class, '__invoke');

                if ($method !== null) {
                    foreach (array_keys($commands ?: [$id => true]) as $label) {
                        yield ['method' => $method, 'kind' => 'command', 'label' => (string) $label];
                    }
                }
            }
        }
        yield from $this->controllerEntries($index);
    }

    /** @return iterable<array{method: string, kind: string, label: string}> */
    private function controllerEntries(ProjectIndex $index): iterable
    {
        $file = dirname($this->xmlFile) . '/url_generating_routes.php';
        $source = is_file($file) ? @file_get_contents($file) : false;

        if ($source === false) {
            return;
        }
        try {
            $nodes = (new ParserFactory())->createForHostVersion()->parse($source);
        } catch (Error) {
            return;
        }

        foreach ($nodes ?? [] as $node) {
            if (!$node instanceof Return_ || !$node->expr instanceof Array_) {
                continue;
            }
            foreach ($node->expr->items as $route) {
                $defaults = $route->value instanceof Array_ ? ($route->value->items[1]->value ?? null) : null;

                if (!$route->key instanceof String_ || !$defaults instanceof Array_) {
                    continue;
                }
                foreach ($defaults->items as $value) {
                    if (!$value->key instanceof String_ || $value->key->value !== '_controller' || !$value->value instanceof String_) {
                        continue;
                    }
                    [$service, $action] = explode('::', $value->value->value, 2) + [1 => '__invoke'];
                    $class = $this->className($this->definition($service)) ?: ltrim($service, '\\');
                    $method = $index->resolveDirectMethod($class, $action);

                    if ($method !== null) {
                        yield ['method' => $method, 'kind' => 'controller', 'label' => $route->key->value];
                    }
                }
            }
        }
    }

    /** @return iterable<GraphEdge> */
    private function messengerEdges(ProjectIndex $index): iterable
    {
        if ($this->messengerSenders() === [] || $this->messengerHandlers() === []) {
            return;
        }
        $buses = [];
        foreach (array_keys($this->messengerHandlers()) as $bus) {
            $service = $this->definition($bus);

            if ($service === null || $this->className($service) !== self::MESSAGE_BUS) {
                continue;
            }
            $stack = $this->children($service)->argument[0] ?? null;

            if ($stack === null) {
                continue;
            }
            foreach ($this->children($stack)->argument as $middleware) {
                $service = $this->argumentService($middleware);

                if ($service === null || $this->className($service) !== self::SEND_MESSAGE) {
                    continue;
                }
                $locator = $this->argumentService($this->children($service)->argument[0] ?? null);

                if ($this->attribute($locator, 'id') === 'messenger.senders_locator') {
                    $buses[$bus] = $bus;
                    break;
                }
            }
        }
        $files = $this->constructorFiles($index, fn (?SimpleXMLElement $service): string => $buses[$this->attribute($service, 'id')] ?? '');
        $ambiguous = 0;
        $unread = 0;
        foreach ($files as $file => $definitions) {
            $sites = ProxyCallSites::read($file, $definitions, $ambiguous);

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

    /** @return array<string, list<string>> */
    private function messengerSenders(): array
    {
        if ($this->senders !== null) {
            return $this->senders;
        }
        $this->senders = [];
        $locator = $this->definition('messenger.senders_locator');
        $map = $locator === null ? null : ($this->children($locator)->argument[0] ?? null);

        if ($map === null) {
            return $this->senders;
        }
        foreach ($this->children($map)->argument as $message) {
            $type = ltrim($this->attribute($message, 'key'), '\\');
            foreach ($this->children($message)->argument as $sender) {
                $name = $this->stringArgument($sender);

                if ($type !== '' && $name !== null && $this->messengerTransport($name) !== null) {
                    $this->senders[$type][] = $name;
                }
            }
        }

        return $this->senders;
    }

    /** @return array<string, array<string, list<array{class: string, method: string, transport: ?string}>>> */
    private function messengerHandlers(): array
    {
        if ($this->handlers !== null) {
            return $this->handlers;
        }
        $this->handlers = [];
        $suffix = '.messenger.handlers_locator';
        foreach ($this->definitions as $id => $locator) {
            if ($locator === null || !str_ends_with((string) $id, $suffix)) {
                continue;
            }
            $bus = substr($id, 0, -strlen($suffix));
            $map = $this->children($locator)->argument[0] ?? null;

            if ($map === null) {
                continue;
            }
            foreach ($this->children($map)->argument as $message) {
                $type = ltrim($this->attribute($message, 'key'), '\\');
                foreach ($this->children($message)->argument as $handler) {
                    $descriptor = $this->argumentService($handler);

                    if ($descriptor === null || $this->className($descriptor) !== self::HANDLER_DESCRIPTOR) {
                        continue;
                    }
                    $args = $this->children($descriptor)->argument;
                    $callback = $args[0] ?? null;
                    $class = $this->className($this->argumentService($callback));
                    $method = '__invoke';

                    if ($class === '' && $callback !== null && $this->attribute($callback, 'type') === 'collection') {
                        $parts = $this->children($callback)->argument;
                        $class = $this->className($this->argumentService($parts[0] ?? null));
                        $method = $this->stringArgument($parts[1] ?? null) ?? '';
                    }
                    $transport = null;

                    if (isset($args[1])) {
                        foreach ($this->children($args[1])->argument as $option) {
                            if ($this->attribute($option, 'key') === 'from_transport') {
                                $transport = $this->stringArgument($option) ?? '';
                            }
                        }
                    }

                    if ($type !== '' && $class !== '' && $method !== '') {
                        $this->handlers[$bus][$type][] = compact('class', 'method', 'transport');
                    }
                }
            }
        }

        return $this->handlers;
    }

    /** @return iterable<array{string, string, ?string}> */
    private function messageRoutes(ProjectIndex $index, string $message, string $bus): iterable
    {
        $class = $index->classes[$message] ?? null;
        $types = array_unique([$message, ...($class?->ancestors ?? []), ...($class?->interfaces ?? []), '*']);
        $senders = $this->messengerSenders();
        $byType = $this->messengerHandlers()[$bus] ?? [];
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
                yield [$target, $transport, $this->messengerTransport($transport)['queue'] ?? null];
            }
        }
    }

    /** @return array{queue: ?string}|null */
    private function messengerTransport(string $name): ?array
    {
        if (array_key_exists($name, $this->transports)) {
            return $this->transports[$name];
        }
        $service = $this->definition($name) ?? $this->definition('messenger.transport.' . $name);

        if ($service === null) {
            return $this->transports[$name] = null;
        }
        $args = $this->children($service)->argument;
        $dsn = $this->stringArgument($args[0] ?? null) ?? '';

        $parameters = $this->children($this->xml)->parameters;

        if (str_starts_with($dsn, '%messenger.dsn%') && $parameters->count() === 1) {
            foreach ($this->children($parameters)->parameter as $parameter) {
                if ($this->attribute($parameter, 'key') === 'messenger.dsn') {
                    $dsn = (string) $parameter . substr($dsn, strlen('%messenger.dsn%'));
                    break;
                }
            }
        }

        // shortcut: unknown factories and environment DSNs need resolved transport metadata.
        if (!preg_match('~^(?:(?:amqps?|redis(?:s)?|doctrine|sqs|beanstalkd)://|%env\((?:resolve:)?(?:RABBITMQ|AMQP)_URL\)%)~i', $dsn)) {
            return $this->transports[$name] = null;
        }
        $queues = [];

        if (isset($args[1])) {
            foreach ($this->children($args[1])->argument as $option) {
                if ($this->attribute($option, 'key') === 'queues') {
                    foreach ($this->children($option)->argument as $queue) {
                        $key = $this->attribute($queue, 'key');

                        if ($key !== '' && !str_contains($key, '%')) {
                            $queues[$key] = true;
                        }
                    }
                }
            }
        }

        return $this->transports[$name] = ['queue' => count($queues) === 1 ? array_key_first($queues) : null];
    }

    private function proxyRoutePrefix(SimpleXMLElement $proxy): ?string
    {
        $children = $this->children($proxy);
        if ($children->factory->count() !== 1 || $this->attribute($children->factory, 'method') !== 'wrap') {
            return null;
        }

        $factory = $children->factory;
        $wrapper = $this->definition($this->attribute($factory, 'service')) ?? $this->inlineService($factory);
        $args = $children->argument;
        $transport = isset($args[2]) && (string) $args[2] !== 'null'
            ? $this->argumentService($args[2])
            : ($wrapper === null ? null : $this->argumentService($this->children($wrapper)->argument[0]));
        if (!$this->hasClassSuffix($wrapper, self::WRAPPER) || !$this->hasClassSuffix($transport, self::TRANSPORT)) {
            return null;
        }

        $router = $this->argumentService($args[1]);
        if ($router === null || !$this->hasClassSuffix($router, self::ROUTER)) {
            return null;
        }
        $routerArgs = $this->children($router)->argument;
        $serviceId = $this->stringArgument($routerArgs[0]);
        $delimiter = isset($routerArgs[2]) ? $this->stringArgument($routerArgs[2]) : '..';

        return $serviceId === null || $delimiter === null ? null : $serviceId . $delimiter;
    }

    /** @return array<string, array{class: string, method: string, queue: string}|null>|null */
    private function collectionConsumers(): ?array
    {
        $records = null;
        foreach ($this->definitions as $definition) {
            if ($definition === null || !$this->hasClassSuffix($definition, self::COLLECTION)) {
                continue;
            }
            $records ??= [];
            foreach ($this->children($definition)->call as $call) {
                $args = $this->children($call)->argument;
                if ($this->attribute($call, 'method') !== 'addRecord' || $args->count() !== 5) {
                    continue;
                }
                $id = $this->stringArgument($args[0]);
                $queue = $this->stringArgument($args[1]);
                $class = $this->stringArgument($args[2]);
                $method = $this->stringArgument($args[3]);
                if ($id === null || $queue === null || $class === null || $method === null) {
                    continue;
                }
                $record = ['class' => ltrim($class, '\\'), 'method' => $method, 'queue' => $queue];
                $records[$id] = array_key_exists($id, $records) && $records[$id] !== $record ? null : $record;
            }
        }

        return $records;
    }

    /** @return array{class: string, method: string, queue: string}|null */
    private function consumer(string $id): ?array
    {
        $consumer = $this->definition($id);
        if ($consumer === null) {
            return null;
        }
        $queue = $callback = null;
        foreach ($this->children($consumer)->call as $call) {
            $args = $this->children($call)->argument;
            if ($args->count() !== 1) {
                continue;
            }
            $options = $this->children($args[0])->argument;
            if ($this->attribute($call, 'method') === 'setQueueOptions') {
                foreach ($options as $option) {
                    if ($this->attribute($option, 'key') === 'name') {
                        if ($queue !== null) {
                            return null;
                        }
                        $queue = $this->stringArgument($option);
                    }
                }
            } elseif ($this->attribute($call, 'method') === 'setCallback') {
                if ($callback !== null) {
                    return null;
                }
                if ($options->count() === 2 && $this->stringArgument($options[1]) === 'execute') {
                    $callback = $this->argumentService($options[0]);
                }
            }
        }
        if ($queue === null || $callback === null || !$this->hasClassSuffix($callback, self::CALLBACK)) {
            return null;
        }
        $args = $this->children($callback)->argument;
        $class = $this->className($this->argumentService($args[0]));
        $method = $this->stringArgument($args[1]);

        return $class !== '' && $method !== null ? ['class' => $class, 'method' => $method, 'queue' => $queue] : null;
    }

    private function definition(string $id): ?SimpleXMLElement
    {
        $seen = [];
        while (isset($this->definitions[$id]) && !isset($seen[$id])) {
            $definition = $this->definitions[$id];
            $alias = $this->attribute($definition, 'alias');
            if ($alias === '') {
                return $definition;
            }
            $seen[$id] = true;
            $id = $alias;
        }

        return null;
    }

    private function children(SimpleXMLElement $node): SimpleXMLElement
    {
        return $node->children($this->namespace);
    }

    private function className(?SimpleXMLElement $definition): string
    {
        return ltrim($this->attribute($definition, 'class'), '\\');
    }

    private function hasClassSuffix(?SimpleXMLElement $definition, string $suffix): bool
    {
        return str_ends_with('\\' . $this->className($definition), $suffix);
    }

    private function attribute(?SimpleXMLElement $node, string $key): string
    {
        return (string) ($node?->attributes()[$key] ?? '');
    }

    private function reference(?SimpleXMLElement $arg): string
    {
        return $this->attribute($arg, 'type') === 'service' ? $this->attribute($arg, 'id') : '';
    }

    private function inlineService(SimpleXMLElement $node): ?SimpleXMLElement
    {
        $services = $this->children($node)->service;

        return $services->count() === 1 ? $services[0] : null;
    }

    private function argumentService(?SimpleXMLElement $arg): ?SimpleXMLElement
    {
        if ($arg === null || $this->attribute($arg, 'type') !== 'service') {
            return null;
        }
        $id = $this->reference($arg);

        return $id === '' ? $this->inlineService($arg) : $this->definition($id);
    }

    private function stringArgument(?SimpleXMLElement $arg): ?string
    {
        if ($arg === null || !in_array($this->attribute($arg, 'type'), ['', 'string'], true)) {
            return null;
        }
        $value = trim((string) $arg);

        return $value !== '' ? $value : null;
    }
}
