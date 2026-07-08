<?php

declare(strict_types=1);

namespace PhpCallGraph\Console;

use PhpCallGraph\Graph\CallGraphBuilder;
use PhpCallGraph\Graph\GraphSlice;
use PhpCallGraph\Output\DotRenderer;
use PhpCallGraph\Output\HtmlRenderer;
use PhpCallGraph\Output\JsonRenderer;
use PhpCallGraph\Symfony\ContainerMapLoader;
use PhpCallGraph\Analysis\ProjectIndexer;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Helper\ProgressBar;

final class AnalyzeCommand extends Command
{
    protected static $defaultName = 'analyze';

    public function __construct()
    {
        parent::__construct('analyze');
    }

    protected function configure(): void
    {
        $this
            ->setDescription('Build a call graph around a PHP method.')
            ->addArgument('method', InputArgument::REQUIRED, 'Target method, e.g. App\\Service\\Foo::bar')
            ->addOption('project', 'p', InputOption::VALUE_REQUIRED, 'Project root to analyze', getcwd())
            ->addOption('out', 'o', InputOption::VALUE_REQUIRED, 'Output file path', 'call-graph.html')
            ->addOption('format', 'f', InputOption::VALUE_REQUIRED, 'Output format: html, dot, json', 'html')
            ->addOption('depth', 'd', InputOption::VALUE_REQUIRED, 'Max traversal depth in each direction', '8')
            ->addOption('include-vendor', null, InputOption::VALUE_NONE, 'Include vendor files in the graph')
            ->addOption('show-infra', null, InputOption::VALUE_NONE, 'Show Symfony/Doctrine/vendor infrastructure nodes expanded')
            ->addOption('diagnose', null, InputOption::VALUE_NONE, 'Print index and target diagnostics')
            ->addOption('include-tests', null, InputOption::VALUE_NONE, 'Include PHP files and service configs under test directories')
            ->addOption('no-cache', null, InputOption::VALUE_NONE, 'Ignore the per-file analysis cache and rebuild the index from scratch')
            ->addOption('cache-dir', null, InputOption::VALUE_REQUIRED, 'Directory for the persistent per-file analysis cache (defaults to $PHP_CALL_GRAPH_CACHE_DIR or the system temp dir)')
            ->addOption('no-progress', null, InputOption::VALUE_NONE, 'Disable progress bars');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $this->registerSignalHandlers($output);

        $projectRoot = realpath((string) $input->getOption('project'));
        if ($projectRoot === false || !is_dir($projectRoot)) {
            $output->writeln('<error>Invalid project root.</error>');

            return Command::FAILURE;
        }

        $target = (string) $input->getArgument('method');
        $format = strtolower((string) $input->getOption('format'));
        $out = (string) $input->getOption('out');
        $depth = max(1, (int) $input->getOption('depth'));
        $includeVendor = (bool) $input->getOption('include-vendor');
        $showInfrastructure = (bool) $input->getOption('show-infra');
        $diagnose = (bool) $input->getOption('diagnose');
        $includeTests = (bool) $input->getOption('include-tests');
        $useCache = !(bool) $input->getOption('no-cache');
        $cacheDirOption = $input->getOption('cache-dir');
        $cacheDir = is_string($cacheDirOption) && $cacheDirOption !== '' ? $cacheDirOption : null;
        $progress = $this->progressReporter($output, !(bool) $input->getOption('no-progress'));

        $output->writeln(sprintf('<info>Indexing %s</info>', $projectRoot));

        $containerMap = (new ContainerMapLoader())->load($projectRoot, $progress, $includeTests);
        $index = (new ProjectIndexer())->index($projectRoot, $includeVendor, $containerMap, $progress, $includeTests, $useCache, $cacheDir);
        $progress('message', ['message' => 'Building adjacency lists']);
        $graph = (new CallGraphBuilder())->build($index);
        if ($diagnose) {
            $this->writeDiagnostics($output, $target, $index, $graph);
        }
        $progress('message', ['message' => sprintf('Slicing graph around target with depth %d', $depth)]);
        $slice = GraphSlice::around($graph, $target, $depth, $showInfrastructure);

        $renderer = match ($format) {
            'html' => new HtmlRenderer(),
            'dot' => new DotRenderer(),
            'json' => new JsonRenderer(),
            default => null,
        };

        if ($renderer === null) {
            $output->writeln('<error>Unsupported format. Use html, dot or json.</error>');

            return Command::FAILURE;
        }

        $directory = dirname($out);
        if ($directory !== '' && $directory !== '.' && !is_dir($directory)) {
            mkdir($directory, 0777, true);
        }

        $progress('message', ['message' => sprintf('Rendering %s output', $format)]);
        file_put_contents($out, $renderer->render($slice));
        $output->writeln(sprintf('<info>Written %s</info>', $out));
        $output->writeln(sprintf('Nodes: %d, edges: %d', count($slice->nodes), count($slice->edges)));

        return Command::SUCCESS;
    }

    private function registerSignalHandlers(OutputInterface $output): void
    {
        if (!function_exists('pcntl_async_signals') || !function_exists('pcntl_signal')) {
            return;
        }

        pcntl_async_signals(true);
        $handler = static function (int $signal) use ($output): void {
            $output->writeln(sprintf("\n<comment>Interrupted by signal %d.</comment>", $signal));
            exit(130);
        };

        pcntl_signal(SIGINT, $handler);
        pcntl_signal(SIGTERM, $handler);
    }

