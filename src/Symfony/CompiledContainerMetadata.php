<?php

declare(strict_types=1);

namespace PhpCallGraph\Symfony;

use PhpParser\Error;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt\Return_;
use PhpParser\ParserFactory;
use RuntimeException;
use SimpleXMLElement;

final class CompiledContainerMetadata
{
    private const COLLECTION = '\DeploymentInfo\ResourcesCollections\OldSoundConsumersCollection';
    private const WRAPPER = '\RemoteTransportBundle\Client\ServiceWrapper';
    private const ROUTER = '\RemoteTransportBundle\Client\Transport\Router\SimpleRouter';
    private const TRANSPORT = '\RemoteTransportRabbitMqBridgeBundle\Client\Transport\Async';
    private const CALLBACK = '\RemoteTransportRabbitMqBridgeBundle\Server\Transport\AsyncCallback';
    private const MESSAGE_BUS = 'Symfony\Component\Messenger\MessageBus';
    private const SEND_MESSAGE = 'Symfony\Component\Messenger\Middleware\SendMessageMiddleware';
    private const HANDLER_DESCRIPTOR = 'Symfony\Component\Messenger\Handler\HandlerDescriptor';
    private const EVENT_DISPATCHER = 'Symfony\Component\EventDispatcher\EventDispatcher';

    private readonly SimpleXMLElement $xml;
    private readonly string $namespace;
    /** @var array<string, SimpleXMLElement|null> */
    private array $definitions = [];
    /** @var array<string, list<string>>|null */
    private ?array $senders = null;
    /** @var array<string, array<string, list<array{class: string, method: string, transport: ?string}>>>|null */
    private ?array $handlers = null;
    /** @var array<string, array{queue: ?string}|null> */
    private array $transports = [];

