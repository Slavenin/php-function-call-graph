<?php

declare(strict_types=1);

namespace PhpCallGraph\Console;

use PhpCallGraph\Analysis\ProjectIndex;
use Symfony\Component\Finder\Finder;

/** Resolves the test matrix and the inputs that make its saved traces valid. */
final class TestSuites
{
    /**
     * @param array<string, mixed> $settings
     * @param array<string, string> $schema
     */
    public static function validate(array $settings, array $schema, string $prefix): void
    {
        foreach ($settings as $key => $value) {
            $valid = match ($schema[$key] ?? null) {
                'bool' => is_bool($value),
                'count' => is_int($value) && $value >= 0,
                'parallel' => is_int($value) && $value >= 1 && $value <= 32,
                'string' => self::validString($value) && $value !== '',
                'path' => self::relative($value),
                'paths' => self::validList($value, self::relative(...)),
                'argv' => self::validList($value, self::validString(...)) && ($value[0] ?? '_') !== '',
                'env' => self::validEnvironment($value),
                'suites' => is_array($value) && ($value === [] || !array_is_list($value)),
                default => throw new \RuntimeException(sprintf('Unknown option %s.%s.', $prefix, $key)),
            };
            if (!$valid) {
                throw new \RuntimeException(sprintf('Invalid value for %s.%s.', $prefix, $key));
            }
        }
    }

    /**
     * @param array<string, mixed> $settings
     * @return array<string, array{path:string, config:string, command:list<string>, env:array<string,string>, watch:list<string>, trace_root:?string, timeout:int}>
     */
    public static function resolve(array $settings, string $root): array
    {
        $definitions = $settings['suites'] ?? [];
        $configured = [];
        foreach ($settings['discover'] ?? [] as $pattern) {
            foreach (self::paths($root, [$pattern]) as $file) {
                if (!is_file($file) || !preg_match('/\.xml(?:\.dist)?$/D', $file)) {
                    throw new \RuntimeException(sprintf('Expected a PHPUnit XML file, got %s.', $file));
                }
                $relative = substr($file, strlen(rtrim($root, '/')) + 1);
                $slug = substr(preg_replace('/[^a-zA-Z0-9._-]+/', '-', dirname($relative)), 0, 48);
                $name = 'discovered-' . $slug . '-' . substr(hash('sha256', $relative), 0, 12);
                if (isset($definitions[$name])) {
                    throw new \RuntimeException(sprintf('Test suite name %s conflicts with discovered config %s.', $name, $file));
                }
                $configured[$name] = $file;
            }
        }
        $single = $definitions === [] && $configured === [] && ($settings['discover'] ?? []) === [];
        if ($single) {
            $definitions['run'] = [];
        }
        if ($definitions === [] && $configured === []) {
            throw new \RuntimeException('No test suites matched tests.discover.');
        }
        $definitions += array_fill_keys(array_keys($configured), []);
        $suites = [];
        foreach ($definitions as $name => $definition) {
            $file = $configured[$name] ?? '';
            $path = $file !== ''
                ? dirname($file)
                : realpath($root . '/' . ($definition['directory'] ?? $settings['working_dir'] ?? '.'));
            if ($path === false || !is_dir($path) || !self::inside($path, $root)) {
                throw new \RuntimeException(sprintf('Test suite %s needs a working directory inside the project.', $name));
            }
            $command = $definition['command'] ?? $settings['command'] ?? [];
            if ($command === []) {
                $phpunit = is_file($path . '/vendor/bin/phpunit') ? $path . '/vendor/bin/phpunit' : $root . '/vendor/bin/phpunit';
                if (!is_file($phpunit)) {
                    throw new \RuntimeException(sprintf('PHPUnit was not found for test suite %s. Configure its command.', $name));
                }
                $command = [PHP_BINARY, $phpunit];
                if ($file !== '') {
                    array_push($command, '-c', $file);
                }
            }
            $filename = $single ? 'run.pcg' : 'suite-' . $name . '.pcg';
            $suites[$filename] = [
                'path' => $path,
                'config' => $file,
                'command' => $command,
                'env' => array_replace($settings['env'] ?? [], $definition['env'] ?? []),
                'watch' => $definition['watch'] ?? [],
                'trace_root' => $definition['trace_root'] ?? $settings['trace_root'] ?? null,
                'timeout' => $definition['timeout'] ?? $settings['timeout'] ?? 0,
            ];
        }

        return $suites;
    }

