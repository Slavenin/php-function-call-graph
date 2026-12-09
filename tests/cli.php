<?php

declare(strict_types=1);

function check(bool $passed, string $message, string $output = ''): void
{
    if (!$passed) {
        throw new RuntimeException($message . ($output === '' ? '' : "\n" . $output));
    }
}

$workspace = sys_get_temp_dir() . '/call-graph-cli-' . bin2hex(random_bytes(6));
$project = $workspace . '/project with spaces';
mkdir($project . '/vendor/bin', 0700, true);
mkdir($workspace . '/tmp with spaces', 0700);
file_put_contents($project . '/Workflow.php', <<<'PHP'
<?php

namespace CliFixture;

final class Workflow
{
    public function run(bool $rare, string $method): void
    {
        $this->always();
        if ($rare) {
            $this->sometimes();
        }
        $this->{$method}();
    }

    private function always(): void {}
    private function sometimes(): void {}
    private function dynamic(): void {}
}
PHP);
file_put_contents($project . '/vendor/bin/phpunit', <<<'PHP'
<?php

if (getcwd() !== dirname(__DIR__, 2)
    || ($argc !== 1 && array_slice($argv, 1) !== ['--filter', 'with spaces', '--', '-q'])
    || ini_get('xdebug.collect_params') !== '0'
    || ini_get('xdebug.collect_return') !== '0'
) {
    exit(4);
}
require 'Workflow.php';
(new \CliFixture\Workflow())->run(false, 'dynamic');
PHP);
file_put_contents($project . '/Publisher.php', <<<'PHP'
<?php

namespace CliFixture;

final class Publisher
{
    public function __construct(private Handler $handler) {}

    public function dispatch(): void
    {
        $this->handler->consume();
    }
}

final class Handler
{
    public function consume(): void {}
}
PHP);
$containerXml = <<<'XML'
<container xmlns="http://symfony.com/schema/dic/services">
  <services>
    <service id="publisher" class="CliFixture\Publisher">
      <argument type="service" id="handler.async"/>
    </service>
    <service id="handler" class="CliFixture\Handler"/>
    <service id="handler.async" class="CliFixture\Handler">
      <factory service="wrapper" method="wrap"/>
      <argument>CliFixture\Handler</argument>
      <argument type="service" id="router"/>
    </service>
    <service id="router" class="DemoVendor\RemoteTransportBundle\Client\Transport\Router\SimpleRouter">
      <argument>handler</argument>
    </service>
    <service id="wrapper" class="DemoVendor\RemoteTransportBundle\Client\ServiceWrapper">
      <argument type="service" id="remote_transport.async.transport"/>
    </service>
    <service id="remote_transport.async.transport" class="DemoVendor\RemoteTransportRabbitMqBridgeBundle\Client\Transport\Async"/>
    <service id="consumers" class="DemoVendor\DeploymentInfo\ResourcesCollections\OldSoundConsumersCollection">
      <call method="addRecord">
        <argument>old_sound_rabbit_mq.handler..consume_consumer</argument>
        <argument>tasks.physical</argument>
        <argument>CliFixture\Handler</argument>
        <argument>consume</argument>
        <argument type="boolean">false</argument>
      </call>
    </service>
  </services>
</container>
XML;
$firstContainer = $project . '/var/cache/prod/AppContainer.xml';
$secondContainer = $project . '/var/cache/test/AppContainer.xml';
mkdir(dirname($firstContainer), 0700, true);
file_put_contents($firstContainer, $containerXml);