    private function __construct(string $source)
    {
        if (!function_exists('simplexml_load_string')) {
            throw new RuntimeException('The SimpleXML extension is required to read a compiled container.');
        }
        $xml = @simplexml_load_string($source, SimpleXMLElement::class, LIBXML_NONET);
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

    public static function extract(string $source, string|false $routes): array
    {
        $container = new self($source);
        $services = $container->services();
        [$proxies, $unsupportedProxies] = $container->proxies();
        $senders = $container->messengerSenders();
        $handlers = $container->messengerHandlers();
        $buses = $senders === [] ? [] : $container->messengerBuses($handlers);
        $arguments = $container->constructorArguments($proxies, $buses);

        return [
            'services' => $services,
            'unsupportedProxies' => $unsupportedProxies,
            'arguments' => $arguments,
            'consumers' => $container->consumers(),
            'senders' => $senders,
            'handlers' => $handlers,
            'transports' => array_filter($container->transports),
            'taggedEntries' => iterator_to_array($container->taggedEntries(), false),
            'controllers' => iterator_to_array($container->controllers($routes, $services)),
        ];
    }

    /** @return array<string, string> */
    private function services(): array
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

    /** @return array{array<string, string>, int} */
    private function proxies(): array
    {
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
        return [$proxies, $unsupported];
    }

    /** @return array<string, string> */
    private function messengerBuses(array $handlers): array
    {
        $buses = [];
        foreach (array_keys($handlers) as $bus) {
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
        return $buses;
    }

    /**
     * @param array<string, string> $proxies
     * @param array<string, string> $buses
     * @return array<string, array<string, list<array<int|string, string>>>>
     */
    private function constructorArguments(array $proxies, array $buses): array
    {
        $definitions = ['di' => [], 'proxy' => [], 'messenger' => []];

        // Every instance, including inline services and factory-created instances, contributes to ambiguity.
        foreach ($this->xml->xpath('//*[local-name()="service"][@class]') ?: [] as $service) {
            $class = $this->className($service);

            if ($class === '' || $this->attribute($service, 'abstract') === 'true') {
                continue;
            }

            $arguments = ['di' => [], 'proxy' => [], 'messenger' => []];
            $children = $this->children($service);

            if ($children->factory->count() === 0) {
                $position = 0;
                foreach ($children->argument as $arg) {
                    $key = $this->attribute($arg, 'key');
                    $key = $key === '' ? $position : $key;
                    $target = $this->argumentService($arg);
                    $id = $this->attribute($target, 'id');
                    $arguments['proxy'][$key] = $proxies[$id] ?? '';
                    $arguments['messenger'][$key] = $buses[$id] ?? '';
                    $isDirect = $target !== null
                        && $this->children($target)->factory->count() === 0
                        && $this->attribute($target, 'abstract') !== 'true';
                    $arguments['di'][$key] = $isDirect ? $this->className($target) : '';
                    ++$position;
                }
            }

            foreach ($arguments as $kind => $args) {
                $definitions[$kind][$class][] = $args;
            }
        }

        foreach ($definitions as $kind => $classes) {
            $definitions[$kind] = array_filter($classes, static function (array $services): bool {
                foreach ($services as $args) {
                    foreach ($args as $target) {
                        if ($target !== '') {
                            return true;
                        }
                    }
                }

                return false;
            });
        }

        return $definitions;
    }

    /** @return array<string, array{class: string, method: string, queue: string}|null> */
    private function consumers(): array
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
        return $consumers;
    }

    /** @return iterable<array{string, string, string, string}> */
    private function taggedEntries(): iterable
    {
        foreach ($this->definitions as $id => $service) {
            $class = $this->className($service);

            if ($service === null || $class === '' || $this->attribute($service, 'abstract') === 'true') {
                continue;
            }

            if ($id === 'event_dispatcher' || $class === self::EVENT_DISPATCHER) {
                yield from $this->dispatcherListeners($service);
            }

            $commands = [];
            foreach ($this->children($service)->tag as $tag) {
                $name = $this->attribute($tag, 'name');

                if ($name === 'console.command') {
                    $commands[$this->attribute($tag, 'command')] = true;
                } elseif ($name === 'kernel.event_listener') {
                    $event = $this->attribute($tag, 'event');
                    $method = $this->attribute($tag, 'method');

                    if ($event !== '' && $method !== '') {
                        yield [$class, $method, 'listener', $event];
                    }
                }
            }

            if ($commands !== []) {
                unset($commands['']);
                foreach (array_keys($commands ?: [$id => true]) as $label) {
                    yield [$class, 'execute', 'command', (string) $label];
                }
            }
        }
    }

    /** @return iterable<array{string, string, string, string}> */
    private function dispatcherListeners(SimpleXMLElement $dispatcher): iterable
    {
        foreach ($this->children($dispatcher)->call as $call) {

            if ($this->attribute($call, 'method') !== 'addListener') {
                continue;
            }

            $args = $this->children($call)->argument;
            $event = $this->stringArgument($args[0] ?? null);
            $callback = $args[1] ?? null;

            if ($event === null || $this->attribute($callback, 'type') !== 'collection') {
                continue;
            }

            $parts = $this->children($callback)->argument;

            if ($parts->count() !== 2) {
                continue;
            }

            $service = $this->attribute($parts[0], 'type') === 'service_closure'
                ? $this->definition($this->attribute($parts[0], 'id'))
                : $this->argumentService($parts[0]);
            $class = $this->className($service);
            $method = $this->stringArgument($parts[1]);

            if ($class !== '' && $method !== null && $this->attribute($service, 'abstract') !== 'true') {
                yield [$class, $method, 'listener', $event];
            }
        }
    }

    /**
     * @param array<string, string> $services
     * @return iterable<array{string, string, string, string}>
     */
    private function controllers(string|false $source, array $services): iterable
    {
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
                    $class = $services[$service] ?? ltrim($service, '\\');
                    yield [$class, $action, 'controller', $route->key->value];
                }
            }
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
            : ($wrapper === null ? null : $this->argumentService($this->children($wrapper)->argument[0] ?? null));
        if (!$this->hasClassSuffix($wrapper, self::WRAPPER) || !$this->hasClassSuffix($transport, self::TRANSPORT)) {
            return null;
        }

        $router = $this->argumentService($args[1] ?? null);
        if ($router === null || !$this->hasClassSuffix($router, self::ROUTER)) {
            return null;
        }
        $routerArgs = $this->children($router)->argument;
        $serviceId = $this->stringArgument($routerArgs[0] ?? null);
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
                $queue = $this->stringArgument($args[1] ?? null);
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
        $class = $this->className($this->argumentService($args[0] ?? null));
        $method = $this->stringArgument($args[1] ?? null);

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
