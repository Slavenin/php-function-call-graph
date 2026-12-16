<?php

declare(strict_types=1);

namespace PhpCallGraph\Analysis;

use Composer\Autoload\ClassLoader;
use PhpCallGraph\Cache\MetadataCache;
use PhpParser\Error;
use PhpParser\Node\Expr;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar;
use PhpParser\Node\Stmt;
use PhpParser\Parser;
use PhpParser\ParserFactory;

/** Finds installed dependencies using Composer's generated maps as data. */
final class ComposerVendors
{
    private const GENERATED_FILES = [
        'autoload_classmap.php', 'autoload_psr4.php', 'autoload_namespaces.php',
        'autoload_files.php', 'autoload_real.php', 'autoload_static.php', 'installed.php', 'installed.json',
    ];

    /** @var array<string, true> */
    private array $directories = [];
    /** @var array<string, string> */
    private array $installations = [];
    /** @var array<string, string|null> */
    private array $scopes = [];
    /** @var array<string, ClassLoader> */
    private array $loaders = [];
    /** @var array<string, array<string, string|null>> */
    private array $classFiles = [];
    /** @var array<string, string|false> */
    private array $hashes = [];
    /** @var list<string> */
    private array $projectInputs = [];
    private string $rootVendor;
    private ?Parser $parser = null;

    public function __construct(
        private string $projectRoot,
        bool $includeTests,
        private ?string $override = null,
        private readonly ?MetadataCache $metadata = null,
    ) {
        $this->projectRoot = rtrim($projectRoot, '/');

        if ($override !== null) {
            $this->directories[$override] = true;
        }

        $this->rootVendor = $this->projectRoot . '/vendor';
        $this->discover($this->projectRoot, $includeTests);
    }

    /** @return list<string> Paths to prune from the project source search. */
    public function excludedPaths(): array
    {
        $paths = [];
        foreach (array_keys($this->directories) as $directory) {
            if (str_starts_with($directory, $this->projectRoot . '/')) {
                $paths[] = substr($directory, strlen($this->projectRoot) + 1);
            }
        }

        return $paths;
    }

    public function scope(string $file, bool $useOverride = true): ?string
    {
        if ($useOverride && $this->override !== null) {
            return $this->override;
        }

        $start = dirname($file);
        $dir = $start;
        while (str_starts_with($dir . '/', $this->projectRoot . '/')) {
            if (array_key_exists($dir, $this->scopes)) {
                return $this->scopes[$start] = $this->scopes[$dir];
            }

            if (isset($this->installations[$dir])) {
                return $this->scopes[$start] = $this->installations[$dir];
            }

            if ($dir === $this->projectRoot) {
                break;
            }

            $dir = dirname($dir);
        }

        return $this->scopes[$start] = null;
    }

    /** @return list<string> */
    public function targetScopes(): array
    {
        if ($this->override !== null) {
            return [$this->override];
        }

        return array_values(array_unique($this->installations));
    }

    /** @return list<string> */
    public function analysisInputs(): array
    {
        $paths = $this->projectInputs;
        $directories = $this->override === null
            ? $this->installations
            : [$this->override, ...$this->installations];
        foreach (array_unique($directories) as $directory) {
            array_push($paths, ...$this->generatedInputs($directory));
        }

        return $paths;
    }

    /** @return list<string> Composer inputs used for PHPStan's project environment. */
    public function rootAnalysisInputs(): array
    {
        return [
            $this->projectRoot . '/composer.json',
            $this->projectRoot . '/composer.lock',
            ...$this->generatedInputs($this->rootVendor),
        ];
    }

    /** @return list<string> Inputs used when resolving calls in this installation. */
    public function scopeInputs(string $directory): array
    {
        $paths = $this->generatedInputs($directory);

        foreach (array_keys($this->installations, $directory, true) as $root) {
            $paths[] = $root . '/composer.json';
            $paths[] = $root . '/composer.lock';
        }

        return $paths;
    }

    /** @return list<string> */
    private function generatedInputs(string $directory): array
    {
        return array_map(static fn (string $file): string => $directory . '/composer/' . $file, self::GENERATED_FILES);
    }

    public function classFile(string $class, string $vendor): ?string
    {
        $path = $this->autoloadFile($class, $vendor);
        $directory = realpath($vendor);

        return $path !== null && $directory !== false && str_starts_with($path, $directory . '/') ? $path : null;
    }

    public function autoloadFile(string $class, string $vendor): ?string
    {
        if (array_key_exists($class, $this->classFiles[$vendor] ?? [])) {
            return $this->classFiles[$vendor][$class];
        }

        $loader = $this->loaders[$vendor] ??= $this->load($vendor);
        $path = $loader->findFile($class);

        return $this->classFiles[$vendor][$class] = $path === false ? null : (realpath($path) ?: null);
    }

    public function hasAutoloadMap(string $vendor): bool
    {
        return is_file($vendor . '/composer/autoload_classmap.php')
            || is_file($vendor . '/composer/autoload_psr4.php')
            || is_file($vendor . '/composer/autoload_namespaces.php');
    }

    public function sameSource(string $first, string $second): bool
    {
        $hash = $this->hashes[$first] ??= @hash_file('sha256', $first);

        return $hash !== false && $hash === ($this->hashes[$second] ??= @hash_file('sha256', $second));
    }

