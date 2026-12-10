<?php

declare(strict_types=1);

namespace PhpCallGraph\PhpStan;

use Composer\InstalledVersions;
use PHPStan\Analyser\FileAnalyser;
use PHPStan\Analyser\NodeScopeResolver;
use PHPStan\Collectors\Registry as CollectorRegistry;
use PHPStan\Command\CommandHelper;
use PHPStan\DependencyInjection\ContainerFactory;
use PHPStan\DependencyInjection\NeonAdapter;
use PHPStan\Parser\Parser;

final class PhpStanCallCollector
{
    public function __construct(private readonly ?string $cacheDir = null)
    {
    }

    private function temporaryDirectory(string $projectRoot): string
    {
        $key = hash('sha256', serialize([
            realpath($projectRoot) ?: $projectRoot,
            InstalledVersions::getVersion('phpstan/phpstan'),
            InstalledVersions::getReference('phpstan/phpstan'),
            PHP_VERSION,
        ]));

        if ($this->cacheDir !== null) {
            // PHPStan writes executable PHP files. Keep them outside source discovery.
            $path = $this->cacheDir . '/.pcg-phpstan/' . $key;

            if ((is_dir($path) || @mkdir($path, 0700, true) || is_dir($path)) && is_writable($path)) {
                return realpath($path) ?: $path;
            }
        }

        // The container compiler needs scratch space even with --no-cache.
        return sys_get_temp_dir() . '/php-call-graph/phpstan-' . $key;
    }

    /**
     * @param list<string> $files All project files, used as the type-resolution context.
     * @param list<string> $filesToAnalyze Subset of $files to actually extract calls from (the rest are served from cache).
     * @param array<string, array<string, string>> $propertyTypesByClass Types inferred from typed constructor parameters.
     * @param null|callable(string, array<string, mixed>): void $progress
     * @param array<string, string> $services
     * @return array{calls: list<CallRecord>, completed: list<string>, dependencies: array<string, list<string>>, ancestry: array<string, list<string>>}
     */
    public function collect(string $projectRoot, array $files, array $filesToAnalyze, array $propertyTypesByClass = [], ?callable $progress = null, array $services = [], int $workers = 1): array
    {
        if ($filesToAnalyze === []) {
            return self::emptyResult();
        }

        $containerFactory = new ContainerFactory($projectRoot);
        $container = $containerFactory->create(
            $this->temporaryDirectory($projectRoot),
            self::configFiles($projectRoot),
            $files,
            [$projectRoot],
            [],
            CommandHelper::DEFAULT_LEVEL,
        );
        ContainerFactory::postInitializeContainer($container);

        $fileAnalyserNames = $container->findServiceNamesByType(FileAnalyser::class);
        $fileAnalyser = $container->getService($fileAnalyserNames[0]);
        $nodeScopeResolverNames = $container->findServiceNamesByType(NodeScopeResolver::class);
        if ($nodeScopeResolverNames !== []) {
            $nodeScopeResolver = $container->getService($nodeScopeResolverNames[0]);
            $nodeScopeResolver->setAnalysedFiles($files);
        }

        $this->useRichParser($container, $fileAnalyser);

        $ruleRegistry = new SimpleRuleRegistry([
            new MethodCallRule($propertyTypesByClass, $services),
            new StaticCallRule(),
            new NewRule(),
            new FunctionCallRule(),
            new ClassAncestryRule(),
        ]);
        $collectorRegistry = new CollectorRegistry([]);
        $analysedFiles = array_fill_keys($files, true);

        $analyse = static function (string $file) use ($fileAnalyser, $analysedFiles, $ruleRegistry, $collectorRegistry): array {
            CallStorage::reset();
            AncestryStorage::reset();
            $result = self::emptyResult();
            $result['file'] = $file;
            $result['diagnostic'] = null;

            try {
                $analysis = $fileAnalyser->analyseFile($file, $analysedFiles, $ruleRegistry, $collectorRegistry, null);

                foreach ($analysis->getErrors() as $error) {
                    if (str_starts_with($error->getIdentifier() ?? '', 'phpstan.')) {
                        $result['diagnostic'] = sprintf('PHPStan could not finish %s: %s', $file, $error->getMessage());
                        break;
                    }
                }

                if ($result['diagnostic'] === null) {
                    $result['completed'][] = $file;
                    $result['dependencies'][$file] = array_values(array_unique([...$analysis->getDependencies(), ...$analysis->getUsedTraitDependencies()]));
                }
            } catch (\Throwable $exception) {
                $result['diagnostic'] = sprintf('PHPStan skipped %s: %s', $file, $exception->getMessage());
            }

            $result['calls'] = CallStorage::all();
            $result['ancestry'] = AncestryStorage::all();
            CallStorage::reset();
            AncestryStorage::reset();

            return $result;
        };

        $phase = 'PHPStan pass: calls';
        $total = count($filesToAnalyze);
        $progress?->__invoke('start', ['phase' => $phase, 'total' => $total]);

        if ($workers > 1 && $total >= 32) {
            $chunks = array_chunk($filesToAnalyze, (int) ceil($total / $workers));
            $progress?->__invoke('message', ['message' => sprintf('PHPStan workers: %d', count($chunks))]);
            $result = (new ParallelFileAnalysis())->run($chunks, $analyse, $progress);
        } else {
            $result = self::emptyResult();

            foreach ($filesToAnalyze as $file) {
                $progress?->__invoke('current', ['file' => $file]);
                $part = $analyse($file);

                if ($part['diagnostic'] !== null) {
                    $progress?->__invoke('message', ['message' => $part['diagnostic']]);
                }

                self::appendResult($result, $part);
                $progress?->__invoke('advance', ['file' => $file]);
            }
        }
        $progress?->__invoke('finish', ['phase' => $phase]);

        return $result;
    }

