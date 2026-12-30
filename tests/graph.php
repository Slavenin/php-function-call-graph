<?php

declare(strict_types=1);

use PhpCallGraph\Analysis\CallSite;
use PhpCallGraph\Analysis\MethodInfo;
use PhpCallGraph\Analysis\ProjectIndex;
use PhpCallGraph\Graph\CallGraph;
use PhpCallGraph\Graph\CallGraphBuilder;
use PhpCallGraph\Graph\GraphEdge;
use PhpCallGraph\Graph\GraphSlice;
use PhpCallGraph\Output\DotRenderer;
use PhpCallGraph\Output\HtmlRenderer;
use PhpCallGraph\Output\JsonRenderer;

require dirname(__DIR__) . '/vendor/autoload.php';

function expect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$trace = tempnam(sys_get_temp_dir(), 'pcg-trace-');
$routes = tempnam(sys_get_temp_dir(), 'pcg-routes-');
$evidence = $trace . '.evidence';
$root = $trace . '.checkout';
$relocated = $trace . '.relocated';
$remoteRoot = '/container';
$path = $root . '/Example.php';
$remote = $remoteRoot . '/Example.php';
$index = new ProjectIndex();
foreach (['dispatch', 'handle', 'save', 'archive', 'isolated'] as $name) {
    $index->addMethod(new MethodInfo('Example::' . $name, 'Example', $name, $path, 1));
}
$index->addMethod(new MethodInfo('App\\format()', null, 'format', $path, 50));
foreach ([5, 6, 12] as $line) {
    $index->methods['Example::dispatch']->calls[] = new CallSite('Example::dispatch', 'Example::handle', 'handle', $path, $line);
}

$entry = static fn (int $depth, int $id, string $name, int $line): string => implode("\t", [$depth, $id, 0, '0.1', 123, $name, 1, '', $remote, $line]) . "\n";
$exit = static fn (int $depth, int $id): string => implode("\t", [$depth, $id, 1, '0.1', 123]) . "\n";
$raw = "Version: 3.5.3\nFile format: 4\nTRACE START [2026-01-01]\n"
    . $entry(3, 0, 'example->Dispatch', 2)
    . $entry(4, 1, 'Example->handle', 5)
    . $entry(5, 2, 'Example->handle', 20)
    . $exit(5, 2)
    . $exit(4, 1)
    . $entry(4, 3, 'Example::save', 10)
    . $exit(4, 3)
    . $entry(4, 4, 'unknown', 11)
    . $entry(5, 5, 'Example::isolated', 16)
    . $exit(5, 5)
    . $exit(4, 4)
    . $entry(4, 6, 'App\\format', 14)
    . $exit(4, 6)
    . $exit(3, 0)
    . $entry(4, 7, 'Example::isolated', 18)
    . "TRACE END [2026-01-01]\n"
    . "TRACE START [2026-01-01]\n"
    . $entry(5, 0, 'Example::archive', 19)
    . "TRACE END [2026-01-01]\n";