    private function discover(string $root, bool $includeTests): void
    {
        $manifest = $root . '/composer.json';
        $json = is_file($manifest) ? json_decode((string) @file_get_contents($manifest), true) : [];
        $lock = $root . '/composer.lock';

        if ($root === $this->projectRoot || is_file($manifest) || is_file($lock)) {
            $this->projectInputs[] = $manifest;
            $this->projectInputs[] = $lock;
        }
        $configured = $json['config']['vendor-dir'] ?? 'vendor';

        if (is_string($configured) && $configured !== '' && !str_contains($configured, "\0")) {
            $directory = self::normalizePath(str_starts_with($configured, '/') ? $configured : $root . '/' . $configured);

            if ($root === $this->projectRoot) {
                $this->rootVendor = $directory;
            }

            if ($directory !== $root && is_dir($directory)) {
                $this->directories[$directory] = true;

                if (is_dir($directory . '/composer')) {
                    $this->installations[$root] = $directory;
                }
            }
        }

        if (!is_readable($root)) {
            return;
        }

        foreach (new \FilesystemIterator($root) as $entry) {
            $name = $entry->getFilename();
            $path = $entry->getPathname();

            if (!$entry->isDir() || $entry->isLink() || isset($this->directories[$path])
                || str_starts_with($name, '.') || $name === 'vendor' || $name === 'node_modules'
                || str_ends_with($path, '/var/cache') || str_ends_with($path, '/var/log')
                || (!$includeTests && in_array($name, ['test', 'tests', 'Test', 'Tests', 'spec', 'features'], true))) {
                continue;
            }

            $this->discover($path, $includeTests);
        }
    }

    private function load(string $vendor): ClassLoader
    {
        $loader = new ClassLoader();
        $classMap = [];
        foreach ($this->readMap($vendor . '/composer/autoload_classmap.php') as $class => $file) {
            if (is_string($class) && is_string($file) && str_starts_with($file, '/')) {
                $classMap[$class] = $file;
            }
        }
        $loader->addClassMap($classMap);

        foreach (['psr4' => 'setPsr4', 'namespaces' => 'set'] as $map => $setter) {
            foreach ($this->readMap($vendor . '/composer/autoload_' . $map . '.php') as $prefix => $dirs) {
                if (!is_string($prefix) || !is_array($dirs) || ($map === 'psr4' && $prefix !== '' && !str_ends_with($prefix, '\\'))) {
                    continue;
                }

                $loader->$setter($prefix, array_filter($dirs, static fn ($path) => is_string($path) && str_starts_with($path, '/')));
            }
        }

        return $loader;
    }

    /** @return array<mixed> */
    private function readMap(string $path): array
    {
        $path = realpath($path);

        if ($path === false || !is_file($path) || ($source = @file_get_contents($path)) === false) {
            return [];
        }

        $parse = fn (): array => $this->parseMap($source, dirname($path));

        return $this->metadata?->remember('composer-map', $path, hash('sha256', $source), $parse) ?? $parse();
    }

    /** @return array<mixed> */
    private function parseMap(string $source, string $directory): array
    {
        $this->parser ??= (new ParserFactory())->createForHostVersion();
        try {
            $statements = $this->parser->parse($source) ?? [];
        } catch (Error) {
            return [];
        }

        $vars = [];
        foreach ($statements as $statement) {
            if ($statement instanceof Stmt\Expression && $statement->expr instanceof Expr\Assign
                && $statement->expr->var instanceof Expr\Variable && is_string($statement->expr->var->name)) {
                $vars[$statement->expr->var->name] = $this->mapValue($statement->expr->expr, $directory, $vars);
            }

            if ($statement instanceof Stmt\Return_ && $statement->expr instanceof Expr\Array_) {
                return $this->mapValue($statement->expr, $directory, $vars);
            }
        }

        return [];
    }

    /** @param array<string, mixed> $vars */
    private function mapValue(Expr $expr, string $directory, array $vars): array|string|null
    {
        if ($expr instanceof Scalar\String_) {
            return str_contains($expr->value, "\0") ? null : $expr->value;
        }

        if ($expr instanceof Scalar\MagicConst\Dir) {
            return $directory;
        }

        if ($expr instanceof Expr\Variable && is_string($expr->name)) {
            return $vars[$expr->name] ?? null;
        }

        if ($expr instanceof Expr\BinaryOp\Concat) {
            $left = $this->mapValue($expr->left, $directory, $vars);
            $right = $this->mapValue($expr->right, $directory, $vars);

            return is_string($left) && is_string($right) ? $left . $right : null;
        }

        if ($expr instanceof Expr\FuncCall && $expr->name instanceof Name && $expr->name->toString() === 'dirname'
            && isset($expr->args[0]) && $expr->args[0] instanceof \PhpParser\Node\Arg) {
            $arg = $expr->args[1] ?? null;
            $levels = $arg === null ? 1 : ($arg instanceof \PhpParser\Node\Arg && $arg->value instanceof Scalar\Int_ ? $arg->value->value : 0);
            $path = $this->mapValue($expr->args[0]->value, $directory, $vars);

            return is_string($path) && $levels > 0 && $levels <= 100 ? dirname($path, $levels) : null;
        }

        if ($expr instanceof Expr\Array_) {
            $values = [];
            foreach ($expr->items as $item) {
                $value = $this->mapValue($item->value, $directory, $vars);

                if ($item->key instanceof Scalar\String_) {
                    $values[$item->key->value] = $value;
                } elseif ($item->key === null && !$item->unpack) {
                    $values[] = $value;
                }
            }

            return $values;
        }

        return null;
    }

    private static function normalizePath(string $path): string
    {
        $parts = [];
        foreach (explode('/', $path) as $part) {
            if ($part === '..') {
                array_pop($parts);
            } elseif ($part !== '' && $part !== '.') {
                $parts[] = $part;
            }
        }

        return '/' . implode('/', $parts);
    }
}