    /** @internal */
    public static function emptyResult(): array
    {
        return ['calls' => [], 'completed' => [], 'dependencies' => [], 'ancestry' => []];
    }

    /** @internal */
    public static function appendResult(array &$result, array $part): void
    {
        array_push($result['calls'], ...$part['calls']);
        array_push($result['completed'], ...$part['completed']);

        foreach ($part['dependencies'] as $file => $dependencies) {
            $result['dependencies'][$file] = $dependencies;
        }

        foreach ($part['ancestry'] as $class => $ancestry) {
            $result['ancestry'][$class] = $ancestry;
        }
    }

    /**
     * PHPStan's default analysis parser keeps method/function bodies empty in this
     * direct FileAnalyser mode. Call graph extraction needs expression nodes, so
     * route FileAnalyser through the rich parser that keeps full bodies.
     */
    private function useRichParser(object $container, FileAnalyser $fileAnalyser): void
    {
        if (!method_exists($container, 'hasService') || !method_exists($container, 'getService')) {
            return;
        }

        if (!$container->hasService('currentPhpVersionRichParser')) {
            return;
        }

        $richParser = $container->getService('currentPhpVersionRichParser');
        if (!$richParser instanceof Parser) {
            return;
        }

        $property = new \ReflectionProperty($fileAnalyser, 'parser');
        $property->setAccessible(true);
        $property->setValue($fileAnalyser, $richParser);
    }

    /** @return list<string> */
    private static function configFiles(string $projectRoot): array
    {
        foreach (['phpstan.neon', 'phpstan.neon.dist'] as $file) {
            $path = $projectRoot . '/' . $file;
            if (is_file($path)) {
                return [$path];
            }
        }

        return [];
    }

    /** @return list<string> */
    public static function analysisInputs(string $projectRoot): array
    {
        $paths = [$projectRoot . '/phpstan.neon' => true, $projectRoot . '/phpstan.neon.dist' => true];
        $pending = self::configFiles($projectRoot);
        $read = [];
        $loader = new NeonAdapter([]);
        while (($config = array_pop($pending)) !== null) {
            $config = realpath($config) ?: $config;

            if (isset($read[$config]) || !is_readable($config) || str_ends_with($config, '.php')) {
                continue;
            }
            $read[$config] = true;

            try {
                $data = $loader->load($config);
            } catch (\Throwable) {
                continue;
            }
            $includes = (array) ($data['includes'] ?? []);
            $external = [
                ...(array) ($data['parameters']['bootstrapFiles'] ?? []),
                ...(array) ($data['parameters']['scanFiles'] ?? []),
                ...(array) ($data['parameters']['stubFiles'] ?? []),
            ];
            foreach ([...$includes, ...$external] as $i => $path) {
                if (!is_string($path) || $path === '') {
                    continue;
                }
                $path = str_replace('%currentWorkingDirectory%', $projectRoot, $path);

                if (str_contains($path, '%rootDir%')) {
                    $path = str_replace('%rootDir%', (new ContainerFactory($projectRoot))->getRootDirectory(), $path);
                }
                $path = preg_replace_callback('/%env\.([^%]+)%/', static fn (array $m): string => getenv($m[1]) ?: $m[0], $path);
                $path = str_starts_with($path, '/') || str_starts_with($path, 'phar://') ? $path : dirname($config) . '/' . $path;
                $paths[$path] = true;

                if ($i < count($includes)) {
                    $pending[] = $path;
                }
            }
        }

        return array_keys($paths);
    }
}