$graph = $workspace . '/graph.json';
$evidence = $workspace . '/evidence.pcg';
$run = static function (array $arguments, string $method = 'run', ?string $format = 'json') use ($workspace, $project, $graph): array {
    $command = [
        PHP_BINARY, dirname(__DIR__) . '/bin/php-call-graph', str_contains($method, '::') ? $method : 'CliFixture\Workflow::' . $method,
        '--project=' . $project, ...($format === null ? [] : ['--format=' . $format]), '--out=' . $graph, '--no-progress',
        '--cache-dir=' . $workspace . '/cache', ...$arguments,
    ];
    $log = $workspace . '/command.log';
    $environment = getenv();
    $environment['TMPDIR'] = $workspace . '/tmp with spaces';
    $environment['XDEBUG_MODE'] = 'off';
    $process = proc_open($command, [STDIN, ['file', $log, 'w'], ['redirect', 1]], $pipes, null, $environment);
    check(is_resource($process), 'Cannot start call graph CLI.');
    $status = proc_close($process);
    check(glob($environment['TMPDIR'] . '/php-call-graph-trace-*') === [], 'Temporary traces survived the command.');

    return [$status, file_get_contents($log)];
};
$assertEvidence = static function () use ($graph): void {
    $data = json_decode(file_get_contents($graph), true, flags: JSON_THROW_ON_ERROR);
    $edges = array_column($data['edges'], 'evidence', 'to');
    check(count($edges) === 3
        && ($edges['CliFixture\Workflow::always'] ?? null) === 'confirmed'
        && ($edges['CliFixture\Workflow::sometimes'] ?? null) === 'static'
        && ($edges['CliFixture\Workflow::dynamic'] ?? null) === 'runtime',
        'Expected static, confirmed and runtime calls.', json_encode($edges));
};

