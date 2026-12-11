<?php

declare(strict_types=1);

namespace PhpCallGraph\Analysis;

use PhpCallGraph\Support\PhpName;
use PhpParser\Error;
use PhpParser\Node;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;

final class BranchDiff
{
    private const BASE_REFS = ['refs/remotes/origin/master', 'refs/heads/master', 'refs/remotes/origin/main', 'refs/heads/main'];

    public function __construct(private readonly string $root)
    {
    }

    /** @return ?array{string, string} Reference and commit ID */
    public function baseRef(): ?array
    {
        $refs = $this->git(['for-each-ref', '--format=%(refname) %(objectname)', ...self::BASE_REFS]);
        $commits = [];

        foreach (explode("\n", trim($refs ?? '')) as $row) {
            if ($row !== '') {
                [$name, $id] = explode(' ', $row, 2);
                $commits[$name] = $id;
            }
        }

        foreach (self::BASE_REFS as $ref) {
            if (isset($commits[$ref])) {
                return [$ref, $commits[$ref]];
            }
        }

        return null;
    }

    /**
     * @param array<string, MethodInfo> $nodes
     * @return array{status: string, baseRef: string, base: string, removed: int, methods: list<string>}
     */
    public function capture(array $nodes): array
    {
        $result = ['status' => 'no-base', 'baseRef' => '', 'base' => '', 'removed' => 0, 'methods' => []];
        $ref = $this->baseRef();

        if ($ref === null) {
            return $result;
        }

        $result['baseRef'] = str_replace(['refs/remotes/', 'refs/heads/'], '', $ref[0]);
        $base = trim($this->git(['merge-base', 'HEAD', $ref[1]]) ?? '');

        if ($base === '') {
            return $result;
        }

        $result['base'] = $base;
        $tracked = $this->git(['diff', '--name-status', '-z', '--relative', '--no-renames', '--no-ext-diff', $base, '--', '.']);
        $untracked = $this->git(['ls-files', '-z', '--others', '--exclude-standard', '--', '.']);
        $prefix = $this->git(['rev-parse', '--show-prefix']);

        if ($tracked === null || $untracked === null || $prefix === null) {
            $result['status'] = 'unavailable';

            return $result;
        }

        $files = array_fill_keys(explode("\0", $untracked), 'A');
        $records = explode("\0", rtrim($tracked, "\0"));

        for ($offset = 0; $offset + 1 < count($records); $offset += 2) {
            $files[$records[$offset + 1]] = $records[$offset];
        }

        $parser = (new ParserFactory())->createForNewestSupportedVersion();
        $traverser = new NodeTraverser(new NameResolver(null, ['replaceNodes' => false]));
        $finder = new NodeFinder();
        $before = $after = $present = $previousDigests = [];
        $result['status'] = 'ready';

        foreach ($files as $file => $status) {
            if (!str_ends_with($file, '.php')) {
                continue;
            }

            $path = rtrim($this->root, '/') . '/' . $file;

            try {
                $oldSource = $status === 'A' ? '' : $this->git(['cat-file', 'blob', $base . ':' . substr($prefix, 0, -1) . $file]);
                $newSource = is_file($path) && !is_link($path) ? @file_get_contents($path) : '';

                if ($oldSource === null || $newSource === false) {
                    $result['status'] = 'partial';
                    continue;
                }

                $snapshots = [];
                foreach ([$oldSource, $newSource] as $source) {
                    if ($source === '') {
                        $snapshots[] = [];
                        continue;
                    }

                    $tree = $traverser->traverse($parser->parse($source) ?? []);
                    $declarations = [];

                    foreach ($finder->find($tree, static fn (Node $node) => $node instanceof Stmt\ClassLike || $node instanceof Stmt\Function_) as $node) {
                        if ($node instanceof Stmt\Function_) {
                            $declarations[PhpName::functionId($node->namespacedName->toString())] = self::digest($node, $source);
                        } elseif ($node->namespacedName !== null) {
                            foreach ($node->getMethods() as $method) {
                                $declarations[PhpName::methodId($node->namespacedName->toString(), $method->name->toString())] = self::digest($method, $source);
                            }
                        }
                    }

                    $snapshots[] = $declarations;
                }

                [$previous, $current] = $snapshots;
                $before[$file] = $previous;
                $present += $current;

                foreach ($previous as $name => $digest) {
                    $previousDigests[$name][$digest] = true;
                }

                $variant = null;
                foreach ($current as $name => $digest) {
                    $id = isset($nodes[$name]) ? $name : $name . '@' . ($variant ??= hash('sha256', $newSource));

                    if (($nodes[$id]->file ?? null) === $path) {
                        $after[$id] = [$file, $name, $digest];
                    }
                }
            } catch (Error) {
                $result['status'] = 'partial';
            }
        }

        foreach ($after as $id => [$file, $name, $digest]) {
            $sameFile = $before[$file][$name] ?? null;

            if ($sameFile === null ? !isset($previousDigests[$name][$digest]) : $sameFile !== $digest) {
                $result['methods'][] = $id;
            }
        }

        $result['removed'] = count(array_diff_key($previousDigests, $present, $nodes));
        sort($result['methods'], SORT_STRING);

        return $result;
    }

    private static function digest(Node $node, string $source): string
    {
        $start = ($node->getComments()[0] ?? $node)->getStartFilePos();

        return hash('xxh128', substr($source, $start, $node->getEndFilePos() - $start + 1));
    }

    /** @param list<string> $arguments */
    private function git(array $arguments): ?string
    {
        $process = @proc_open([
            'git', '--no-optional-locks', '-c', 'core.fsmonitor=false', '-C', $this->root, ...$arguments,
        ], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);

        if ($process === false) {
            return null;
        }

        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);

        return proc_close($process) === 0 && $output !== false ? $output : null;
    }
}