try {
    mkdir($root);
    mkdir($relocated);
    file_put_contents($path, '<?php class Example {}');
    copy($path, $relocated . '/Example.php');
    file_put_contents($trace, $raw);
    $rawTraces = [$trace, $trace];
    if (function_exists('gzencode')) {
        file_put_contents($trace . '.gz', gzencode($raw));
        $rawTraces[1] = $trace . '.gz';
    }
    file_put_contents($routes, json_encode([
        ['from' => 'example::dispatch', 'to' => 'Example::handle', 'route' => 'loans.accepted', 'file' => 'Example.php', 'line' => 6],
        ['from' => 'Example::dispatch', 'to' => 'Example::handle', 'route' => 'loans.replayed', 'file' => 'Example.php', 'line' => 5],
        ['from' => 'Example::dispatch', 'to' => 'Example::handle', 'route' => 'loans.retried'],
        ['from' => 'Example::dispatch', 'to' => 'Example::handle', 'route' => '</script><img src=x>'],
    ], JSON_THROW_ON_ERROR));
    $builder = new CallGraphBuilder();
    $graph = $builder->build($index, $rawTraces, $routes, $remoteRoot, $root, $evidence);
    $slice = GraphSlice::around($graph, 'example::HANDLE', 1, false);
    $json = new JsonRenderer();
    $payload = json_decode($json->render($slice), true, 512, JSON_THROW_ON_ERROR);
    expect(count($payload['edges']) === 7, 'The reverse slice should retain four parallel async routes, one confirmed, one static and one recursion.');
    $confirmed = array_values(array_filter($payload['edges'], static fn (array $edge): bool => $edge['evidence'] === 'confirmed'));
    expect(count($confirmed) === 1 && $confirmed[0]['hits'] === 2 && $confirmed[0]['line'] === 5, 'Exact callsite receives hits from both traces.');
    $staticCalls = array_values(array_filter($payload['edges'], static fn (array $edge): bool => $edge['kind'] === 'call' && $edge['evidence'] === 'static'));
    expect(count($staticCalls) === 1 && $staticCalls[0]['line'] === 12, 'Only the static call at the mapped async callsite is replaced.');
    expect(count(array_filter($payload['edges'], static fn (array $edge): bool => $edge['kind'] === 'async' && $edge['hits'] > 0)) === 0, 'No synchronous hit confirms an async route.');
    expect($graph->in['Example::isolated'] === [] && $graph->in['Example::archive'] === [], 'Unknown or exited frames never produce fabricated edges.');
    expect($graph->in['Example::save'][0]->evidence === 'runtime' && $graph->in['App\\format()'][0]->hits === 2, 'Sibling, static call syntax and free function are recorded.');
    expect(str_contains((new DotRenderer())->render($slice), 'style=dashed'), 'DOT shows async transitions.');
    $html = (new HtmlRenderer())->render($slice);
    expect(!str_contains($html, '</script><img'), 'HTML safely embeds untrusted route names.');
    expect(preg_match('/^const data = (.*?);$/ms', $html, $embedded) === 1, 'HTML contains the serialized graph.');
    expect(json_decode($embedded[1], true, 512, JSON_THROW_ON_ERROR) === $payload, 'HTML preserves call sites, directions and async routes.');

    file_put_contents($routes, json_encode([
        ['from' => 'Example::dispatch', 'to' => 'Example::handle', 'route' => 'manual', 'queue' => 'configured.a', 'file' => 'Example.php', 'line' => 5],
        ['from' => 'Example::dispatch', 'to' => 'Example::handle', 'route' => 'manual', 'queue' => 'configured.b', 'file' => 'Example.php', 'line' => 5],
    ], JSON_THROW_ON_ERROR));
    $compiled = static fn (int $line, string $queue): GraphEdge => new GraphEdge(
        'Example::dispatch', 'Example::handle', 'automatic', $path, $line, kind: 'async', route: 'automatic', queue: $queue,
    );
    $bus = static fn (int $line): GraphEdge => new GraphEdge('Example::dispatch', 'Example::handle', '__invoke', $path, $line);
    $merged = $builder->build(
        $index, $rawTraces, $routes, $remoteRoot, $root,
        compiledAsyncEdges: [$compiled(5, 'overridden'), $compiled(6, 'preserved'), $bus(5), $bus(6), $bus(12), $bus(15), $bus(15)],
    );
    $mergedSlice = GraphSlice::around($merged, 'Example::dispatch', 1, false);
    $combined = json_decode($json->render($mergedSlice), true, 512, JSON_THROW_ON_ERROR)['edges'];
    $byQueue = array_column(array_filter($combined, static fn (array $edge): bool => $edge['kind'] === 'async'), 'route', 'queue');
    expect($byQueue === ['configured.a' => 'manual', 'configured.b' => 'manual', 'preserved' => 'automatic'], 'Manual routes override the matching call site and queues stay distinct.');
    $direct = array_filter($combined, static fn (array $edge): bool => $edge['kind'] === 'call' && $edge['to'] === 'Example::handle');
    expect(array_column($direct, 'evidence', 'line') === [5 => 'confirmed', 12 => 'static', 15 => 'static'] && count($direct) === 3,
        'Bus calls retain trace evidence, avoid duplicate call sites and respect async transitions.');
    expect(str_contains((new DotRenderer())->render($mergedSlice), 'queue: configured.a'), 'DOT shows the physical queue separately from the route.');

    $withoutArchive = clone $index;
    unset($withoutArchive->methods['Example::save']);
    $reloaded = $builder->build($withoutArchive, [$evidence], $routes, $root, $relocated);
    expect(!isset($reloaded->nodes['Example::save']), 'Evidence import keeps indexed targets only.');
    expect($reloaded->in['App\\format()'][0]->file === $relocated . '/Example.php' && $reloaded->in['App\\format()'][0]->hits === 2, 'Evidence roundtrip keeps hit count after mapping to the same source.');
    unlink($relocated . '/Example.php');
    $withoutSource = $builder->build($index, [$evidence], $routes, $root, $relocated);
    expect($withoutSource->in['App\\format()'] === [], 'A missing relocated file cannot contribute runtime evidence.');
    try {
        $builder->build($index, [$trace], saveEvidence: $trace);
        throw new LogicException('Expected an exception when overwriting a raw trace.');
    } catch (RuntimeException $error) {
        expect(file_get_contents($trace) === $raw, 'Raw trace is preserved.');
    }

    file_put_contents($trace, "File format: 4\nTRACE START [2026-01-01]\n");
    try {
        $builder->build($index, [$trace]);
        throw new LogicException('Expected an exception for an incomplete trace.');
    } catch (RuntimeException $error) {
        expect(str_contains($error->getMessage(), 'complete Xdebug'), 'Report a malformed trace.');
    }
} finally {
    foreach ([$trace, $trace . '.gz', $routes, $evidence, $path, $relocated . '/Example.php'] as $file) {
        if (is_file($file)) {
            unlink($file);
        }
    }
    rmdir($relocated);
    rmdir($root);
}