try {
    [$status, $output] = $run(['--out=' . $workspace]);
    check($status === 1 && str_contains($output, 'Cannot write') && !str_contains($output, 'Written '), 'Output failure was reported as success.', $output);

    [$status, $output] = $run(['--format=invalid']);
    check($status === 1 && !str_contains($output, 'Indexing '), 'Unsupported format should fail before indexing.', $output);

    [$status, $output] = $run(['--vendor-depth=0']);
    check($status === 2 && str_contains($output, '--vendor-depth') && !str_contains($output, 'Indexing '), 'An invalid vendor depth should fail before indexing.', $output);

    [$status, $output] = $run(['--vendor-dir=missing-vendor']);
    check($status === 2 && str_contains($output, '--vendor-dir') && !str_contains($output, 'Indexing '), 'A missing vendor directory should fail before indexing.', $output);

    [$status, $output] = $run(['--', PHP_BINARY]);
    check($status === 2 && str_contains($output, 'requires --run'), 'Extra command must require --run.', $output);

    [$status, $output] = $run(['--save-evidence=' . $evidence]);
    check($status === 2 && str_contains($output, 'requires --run or --trace'), 'Saving evidence must require an observation source.', $output);

    [$status, $output] = $run(['--run', '--save-evidence=' . $workspace . '/./graph.json']);
    check($status !== 0 && !str_contains($output, 'Indexing '), 'Evidence must use a distinct output path.', $output);

    [$status, $output] = $run(['--trace=' . $graph]);
    check($status === 2 && str_contains($output, '--out must use a path distinct'), 'Trace input was accepted as the graph output.', $output);

    [$status, $output] = $run(['--async-map=' . $graph]);
    check($status === 2 && str_contains($output, '--out must use a path distinct'), 'Async map input was accepted as the graph output.', $output);

    [$status, $output] = $run(['--container=' . $firstContainer, '--out=' . $firstContainer]);
    check($status === 2 && file_get_contents($firstContainer) === $containerXml, 'Container XML was accepted as the graph output.', $output);

    [$status, $output] = $run(['--run', '--', PHP_BINARY, '-n', '-r', 'exit(23);'], 'missing');
    check($status === 1 && str_contains($output, 'Target is not indexed') && !str_contains($output, 'Running tests'), 'Unknown target started the tests.', $output);

    [$status, $output] = $run(['--run', '--', PHP_BINARY, '-n', '-r', 'exit(23);']);
    check($status === 23 && !str_contains($output, 'Written '), 'Test command status should pass through.', $output);

    [$status, $output] = $run(['--run', '--', PHP_BINARY, '-n', '-r', 'exit(0);']);
    check($status === 1 && str_contains($output, 'No Xdebug traces'), 'A successful command without tracing should fail.', $output);

    if (version_compare(phpversion('xdebug') ?: '0', '3.3', '>=')) {
        [$status, $output] = $run(['--run', '--save-evidence=' . $evidence]);
        check($status === 0, 'Default PHPUnit command failed.', $output);
        $assertEvidence();

        [$status, $output] = $run(['--trace=' . $evidence], 'dynamic');
        check($status === 0, 'Importing the compact evidence for another method failed.', $output);
        $edges = json_decode(file_get_contents($graph), true, flags: JSON_THROW_ON_ERROR)['edges'];
        check(($edges[0]['evidence'] ?? null) === 'runtime', 'The compact evidence lost the observed incoming call.');

        [$status, $output] = $run(['--trace=' . $evidence, '--save-evidence=' . $evidence]);
        check($status === 2 && str_contains($output, 'distinct'), 'Evidence input was accepted as an output.', $output);

        [$status, $output] = $run(['--run', '--', PHP_BINARY, 'vendor/bin/phpunit', '--filter', 'with spaces', '--', '-q']);
        check($status === 0, 'Custom test command failed.', $output);
        $assertEvidence();
    } else {
        echo "Skipped live trace checks. Run with PHP CLI and Xdebug 3.3 or later.\n";
    }

    $dispatch = 'CliFixture\Publisher::dispatch';
    [$status, $output] = $run(['--diagnose'], $dispatch);
    check($status === 0, 'Single compiled container auto-detection failed.', $output);
    $detected = json_decode(file_get_contents($graph), true, flags: JSON_THROW_ON_ERROR)['edges'];
    check(count($detected) === 1 && $detected[0]['kind'] === 'async' && $detected[0]['queue'] === 'tasks.physical', 'The detected compiled container did not label the physical queue.', $output . json_encode($detected));

    mkdir(dirname($secondContainer), 0700, true);
    file_put_contents($secondContainer, str_replace('tasks.physical', 'tasks.test', $containerXml));
    [$status, $output] = $run([], $dispatch);
    check($status === 0 && str_contains($output, 'Multiple compiled Symfony containers') && str_contains($output, '--container=FILE'), 'Ambiguous containers did not produce the selection hint.', $output);
    $ambiguous = json_decode(file_get_contents($graph), true, flags: JSON_THROW_ON_ERROR)['edges'];
    check(count($ambiguous) === 1 && $ambiguous[0]['kind'] === 'call', 'An ambiguous container was used for async discovery.', json_encode($ambiguous));

    [$status, $output] = $run(['--container=' . $secondContainer], $dispatch);
    check($status === 0, 'Explicit compiled container could not be selected.', $output);
    $second = json_decode(file_get_contents($graph), true, flags: JSON_THROW_ON_ERROR)['edges'];
    check(count($second) === 1 && $second[0]['kind'] === 'async' && $second[0]['queue'] === 'tasks.test', 'The explicit container was not used for async discovery.', json_encode($second));

    $asyncMap = $workspace . '/manual-async.json';
    file_put_contents($asyncMap, json_encode([[
        'from' => $dispatch, 'to' => 'CliFixture\Handler::consume', 'file' => 'Publisher.php',
        'line' => $second[0]['line'], 'route' => 'manually.configured', 'queue' => 'tasks.override',
    ]], JSON_THROW_ON_ERROR));
    [$status, $output] = $run(['--container=' . $secondContainer, '--async-map=' . $asyncMap], $dispatch);
    check($status === 0, 'Manual map could not be applied with a compiled container.', $output);
    $overridden = json_decode(file_get_contents($graph), true, flags: JSON_THROW_ON_ERROR)['edges'];
    check(count($overridden) === 1 && $overridden[0]['route'] === 'manually.configured' && $overridden[0]['queue'] === 'tasks.override', 'Manual map did not override the exact call site.', json_encode($overridden));

    [$status, $output] = $run(['--container=' . $firstContainer], $dispatch, null);
    $default = file_get_contents($graph);
    check($status === 0 && str_contains(strtolower($default), '<!doctype html>'), 'Default format did not write HTML.', $output);
    [$status, $output] = $run(['--container=' . $firstContainer], $dispatch, '3d');
    check($status === 0 && file_get_contents($graph) === $default, 'The default renderer differs from explicit 3D.', $output);
    [$status, $output] = $run(['--container=' . $firstContainer], $dispatch, 'html');
    $flat = file_get_contents($graph);
    check($status === 0 && str_contains(strtolower($flat), '<!doctype html>') && $flat !== $default, 'Explicit HTML could not render the old 2D view.', $output);

    $deps = $project . '/deps with spaces';
    mkdir($deps . '/composer', 0700, true);
    mkdir($deps . '/Resources/config', 0700, true);
    file_put_contents($project . '/composer.json', '{"config":{"vendor-dir":"deps with spaces"}}');
    file_put_contents($deps . '/Resources/config/services.xml', '<container><services><service id="dependency.library" class="External\Library"/></services></container>');
    file_put_contents($deps . '/composer/autoload_psr4.php', <<<'PHP'
<?php
$vendorDir = dirname(__DIR__);
$baseDir = dirname($vendorDir);
return ['External\\' => [$vendorDir]];
PHP);
    file_put_contents($deps . '/Library.php', <<<'PHP'
<?php
namespace External;
final class Library
{
    public static function called(): void { self::deeper(); }
    private static function deeper(): void {}
}
PHP);
    file_put_contents($project . '/Dependent.php', <<<'PHP'
<?php
namespace CliFixture;
final class Dependent
{
    public function call(): void { \External\Library::called(); }
}
PHP);
    $dependent = 'CliFixture\Dependent::call';
    [$status, $output] = $run([], $dependent);
    check($status === 0, 'Analysis without vendor failed.', $output);
    $withoutVendor = json_decode(file_get_contents($graph), true, flags: JSON_THROW_ON_ERROR);
    check(count($withoutVendor['nodes']) === 1, 'Custom dependency directory was scanned without opting in.');
    check(str_contains($output, 'Discovered 0 Symfony service mappings'), 'Symfony configuration discovery scanned the dependency directory.', $output);

    [$status, $output] = $run(['--container=' . $firstContainer, '--vendor-depth=1'], $dependent);
    check($status === 0, '--vendor-depth alone did not enable Composer dependencies.', $output);
    $direct = json_decode(file_get_contents($graph), true, flags: JSON_THROW_ON_ERROR);
    $flags = array_column($direct['nodes'], 'vendor', 'id');
    check($flags === [$dependent => false, 'External\Library::called' => true], 'The default limit must include the first dependency and mark it as vendor.', json_encode($flags));

    check(rename($deps, $project . '/selected deps with spaces'), 'Cannot move the fixture installation.');
    [$status, $output] = $run(['--container=' . $firstContainer, '--vendor-dir=selected deps with spaces', '--vendor-depth=2'], $dependent);
    check($status === 0, 'The project-relative Composer installation could not be selected.', $output);
    $deeper = json_decode(file_get_contents($graph), true, flags: JSON_THROW_ON_ERROR);
    $nodes = array_column($deeper['nodes'], null, 'id');
    $dependency = $nodes['External\Library::deeper'] ?? [];
    check(($dependency['vendor'] ?? false) && str_contains($dependency['file'], '/selected deps with spaces/'), 'Vendor depth 2 did not include a second method from the selected installation.');

    echo "CLI checks passed.\n";
} finally {
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($workspace, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($files as $entry) {
        $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
    }
    rmdir($workspace);
}