    /** @return callable(string, array<string, mixed>): void */
    private function progressReporter(OutputInterface $output, bool $enabled): callable
    {
        $bar = null;
        $phase = null;
        $startedAt = null;
        $current = 0;
        $total = 0;
        $lastPlainAt = 0.0;
        $decorated = $output->isDecorated();

        return static function (string $event, array $context = []) use ($output, $enabled, $decorated, &$bar, &$phase, &$startedAt, &$current, &$total, &$lastPlainAt): void {
            if (!$enabled) {
                if ($event === 'message' && isset($context['message'])) {
                    $output->writeln((string) $context['message']);
                }

                return;
            }

            if (!$decorated) {
                if ($event === 'message') {
                    $output->writeln((string) ($context['message'] ?? ''));

                    return;
                }

                if ($event === 'start') {
                    $phase = (string) ($context['phase'] ?? 'Working');
                    $total = max(0, (int) ($context['total'] ?? 0));
                    $current = 0;
                    $startedAt = microtime(true);
                    $lastPlainAt = $startedAt;
                    $output->writeln(sprintf('%s: 0/%d', $phase, $total));

                    return;
                }

                if ($event === 'current') {
                    $now = microtime(true);
                    if ($current === 0 || ($now - $lastPlainAt) >= 5.0) {
                        $output->writeln(sprintf('%s: analyzing %d/%d %s', $phase ?? 'Working', $current + 1, $total, (string) ($context['file'] ?? '')));
                        $lastPlainAt = $now;
                    }

                    return;
                }

                if ($event === 'advance') {
                    ++$current;
                    $now = microtime(true);
                    if ($current === $total || $current % 100 === 0 || ($now - $lastPlainAt) >= 5.0) {
                        $elapsed = $startedAt === null ? 0.0 : $now - $startedAt;
                        $output->writeln(sprintf('%s: %d/%d, %.1fs, %.1f MiB', $phase ?? 'Working', $current, $total, $elapsed, memory_get_usage(true) / 1048576));
                        $lastPlainAt = $now;
                    }

                    return;
                }

                if ($event === 'finish') {
                    $elapsed = $startedAt === null ? 0.0 : microtime(true) - $startedAt;
                    $output->writeln(sprintf('%s: done in %.1fs', $phase ?? 'Working', $elapsed));
                    $phase = null;
                    $startedAt = null;
                }

                return;
            }

            if ($event === 'message') {
                if ($bar instanceof ProgressBar) {
                    $bar->clear();
                }
                $output->writeln(sprintf('<comment>%s</comment>', (string) ($context['message'] ?? '')));
                if ($bar instanceof ProgressBar) {
                    $bar->display();
                }

                return;
            }

            if ($event === 'start') {
                if ($bar instanceof ProgressBar) {
                    $bar->finish();
                    $output->writeln('');
                }

                $phase = (string) ($context['phase'] ?? 'Working');
                $startedAt = microtime(true);
                $total = max(0, (int) ($context['total'] ?? 0));
                $output->writeln(sprintf('<comment>%s</comment>', $phase));
                if ($total === 0) {
                    $output->writeln(' 0 items');
                    $bar = null;

                    return;
                }

                $bar = new ProgressBar($output, $total);
                $bar->setFormat(' %current%/%max% [%bar%] %percent:3s%% %elapsed:6s%/%estimated:-6s% %memory:6s%');
                $bar->setRedrawFrequency(max(1, (int) floor(max(1, $total) / 200)));
                $bar->start();

                return;
            }

            if ($event === 'advance' && $bar instanceof ProgressBar) {
                $bar->advance();

                return;
            }

            if ($event === 'finish' && $bar instanceof ProgressBar) {
                $bar->finish();
                $elapsed = $startedAt === null ? 0.0 : microtime(true) - $startedAt;
                $output->writeln(sprintf(' done in %.1fs', $elapsed));
                $bar = null;
                $phase = null;
                $startedAt = null;
            }
        };
    }

    private function writeDiagnostics(OutputInterface $output, string $target, mixed $index, mixed $graph): void
    {
        $actualTarget = $graph->nodes[$target] ?? null;
        if ($actualTarget === null) {
            foreach ($graph->nodes as $id => $node) {
                if (strtolower($id) === strtolower($target)) {
                    $actualTarget = $node;
                    $target = $id;
                    break;
                }
            }
        }

        $output->writeln('<comment>Diagnostics</comment>');
        $output->writeln(sprintf('Classes: %d', count($index->classes)));
        $output->writeln(sprintf('Methods/functions: %d', count($index->methods)));
        $output->writeln(sprintf('Symfony services: %d', count($index->services)));
        $output->writeln(sprintf('Graph edges: %d', array_sum(array_map('count', $graph->out))));

        if ($actualTarget === null) {
            $output->writeln(sprintf('<error>Target is not indexed: %s</error>', $target));
            $similar = $index->similarMethods($target);
            if ($similar !== []) {
                $output->writeln('Similar indexed methods:');
                foreach ($similar as $method) {
                    $output->writeln('  - ' . $method);
                }
            }

            return;
        }

        $output->writeln(sprintf('<info>Target indexed: %s</info>', $target));
        $output->writeln(sprintf('Target file: %s:%d', $actualTarget->file, $actualTarget->line));
        $output->writeln(sprintf('Incoming edges: %d', count($graph->in[$target] ?? [])));
        $output->writeln(sprintf('Outgoing edges: %d', count($graph->out[$target] ?? [])));
    }
}
