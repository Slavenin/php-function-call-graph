<?php

declare(strict_types=1);

use PhpCallGraph\Analysis\ProjectIndexer;
use PhpCallGraph\Symfony\CompiledContainer;

require dirname(__DIR__) . '/vendor/autoload.php';

function expectSame(mixed $expected, mixed $actual, string $reason): void
{
    if ($expected !== $actual) {
        throw new RuntimeException($reason . ': expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
}

$project = sys_get_temp_dir() . '/call-graph-queues-' . bin2hex(random_bytes(6));
mkdir($project, 0700);
$source = $project . '/fixture.php';
$dump = $project . '/Container.xml';

try {
    file_put_contents($source, <<<'PHP'
<?php
namespace QueueFixture;

final class Handler { public function process(): void {} }
final class First
{
    public function __construct(private Handler $async, private Handler $sync) {}
    public function publish(): void { $this->async->process(); }
    public function sync(): void { $this->sync->process(); }
    public function ambiguousLine(): void { $this->sync->process(); $this->async->process(); }
}
final class Second
{
    private Handler $queue;
    public function __construct(Handler $handler) { $this->queue = $handler; }
    public function notify(): void { $this->queue->process(); }
}
final class Ambiguous
{
    public function __construct(private Handler $queue) {}
    public function publish(): void { $this->queue->process(); }
}
final class Unknown
{
    public function __construct(private Handler $queue) {}
    public function publish(): void { $this->queue->process(); }
}
PHP);
    $record = <<<'XML'
    <call method="addRecord">
      <argument>old_sound_rabbit_mq.orders..process_consumer</argument>
      <argument>physical.checkout.queue</argument>
      <argument>QueueFixture\Handler</argument>
      <argument>process</argument>
      <argument>false</argument>
    </call>
XML;
    $collection = '<service id="collection" class="FixtureVendor\DeploymentInfo\ResourcesCollections\OldSoundConsumersCollection">' . $record . '</service>';
    $definitions = <<<'XML'
    <service id="orders" class="QueueFixture\Handler"/>
    <service id="sending.alias" alias="orders.async"/>
    <service id="orders.async" class="QueueFixture\Handler">
      <argument>QueueFixture\Handler</argument>
      <argument type="service" id="router"/>
      <factory method="wrap">
        <service class="FixtureVendor\RemoteTransportBundle\Client\ServiceWrapper">
          <argument type="service" id="transport"/>
        </service>
      </factory>
    </service>
    <service id="unknown.async" class="QueueFixture\Handler">
      <argument>QueueFixture\Handler</argument>
      <argument type="service" id="unknown.router"/>
      <factory method="wrap" service="wrapper"/>
    </service>
    <service id="router" class="FixtureVendor\RemoteTransportBundle\Client\Transport\Router\SimpleRouter">
      <argument>orders</argument>
    </service>
    <service id="unknown.router" class="FixtureVendor\OtherRemoteTransportBundle\Client\Transport\Router\SimpleRouter">
      <argument>orders</argument>
    </service>
    <service id="wrapper" class="FixtureVendor\RemoteTransportBundle\Client\ServiceWrapper">
      <argument type="service" id="transport"/>
    </service>
    <service id="transport" class="FixtureVendor\RemoteTransportRabbitMqBridgeBundle\Client\Transport\Async"/>
    <service id="first" class="QueueFixture\First">
      <argument type="service" id="orders.async"/>
      <argument type="service" id="orders"/>
    </service>
    <service id="second" class="QueueFixture\Second">
      <argument type="service" id="sending.alias" key="$handler"/>
    </service>
    <service id="ambiguous.async.sender" class="QueueFixture\Ambiguous">
      <argument type="service" id="orders.async"/>
    </service>
    <service id="ambiguous.sync.sender" class="QueueFixture\Ambiguous">
      <argument type="service" id="orders"/>
    </service>
    <service id="unknown.sender" class="QueueFixture\Unknown">
      <argument type="service" id="unknown.async"/>
    </service>
    <service id="duplicate" class="QueueFixture\Handler"/>
    <service id="duplicate" class="QueueFixture\CustomRouter"/>
XML;
    $fallback = <<<'XML'
    <service id="old_sound_rabbit_mq.orders..process_consumer" class="OldSound\RabbitMqBundle\RabbitMq\Consumer">
      <call method="setQueueOptions">
        <argument type="collection"><argument key="name">other.physical.queue</argument></argument>
      </call>
      <call method="setCallback">
        <argument type="collection">
          <argument type="service" id="handler.callback"/>
          <argument>execute</argument>
        </argument>
      </call>
    </service>
    <service id="handler.callback" class="FixtureVendor\RemoteTransportRabbitMqBridgeBundle\Server\Transport\AsyncCallback">
      <argument type="service" id="orders"/>
      <argument>process</argument>
    </service>
XML;
    $wrap = static fn (string $services): string =>
        '<container xmlns="http://symfony.com/schema/dic/services"><services>' . $services . '</services></container>';
    file_put_contents($dump, $wrap($definitions . $collection));
    $container = new CompiledContainer($dump);
    $services = $container->services();
    expectSame('QueueFixture\Handler', $services['sending.alias'] ?? null, 'The map resolves the selected container alias');
    expectSame(false, isset($services['duplicate']), 'Conflicting IDs remain unresolved');

    $index = (new ProjectIndexer())->index($project, false, $services, useCache: false);
    $edges = iterator_to_array($container->asyncEdges($index));
    $expectedCalls = ['QueueFixture\First::publish', 'QueueFixture\Second::notify'];
    sort($expectedCalls);
    $callers = array_column($edges, 'from');
    sort($callers);
    expectSame($expectedCalls, $callers, 'Only the two unambiguous calls through the async proxy produce edges');
    foreach ($edges as $edge) {
        expectSame('orders..process', $edge->route, 'The route follows the SimpleRouter service ID and action');
        expectSame('physical.checkout.queue', $edge->queue, 'The physical queue follows consumer metadata');
        expectSame('QueueFixture\Handler::process', $edge->to, 'The handler comes from RabbitMQ metadata');
        expectSame('static', $edge->evidence, 'A compiled route does not establish delivery');
        expectSame($source, $edge->file, 'The transition refers to the source file of the call');
    }
    expectSame(true, str_contains(implode(' ', $container->diagnostics()), 'unsupported .async'), 'A router in a similarly named bundle is rejected');
    expectSame(true, str_contains(implode(' ', $container->diagnostics()), 'ambiguous proxy'), 'Ambiguous bindings and calls are reported');

    file_put_contents($dump, $wrap($definitions . $fallback));
    $fallbackEdges = iterator_to_array((new CompiledContainer($dump))->asyncEdges($index));
    expectSame(2, count($fallbackEdges), 'The OldSound callback provides a route when the collection is absent');
    expectSame(['other.physical.queue', 'other.physical.queue'], array_column($fallbackEdges, 'queue'), 'Fallback uses the configured queue name');

    $conflict = str_replace('physical.checkout.queue', 'queue.conflict', $record);
    file_put_contents($dump, $wrap($definitions . str_replace($record, $record . $conflict, $collection)));
    $conflicting = new CompiledContainer($dump);
    expectSame([], iterator_to_array($conflicting->asyncEdges($index)), 'Conflicting consumer metadata cannot produce an async edge');
    echo "Queue checks passed\n";
} finally {
    unlink($source);
    unlink($dump);
    rmdir($project);
}
