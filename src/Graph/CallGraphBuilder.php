<?php

declare(strict_types=1);

namespace PhpCallGraph\Graph;

use PhpCallGraph\Analysis\ProjectIndex;
use PhpCallGraph\Trace\TraceReader;

final class CallGraphBuilder
{
    /**
     * @param list<string> $traces
     * @param iterable<GraphEdge> $compiledAsyncEdges Calls and async transitions from the compiled container.
     * @param list<string> $storedEvidence
     * @param (callable(): void)|null $beforeSave
     */
    public function build(
        ProjectIndex $index,
        array $traces = [],
        ?string $asyncMap = null,
        ?string $traceRoot = null,
        ?string $projectRoot = null,
        ?string $saveEvidence = null,
        iterable $compiledAsyncEdges = [],
        array $storedEvidence = [],
        ?callable $beforeSave = null,
    ): CallGraph
    {
        $graph = new CallGraph();
        foreach ($index->methods as $method) {
            $graph->addNode($method);
        }

        $symbols = $traces !== [] || $storedEvidence !== [] || $asyncMap !== null ? self::symbols($index) : [];
        $observed = [];
        $reader = new TraceReader();
        $this->readObservations($reader, $observed, $traces, $symbols, $traceRoot, $projectRoot);
        $fresh = $saveEvidence === null ? [] : $observed;
        $this->readObservations($reader, $observed, $storedEvidence, $symbols, null, $projectRoot);

        $asyncCallSites = [];
        $routes = [];
        if ($asyncMap !== null) {
            foreach ($this->readAsyncMap($asyncMap, $symbols, $projectRoot) as $edge) {
                if ($edge->file !== '' && $edge->line > 0) {
                    $asyncCallSites[GraphEdge::callSiteKey($edge->from, $edge->to, $edge->file, $edge->line)] = true;
                }
                $routes[$edge->key()] = $edge;
            }
        }
        $manualCallSites = $asyncCallSites;
        $compiledCalls = [];
        foreach ($compiledAsyncEdges as $edge) {
            if ($edge->kind === 'call') {
                $compiledCalls[GraphEdge::callSiteKey($edge->from, $edge->to, $edge->file, $edge->line)] ??= $edge;
                continue;
            }

            if ($edge->file !== '' && $edge->line > 0) {
                $site = GraphEdge::callSiteKey($edge->from, $edge->to, $edge->file, $edge->line);
                if (isset($manualCallSites[$site])) {
                    continue;
                }
                $asyncCallSites[$site] = true;
            }
            $routes[$edge->key()] ??= $edge;
        }
        foreach ($routes as $edge) {
            $graph->addEdge($edge);
        }

        if ($saveEvidence !== null) {
            $this->saveEvidence($reader, $saveEvidence, $fresh, $beforeSave);
            unset($fresh);
        }

        foreach ($index->methods as $method) {
            foreach ($method->calls as $call) {
                if (!isset($graph->nodes[$call->callee])) {
                    continue;
                }

                $hits = 0;
                if ($observed !== [] || $asyncCallSites !== [] || $compiledCalls !== []) {
                    $key = GraphEdge::callSiteKey($call->caller, $call->callee, $call->file, $call->line);
                    $hits = $observed[$key][4] ?? 0;
                    unset($observed[$key], $compiledCalls[$key]);
                    if ($hits === 0 && isset($asyncCallSites[$key])) {
                        continue; // An explicit async route replaces the inferred synchronous call.
                    }
                }

                $graph->addEdge(new GraphEdge(
                    $call->caller,
                    $call->callee,
                    $call->label,
                    $call->file,
                    $call->line,
                    $call->resolved,
                    $call->visualFrom,
                    $hits > 0 ? 'confirmed' : 'static',
                    $hits,
                ));
            }
        }

        foreach ($compiledCalls as $site => $call) {
            $hits = $observed[$site][4] ?? 0;

            if ($hits === 0 && isset($asyncCallSites[$site])) {
                continue;
            }
            unset($observed[$site]);
            $graph->addEdge(new GraphEdge(
                $call->from, $call->to, $call->label, $call->file, $call->line,
                evidence: $hits > 0 ? 'confirmed' : 'static', hits: $hits,
            ));
        }

        foreach ($observed as [$from, $to, $file, $line, $hits]) {
            $graph->addEdge(new GraphEdge(
                $from,
                $to,
                $graph->nodes[$to]->name,
                $file,
                $line,
                evidence: 'runtime',
                hits: $hits,
            ));
        }

        return $graph;
    }

    /** @return array<string, string> */
    public static function symbols(ProjectIndex $index): array
    {
        $symbols = [];
        foreach ($index->methods as $method) {
            $symbols[strtolower($method->id)] = $method->id;
        }

        return $symbols;
    }

    /**
     * @param list<string> $traces
     * @param array<string, string> $symbols
     * @param (callable(): void)|null $beforeSave
     */
    public function compactTraces(
        array $traces,
        array $symbols,
        ?string $traceRoot,
        string $projectRoot,
        string $path,
        ?callable $beforeSave = null,
    ): void
    {
        $observed = [];
        $reader = new TraceReader();
        $this->readObservations($reader, $observed, $traces, $symbols, $traceRoot, $projectRoot);
        $this->saveEvidence($reader, $path, $observed, $beforeSave);
    }

