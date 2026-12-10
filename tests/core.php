<?php

declare(strict_types=1);

use PhpCallGraph\Analysis\ProjectIndexer;
use PhpCallGraph\PhpStan\PhpStanCallCollector;
use PhpCallGraph\Symfony\ContainerMapLoader;

require dirname(__DIR__) . '/vendor/autoload.php';

function expectSame(mixed $expected, mixed $actual, string $reason): void
{
    if ($expected !== $actual) {
        throw new RuntimeException($reason . ': expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
}

$project = sys_get_temp_dir() . '/call-graph-core-' . bin2hex(random_bytes(6));
mkdir($project . '/config', 0700, true);

try {
    file_put_contents($project . '/fixture.php', <<<'PHP'
<?php
namespace Symfony\Component\DependencyInjection {
    interface ContainerInterface { public function get(string $id): ?object; }
}
namespace Calls {
    use Symfony\Component\DependencyInjection\ContainerInterface;

    interface Payment { public function charge(): void; }
    interface ExternalGateway { public function finish(): void; }
    class PaymentBase { public function charge(): void {} }
    class FirstPayment extends PaymentBase implements Payment {}
    class SecondPayment extends PaymentBase implements Payment {}
    abstract class PartialPayment implements Payment { abstract public function charge(): void; }
    class OtherContainer { public function get(string $id): ?object { return null; } }

    function charge(Payment $payment): void { $payment->charge(); }
    function finish(ExternalGateway $gateway): void { $gateway->finish(); }
    function di(ContainerInterface $container): void { $container->get('payment')->charge(); }
    function ambiguous(ContainerInterface $container): void { $container->get('conflict')->charge(); }
    function unrelated(OtherContainer $container): void { $container->get('payment')->charge(); }
}
PHP);
    file_put_contents($project . '/broken.php', '<?php function {');
    file_put_contents($project . '/config/services.yaml', <<<'YAML'
parameters:
    no_service:
        class: Calls\FirstPayment
services:
    payment:
        class: Calls\FirstPayment
    conflict:
        class: Calls\FirstPayment
YAML);
    $compiled = $project . '/config/conflicting.xml';
    file_put_contents($compiled, <<<'XML'
<?xml version="1.0"?>
<container xmlns="http://symfony.com/schema/dic/services">
  <services>
    <service id="payment" class="Calls\FirstPayment" />
    <service id="conflict" class="Calls\SecondPayment" />
  </services>
</container>
XML);

    $loader = new ContainerMapLoader();
    $indexer = new ProjectIndexer();
    $services = $loader->load($project);
    expectSame(['payment' => 'Calls\FirstPayment'], $services, 'Only unambiguous service metadata can resolve calls');
    $messages = [];
    $progress = static function (string $event, array $data = []) use (&$messages): void {
        if ($event === 'message') {
            $messages[] = $data['message'];
        }
    };

    foreach ([false, true, true] as $run => $cache) {
        $messages = [];
        $index = $indexer->index($project, false, $services, $progress, useCache: $cache, cacheDir: $project . '/index-cache');
        $targets = static fn (string $method): array => array_column($index->methods['Calls\\' . $method . '()']->calls, 'callee');
        $body = 'Calls\PaymentBase::charge';
        expectSame([$body], $targets('charge'), 'Concrete classes inheriting one body yield one target');
        expectSame(['Calls\ExternalGateway::finish'], $targets('finish'), 'A contract without indexed implementations is preserved');
        expectSame(true, $index->methods['Calls\PartialPayment::charge']->abstract, 'Bodyless method metadata survives cache reload');
        expectSame(true, in_array($body, $targets('di'), true), 'Symfony service lookup links to the inherited body');
        expectSame(false, in_array($body, $targets('ambiguous'), true), 'Conflicting container definitions do not create an edge');
        expectSame(false, in_array($body, $targets('unrelated'), true), 'An unrelated get() is not treated as a Symfony service lookup');
        expectSame(true, in_array('Could not parse ' . $project . '/broken.php', $messages, true), 'A failed parse is retried');

        if ($run === 0) {
            expectSame(false, file_exists($project . '/index-cache'), '--no-cache leaves the entire persistent cache untouched');
        }

        if ($run === 2) {
            expectSame(true, in_array('Cache: 1/2 files reused, 0 to (re)analyze', $messages, true), 'Valid files still hit the warm cache');
        }
    }

    $index = $indexer->index($project, false, [], cacheDir: $project . '/index-cache');
    expectSame(false, in_array($body, array_column($index->methods['Calls\di()']->calls, 'callee'), true), 'Changing service metadata invalidates cached call records');
    $stan = $project . '/index-cache/.pcg-phpstan';
    $directories = glob($stan . '/*', GLOB_ONLYDIR);
    expectSame(1, count($directories), 'Service maps for the same project share a PHPStan cache');
    expectSame(true, glob($directories[0] . '/cache/*/*.php') !== [], 'PHPStan actually wrote its container to the configured path');

    $other = $project . '/other';
    mkdir($other);
    file_put_contents($other . '/fixture.php', '<?php function isolated(): void {}');
    $indexer->index($other, false, [], cacheDir: $project . '/index-cache');
    expectSame(2, count(glob($stan . '/*', GLOB_ONLYDIR)), 'Different projects in the same cache directory have separate PHPStan data');

    $missing = $project . '/missing.php';
    $failed = (new PhpStanCallCollector())->collect($project, [$missing], [$missing]);
    expectSame([], $failed['completed'], 'PHPStan errors returned without an exception prevent cache writes');
    echo "Core checks passed\n";
} finally {
    $entries = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($project, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );
    foreach ($entries as $entry) {
        $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
    }
    rmdir($project);
}
