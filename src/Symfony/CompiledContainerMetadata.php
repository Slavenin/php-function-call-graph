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
    private const HANDLE_MESSAGE = 'Symfony\Component\Messenger\Middleware\HandleMessageMiddleware';
    private const SENDERS_LOCATOR = 'Symfony\Component\Messenger\Transport\Sender\SendersLocator';
    private const HANDLERS_LOCATOR = 'Symfony\Component\Messenger\Handler\HandlersLocator';
    private const HANDLER_DESCRIPTOR = 'Symfony\Component\Messenger\Handler\HandlerDescriptor';
    private const EVENT_DISPATCHER = 'Symfony\Component\EventDispatcher\EventDispatcher';
    private const RABBIT_PRODUCER = 'OldSound\RabbitMqBundle\RabbitMq\Producer';
    private const RABBIT_CONSUMER = 'OldSound\RabbitMqBundle\RabbitMq\Consumer';
    private const RABBIT_BATCH_CONSUMER = 'OldSound\RabbitMqBundle\RabbitMq\BatchConsumer';

    private readonly SimpleXMLElement $xml;
    private readonly string $namespace;
    /** @var array<string, SimpleXMLElement|null> */
    private array $definitions = [];
    /** @var array<string, list<string>>|null */
    private ?array $senders = null;
    /** @var array<string, true> */
    private array $senderTypes = [];
    private bool $senderMapKnown = false;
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

    public static function extract(string $source, string|false $routes, array $locatorRules = []): array
    {
        $container = new self($source);
        $services = $container->services();
        [$proxies, $unsupportedProxies] = $container->proxies();
        $senders = $container->messengerSenders();
        $handlers = $container->messengerHandlers();
        $buses = $container->messengerBuses($handlers);
        $locators = $container->senderLocators($locatorRules, $buses);
        $listeners = $container->eventListeners();
        $consumers = $container->consumers();
        $rabbit = $container->directRabbitRoutes($consumers);
        $arguments = $container->constructorArguments($proxies, $buses, $rabbit['producers'], $listeners);

        return [
            'services' => $services,
            'unsupportedProxies' => $unsupportedProxies,
            'arguments' => $arguments,
            'consumers' => $consumers,
            'rabbit' => $rabbit,
            'buses' => $buses,
            'locators' => $locators,
            'listeners' => $listeners,
            'dispatcherAliases' => $container->dispatcherAliases($listeners),
            'senderTypes' => $container->senderTypes,
            'standardLocator' => $container->senderMapKnown ? $container->attribute($container->definition('messenger.senders_locator'), 'id') : null,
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

    /** @return array<string, list<array{string, ?string}>> */
    private function messengerBuses(array $handlers): array
    {
        $buses = [];
        foreach ($this->definitions as $bus => $service) {
            if ($this->className($service) !== self::MESSAGE_BUS) {
                continue;
            }
            $stack = $this->children($service)->argument[0] ?? null;

            if ($stack === null) {
                continue;
            }
            $buses[$bus] = [];
            foreach ($this->children($stack)->argument as $middleware) {
                $service = $this->argumentService($middleware);
                $class = $this->className($service);

                if ($class !== self::SEND_MESSAGE && $class !== self::HANDLE_MESSAGE) {
                    continue;
                }
                $locator = $this->argumentService($this->children($service)->argument[0] ?? null);
                $id = $this->attribute($locator, 'id');

                if ($class === self::SEND_MESSAGE) {
                    $buses[$bus][] = ['send', $id === '' ? null : $id];
                } else {
                    $known = isset($handlers[$bus]) && $id === $bus . '.messenger.handlers_locator'
                        && $this->className($locator) === self::HANDLERS_LOCATOR;
                    $buses[$bus][] = ['handle', $known ? $id : null];
                }
            }
        }
        return $buses;
    }

    private function senderLocators(array $rules, array $buses): array
    {
        $result = [];
        foreach ($rules as $name => $rule) {
            $bus = $rule['bus'];
            $locator = $this->definition($rule['locator']);
            $id = $this->attribute($locator, 'id');

            if ($id === '' || !in_array(['send', $id], $buses[$bus] ?? [], true)) {
                continue;
            }
            $args = $this->children($locator)->argument;
            $map = $args[$rule['map_argument']] ?? null;

            if ($map === null || $this->attribute($map, 'type') !== 'collection') {
                continue;
            }
            $transports = [];
            foreach ($this->children($map)->argument as $option) {
                $key = $this->attribute($option, 'key');

                if ($key === '') {
                    continue 2;
                }
                $transports[$key] = array_key_exists($key, $transports) ? null : $this->transportReference($option);
            }
            $fallback = isset($rule['fallback_argument']) ? $this->transportReference($args[$rule['fallback_argument']] ?? null) : null;
            $result[$name] = [
                'bus' => $bus,
                'id' => $id,
                'message' => $rule['message'],
                'continue' => ($rule['other_messages'] ?? null) === 'continue',
                'map' => $transports,
                'fallback' => $fallback,
            ];
        }

        return $result;
    }

    private function transportReference(?SimpleXMLElement $arg): ?string
    {
        $id = $this->attribute($this->argumentService($arg), 'id');
        $prefix = 'messenger.transport.';
        $name = str_starts_with($id, $prefix) ? substr($id, strlen($prefix)) : null;

        return $name !== null && $this->messengerTransport($name) !== null ? $name : null;
    }

    /**
     * @param array<string, string> $proxies
     * @param array<string, list<array{string, ?string}>> $buses
     * @return array<string, array<string, list<array<int|string, string>>>>
     */
    private function constructorArguments(array $proxies, array $buses, array $producers, array $listeners): array
    {
        $definitions = ['di' => [], 'proxy' => [], 'messenger' => [], 'rabbit' => [], 'dispatcher' => []];

        // Every instance, including inline services and factory-created instances, contributes to ambiguity.
        foreach ($this->xml->xpath('//*[local-name()="service"][@class]') ?: [] as $service) {
            $class = $this->className($service);

            if ($class === '' || $this->attribute($service, 'abstract') === 'true') {
                continue;
            }

            $arguments = ['di' => [], 'proxy' => [], 'messenger' => [], 'rabbit' => [], 'dispatcher' => []];
            $children = $this->children($service);

            if ($children->factory->count() === 0) {
                $position = 0;
                foreach ($children->argument as $arg) {
                    $key = $this->attribute($arg, 'key');
                    $key = $key === '' ? $position : $key;
                    $target = $this->argumentService($arg);
                    $id = $this->attribute($target, 'id');
                    $arguments['proxy'][$key] = $proxies[$id] ?? '';
                    $arguments['messenger'][$key] = isset($buses[$id]) ? $id : '';
                    $arguments['rabbit'][$key] = isset($producers[$id]) ? $id : '';
                    $isDirect = $target !== null
                        && $this->children($target)->factory->count() === 0
                        && $this->attribute($target, 'abstract') !== 'true';
                    $arguments['dispatcher'][$key] = $isDirect && isset($listeners[$id]) ? $id : '';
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
                    $consumer = $this->consumer((string) $id);

                    if ($consumer !== null) {
                        $consumers[$id] = $consumer;
                    }
                }
            }
        }
        return $consumers;
    }

    private function directRabbitRoutes(array &$consumers): array
    {
        $producers = $bindings = [];
        foreach ($this->definitions as $id => $service) {
            $class = $this->className($service);

            if (!in_array($class, [self::RABBIT_PRODUCER, self::RABBIT_CONSUMER, self::RABBIT_BATCH_CONSUMER], true)) {
                continue;
            }
            $producer = $class === self::RABBIT_PRODUCER;
            $method = $producer ? 'setDefaultRoutingKey' : 'setRoutingKey';
            $children = $this->children($service);
            $connection = $this->attribute($this->argumentService($children->argument[0] ?? null), 'id');

            if ($connection === '' || $children->factory->count() !== 0 || $this->attribute($service, 'abstract') === 'true'
                || !in_array($this->attribute($children->argument[0], 'key'), ['', '$conn'], true)
                || isset($children->argument[1]) && $this->attribute($children->argument[1], 'type') !== 'null') {
                continue;
            }
            $settings = $this->rabbitSettings($service, $producer ? ['setExchangeOptions', $method]
                : ['setExchangeOptions', 'setQueueOptions', 'setCallback', $method]);

            if ($settings === null) {
                continue;
            }
            $exchange = $this->rabbitOptions($settings['setExchangeOptions'] ?? null);
            $route = $this->rabbitString($exchange['name'] ?? null);
            $type = $this->rabbitString($exchange['type'] ?? null);
            $key = $type === 'direct' && array_key_exists($method, $settings) ? $this->rabbitString($settings[$method]) : '';

            if ($route === null || $route === '' || !in_array($type, ['direct', 'fanout'], true) || $key === null) {
                continue;
            }

            if ($producer) {
                $producers[$id] = compact('connection', 'route', 'type', 'key');
                continue;
            }
            $options = $this->rabbitOptions($settings['setQueueOptions'] ?? null);
            $queue = $this->rabbitString($options['name'] ?? null);
            $callback = isset($settings['setCallback']) ? $this->children($settings['setCallback'])->argument : null;

            if ($queue === null || $queue === '' || $callback?->count() !== 2) {
                continue;
            }
            $handler = $this->argumentService($callback[0]);
            $action = $this->rabbitString($callback[1]);
            $handlerClass = $this->className($handler);

            if ($handlerClass === '' || $action === null || $action === '') {
                continue;
            }
            $target = $this->hasClassSuffix($handler, self::CALLBACK) ? $this->consumer($id)
                : ['class' => $handlerClass, 'method' => $action, 'queue' => $queue];

            if ($target === null || (array_key_exists($id, $consumers) && $consumers[$id] !== $target)) {
                continue;
            }
            $consumers[$id] = $target;
            $keys = [$key];

            if ($type === 'direct' && isset($options['routing_keys'])) {
                $configured = $this->rabbitOptions($options['routing_keys'], false);

                if ($configured === null) {
                    continue;
                }

                if ($configured !== []) {
                    $keys = array_map($this->rabbitString(...), $configured);
                }
            }

            if (!in_array(null, $keys, true)) {
                foreach ($keys as $binding) {
                    $bindings[$connection][$type][$route][$binding][] = $target;
                }
            }
        }

        return compact('producers', 'bindings');
    }

    /** @param list<string> $methods */
    private function rabbitSettings(SimpleXMLElement $service, array $methods): ?array
    {
        $settings = [];
        foreach ($this->children($service)->call as $call) {
            $method = $this->attribute($call, 'method');

            if (!in_array($method, $methods, true)) {
                continue;
            }
            $args = $this->children($call)->argument;

            if (isset($settings[$method]) || $args->count() !== 1) {
                return null;
            }
            $settings[$method] = $args[0];
        }

        return $settings;
    }

    private function rabbitOptions(?SimpleXMLElement $collection, bool $named = true): ?array
    {
        if ($collection === null || $this->attribute($collection, 'type') !== 'collection') {
            return null;
        }
        $options = [];
        foreach ($this->children($collection)->argument as $option) {
            $key = $this->attribute($option, 'key');

            if ($named && ($key === '' || isset($options[$key]))) {
                return null;
            }

            if ($named) {
                $options[$key] = $option;
            } else {
                $options[] = $option;
            }
        }

        return $options;
    }

    private function rabbitString(?SimpleXMLElement $arg): ?string
    {
        if ($arg === null || !in_array($this->attribute($arg, 'type'), ['', 'string'], true)) {
            return null;
        }
        $value = (string) $arg;

        return str_contains($value, '%') ? null : $value;
    }

    /** @return iterable<array{string, string, string, string}> */
    private function taggedEntries(): iterable
    {
        foreach ($this->definitions as $id => $service) {
            $class = $this->className($service);

            if ($service === null || $class === '' || $this->attribute($service, 'abstract') === 'true') {
                continue;
            }

            $commands = [];
            foreach ($this->children($service)->tag as $tag) {
                $name = $this->attribute($tag, 'name');

                if ($name === 'console.command') {
                    $commands[$this->attribute($tag, 'command')] = true;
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

    /** @return array<string, array<string, list<array{string, string}>>> */
    private function eventListeners(): array
    {
        $dispatchers = [];
        $main = $this->attribute($this->definition('event_dispatcher'), 'id') ?: 'event_dispatcher';
        foreach ($this->definitions as $id => $service) {
            $class = $this->className($service);

            if ($class === '' || $this->attribute($service, 'abstract') === 'true') {
                continue;
            }

            if ($id === $main || $class === self::EVENT_DISPATCHER) {
                $dispatchers[$id] ??= [];
            }
            foreach ($this->children($service)->tag as $tag) {
                if ($this->attribute($tag, 'name') !== 'kernel.event_listener') {
                    continue;
                }
                $dispatcher = $this->attribute($tag, 'dispatcher');
                $event = $this->attribute($tag, 'event');
                $method = $this->attribute($tag, 'method');

                if ($event === '' || $method === '') {
                    continue;
                }
                $target = $dispatcher === '' ? $main : $this->attribute($this->definition($dispatcher), 'id');

                if ($target !== '') {
                    $dispatchers[$target][$event][$class . '::' . strtolower($method)] = [$class, $method];
                }
            }
        }
        foreach ($dispatchers as $id => &$events) {
            $service = $this->definition($id);

            if ($service !== null) {
                foreach ($this->dispatcherListeners($service) as [$class, $method, $event]) {
                    $events[$event][$class . '::' . strtolower($method)] = [$class, $method];
                }
            }
            $events = array_map(array_values(...), $events);
        }
        unset($events);

        return $dispatchers;
    }

    private function dispatcherAliases(array $listeners): array
    {
        $aliases = [];
        foreach ($this->definitions as $id => $service) {
            if ($this->attribute($service, 'alias') !== '') {
                $target = $this->attribute($this->definition($id), 'id');

                if (isset($listeners[$target])) {
                    $aliases[$id] = $target;
                }
            }
        }

        return $aliases;
    }

    /** @return iterable<array{string, string, string}> */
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
                yield [$class, $method, $event];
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

        if ($map === null || $this->className($locator) !== self::SENDERS_LOCATOR || $this->attribute($map, 'type') !== 'collection') {
            return $this->senders;
        }
        $this->senderMapKnown = true;
        foreach ($this->children($map)->argument as $message) {
            $type = ltrim($this->attribute($message, 'key'), '\\');

            if ($type === '') {
                $this->senderMapKnown = false;
                continue;
            }
            $names = $this->children($message)->argument;

            if ($names->count() !== 0 || !in_array($this->attribute($message, 'type'), ['collection', 'iterator'], true)) {
                $this->senderTypes[$type] = true;
            }
            foreach ($names as $sender) {
                $name = $this->stringArgument($sender);

                if ($name !== null && str_starts_with($name, 'messenger.transport.')) {
                    $name = substr($name, strlen('messenger.transport.'));
                }
                $name ??= $this->transportReference($sender);

                if ($name !== null && $this->messengerTransport($name) !== null) {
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

        $environmentDsn = preg_match('~^%env\((?:resolve:)?(?:RABBITMQ|AMQP)_URL\)%~i', $dsn, $match) === 1;
        $amqp = $environmentDsn || preg_match('~^amqps?://~i', $dsn) === 1;

        if (!$amqp && !preg_match('~^(?:redis(?:s)?|doctrine|sqs|beanstalkd)://~i', $dsn)) {
            return $this->transports[$name] = null;
        }

        return $this->transports[$name] = [
            'queue' => $this->messengerQueue($args[1] ?? null, $dsn, $amqp, $environmentDsn ? $match[0] : null),
        ];
    }

    private function messengerQueue(?SimpleXMLElement $options, string $dsn, bool $amqp, ?string $environmentPrefix): ?string
    {
        if ($options !== null && $this->attribute($options, 'type') !== 'collection') {
            return null;
        }
        $queues = null;
        foreach ($options === null ? [] : $this->children($options)->argument as $option) {
            if ($this->attribute($option, 'key') === 'queues') {
                if ($queues !== null || $this->attribute($option, 'type') !== 'collection') {
                    return null;
                }
                $queues = [];
                foreach ($this->children($option)->argument as $queue) {
                    $queues[$this->attribute($queue, 'key')] = true;
                }
            }
        }

        if (!$amqp) {
            return self::singleQueue($queues ?? []);
        }
        // Symfony selects the AMQP queue from DSN options and the configured queues.
        // Use a dummy host for an unresolved URL prefix. Only its static suffix is read.
        $url = $environmentPrefix === null ? $dsn : 'amqp://localhost' . substr($dsn, strlen($environmentPrefix));
        $parsed = parse_url($url);

        if ($parsed === false && !in_array($url, ['amqp://', 'amqps://'], true)) {
            return self::singleQueue($queues ?? []);
        }
        parse_str($parsed['query'] ?? '', $query);

        if (array_key_exists('queues', $query)) {
            if (!is_array($query['queues'])) {
                return null;
            }
            $queues = ($queues ?? []) + array_fill_keys(array_keys($query['queues']), true);
        }

        if ($queues !== null) {
            return self::singleQueue($queues);
        }
        $path = trim($parsed['path'] ?? '', '/');
        $segments = $path === '' ? [] : explode('/', $path);
        // An absolute DSN starts with a vhost. A suffix on a broker URL may
        // provide just the exchange when that URL already contains the vhost.
        $name = $segments[1] ?? ($environmentPrefix === null ? 'messages' : ($segments[0] ?? ''));

        return self::queueName($name);
    }

    private static function singleQueue(array $queues): ?string
    {
        return count($queues) === 1 ? self::queueName((string) array_key_first($queues)) : null;
    }

    private static function queueName(string $name): ?string
    {
        return $name !== '' && !preg_match('~[%/?#\x00-\x20\x7f]~', $name) ? $name : null;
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