    /**
     * @param array<string, array{string, string, string, int, int}> $observed
     * @param list<string> $traces
     * @param array<string, string> $symbols
     */
    private function readObservations(
        TraceReader $reader,
        array &$observed,
        array $traces,
        array $symbols,
        ?string $traceRoot,
        ?string $projectRoot,
    ): void
    {
        foreach ($traces as $trace) {
            foreach ($reader->calls($trace, $symbols, $traceRoot, $projectRoot) as [$from, $to, $file, $line, $hits]) {
                $key = GraphEdge::callSiteKey($from, $to, $file, $line);
                $observed[$key] ??= [$from, $to, $file, $line, 0];
                if ($observed[$key][4] > PHP_INT_MAX - $hits) {
                    throw new \RuntimeException(sprintf('Evidence hit count overflow in %s', $trace));
                }
                $observed[$key][4] += $hits;
            }
        }
    }

    /** @param array<string, array{string, string, string, int, int}> $observed */
    private function saveEvidence(TraceReader $reader, string $path, array $observed, ?callable $beforeSave): void
    {
        if ((file_exists($path) || is_link($path)) && TraceReader::evidenceVersion($path) === null) {
            throw new \RuntimeException(sprintf('Refusing to overwrite a file that is not an evidence snapshot: %s', $path));
        }

        $directory = dirname($path);
        $temporary = is_dir($directory) ? @tempnam($directory, '.evidence-') : false;
        if ($temporary === false) {
            throw new \RuntimeException(sprintf('Cannot write evidence snapshot: %s', $path));
        }
        try {
            $output = @fopen($temporary, 'wb');
            if ($output === false) {
                throw new \RuntimeException(sprintf('Cannot write evidence snapshot: %s', $path));
            }
            try {
                $files = [];

                foreach ($observed as [, , $file]) {
                    $files[$file] ??= $reader->sourceDigest($file);
                }
                $files = array_filter($files);
                $this->writeEvidenceLine($output, TraceReader::EVIDENCE_HEADER);
                $line = json_encode((object) $files, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
                $this->writeEvidenceLine($output, $line . "\n");

                foreach ($observed as $record) {
                    if (isset($files[$record[2]])) {
                        $this->writeEvidenceLine($output, json_encode($record, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
                    }
                }
            } finally {
                fclose($output);
            }
            if ($beforeSave !== null) {
                $beforeSave();
            }

            if (!@rename($temporary, $path)) {
                throw new \RuntimeException(sprintf('Cannot replace evidence snapshot: %s', $path));
            }
        } finally {
            if (is_file($temporary)) {
                unlink($temporary);
            }
        }
    }

    /** @param resource $output */
    private function writeEvidenceLine($output, string $line): void
    {
        if (@fwrite($output, $line) !== strlen($line)) {
            throw new \RuntimeException('Cannot write evidence snapshot.');
        }
    }

    /**
     * @param array<string, string> $symbols
     * @return \Generator<GraphEdge>
     */
    private function readAsyncMap(string $path, array $symbols, ?string $projectRoot): \Generator
    {
        $json = is_file($path) ? @file_get_contents($path) : false;
        if ($json === false) {
            throw new \RuntimeException(sprintf('Cannot read async map: %s', $path));
        }
        try {
            $routes = json_decode($json, false, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException $error) {
            throw new \RuntimeException(sprintf('Invalid async map %s: %s', $path, $error->getMessage()), previous: $error);
        }
        if (!is_array($routes)) {
            throw new \RuntimeException(sprintf('Expected a JSON array in async map: %s', $path));
        }
        foreach ($routes as $offset => $entry) {
            $from = is_string($entry->from ?? null) ? ($symbols[strtolower(ltrim($entry->from, '\\'))] ?? null) : null;
            $to = is_string($entry->to ?? null) ? ($symbols[strtolower(ltrim($entry->to, '\\'))] ?? null) : null;
            $route = $entry->route ?? null;
            $queue = $entry->queue ?? null;
            $file = $entry->file ?? '';
            $line = $entry->line ?? 0;
            if (
                $from === null || $to === null
                || !is_string($route) || trim($route) === '' || str_contains($route, "\0")
                || ($queue !== null && (!is_string($queue) || trim($queue) === '' || str_contains($queue, "\0")))
                || !is_string($file) || str_contains($file, "\0")
                || !is_int($line) || $line < 0
            ) {
                throw new \RuntimeException(sprintf(
                    'Invalid entry %d in async map %s. Expected indexed from/to IDs, a route, and optional queue/file/line.',
                    $offset + 1,
                    $path,
                ));
            }
            if ($projectRoot !== null && $file !== '' && !str_starts_with($file, '/') && !preg_match('~^[A-Za-z]:[/\\\\]~', $file)) {
                $file = rtrim($projectRoot, '/\\') . '/' . $file;
            }
            if ($file !== '') {
                $file = realpath($file) ?: $file;
            }
            yield new GraphEdge($from, $to, $route, $file, $line, kind: 'async', route: $route, queue: $queue);
        }
    }
}
