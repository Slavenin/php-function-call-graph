<?php

declare(strict_types=1);

use PhpCallGraph\Analysis\MethodInfo;
use PhpCallGraph\Graph\GraphEdge;
use PhpCallGraph\Graph\GraphSlice;
use PhpCallGraph\Output\HtmlRenderer;
use PhpCallGraph\Output\Html3dRenderer;

require dirname(__DIR__) . '/vendor/autoload.php';

function expect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$nodes = [];
foreach (['Producer::dispatch', 'Retry::dispatch', 'Consumer::handle', 'Consumer::save'] as $id) {
    [$class, $method] = explode('::', $id);
    $vendor = $class === 'Retry';
    $file = $vendor ? '/project/packages/Retry.php' : '/project/' . $class . '.php';
    $nodes[$id] = new MethodInfo($id, $class, $method, $file, 1, vendor: $vendor);
}
$edges = [
    new GraphEdge('Producer::dispatch', 'Consumer::handle', 'publish', '/project/Producer.php', 17,
        kind: 'async', route: 'overlay.</script><img src=x>', queue: 'loans.cards'),
    new GraphEdge('Consumer::handle', 'Consumer::save', 'save', '/project/Consumer.php', 20,
        evidence: 'confirmed', hits: 9),
    new GraphEdge('Retry::dispatch', 'Consumer::handle', 'publish', '/project/packages/Retry.php', 25,
        kind: 'async', route: 'overlay.</script><img src=x>', queue: 'loans.cards'),
];

$renderer = new Html3dRenderer();
$slice = new GraphSlice('Consumer::handle', $nodes, $edges);
$html = $renderer->render($slice);
expect(!str_contains($html, '<script src='), 'The CLI 3D export has no external script references.');
expect(str_contains($html, file_get_contents(__DIR__ . '/../public/assets/3d-force-graph-1.80.3.min.js')),
    'The CLI 3D export embeds the bundled distribution.');
expect(!str_contains($html, '</script><img'), 'Unsafe route names remain data inside the HTML.');
expect(preg_match('/^const data = (.*?);$/ms', $html, $embedded) === 1, 'The template embeds the graph.');
$graph = json_decode($embedded[1], true, flags: JSON_THROW_ON_ERROR);
expect(array_column($graph['nodes'], 'id') === array_keys($nodes), 'Both endpoints survive embedding.');
expect(array_column($graph['nodes'], 'vendor') === [false, true, false, false],
    'Vendor nodes use the indexer flag even when the dependency directory has a custom name.');
expect($graph['edges'][0]['kind'] === 'async'
    && $graph['edges'][0]['route'] === 'overlay.</script><img src=x>'
    && $graph['edges'][0]['queue'] === 'loans.cards'
    && $graph['edges'][0]['line'] === 17, 'Route, physical queue and call site survive embedding.');
expect($graph['edges'][1]['evidence'] === 'confirmed' && $graph['edges'][1]['hits'] === 9, 'Evidence survives embedding.');
expect($graph['target'] === 'Consumer::handle'
    && $graph['edges'][2]['from'] === 'Retry::dispatch'
    && $graph['edges'][2]['queue'] === $graph['edges'][0]['queue']
    && $graph['edges'][2]['route'] === $graph['edges'][0]['route'], 'Both senders and their shared route reach the selected handler.');

$overview = [
    'entries' => [
        ['name' => 'Producer::dispatch', 'kind' => 'command', 'label' => 'produce</script><img src=x>', 'distance' => 1],
        ['name' => 'Retry::dispatch', 'kind' => 'candidate', 'label' => 'Нет входящих вызовов', 'distance' => 1],
    ],
    'highlighted' => [0, 2],
    'truncated' => true,
];
$html = $renderer->render(new GraphSlice('Consumer::handle', $nodes, $edges), 'overview', $overview);
expect(!str_contains($html, '</script><img'), 'Entry labels remain data inside the HTML.');
expect(str_contains($html, 'const mode = "overview";'), 'The renderer opens the full graph with route highlighting.');
expect(preg_match('/^const overview = (.*);$/m', $html, $embedded) === 1
    && json_decode($embedded[1], true, flags: JSON_THROW_ON_ERROR) === $overview, 'Both entry routes and the limit reach the browser.');
expect(preg_match('/^const data = (.*?);$/ms', $html, $embedded) === 1
    && json_decode($embedded[1], true, flags: JSON_THROW_ON_ERROR) === $graph, 'The overview keeps the surrounding gray calls and all original call-site details.');

$webHtml = $renderer->render($slice, 'overview', $overview, web: true);
expect(preg_match_all('/<script src="([^"]+)"><\/script>/', $webHtml, $scripts) === 1
    && $scripts[1] === ['graph-script.php?file=3d-force-graph-1.80.3.min.js'], 'The explorer refers to a local versioned library.');
expect(strlen($webHtml) < strlen($html), 'Explorer responses leave the bundle in the browser cache.');

$twoDimensional = (new HtmlRenderer())->render($slice);
expect(!str_contains($twoDimensional, '<script src='), 'The CLI 2D export has no external script references.');
foreach (['cytoscape-3.35.0.min.js', 'dagre-0.8.5.min.js', 'cytoscape-dagre-2.5.0.js'] as $file) {
    expect(str_contains($twoDimensional, file_get_contents(__DIR__ . '/../public/assets/' . $file)),
        'The CLI 2D export embeds ' . $file . '.');
}

echo "3D graph checks passed.\n";