    /** @param array<string, mixed> $settings */
    public static function projectDigest(ProjectIndex $index, array $settings, string $root): string
    {
        $files = [];
        foreach ($index->methods as $method) {
            $file = $method->file;
            if (!self::inside($file, $root)) {
                continue;
            }
            $relative = substr($file, strlen(rtrim($root, '/')) + 1);
            if (!preg_match('~(?:^|/)(?:test|tests|fixtures)/|Test\.php$~i', $relative)) {
                $files[$file] = true;
            }
        }
        $files = [...array_keys($files), ...self::files($root, ['composer.json', 'composer.lock', ...($settings['watch'] ?? [])])];
        $hookPath = realpath($root . '/' . ($settings['working_dir'] ?? '.'));
        if ($hookPath !== false && self::inside($hookPath, $root)) {
            foreach (['setup', 'teardown'] as $hook) {
                array_push($files, ...self::commandFiles($settings[$hook] ?? [], $hookPath, $root));
            }
        }
        $state = [
            PHP_VERSION,
            phpversion('xdebug'),
            $settings['setup'] ?? [],
            $settings['teardown'] ?? [],
            $settings['env'] ?? [],
            $settings['working_dir'] ?? '.',
        ];

        return self::digest($files, $state);
    }

    /** @param array{path:string, config:string, command:list<string>, env:array<string,string>, watch:list<string>, trace_root:?string, timeout:int} $suite */
    public static function fingerprint(array $suite, string $root, string $projectDigest): string
    {
        $files = self::files($suite['path'], [
            '*.php', 'phpunit.xml', 'phpunit.xml.dist', 'tests', 'Tests', 'test', 'Test',
            'composer.json', 'composer.lock', ...$suite['watch'],
        ]);
        if ($suite['config'] !== '') {
            $files[] = $suite['config'];
        }
        array_push($files, ...self::commandFiles($suite['command'], $suite['path'], $root));

        return self::digest($files, [$projectDigest, $suite]);
    }

    /**
     * @param list<string> $command
     * @return list<string>
     */
    private static function commandFiles(array $command, string $cwd, string $root): array
    {
        $files = [];
        foreach ($command as $argument) {
            $argument = strtr($argument, ['{project_dir}' => $root, '{suite_dir}' => $cwd]);
            if ($argument === '') {
                continue;
            }
            $file = realpath(str_starts_with($argument, '/') ? $argument : $cwd . '/' . $argument);
            if ($file !== false && self::inside($file, $root) && is_file($file)) {
                $files[] = $file;
            }
        }

        return $files;
    }

    /**
     * @param list<string> $files
     * @param array<mixed> $state
     */
    private static function digest(array $files, array $state): string
    {
        sort($files, SORT_STRING);
        $hash = hash_init('sha256');
        hash_update($hash, serialize($state));
        foreach (array_unique($files) as $file) {
            $digest = @hash_file('sha256', $file);
            if ($digest === false) {
                throw new \RuntimeException(sprintf('Cannot read trace fingerprint input %s.', $file));
            }
            hash_update($hash, $file . "\0" . $digest);
        }

        return hash_final($hash);
    }

    /**
     * @param list<string> $patterns
     * @return list<string>
     */
    private static function files(string $root, array $patterns): array
    {
        $files = [];
        foreach (self::paths($root, $patterns) as $path) {
            if (is_file($path)) {
                $files[] = $path;
            } elseif (is_dir($path)) {
                foreach ((new Finder())->files()->in($path)->exclude(['.git', 'vendor', 'node_modules', 'cache']) as $file) {
                    if ($file->isLink()) {
                        continue;
                    }
                    $files[] = $file->getPathname();
                }
            }
        }

        return $files;
    }

    /**
     * @param list<string> $patterns
     * @return list<string>
     */
    private static function paths(string $root, array $patterns): array
    {
        $paths = [];
        $literalRoot = addcslashes($root, '\\*?[]');
        foreach ($patterns as $pattern) {
            foreach (glob($literalRoot . '/' . $pattern) ?: [] as $match) {
                $path = realpath($match);
                if ($path === false || !self::inside($path, $root)) {
                    throw new \RuntimeException(sprintf('Test pattern %s must match files inside %s.', $pattern, $root));
                }
                $paths[$path] = true;
            }
        }

        return array_keys($paths);
    }

    private static function inside(string $path, string $root): bool
    {
        return $path === $root || str_starts_with($path, rtrim($root, '/') . '/');
    }

    private static function validList(mixed $value, callable $validate): bool
    {
        if (!is_array($value) || !array_is_list($value)) {
            return false;
        }
        foreach ($value as $item) {
            if (!$validate($item)) {
                return false;
            }
        }

        return true;
    }

    private static function validEnvironment(mixed $value): bool
    {
        if (!is_array($value)) {
            return false;
        }
        foreach ($value as $key => $item) {
            if (!is_string($key) || !preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/D', $key) || !self::validString($item)) {
                return false;
            }
        }

        return true;
    }

    private static function relative(mixed $value): bool
    {
        return self::validString($value) && $value !== '' && !preg_match('~^(?:[A-Za-z]:|[/\\\\])|(?:^|/)\.\.(?:/|$)~', $value);
    }

    private static function validString(mixed $value): bool
    {
        return is_string($value) && !str_contains($value, "\0");
    }
}
