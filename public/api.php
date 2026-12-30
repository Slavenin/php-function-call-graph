<?php

declare(strict_types=1);

use PhpCallGraph\Output\Html3dRenderer;
use PhpCallGraph\Output\JsonRenderer;
use PhpCallGraph\Output\SqliteWriter;
use PhpCallGraph\Web\AnalysisClient;
use PhpCallGraph\Web\GraphReader;

require dirname(__DIR__) . '/vendor/autoload.php';

function parameter(string $name, string $default = ''): string
{
    $value = $_GET[$name] ?? $default;

    if (!is_string($value) || strlen($value) > 500) {
        throw new InvalidArgumentException('Недопустимый параметр ' . $name . '.');
    }

    return $value;
}

function number(string $name, string $default = '', int $min = 1, int $max = PHP_INT_MAX): int
{
    $value = filter_var(parameter($name, $default), FILTER_VALIDATE_INT, [
        'options' => ['min_range' => $min, 'max_range' => $max],
    ]);

    if ($value === false) {
        throw new InvalidArgumentException('Недопустимый параметр ' . $name . '.');
    }

    return $value;
}

function json(array $data): void
{
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
}

header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    header('Allow: GET');
    http_response_code(405);
    json(['error' => 'Используйте GET.']);
    return;
}

$engine = 'sqlite';
try {
    $action = parameter('action');
    $file = getenv('PHP_CALL_GRAPH_DB') ?: dirname(__DIR__) . '/var/graph/graph.sqlite';

    if ($action === 'status') {
        $building = SqliteWriter::isWriting($file);
        clearstatcache(true, $file);
        $stat = is_file($file) ? @stat($file) : false;
        $version = $stat === false ? null : hash('sha256', implode(':', [$stat['dev'], $stat['ino'], $stat['size'], $stat['mtime']]));
        json(['building' => $building, 'version' => $version]);
        return;
    }

    if (!in_array($action, ['apps', 'search', 'entries', 'path', 'neighbors', 'overview', 'diff'], true)) {
        throw new InvalidArgumentException('Неизвестный запрос.');
    }

    $app = parameter('app');
    $vendor = number('vendor', '1', 0, 1);
    $analysisUrl = getenv('PHP_CALL_GRAPH_ANALYSIS_URL');
    $remote = $analysisUrl !== false && $analysisUrl !== '' && !in_array($action, ['apps', 'search'], true);

    if ($action === 'diff' && !$remote) {
        throw new DomainException('Для графа изменений нужен сервис анализа NetworkX.');
    }
    $engine = $remote ? 'networkx' : 'sqlite';
    header('X-Graph-Engine: ' . $engine);
    $reader = $remote ? null : new GraphReader($file, $app, $vendor === 1);

    if ($action === 'apps') {
        json(['apps' => $reader->apps(), 'warnings' => $reader->warnings(), 'defaultDepth' => $reader->defaultDepth()]);
        return;
    }

    if ($action === 'search') {
        $q = parameter('q');
        $result = ['methods' => $reader->search($q)];

        if ($app === '' && parameter('suggestApp') === '1') {
            foreach ($result['methods'] as $method) {
                if ($method['name'] === $q) {
                    $result['suggestedApp'] = $reader->uniqueAppForMethod((int) $method['id']);
                    break;
                }
            }
        }

        json($result);
        return;
    }

    $target = $action === 'diff' ? null : number('target');
    $targetName = $target === null ? '' : parameter('targetName');
    $depth = isset($_GET['depth']) || $action === 'neighbors'
        ? number('depth', '1', -1)
        : ($reader ?? new GraphReader($file))->defaultDepth();

    $start = $action === 'path' ? number('start') : null;

    if ($reader === null) {
        $parameters = ['depth' => $depth, 'app' => $app, 'vendor' => $vendor];

        if ($target !== null) {
            $parameters['target'] = $target;
        } else {
            $parameters['component'] = number('component', '0', 0, 2000);
            $diffMethod = parameter('diffMethod');

            if ($diffMethod !== '') {
                $parameters['diffMethod'] = $diffMethod;
            }
        }

        if ($targetName !== '') {
            $parameters['targetName'] = $targetName;
        }

        if ($start !== null) {
            $parameters['start'] = $start;
        }
        $result = (new AnalysisClient($analysisUrl))->query($action, $parameters);
    } else {
        if ($targetName !== '') {
            $reader->assertTargetName($target, $targetName);
        }
        $result = match ($action) {
            'entries' => $reader->entries($target, $depth),
            'path' => $reader->path($start, $target, $depth),
            'overview' => $reader->overview($target, $depth),
            default => $reader->neighbors($target, $depth),
        };
    }

    if ($action === 'entries') {
        json($result);
        return;
    }

    $overview = in_array($action, ['overview', 'diff'], true) ? [
        'entries' => $result['entries'],
        'highlighted' => $result['highlighted'],
        'truncated' => $result['truncated'],
    ] : [];

    if (isset($result['scopes'])) {
        $overview['scopes'] = $result['scopes'];
    }

    if ($action === 'diff') {
        $overview += ['diff' => $result['diff'], 'changed' => $result['changed']];
    }

    if (parameter('view') === '3d' && $result['found']) {
        $mode = match ($action) {
            'path', 'overview' => $action,
            'diff' => 'overview',
            default => 'all',
        };
        header('Content-Type: text/html; charset=utf-8');
        echo (new Html3dRenderer())->render($result['slice'], $mode, $overview, web: true);
        return;
    }

    $graph = (new JsonRenderer())->toArray($result['slice']);
    json($graph + ['found' => $result['found'], 'truncated' => $result['truncated']] + $overview);
} catch (InvalidArgumentException $e) {
    http_response_code(400);
    json(['error' => $e->getMessage()]);
} catch (OutOfBoundsException $e) {
    http_response_code(404);
    json(['error' => $e->getMessage()]);
} catch (DomainException $e) {
    http_response_code(409);
    json(['error' => $e->getMessage()]);
} catch (Throwable $e) {
    error_log($e->getMessage());
    http_response_code(503);
    json(['error' => $engine === 'networkx'
        ? 'Сервис анализа NetworkX недоступен. Проверьте журнал сервиса analysis.'
        : 'Индекс недоступен. Проверьте файл SQLite и журнал сервиса.']);
}
