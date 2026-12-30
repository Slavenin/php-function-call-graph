<?php

declare(strict_types=1);

use PhpCallGraph\Analysis\ComposerVendors;
use PhpCallGraph\Analysis\ProjectIndexer;
use PhpCallGraph\Cache\MetadataCache;
use PhpCallGraph\Graph\CallGraphBuilder;
use PhpCallGraph\Graph\GraphEdge;
use PhpCallGraph\Output\SqliteWriter;
use PhpCallGraph\Symfony\CompiledContainer;
use PhpCallGraph\Web\GraphReader;

require dirname(__DIR__) . '/vendor/autoload.php';

function expectSame(mixed $expected, mixed $actual, string $test): void
{
    if ($expected !== $actual) {
        throw new RuntimeException($test . ', expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
}

$root = sys_get_temp_dir() . '/call-graph-dispatch-' . bin2hex(random_bytes(6));
mkdir($root, 0700);
$source = $root . '/fixture.php';
$xml = $root . '/first.xml';
$otherXml = $root . '/second.xml';
$emptyXml = $root . '/empty.xml';
$output = $root . '/graph.sqlite';
$cache = $root . '/cache';

try {
    file_put_contents($source, <<<'PHP'
    <?php
    namespace DispatchFixture;

    use Symfony\Component\Messenger\Stamp\TransportNamesStamp;

    interface Command {}
    abstract class BaseCommand implements Command {}
    final class One extends BaseCommand {}
    final class Two implements Command {}
    final class Routed implements Command {}
    final class Unrelated {}
    final class First { public function __invoke(): void {} }
    final class Second { public function execute(): void {} }
    final class Remote { public function __invoke(): void {} }
    final class Batch { public function batchExecute(): void {} }
    final class Publisher
    {
        public function __construct(private object $producer, private object $fanout) {}
        public function send(): void { $this->producer->publish('payload'); }
        public function sendNull(): void { $this->producer->publish('payload', null); }
        public function override(): void { $this->producer->publish(routingKey: 'secondary', msgBody: 'payload'); }
        public function dynamic(string $key): void { $this->producer->publish('payload', $key); }
        public function missing(): void { $this->producer->publish('payload', 'unbound'); }
        public function broadcast(string $key): void { $this->fanout->publish('payload', $key); }
    }
    final class Bus
    {
        public function __construct(private object $bus) {}
        public function submit(Command $request): void
        {
            $message = $request;
            try {
                $result = $this->bus->dispatch($message);
            } catch (\Throwable) {}
        }
        public function exact(): void { $this->bus->dispatch(new One()); }
        public function unknownSender(): void { $this->bus->dispatch(new Routed()); }
        public function overrideSender(): void { $this->bus->dispatch(new One(), [new TransportNamesStamp('other')]); }
        public function wrong(): void { $this->bus->dispatch(new Unrelated()); }
    }
    PHP);
    $build = static fn (string $services): string =>
        '<container xmlns="http://symfony.com/schema/dic/services"><services>' . $services . '</services></container>';
    $rabbit = <<<'XML'
    <service id="connection" class="FixtureConnection"/>
    <service id="foreign" class="FixtureConnection"/>
    <service id="connection.alias" alias="connection"/>
    <service id="publisher" class="DispatchFixture\Publisher">
      <argument type="service" id="producer.alias"/>
      <argument type="service" id="broadcast"/>
    </service>
    <service id="producer.alias" alias="producer"/>
    <service id="producer" class="OldSound\RabbitMqBundle\RabbitMq\Producer">
      <argument type="service" id="connection"/>
      <call method="setDefaultRoutingKey"><argument>primary</argument></call>
      <call method="setExchangeOptions"><argument type="collection">
        <argument key="name">jobs</argument><argument key="type">direct</argument>
      </argument></call>
    </service>
    <service id="broadcast" class="OldSound\RabbitMqBundle\RabbitMq\Producer">
      <argument type="service" id="connection"/>
      <call method="setExchangeOptions"><argument type="collection">
        <argument key="name">events</argument><argument key="type">fanout</argument>
      </argument></call>
    </service>
    <service id="old_sound_rabbit_mq.jobs_consumer" class="OldSound\RabbitMqBundle\RabbitMq\Consumer">
      <argument type="service" id="connection.alias"/>
      <call method="setExchangeOptions"><argument type="collection">
        <argument key="name">jobs</argument><argument key="type">direct</argument>
      </argument></call>
      <call method="disableAutoSetupFabric"/>
      <call method="setRoutingKey"><argument>primary</argument></call>
      <call method="setQueueOptions"><argument type="collection">
        <argument key="name">jobs.primary</argument><argument key="routing_keys" type="collection"/>
      </argument></call>
      <call method="setCallback"><argument type="collection">
        <argument type="service" id="remote"/><argument>__invoke</argument>
      </argument></call>
    </service>
    <service id="old_sound_rabbit_mq.other_consumer" class="OldSound\RabbitMqBundle\RabbitMq\Consumer">
      <argument type="service" id="connection"/>
      <call method="setExchangeOptions"><argument type="collection">
        <argument key="name">jobs</argument><argument key="type">direct</argument>
      </argument></call>
      <call method="setRoutingKey"><argument>primary</argument></call>
      <call method="setQueueOptions"><argument type="collection">
        <argument key="name">jobs.secondary</argument>
        <argument key="routing_keys" type="collection"><argument>secondary</argument></argument>
      </argument></call>
      <call method="setCallback"><argument type="collection">
        <argument type="service" id="remote"/><argument>__invoke</argument>
      </argument></call>
    </service>
    <service id="old_sound_rabbit_mq.batch_consumer" class="OldSound\RabbitMqBundle\RabbitMq\BatchConsumer">
      <argument type="service" id="connection"/>
      <call method="setExchangeOptions"><argument type="collection">
        <argument key="name">events</argument><argument key="type">fanout</argument>
      </argument></call>
      <call method="setQueueOptions"><argument type="collection"><argument key="name">event_queue</argument></argument></call>
      <call method="setCallback"><argument type="collection">
        <argument type="service" id="batch"/><argument>batchExecute</argument>
      </argument></call>
    </service>
    <service id="remote" class="DispatchFixture\Remote"/>
    <service id="batch" class="DispatchFixture\Batch"/>
    XML;
    $messenger = <<<'XML'
    <service id="adapter" class="DispatchFixture\Bus"><argument type="service" id="commands"/></service>
    <service id="commands" class="Symfony\Component\Messenger\MessageBus">
      <argument type="iterator">
        <argument type="service" id="send"/>
        <argument type="service" id="handle"/>
      </argument>
    </service>
    <service id="send" class="Symfony\Component\Messenger\Middleware\SendMessageMiddleware">
      <argument type="service" id="messenger.senders_locator"/>
    </service>
    <service id="handle" class="Symfony\Component\Messenger\Middleware\HandleMessageMiddleware">
      <argument type="service" id="commands.messenger.handlers_locator"/>
    </service>
    <service id="messenger.senders_locator" class="Symfony\Component\Messenger\Transport\Sender\SendersLocator">
      <argument type="collection">
        <argument type="collection" key="DispatchFixture\Routed"><argument>unknown_transport</argument></argument>
        <argument type="collection" key="DispatchFixture\Unrelated"><argument>jobs</argument></argument>
      </argument>
    </service>
    <service id="messenger.transport.jobs" class="Symfony\Component\Messenger\Transport\TransportInterface">
      <argument>amqp://local/vhost/messenger_jobs</argument>
    </service>
    <service id="commands.messenger.handlers_locator" class="Symfony\Component\Messenger\Handler\HandlersLocator">
      <argument type="collection">
        <argument key="DispatchFixture\BaseCommand" type="iterator"><argument type="service" id="one"/></argument>
        <argument key="DispatchFixture\Two" type="iterator"><argument type="service" id="two"/></argument>
        <argument key="DispatchFixture\Routed" type="iterator"><argument type="service" id="two"/></argument>
        <argument key="DispatchFixture\Unrelated" type="iterator"><argument type="service" id="one"/></argument>
      </argument>
    </service>
    <service id="one" class="Symfony\Component\Messenger\Handler\HandlerDescriptor">
      <argument type="service" id="first"/>
      <argument type="collection"><argument key="from_transport">jobs</argument></argument>
    </service>
    <service id="two" class="Symfony\Component\Messenger\Handler\HandlerDescriptor">
      <argument type="collection"><argument type="service" id="second"/><argument>execute</argument></argument>
    </service>
    <service id="first" class="DispatchFixture\First"/>
    <service id="second" class="DispatchFixture\Second"/>
    XML;
    $metadata = new MetadataCache(true, $cache);
    file_put_contents($xml, $build($rabbit . $messenger));
    $handleOnly = str_replace('<argument type="service" id="send"/>', '', $messenger);
    file_put_contents($otherXml, $build($handleOnly));
    $first = new CompiledContainer($xml, $metadata);
    $second = new CompiledContainer($otherXml, $metadata);
    $indexer = new ProjectIndexer();
    $index = $indexer->index($root, false, [], cacheDir: $cache);
    $target = 'DispatchFixture\Bus::submit';
    $firstHandler = 'DispatchFixture\First::__invoke';
    $secondHandler = 'DispatchFixture\Second::execute';
    $edges = iterator_to_array($first->edges($index));
    $calls = static fn (array $edges): array => array_values(array_filter($edges, static fn ($edge): bool => $edge->kind === 'call'));
    expectSame([$target, $target, 'DispatchFixture\Bus::exact'], array_column($calls($edges), 'from'), 'Sync handling uses compatible registered types and ignores the unknown sender');
    expectSame([$firstHandler, $secondHandler, $firstHandler], array_column($calls($edges), 'to'), 'Exact messages use parents and typed parameters use compatible commands');
    expectSame(['DispatchFixture\Bus::wrong', 'DispatchFixture\Publisher::send', 'DispatchFixture\Publisher::sendNull',
        'DispatchFixture\Publisher::override', 'DispatchFixture\Publisher::broadcast'],
        array_column(iterator_to_array($first->asyncEdges($index)), 'from'), 'OldSound and Messenger route only resolved dispatch sites');
    expectSame(['messenger_jobs', 'jobs.primary', 'jobs.primary', 'jobs.secondary', 'event_queue'],
        array_column(iterator_to_array($first->asyncEdges($index)), 'queue'), 'Direct routes use exact keys, fanout ignores keys');
    expectSame([], iterator_to_array($second->entries($index)), 'Handle-only bus does not create queue entry points');
    expectSame([], iterator_to_array($second->asyncEdges($index)), 'Handle-only bus ignores the sender map');

    $writer = new SqliteWriter();
    $vendors = new ComposerVendors($root, false);
    file_put_contents($emptyXml, $build(''));
    $apps = ['first' => [$xml, $first], 'empty' => [$emptyXml, new CompiledContainer($emptyXml)]];
    $writer->write($output, null, $index, $vendors, $root, $apps);
    $sqlite = new PDO('sqlite:' . $output);
    expectSame(3, (int) $sqlite->query('SELECT count(*) FROM bus_calls')->fetchColumn(), 'Static SQLite export stores app-scoped calls');
    $id = (int) $sqlite->query("SELECT id FROM methods WHERE name = '$target'")->fetchColumn();
    $sqlite = null;
    $neighbors = static function (string $app) use ($output, $id): array {
        $slice = (new GraphReader($output, $app))->neighbors($id, 1)['slice'];

        return array_values(array_filter(array_column($slice->edges, 'to'), static fn (string $name): bool =>
            in_array($name, ['DispatchFixture\First::__invoke', 'DispatchFixture\Second::execute'], true)));
    };
    expectSame([$firstHandler, $secondHandler], $neighbors('first'), 'PHP reads matching scoped calls');
    expectSame([], $neighbors('empty'), 'PHP excludes calls from other applications');
    $export = $root . '/fixture.json';
    $process = proc_open([PHP_BINARY, dirname(__DIR__) . '/bin/php-call-graph', $target, '--project=' . $root,
        '--format=json', '--container=' . $xml, '--out=' . $export, '--no-cache', '--no-progress'],
        [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes);
    $message = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    expectSame(0, proc_close($process), $message);
    $exported = json_decode(file_get_contents($export), true, flags: JSON_THROW_ON_ERROR);
    $dispatches = array_filter($exported['edges'], static fn (array $edge): bool => $edge['from'] === $target);
    expectSame([$firstHandler, $secondHandler], array_values(array_column($dispatches, 'to')),
        'The CLI JSON export includes both static bus targets.');
    $graph = (new CallGraphBuilder())->build($index);
    $site = $calls($edges)[0];
    $graph->addEdge(new GraphEdge($site->from, $site->to, $site->label, $site->file, $site->line, evidence: 'runtime', hits: 1));
    $writer->write($output, $graph, $index, $vendors, $root, $apps);
    expectSame([$firstHandler, $secondHandler], $neighbors('first'), 'Full SQLite export keeps matching calls');
    expectSame(2, (int) (new PDO('sqlite:' . $output))->query('SELECT count(*) FROM bus_calls')->fetchColumn(),
        'The export omits the duplicate static bus call where trace evidence already exists.');
    $index = $indexer->index($root, false, [], cacheDir: $cache);
    file_put_contents($xml, $build(str_replace('<argument type="service" id="connection.alias"/>',
        '<argument type="service" id="foreign"/>', $rabbit)));
    $replacement = new CompiledContainer($xml, $metadata);
    $writer->write($output, null, $index, $vendors, $root, ['first' => [$xml, $replacement]]);
    expectSame([], $neighbors('first'), 'Changing XML removes old sync calls');
    expectSame(['jobs.secondary', 'event_queue'], array_column(iterator_to_array($replacement->asyncEdges($index)), 'queue'),
        'Changing connection removes the two former direct matches');
} finally {
    $entries = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($entries as $entry) {
        $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
    }
    rmdir($root);
}

echo "Compiled dispatch checks passed.\n";
