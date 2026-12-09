<?php

declare(strict_types=1);

namespace PhpCallGraph\PhpStan;

use PHPStan\Analyser\FileAnalyser;
use PHPStan\Analyser\NodeScopeResolver;
use PHPStan\Collectors\Registry as CollectorRegistry;
use PHPStan\Command\CommandHelper;
use PHPStan\DependencyInjection\ContainerFactory;
use PHPStan\Parser\Parser;

final class PhpStanCallCollector
{
    /**
     * @param list<string> $files All project files, used as the type-resolution context.
     * @param list<string> $filesToAnalyze Subset of $files to actually extract calls from (the rest are served from cache).
     * @param array<string, array<string, string>> $propertyTypesByClass Types inferred from typed constructor parameters.
     * @param null|callable(string, array<string, mixed>): void $progress
     * @param array<string, string> $services
     * @return array{calls: list<CallRecord>, completed: list<string>}
     */
    public function collect(string $projectRoot, array $files, array $filesToAnalyze, array $propertyTypesByClass = [], ?callable $progress = null, array $services = []): array
    {
        if ($filesToAnalyze === []) {
            return ['calls' => [], 'completed' => []];
        }

        CallStorage::reset();
        AncestryStorage::reset();

        $containerFactory = new ContainerFactory($projectRoot);
        $container = $containerFactory->create(
            sys_get_temp_dir() . '/php-call-graph/phpstan-' . substr(sha1($projectRoot), 0, 12),
            $this->configFiles($projectRoot),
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

        $completed = [];
        $progress?->__invoke('start', ['phase' => 'PHPStan pass: calls', 'total' => count($filesToAnalyze)]);
        foreach ($filesToAnalyze as $file) {
            $progress?->__invoke('current', ['file' => $file]);
            try {
                $result = $fileAnalyser->analyseFile($file, $analysedFiles, $ruleRegistry, $collectorRegistry, null);
                $failure = null;
                foreach ($result->getErrors() as $error) {
                    if (str_starts_with($error->getIdentifier() ?? '', 'phpstan.')) {
                        $failure = $error->getMessage();
                        break;
                    }
                }
                if ($failure === null) {
                    $completed[] = $file;
                } else {
                    $progress?->__invoke('message', ['message' => sprintf('PHPStan could not finish %s: %s', $file, $failure)]);
                }
            } catch (\Throwable $exception) {
                $progress?->__invoke('message', ['message' => sprintf('PHPStan skipped %s: %s', $file, $exception->getMessage())]);
            }
            $progress?->__invoke('advance', ['file' => $file]);
        }
        $progress?->__invoke('finish', ['phase' => 'PHPStan pass: calls']);

        return ['calls' => CallStorage::all(), 'completed' => $completed];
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
    private function configFiles(string $projectRoot): array
    {
        foreach (['phpstan.neon', 'phpstan.neon.dist'] as $file) {
            $path = $projectRoot . '/' . $file;
            if (is_file($path)) {
                return [$path];
            }
        }

        return [];
    }
}
