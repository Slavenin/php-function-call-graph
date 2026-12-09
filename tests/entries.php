<?php

declare(strict_types=1);

use PhpCallGraph\Analysis\ProjectIndexer;
use PhpCallGraph\Symfony\CompiledContainer;

require dirname(__DIR__) . '/vendor/autoload.php';

function same(mixed $expected, mixed $actual): void
{
    if ($expected !== $actual) {
        throw new RuntimeException('Expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
}

$project = sys_get_temp_dir() . '/call-graph-entries-' . bin2hex(random_bytes(6));
mkdir($project, 0700);
$source = $project . '/fixture.php';
$xml = $project . '/Container.xml';
$routes = $project . '/url_generating_routes.php';

try {
    file_put_contents($source, <<<'PHP'
<?php
namespace EntryFixture;

use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBus;

interface AsyncMessage {}
final class Job implements AsyncMessage {}
final class SyncJob {}
final class Worker { public function __invoke(): void {} }
final class OtherWorker { public function __invoke(): void {} }
final class LegacyWorker { public function consume(): void {} }
final class Controller { public function action(): void {} }
final class Listener { public function onEvent(): void {} }
final class Command
{
    public function __construct(private MessageBus $bus) {}
    public function execute(): void { $this->bus->dispatch(new Job()); }
    public function envelope(): void { $this->bus->dispatch(new Envelope(new Job(), [])); }
    public function sync(): void { $this->bus->dispatch(new SyncJob()); }
    public function dynamic(object $message): void { $this->bus->dispatch($message); }
    public function stamped(): void { $this->bus->dispatch(new Envelope(new Job(), [new OtherWorker()])); }
    public function conflict(): void { $this->bus->dispatch(new Job()); $this->bus->dispatch(new SyncJob()); }
}
interface Handler { public function handle(): void; }
final class Preferred implements Handler { public function handle(): void {} }
final class Alternative implements Handler { public function handle(): void {} }
final class OtherStatic { public static function handle(): void {} }
final class Bound
{
    private Handler $receiver;
    public function __construct(Handler $handler) { $this->receiver = $handler; }
    public function run(): void { $this->receiver->handle(); }
    public function conflict(): void { $this->receiver->handle(); OtherStatic::handle(); }
}
final class Ambiguous
{
    public function __construct(private Handler $handler) {}
    public function run(): void { $this->handler->handle(); }
}
final class Manual
{
    public function __construct(private Handler $handler) {}
    public function run(): void { $this->handler->handle(); }
}
function makeManual(): Manual { return new Manual(new Alternative()); }
PHP);
    file_put_contents($xml, <<<'XML'
<container xmlns="http://symfony.com/schema/dic/services">
  <services>
    <service id="publish" class="EntryFixture\Command">
      <tag name="console.command" command="test:publish"/>
      <tag name="console.command"/>
      <argument type="service" id="main.bus"/>
    </service>
    <service id="controller" class="EntryFixture\Controller"/>
    <service id="controller.alias" alias="controller"/>
    <service id="listener" class="EntryFixture\Listener">
      <tag name="kernel.event_listener" event="test.event" method="onEvent"/>
    </service>
    <service id="rabbitmq" class="ExampleVendor\DeploymentInfo\ResourcesCollections\OldSoundConsumersCollection">
      <call method="addRecord">
        <argument>old_sound_rabbit_mq.legacy_consumer</argument>
        <argument>legacy.queue</argument>
        <argument>EntryFixture\LegacyWorker</argument>
        <argument>consume</argument>
        <argument>false</argument>
      </call>
    </service>
    <service id="bound" class="EntryFixture\Bound">
      <argument type="service" key="$handler" id="preferred"/>
    </service>
    <service id="ambiguous.first" class="EntryFixture\Ambiguous">
      <argument type="service" id="preferred"/>
    </service>
    <service id="ambiguous.second" class="EntryFixture\Ambiguous">
      <argument type="service" id="alternative"/>
    </service>
    <service id="manual" class="EntryFixture\Manual">
      <argument type="service" id="preferred"/>
    </service>
    <service id="preferred" class="EntryFixture\Preferred"/>
    <service id="alternative" class="EntryFixture\Alternative"/>
    <service id="main.bus" class="Symfony\Component\Messenger\MessageBus">
      <argument type="iterator">
        <argument type="service" id="messenger.middleware.send_message"/>
      </argument>
    </service>
    <service id="messenger.middleware.send_message" class="Symfony\Component\Messenger\Middleware\SendMessageMiddleware">
      <argument type="service" id="messenger.senders_locator"/>
    </service>
    <service id="messenger.senders_locator" class="Symfony\Component\Messenger\Transport\Sender\SendersLocator">
      <argument type="collection">
        <argument key="EntryFixture\AsyncMessage" type="collection">
          <argument>jobs</argument>
        </argument>
        <argument key="EntryFixture\SyncJob" type="collection">
          <argument>sync</argument>
        </argument>
      </argument>
    </service>
    <service id="messenger.transport.jobs" class="Symfony\Component\Messenger\Transport\TransportInterface">
      <argument>amqp://local</argument>
      <argument type="collection">
        <argument key="queues" type="collection">
          <argument key="physical.jobs" type="collection"/>
        </argument>
      </argument>
    </service>
    <service id="messenger.transport.sync" class="Symfony\Component\Messenger\Transport\TransportInterface">
      <argument>sync://</argument>
    </service>
    <service id="main.bus.messenger.handlers_locator" class="Symfony\Component\Messenger\Handler\HandlersLocator">
      <argument type="collection">
        <argument key="EntryFixture\Job" type="iterator">
          <argument type="service" id="worker.descriptor"/>
          <argument type="service" id="worker.other.transport"/>
        </argument>
        <argument key="EntryFixture\SyncJob" type="iterator">
          <argument type="service" id="other.descriptor"/>
        </argument>
      </argument>
    </service>
    <service id="different.bus.messenger.handlers_locator" class="Symfony\Component\Messenger\Handler\HandlersLocator">
      <argument type="collection">
        <argument key="EntryFixture\Job" type="iterator">
          <argument type="service" id="other.descriptor"/>
        </argument>
      </argument>
    </service>
    <service id="worker.descriptor" class="Symfony\Component\Messenger\Handler\HandlerDescriptor">
      <argument type="service" id="worker"/>
      <argument type="collection">
        <argument key="from_transport">jobs</argument>
      </argument>
    </service>
    <service id="worker.other.transport" class="Symfony\Component\Messenger\Handler\HandlerDescriptor">
      <argument type="service" id="other"/>
      <argument type="collection">
        <argument key="from_transport">something_else</argument>
      </argument>
    </service>
    <service id="other.descriptor" class="Symfony\Component\Messenger\Handler\HandlerDescriptor">
      <argument type="service" id="other"/>
    </service>
    <service id="worker" class="EntryFixture\Worker"/>
    <service id="other" class="EntryFixture\OtherWorker"/>
  </services>
</container>
XML);
    $index = (new ProjectIndexer())->index($project, false, [], useCache: false);
    file_put_contents($routes, <<<'PHP'
<?php
throw new RuntimeException('Route cache must not be executed');
return ['test.request' => [[], ['_controller' => 'controller.alias::action']]];
PHP);
    $container = new CompiledContainer($xml);
    $entries = [];
    foreach ($container->entries($index) as $entry) {
        $entries[$entry['kind'] . '/' . $entry['label'] . '/' . $entry['method']] = true;
    }
    ksort($entries);
    same([
        'command/test:publish/EntryFixture\Command::execute',
        'controller/test.request/EntryFixture\Controller::action',
        'listener/test.event/EntryFixture\Listener::onEvent',
        'queue/jobs/EntryFixture\OtherWorker::__invoke',
        'queue/jobs/EntryFixture\Worker::__invoke',
        'queue/legacy.queue/EntryFixture\LegacyWorker::consume',
    ], array_keys($entries));

    $edges = iterator_to_array($container->asyncEdges($index));
    same(['EntryFixture\Command::execute', 'EntryFixture\Command::envelope'], array_column($edges, 'from'));
    same(['EntryFixture\Worker::__invoke', 'EntryFixture\Worker::__invoke'], array_column($edges, 'to'));
    same(['jobs', 'jobs'], array_column($edges, 'route'));
    same(['physical.jobs', 'physical.jobs'], array_column($edges, 'queue'));
    same(['static', 'static'], array_column($edges, 'evidence'));

    $bindings = iterator_to_array($container->bindings($index));
    same(['EntryFixture\Bound::run'], array_column($bindings, 'caller'));
    same(['EntryFixture\Preferred::handle'], array_column($bindings, 'target'));
    echo "Entry checks passed\n";
} finally {
    foreach ([$source, $xml, $routes] as $file) {
        if (is_file($file)) {
            unlink($file);
        }
    }
    rmdir($project);
}