$libraries = new CallGraph();
foreach (['start', 'short', 'join', 'next', 'stop', 'app1', 'app2', 'reset', 'fresh', 'in1', 'in2', 'in3', 'infra', 'internal'] as $name) {
    $vendor = in_array($name, ['short', 'join', 'next', 'stop', 'fresh', 'in1', 'in2', 'in3'], true);
    $file = $vendor ? '/project/apps/a/vendor/pkg/File.php' : '/project/File.php';
    $libraries->addNode(new MethodInfo($name, null, $name, $file, 1, infrastructure: $vendor || $name === 'infra', vendor: $vendor));
}
foreach ([
    ['start', 'short'], ['short', 'join'], ['join', 'next'], ['next', 'stop'],
    ['start', 'app1'], ['app1', 'app2'], ['app2', 'join'],
    ['short', 'reset'], ['reset', 'fresh'],
    ['in3', 'in2'], ['in2', 'in1'], ['in1', 'start'],
    ['start', 'infra'], ['infra', 'internal'],
] as [$from, $to]) {
    $libraries->addEdge(new GraphEdge($from, $to, $to, '/project/File.php', 1));
}

$boundary = GraphSlice::around($libraries, 'start', 8, false);
expect(isset($boundary->nodes['short'], $boundary->nodes['join'], $boundary->nodes['in1']), 'The first vendor node on each path remains visible.');
expect(!isset($boundary->nodes['next']) && !isset($boundary->nodes['in2']), 'The default limit stops in both directions.');
expect(isset($boundary->nodes['fresh']), 'A project method resets the consecutive vendor budget.');
expect(count(array_filter($boundary->edges, static fn (GraphEdge $edge): bool => $edge->from === 'short' && $edge->to === 'join')) === 0, 'An over-limit edge stays hidden even when both endpoints are visible.');
$boundaryData = json_decode((new JsonRenderer())->render($boundary), true, flags: JSON_THROW_ON_ERROR);
$vendorFlags = array_column($boundaryData['nodes'], 'vendor', 'id');
expect($vendorFlags['short'] === true && $vendorFlags['infra'] === false, 'JSON distinguishes vendor and project infrastructure nodes.');

$deeper = GraphSlice::around($libraries, 'start', 4, false, 2);
expect(isset($deeper->nodes['next'], $deeper->nodes['in2']), 'A longer path to the same node with more vendor budget can reveal another dependency.');
expect(!isset($deeper->nodes['in3']) && !isset($deeper->nodes['internal']), 'Vendor depth and --show-infra limit independent paths.');
$overallBoundary = GraphSlice::around($libraries, 'start', 3, true, 2);
expect(!isset($overallBoundary->nodes['next']) && isset($overallBoundary->nodes['internal']), 'The total depth still limits a path with remaining vendor budget.');
$vendorTarget = GraphSlice::around($libraries, 'short', 1, true);
expect(isset($vendorTarget->nodes['short'], $vendorTarget->nodes['start']) && !isset($vendorTarget->nodes['join']), 'A vendor target counts as the first consecutive dependency.');

echo "Graph regressions passed.\n";
