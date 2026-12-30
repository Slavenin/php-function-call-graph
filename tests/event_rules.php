<?php

declare(strict_types=1);

use PhpCallGraph\Analysis\ComposerVendors;
use PhpCallGraph\Analysis\ProjectIndexer;
use PhpCallGraph\Cache\MetadataCache;
use PhpCallGraph\Console\AppRules;
use PhpCallGraph\Output\SqliteWriter;
use PhpCallGraph\Symfony\CompiledContainer;
use PhpCallGraph\Web\GraphReader;
use Symfony\Component\Yaml\Yaml;

require dirname(__DIR__) . '/vendor/autoload.php';

function check(mixed $actual, mixed $expected): void
{
    if ($actual !== $expected) {
        throw new RuntimeException(var_export(compact('actual', 'expected'), true));
    }
}

$project = sys_get_temp_dir() . '/call-graph-events-' . bin2hex(random_bytes(6));
mkdir($project, 0700, true);
$file = $project . '/fixture.php';
$xml = $project . '/app.xml';
$db = $project . '/graph.sqlite';
$cache = $project . '/cache';

try {
    file_put_contents($file, <<<'PHP'
    <?php
    namespace Fixture;

    class BaseEvent {}
    final class Created extends BaseEvent {}
    final class Different {}
    final class Message {}
    final class Normal {}
    final class Listener
    {
        public function receive(BaseEvent $event): void {}
        public function other(BaseEvent $event): void {}
        public function outdated(Different $event): void {}
        public function worker(): void {}
    }
    final class Source
    {
        public function __construct(private object $first, private object $second, private object $bus) {}
        public function single(): void { $this->first->dispatch(new Created()); }
        public function named(): void
        {
            $event = new Created();
            $this->second->dispatch(eventName: Created::class, event: $event);
        }
        public function alias(): void { $this->second->dispatch(new Created(), 'alias.created'); }
        public function dynamic(string $name): void { $this->second->dispatch(new Created(), $name); }
        public function unproven(Created $event): void { $this->first->dispatch($event); }
        public function publish(): void { $this->bus->dispatch(new Message()); }
        public function normal(): void { $this->bus->dispatch(new Normal()); }
        public function save(): void {}
    }
    PHP);
    $containerXml = <<<'XML'
    <container xmlns="http://symfony.com/schema/dic/services">
      <services>
        <service id="source" class="Fixture\Source">
          <argument type="service" id="event_dispatcher"/>
          <argument type="service" id="second.alias"/>
          <argument type="service" id="bus"/>
        </service>
        <service id="event_dispatcher" alias="primary"/>
        <service id="primary" class="CustomDispatcher">
          <call method="addListener">
            <argument>Fixture\Created</argument>
            <argument type="collection"><argument type="service_closure" id="listener.alias"/><argument>receive</argument></argument>
          </call>
          <call method="addListener">
            <argument>Fixture\Created</argument>
            <argument type="collection"><argument type="service" id="listener"/><argument>outdated</argument></argument>
          </call>
          <call method="addListener">
            <argument>Fixture\Created</argument>
            <argument type="collection"><argument type="service" id="listener"/><argument>removed</argument></argument>
          </call>
          <call method="addListener">
            <argument>string.event</argument>
            <argument type="collection"><argument type="service" id="listener"/><argument>outdated</argument></argument>
          </call>
        </service>
        <service id="second.alias" alias="second"/>
        <service id="second" class="Symfony\Component\EventDispatcher\EventDispatcher">
          <call method="addListener">
            <argument>alias.created</argument>
            <argument type="collection"><argument type="service" id="listener"/><argument>other</argument></argument>
          </call>
        </service>
        <service id="listener.alias" alias="listener"/>
        <service id="listener" class="Fixture\Listener">
          <tag name="kernel.event_listener" event="Fixture\Created" method="receive"/>
          <tag name="kernel.event_listener" event="Fixture\Created" method="other" dispatcher="second.alias"/>
        </service>
        <service id="bus" class="Symfony\Component\Messenger\MessageBus">
          <argument type="iterator"><argument type="service" id="custom.send"/><argument type="service" id="standard.send"/></argument>
        </service>
        <service id="custom.send" class="Symfony\Component\Messenger\Middleware\SendMessageMiddleware"><argument type="service" id="locator"/></service>
        <service id="standard.send" class="Symfony\Component\Messenger\Middleware\SendMessageMiddleware"><argument type="service" id="messenger.senders_locator"/></service>
        <service id="locator" class="CustomLocator">
          <argument type="service" id="messenger.transport.fallback"/>
          <argument type="collection">
            <argument key="known" type="service" id="transport.alias"/>
            <argument key="unresolved" type="service" id="absent"/>
          </argument>
        </service>
        <service id="transport.alias" alias="messenger.transport.marked"/>
        <service id="messenger.transport.marked" class="Symfony\Component\Messenger\Transport\TransportInterface"><argument>amqp://local/vhost/physical</argument></service>
        <service id="messenger.transport.fallback" class="Symfony\Component\Messenger\Transport\TransportInterface"><argument>amqp://local/vhost/secondary</argument></service>
        <service id="messenger.senders_locator" class="Symfony\Component\Messenger\Transport\Sender\SendersLocator">
          <argument type="collection">
            <argument key="Fixture\Message" type="collection"><argument>fallback</argument></argument>
            <argument key="Fixture\Normal" type="collection"><argument>fallback</argument></argument>
          </argument>
        </service>
        <service id="bus.messenger.handlers_locator" class="Symfony\Component\Messenger\Handler\HandlersLocator">
          <argument type="collection">
            <argument key="Fixture\Message" type="iterator"><argument type="service" id="worker"/></argument>
            <argument key="Fixture\Normal" type="iterator"><argument type="service" id="worker"/></argument>
          </argument>
        </service>
        <service id="worker" class="Symfony\Component\Messenger\Handler\HandlerDescriptor">
          <argument type="collection"><argument type="service" id="listener"/><argument>worker</argument></argument>
        </service>
      </services>
    </container>
    XML;
    file_put_contents($xml, $containerXml);
    $config = [
        'sender_locators' => ['custom' => ['bus' => 'bus', 'locator' => 'locator', 'message' => 'Fixture\Message',
            'map_argument' => 1, 'fallback_argument' => 0, 'other_messages' => 'continue']],
        'transitions' => [[
            'from' => 'Fixture\Source::save', 'to' => 'Fixture\Listener::receive',
            'route' => 'events.created', 'event' => 'Fixture\Created', 'dispatcher' => 'event_dispatcher',
            'sender' => 'custom', 'key' => 'known',
        ]],
    ];
    $rules = AppRules::read(['app' => $config])['app'];
    foreach ([['sender_locators' => null], ['transitions' => null], ['invalid' => true],
        ['transitions' => [['from' => 'a()', 'to' => 'b()', 'route' => 'r', 'sender' => 'unknown']]]] as $invalid) {
        try {
            AppRules::read(['app' => $invalid]);
            throw new LogicException('Expected invalid app_rules to fail.');
        } catch (RuntimeException) {}
    }
    $index = (new ProjectIndexer())->index($project, false, [], cacheDir: $cache);
    $metadata = new MetadataCache(true, $cache);
    $literal = new CompiledContainer($xml, $metadata);
    check(iterator_to_array($literal->asyncEdges($index)), []);
    $stale = $literal->warnings($index);
    check(count($stale), 2);
    check(str_contains(implode(' ', $stale), '::removed'), true);
    check(str_contains(implode(' ', $stale), '::outdated expects Fixture\Different'), true);
    $resolved = new CompiledContainer($xml, $metadata, $rules);
    $list = iterator_to_array($resolved->edges($index));
    $targets = [];
    foreach ($list as $edge) {
        $targets[$edge->from][] = [$edge->kind, $edge->to, $edge->route, $edge->queue, $edge->transport];
    }
    check($targets['Fixture\Source::single'], [['call', 'Fixture\Listener::receive', null, null, null]]);
    check($targets['Fixture\Source::named'], [['call', 'Fixture\Listener::other', null, null, null]]);
    check($targets['Fixture\Source::alias'], [['call', 'Fixture\Listener::other', null, null, null]]);
    check(isset($targets['Fixture\Source::dynamic']), false);
    check(isset($targets['Fixture\Source::unproven']), false);
    check($targets['Fixture\Source::publish'], [['async', 'Fixture\Listener::worker', 'marked', 'physical', null]]);
    check($targets['Fixture\Source::normal'], [['async', 'Fixture\Listener::worker', 'fallback', 'secondary', null]]);
    check($targets['Fixture\Source::save'], [['async', 'Fixture\Listener::receive', 'events.created', 'physical', 'marked']]);
    $entries = array_column(iterator_to_array($resolved->entries($index)), 'label');
    check(in_array('marked', $entries, true) && in_array('fallback', $entries, true), true);

    $rules['transitions'][0]['key'] = 'unlisted';
    $fallback = new CompiledContainer($xml, $metadata, $rules);
    check(array_column(iterator_to_array($fallback->asyncEdges($index)), 'queue'), ['secondary', 'secondary', 'secondary']);
    $rules['transitions'][0]['key'] = 'unresolved';
    $unknown = new CompiledContainer($xml, $metadata, $rules);
    check(array_column(iterator_to_array($unknown->asyncEdges($index)), 'from'), ['Fixture\Source::normal']);
    check(count($unknown->diagnostics()), 1);
    $rules['transitions'][0]['key'] = 'known';
    $rules['transitions'][0]['dispatcher'] = 'second';
    $wrongBus = new CompiledContainer($xml, $metadata, $rules);
    check(array_column(iterator_to_array($wrongBus->asyncEdges($index)), 'from'), ['Fixture\Source::normal']);

    $writer = new SqliteWriter();
    $vendors = new ComposerVendors($project, false);
    $parallelXml = $project . '/parallel.xml';
    file_put_contents($parallelXml, str_replace('messenger.transport.marked', 'messenger.transport.parallel', $containerXml));
    $parallel = new CompiledContainer($parallelXml, $metadata, $config);
    $writer->write($db, null, $index, $vendors, $project,
        ['app' => [$xml, $resolved], 'other' => [$xml, $literal], 'parallel' => [$parallelXml, $parallel]]);
    $app = new GraphReader($db, 'app');
    $other = new GraphReader($db, 'other');
    check(count($app->warnings()), 6);
    $id = $app->search('Source::save')[0]['id'];
    check(array_column($app->neighbors($id, 1)['slice']->edges, 'transport'), ['marked']);
    check($other->neighbors($id, 1)['slice']->edges, []);
    $all = new GraphReader($db);
    $handler = $all->search('Listener::receive')[0]['id'];
    $transports = array_filter(array_column($all->overview($handler, 1)['slice']->edges, 'transport'));
    sort($transports);
    check($transports, ['marked', 'parallel']);

    $settings = $project . '/test.yaml';
    $cliDb = $project . '/cli.sqlite';
    file_put_contents($settings, Yaml::dump([
        'project' => $project, 'out' => $cliDb, 'format' => 'sqlite', 'cache' => false, 'progress' => false,
        'app_containers' => ['app' => $xml], 'app_rules' => ['app' => $config],
    ], 7));
    $process = proc_open([PHP_BINARY, dirname(__DIR__) . '/bin/php-call-graph', '--config=' . $settings], [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes);
    $log = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    check(proc_close($process), 0);
    check(str_contains($log, 'Warning: Symfony container for app may be out of date.'), true);
    $cli = new PDO('sqlite:' . $cliDb);
    check($cli->query("SELECT route, transport, queue FROM async WHERE route = 'events.created'")->fetchAll(PDO::FETCH_NUM),
        [['events.created', 'marked', 'physical']]);

    $clean = str_replace(['<argument>outdated</argument>', '<argument>removed</argument>'], '<argument>receive</argument>', $containerXml);
    file_put_contents($xml, $clean);
    $index = (new ProjectIndexer())->index($project, false, [], cacheDir: $cache);
    $new = new CompiledContainer($xml, $metadata);
    check($new->warnings($index), []);
    $writer->write($db, null, $index, $vendors, $project, ['app' => [$xml, $new]]);
    check((new GraphReader($db))->warnings(), []);
} finally {
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($project, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($files as $item) {
        $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
    }
    rmdir($project);
}

echo "Event and app rules checks passed.\n";
