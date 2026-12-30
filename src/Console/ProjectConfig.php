<?php

declare(strict_types=1);

namespace PhpCallGraph\Console;

use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

final readonly class ProjectConfig
{
    private const OPTIONS = [
        'project' => 'path',
        'out' => 'path',
        'format' => 'string',
        'depth' => 'depth',
        'include_vendor' => 'bool',
        'vendor_depth' => 'int',
        'vendor_dir' => 'path',
        'show_infra' => 'bool',
        'diagnose' => 'bool',
        'include_tests' => 'bool',
        'workers' => 'int',
        'cache' => 'bool',
        'cache_dir' => 'path',
        'trace' => 'paths',
        'trace_root' => 'string',
        'container' => 'path',
        'app_containers' => 'apps',
        'async_map' => 'path',
        'save_evidence' => 'path',
        'progress' => 'bool',
    ];

    private const WATCH_DEFAULTS = ['enabled' => false, 'interval' => 5, 'branches' => true, 'local_changes' => false];

    /**
     * @param list<string> $files
     * @param array<string, mixed> $tests
     */
    private function __construct(
        public array $files = [],
        public array $tests = [],
        public bool $explicit = false,
        public ?string $method = null,
        public array $watch = self::WATCH_DEFAULTS,
        public array $appRules = [],
    ) {
    }

    public static function apply(InputInterface $input): self
    {
        $explicit = $input->getOption('config');

        if ($input->getOption('no-config')) {
            if ($explicit !== null) {
                throw new \RuntimeException('--no-config cannot be combined with --config.');
            }

            return new self();
        }

        $path = self::configPath($input);

        if ($explicit === null && !file_exists($path)) {
            $path = dirname($path) . '/call-graph.local.yaml';

            if (!file_exists($path)) {
                return new self();
            }
        }

        $file = realpath($path);

        if ($file === false || !is_file($file) || !is_readable($file)) {
            throw new \RuntimeException(sprintf('Cannot read config file: %s', $path));
        }

        $directory = dirname($file);
        $files = [$file];
        $data = self::read($file);
        $local = $directory . '/' . pathinfo($file, PATHINFO_FILENAME) . '.local.yaml';

        if (!str_ends_with(pathinfo($file, PATHINFO_FILENAME), '.local') && is_file($local) && realpath($local) !== $file) {
            $files[] = $local;
            $data = self::merge($data, self::read($local));
        }

        $commandFormat = $input->getOption('format');
        $yamlFormat = $data['format'] ?? '3d';
        $switchOutput = $commandFormat !== null && is_string($yamlFormat)
            && (strtolower($commandFormat) === 'sqlite') !== (strtolower($yamlFormat) === 'sqlite');
        $commandApps = $input->getOption('app-container') !== [];
        $commandContainer = $input->getOption('container') !== null;
        $watch = self::watchSettings(array_key_exists('watch', $data) ? $data['watch'] : false);

        foreach ($data as $key => $value) {
            if ($key === 'watch' || $key === 'app_rules') {
                continue;
            }

            if ($key === 'method') {
                self::validate($key, $value, 'string');

                if ($input->getArgument('method') === null) {
                    $input->setArgument('method', $value);
                }

                continue;
            }

            if ($key === 'tests') {
                self::validate($key, $value, 'map');
                continue;
            }

            $type = self::OPTIONS[$key] ?? throw new \RuntimeException(sprintf('Unknown config option: %s', $key));
            self::validate($key, $value, $type);

            if (($key === 'out' && $switchOutput)
                || ($key === 'app_containers' && ($commandContainer || ($commandFormat !== null && strtolower($commandFormat) !== 'sqlite')))
                || ($key === 'container' && $commandApps)) {
                continue;
            }

            $option = $key === 'app_containers' ? 'app-container' : str_replace('_', '-', $key);
            $current = $input->getOption($option);

            if ($current !== null && $current !== []) {
                continue;
            }

            if ($key === 'app_containers') {
                $apps = [];
                foreach ($value as $name => $xml) {
                    $apps[] = $name . '=' . self::path($directory, $xml);
                }
                $value = $apps;
            } elseif ($type === 'path') {
                $value = self::path($directory, $value);
            } elseif ($type === 'paths') {
                $value = array_map(static fn (string $file): string => self::path($directory, $file), $value);
            }

            $input->setOption($option, $value);
        }

        $input->setOption('project', $input->getOption('project') ?? $directory);

        $appRules = AppRules::read(array_key_exists('app_rules', $data) ? $data['app_rules'] : []);

        return new self($files, $data['tests'] ?? [], $explicit !== null, $data['method'] ?? null, $watch, $appRules);
    }

    /** @return array{enabled: bool, interval: int, branches: bool, local_changes: bool} */
    private static function watchSettings(mixed $value): array
    {
        if (is_bool($value)) {
            return ['enabled' => $value] + self::WATCH_DEFAULTS;
        }

        self::validate('watch', $value, 'map');

        foreach ($value as $key => $setting) {
            if (!array_key_exists($key, self::WATCH_DEFAULTS)) {
                throw new \RuntimeException('Unknown watch setting: ' . $key);
            }

            self::validate('watch.' . $key, $setting, $key === 'interval' ? 'int' : 'bool');
        }

        return $value + ['enabled' => true] + self::WATCH_DEFAULTS;
    }

    /** @return list<string> */
    public static function watchPaths(InputInterface $input): array
    {
        if ($input->getOption('no-config')) {
            return [];
        }

        $path = self::configPath($input);
        $resolved = realpath($path) ?: $path;
        $paths = [$path, $resolved];
        foreach ([$path, $resolved] as $file) {
            if (!str_ends_with(pathinfo($file, PATHINFO_FILENAME), '.local')) {
                $paths[] = dirname($file) . '/' . pathinfo($file, PATHINFO_FILENAME) . '.local.yaml';
            }
        }

        return array_values(array_unique($paths));
    }

    private static function configPath(InputInterface $input): string
    {
        return $input->getOption('config') ?? rtrim($input->getOption('project') ?? getcwd(), '/\\') . '/call-graph.yaml';
    }

    /** @return array<string, mixed> */
    private static function read(string $path): array
    {
        try {
            $value = Yaml::parseFile($path, Yaml::PARSE_EXCEPTION_ON_INVALID_TYPE) ?? [];
        } catch (ParseException $error) {
            throw new \RuntimeException($error->getMessage(), previous: $error);
        }
        self::validate($path, $value, 'map');

        return $value;
    }

    /**
     * @param array<string, mixed> $base
     * @param array<string, mixed> $local
     * @return array<string, mixed>
     */
    private static function merge(array $base, array $local): array
    {
        foreach ($local as $key => $value) {
            $previous = $base[$key] ?? null;
            $base[$key] = is_array($previous) && !array_is_list($previous) && is_array($value) && !array_is_list($value)
                ? self::merge($previous, $value)
                : $value;
        }

        return $base;
    }

    private static function validate(string $key, mixed $value, string $type): void
    {
        $valid = match ($type) {
            'bool' => is_bool($value),
            'int' => is_int($value) && $value > 0,
            'depth' => is_int($value) && $value >= -1,
            'string', 'path' => self::validString($value),
            'paths' => is_array($value) && array_is_list($value),
            'apps', 'map' => is_array($value) && ($value === [] || !array_is_list($value)),
        };

        if ($valid && ($type === 'paths' || $type === 'apps')) {
            foreach ($value as $item) {
                $valid = $valid && self::validString($item);
            }
        }

        if (!$valid) {
            throw new \RuntimeException(sprintf('Invalid value for config option %s (expected %s).', $key, $type));
        }
    }

    private static function validString(mixed $value): bool
    {
        return is_string($value) && $value !== '' && !str_contains($value, "\0");
    }

    private static function path(string $directory, string $path): string
    {
        return preg_match('~^(?:[A-Za-z]:)?[/\\\\]~', $path) === 1 ? $path : $directory . '/' . $path;
    }
}
