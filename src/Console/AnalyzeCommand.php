<?php

declare(strict_types=1);

namespace PhpCallGraph\Console;

use PhpCallGraph\Analysis\ComposerVendors;
use PhpCallGraph\Analysis\ProjectFiles;
use PhpCallGraph\Analysis\ProjectIndex;
use PhpCallGraph\Analysis\ProjectIndexer;
use PhpCallGraph\Cache\MetadataCache;
use PhpCallGraph\Graph\CallGraph;
use PhpCallGraph\Graph\CallGraphBuilder;
use PhpCallGraph\Graph\GraphSlice;
use PhpCallGraph\Output\DotRenderer;
use PhpCallGraph\Output\Html3dRenderer;
use PhpCallGraph\Output\HtmlRenderer;
use PhpCallGraph\Output\JsonRenderer;
use PhpCallGraph\Output\SqliteWriter;
use PhpCallGraph\Symfony\CompiledContainer;
use PhpCallGraph\Symfony\ContainerMapLoader;
use PhpCallGraph\Trace\TraceReader;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArgvInput;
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
            ->setDescription('Build a call graph around a PHP method or index the whole project.')
            ->addArgument('method', InputArgument::OPTIONAL, 'Target method, e.g. App\\Service\\Foo::bar (optional for SQLite)')
            ->addArgument('test-command', InputArgument::IS_ARRAY, 'Command and arguments after -- when using --run')
            ->addOption('config', 'c', InputOption::VALUE_REQUIRED, 'Settings in a YAML file (default: call-graph.yaml in the project)')
            ->addOption('no-config', null, InputOption::VALUE_NONE, 'Ignore the project YAML configuration')
            ->addOption('project', 'p', InputOption::VALUE_REQUIRED, 'Project root to analyze (default: current directory)')
            ->addOption('out', 'o', InputOption::VALUE_REQUIRED, 'Output file path (call-graph.html or graph.sqlite)')
            ->addOption('format', 'f', InputOption::VALUE_REQUIRED, 'Output format: 3d (default), html (2D), dot, json, sqlite')
            ->addOption('depth', 'd', InputOption::VALUE_REQUIRED, 'Max traversal depth in each direction (-1 for unlimited depth, default: -1)')
            ->addOption('include-vendor', null, InputOption::VALUE_NEGATABLE, 'Include methods from referenced Composer dependencies')
            ->addOption('vendor-depth', null, InputOption::VALUE_REQUIRED, 'Max consecutive dependency methods on a path (default: 1). Implies --include-vendor')
            ->addOption('vendor-dir', null, InputOption::VALUE_REQUIRED, 'Use one Composer vendor installation for all dependency lookups. Implies --include-vendor')
            ->addOption('show-infra', null, InputOption::VALUE_NEGATABLE, 'Expand infrastructure nodes in project code')
            ->addOption('diagnose', null, InputOption::VALUE_NEGATABLE, 'Print index and target diagnostics')
            ->addOption('include-tests', null, InputOption::VALUE_NEGATABLE, 'Include PHP files and service configs under test directories')
            ->addOption('workers', null, InputOption::VALUE_REQUIRED, 'Number of PHPStan analysis processes (1-16, default: 1)')
            ->addOption('cache', null, InputOption::VALUE_NEGATABLE, 'Use persistent analysis caches (enabled by default)')
            ->addOption('cache-dir', null, InputOption::VALUE_REQUIRED, 'Directory for the persistent analysis caches (defaults to $PHP_CALL_GRAPH_CACHE_DIR or the system temp dir)')
            ->addOption('run', null, InputOption::VALUE_NEGATABLE, 'Run tests with Xdebug and import traces (default command: php vendor/bin/phpunit)')
            ->addOption('trace', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Import an Xdebug computerized trace (.xt or .xt.gz) or evidence snapshot (.pcg)')
            ->addOption('trace-root', null, InputOption::VALUE_REQUIRED, 'Project root as recorded in traces from a different filesystem')
            ->addOption('container', null, InputOption::VALUE_REQUIRED, 'Compiled Symfony container XML for this application and environment')
            ->addOption('app-container', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Add an application to the SQLite index as NAME=FILE')
            ->addOption('async-map', null, InputOption::VALUE_REQUIRED, 'JSON file with configured async transitions')
            ->addOption('save-evidence', null, InputOption::VALUE_REQUIRED, 'Save aggregated call observations for reuse with --trace')
            ->addOption('watch', null, InputOption::VALUE_NEGATABLE, 'Keep a SQLite index updated as project inputs change')
            ->addOption('progress', null, InputOption::VALUE_NEGATABLE, 'Show progress bars (enabled by default)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $this->registerSignalHandlers($output);
        $cycleCollectionEnabled = gc_enabled();

        try {
            return $this->build($input, $output);
        } catch (WatchStopped $error) {
            return 128 + $error->getCode();
        } catch (ProjectChanged $error) {
            $output->writeln('<error>' . OutputFormatter::escape($error->getMessage()) . '</error>');

            return Command::FAILURE;
        } finally {
            if ($cycleCollectionEnabled) {
                gc_enable();
            } else {
                gc_disable();
            }
        }
    }

    private function build(InputInterface $input, OutputInterface $output): int
    {
        $worker = getenv('PHP_CALL_GRAPH_WATCH_WORKER') === '1';
        $watchService = getenv('PHP_CALL_GRAPH_WATCH_SERVICE') === '1';
        $configPaths = ProjectConfig::watchPaths($input);
        $configFingerprint = $worker ? IndexWatcher::configFingerprint($configPaths) : '';
        $vendorOverride = $input->getOption('vendor-depth') !== null || $input->getOption('vendor-dir') !== null;
        $vendorEnabled = $input->getOption('include-vendor');
        $traceRootOverride = $input->getOption('trace-root');

        try {
            $config = ProjectConfig::apply($input);

            if ($watchService && !$config->watch['enabled']) {
                $output->writeln('Watch is disabled in the YAML configuration.');

                return $worker ? IndexWatcher::DISABLED : Command::SUCCESS;
            }

            if ($watchService && !getenv('PHP_CALL_GRAPH_PROJECT_DIR')) {
                $output->writeln('<error>Watch requires PHP_CALL_GRAPH_PROJECT_DIR in Compose.</error>');

                return Command::INVALID;
            }

            $watch = $worker || ($input->getOption('watch') ?? $config->watch['enabled']);

            if (!$watch && $config->tests !== []) {
                SuiteRunner::validate($config->tests);
            }
        } catch (\RuntimeException|\InvalidArgumentException $error) {
            $output->writeln('<error>' . OutputFormatter::escape($error->getMessage()) . '</error>');

            return Command::INVALID;
        }

        $projectRoot = realpath($input->getOption('project') ?? getcwd());
        if ($projectRoot === false || !is_dir($projectRoot)) {
            $output->writeln('<error>Invalid project root.</error>');

            return Command::FAILURE;
        }

        if ($watchService) {
            $projectMount = realpath(getenv('PHP_CALL_GRAPH_PROJECT_TARGET') ?: '/project');

            if ($projectMount === false || ($projectRoot !== $projectMount && !str_starts_with($projectRoot, $projectMount . '/'))) {
                $output->writeln('<error>The YAML project path must be inside the Compose project mount.</error>');

                return Command::INVALID;
            }
        }

        $format = strtolower($input->getOption('format') ?? '3d');
        $sqlite = $format === 'sqlite';
        $depth = filter_var($input->getOption('depth') ?? -1, FILTER_VALIDATE_INT, ['options' => ['min_range' => -1]]);

        if ($depth === false) {
            $output->writeln('<error>--depth requires an integer of -1 or greater.</error>');

            return Command::INVALID;
        }

        if ($watch && (!$sqlite || $input->getOption('run') === true || $input->hasParameterOption('--save-evidence', true))) {
            $output->writeln('<error>--watch requires --format=sqlite and cannot be combined with --run or --save-evidence.</error>');

            return Command::INVALID;
        }

        $configuredTarget = $input->getArgument('method');
        if ($sqlite && $input instanceof ArgvInput) {
            $tokens = method_exists($input, 'getRawTokens') ? $input->getRawTokens() : array_slice($_SERVER['argv'] ?? [], 1);
            $separator = array_search('--', $tokens, true);

            if ($separator !== false && count($tokens) - $separator - 1 === count($input->getArgument('test-command')) + 1
                && $configuredTarget === $tokens[$separator + 1]) {
                $input->setArgument('test-command', array_slice($tokens, $separator + 1));
                $configuredTarget = $config->method;
            }
        }
        $target = (string) $configuredTarget;
        $renderer = match ($format) {
            '3d' => new Html3dRenderer(),
            'html' => new HtmlRenderer(),
            'dot' => new DotRenderer(),
            'json' => new JsonRenderer(),
            default => null,
        };

        if (!$sqlite && $renderer === null) {
            $output->writeln('<error>Unsupported format. Use 3d, html, dot, json or sqlite.</error>');

            return Command::FAILURE;
        }

        if (!$sqlite && $target === '') {
            $output->writeln('<error>A target method is required for this output format.</error>');

            return Command::INVALID;
        }

        if ($sqlite && (!class_exists(\PDO::class) || !in_array('sqlite', \PDO::getAvailableDrivers(), true))) {
            $output->writeln('<error>The SQLite index requires the PDO SQLite extension.</error>');

            return Command::FAILURE;
        }

        $vendorEnabled ??= $vendorOverride ? true : $input->getOption('include-vendor');
        $vendorDepthOption = $vendorEnabled === false ? null : $input->getOption('vendor-depth');
        $vendorDepth = filter_var($vendorDepthOption ?? '1', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        if ($vendorDepth === false) {
            $output->writeln('<error>--vendor-depth requires a positive integer.</error>');

            return Command::INVALID;
        }

        $vendorDir = null;
        $vendorDirOption = $vendorEnabled === false ? null : $input->getOption('vendor-dir');

        if ($vendorDirOption !== null) {
            $path = preg_match('~^(?:[A-Za-z]:)?[/\\\\]~', $vendorDirOption) === 1
                ? $vendorDirOption
                : $projectRoot . '/' . $vendorDirOption;
            $vendorDir = realpath($path);

            if ($vendorDirOption === '' || $vendorDir === false || !is_dir($vendorDir . '/composer')) {
                $output->writeln('<error>--vendor-dir requires an existing Composer vendor directory.</error>');

                return Command::INVALID;
            }
        }

        $tests = $watch ? [] : $config->tests;
        $configuredRun = $input->getOption('run') === null && ($tests['enabled'] ?? false);
        if ($configuredRun && !$config->explicit) {
            $output->writeln('<error>Tests are enabled in the project config. Use --run or select a trusted file with --config. Use --no-run to only build the graph.</error>');

            return Command::INVALID;
        }

        $run = $input->getOption('run') ?? $configuredRun;
        $cliCommand = $input->getArgument('test-command');
        if (!$run && $cliCommand !== []) {
            $output->writeln('<error>A test command requires --run. Put its arguments after --.</error>');

            return Command::INVALID;
        }
        $suiteRun = $run && $cliCommand === [] && array_diff_key($tests, array_flip(['enabled', 'command'])) !== [];
        if ($suiteRun && !$sqlite) {
            $output->writeln('<error>Configured test suites and runner settings require --format=sqlite.</error>');

            return Command::INVALID;
        }

        $command = $cliCommand ?: ($tests['command'] ?? []);
        if ($run && !$suiteRun && $command === []) {
            if (!is_file($projectRoot . '/vendor/bin/phpunit')) {
                $output->writeln('<error>vendor/bin/phpunit is missing. Specify a test command after --.</error>');

                return Command::FAILURE;
            }
            if (version_compare(phpversion('xdebug') ?: '0', '3.3', '<')) {
                $output->writeln('<error>The default test command requires Xdebug 3.3 or later in PHP CLI.</error>');

                return Command::FAILURE;
            }
            $command = [PHP_BINARY, 'vendor/bin/phpunit'];
        }
        if ($run && !$suiteRun && $command[0] === '') {
            $output->writeln('<error>The test command executable must not be empty.</error>');

            return Command::INVALID;
        }

        $traces = $input->getOption('trace');
        $traceRoot = $input->getOption('trace-root');
        if ($suiteRun) {
            $tests['trace_root'] ??= $traceRoot;
            if ($traceRootOverride !== null) {
                $tests['trace_root'] = $traceRootOverride;
                foreach ($tests['suites'] ?? [] as $name => $settings) {
                    $tests['suites'][$name]['trace_root'] = $traceRootOverride;
                }
            }
        } elseif ($run) {
            $traceRoot = $traceRootOverride ?? $tests['trace_root'] ?? $traceRoot;
        }
        $asyncMap = $input->getOption('async-map');
        $saveEvidence = $watch ? null : $input->getOption('save-evidence');
        if ($input->getOption('run') === false && $traces === [] && !$input->hasParameterOption('--save-evidence', true)) {
            $saveEvidence = null;
        }
        if ($suiteRun && $saveEvidence !== null) {
            $output->writeln('<error>Configured test suites save separate snapshots automatically. Remove --save-evidence or use an explicit single test command.</error>');

            return Command::INVALID;
        }
        $containerFile = $input->getOption('container');
        $appOptions = $input->getOption('app-container');
        $out = $input->getOption('out') ?? ($sqlite ? 'graph.sqlite' : 'call-graph.html');

        if ($appOptions !== [] && (!$sqlite || $containerFile !== null)) {
            $output->writeln('<error>--app-container requires --format=sqlite and cannot be combined with --container.</error>');

            return Command::INVALID;
        }

        $appFiles = [];
        $appInputPaths = [];
        foreach ($appOptions as $option) {
            [$name, $file] = array_pad(explode('=', $option, 2), 2, '');
            $candidate = is_file($file) ? $file : $projectRoot . '/' . $file;
            $path = realpath($candidate);

            if (preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]{0,79}$/D', $name) !== 1 || isset($appFiles[$name])
                || $path === false || !is_file($path) || !is_readable($path)) {
                $output->writeln('<error>Each --app-container needs a unique NAME and a readable XML file.</error>');

                return Command::INVALID;
            }

            $appFiles[$name] = $path;
            $appInputPaths[] = $candidate;
        }

        if ($out === '' || $saveEvidence === '') {
            $output->writeln('<error>Output paths must not be empty.</error>');

            return Command::INVALID;
        }
        $evidenceDirectory = $sqlite && !$watch ? $out . '.evidence' : null;
        if ($evidenceDirectory !== null && $run && !$suiteRun) {
            $saveEvidence ??= $evidenceDirectory . '/run.pcg';
        }
        $containerLoader = new ContainerMapLoader();
        if ($containerFile === null && !$sqlite) {
            $candidates = $containerLoader->compiledContainerFiles($projectRoot);
            if (count($candidates) === 1) {
                $containerFile = $candidates[0];
            } elseif ($candidates !== []) {
                $output->writeln('<comment>Multiple compiled Symfony containers were found. Use --container=FILE to select the application and environment.</comment>');
            }
        }
        $inputPaths = [...$config->files, ...$traces, ...array_values($appFiles)];
        if ($asyncMap !== null) {
            $inputPaths[] = $asyncMap;
        }
        if ($containerFile !== null) {
            $inputPaths[] = $containerFile;
        }
        if (self::matchesAnyPath($out, $inputPaths)) {
            $output->writeln('<error>--out must use a path distinct from all inputs.</error>');

            return Command::INVALID;
        }
        if ($saveEvidence !== null) {
            if (self::matchesAnyPath($saveEvidence, [$out, ...$inputPaths])) {
                $output->writeln('<error>--save-evidence must use a path distinct from --out and all inputs.</error>');

                return Command::INVALID;
            }
        }
        foreach ($traces as $trace) {
            if (TraceReader::evidenceVersion($trace) === 1) {
                $output->writeln('Importing legacy evidence without source hashes: ' . $trace, OutputInterface::OUTPUT_RAW);
            }
        }
        $storedEvidence = self::storedEvidence($evidenceDirectory, $saveEvidence, $output, $traces);
        $explicitTraces = $traces;
        if ($storedEvidence !== []) {
            if (self::matchesAnyPath($out, $storedEvidence)) {
                $output->writeln('<error>--out must use a path distinct from all inputs.</error>');

                return Command::INVALID;
            }
            $inputPaths = [...$inputPaths, ...$storedEvidence];
            $traces = array_values(array_filter($traces, static fn (string $path): bool => !self::matchesAnyPath($path, $storedEvidence)));
        }
        if ($saveEvidence !== null && !$run && $traces === []) {
            $output->writeln('<error>--save-evidence requires --run or --trace for a new source outside the stored snapshots.</error>');

            return Command::INVALID;
        }
        $includeVendor = $vendorEnabled === true || $vendorDepthOption !== null || $vendorDir !== null;
        $showInfrastructure = (bool) $input->getOption('show-infra');
        $diagnose = (bool) $input->getOption('diagnose');
        $includeTests = (bool) $input->getOption('include-tests');
        $workers = filter_var($input->getOption('workers') ?? 1, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 16]]);

        if ($workers === false) {
            $output->writeln('<error>--workers requires an integer from 1 to 16.</error>');

            return Command::INVALID;
        }

        $useCache = $input->getOption('cache') ?? true;
        $cacheDirOption = $input->getOption('cache-dir');
        $cacheDir = is_string($cacheDirOption) && $cacheDirOption !== '' ? $cacheDirOption : null;
        $progress = $this->progressReporter($output, $input->getOption('progress') ?? true);
        // The target may itself be a vendor node. The total depth counts edges.
        $indexVendorDepth = $sqlite || $depth === -1 ? $vendorDepth : min($vendorDepth - 1, $depth) + 1;
        $deferCycleCollection = $sqlite && !$run && $indexVendorDepth <= 1;
        $watcher = null;
        $writer = null;
        $assertGitUnchanged = static function (): void {};
        try {
            if ($watch) {
                $xml = $containerFile === null ? $appFiles : [$containerFile];
                $inputs = [...$inputPaths, ...$appInputPaths, ...$configPaths];
                foreach ($xml as $file) {
                    $inputs[] = dirname($file) . '/url_generating_routes.php';
                }

                if (self::matchesAnyPath($out, $inputs)) {
                    throw new \RuntimeException('--out must use a path distinct from all watch inputs.');
                }

                if (!$worker) {
                    IndexWatcher::launch($projectRoot, $config->watch, array_values(array_unique($inputs)));
                }
            }

            if ($sqlite) {
                self::prepareOutputDirectory($out);
                $writer = SqliteWriter::acquire($out);
            }

            $metadata = new MetadataCache($useCache, $cacheDir);

            if ($worker) {
                $watcher = new IndexWatcher(
                    new WatchInputs($projectRoot, $includeTests, $vendorDir, $inputs, $out),
                    $configPaths,
                    $configFingerprint,
                    $metadata,
                    $useCache,
                    $watchService ? $config->watch['interval'] : null,
                );
                $report = $progress;
                $progress = static function (string $event, array $context = []) use ($watcher, $report): void {
                    $watcher->checkpoint();
                    $report($event, $context);
                };
            } elseif ($sqlite || $run || $saveEvidence !== null) {
                $gitInputs = new WatchInputs($projectRoot, $includeTests, $vendorDir, [], $out);
                $gitState = $gitInputs->gitState();
                $assertGitUnchanged = static function () use ($gitInputs, $gitState): void {
                    if ($gitInputs->gitState() !== $gitState) {
                        throw new ProjectChanged('Git references changed during analysis. Restart the build for the current checkout.');
                    }
                };
            }

            $output->writeln(sprintf('<info>Indexing %s</info>', $projectRoot));
            $containerName = $containerFile === null ? '' : basename($containerFile, '.xml');
            $container = $containerFile === null ? null : new CompiledContainer($containerFile, $metadata, $config->appRules[$containerName] ?? []);
            $generalRules = isset($config->appRules['']) ? new CompiledContainer(null, rules: $config->appRules['']) : null;

            if ($container !== null) {
                $progress('message', ['message' => sprintf('Using compiled Symfony container %s', $containerFile)]);
            }

            $apps = [];
            foreach ($appFiles as $app => $file) {
                $apps[$app] = [$file, new CompiledContainer($file, $metadata, $config->appRules[$app] ?? [])];
            }

            if ($sqlite && $container !== null) {
                $apps[$containerName] = [realpath($containerFile), $container];
            }

            if ($sqlite && $generalRules !== null) {
                $apps[''] = [$projectRoot, $generalRules];
            }

            $vendors = $watcher?->snapshot['vendors'] ?? new ComposerVendors($projectRoot, $includeTests, $vendorDir, $metadata);
            $excluded = $vendors->excludedPaths();
            $projectFiles = $watcher?->snapshot['files'];

            if ($projectFiles === null) {
                $progress('message', ['message' => 'Discovering project files with fdfind']);
                $projectFiles = ProjectFiles::discover($projectRoot, $includeTests, $excluded);
            }

            $containerMap = $container?->services() ?? $containerLoader->load(
                $projectRoot, $progress, $includeTests, vendorExcludedPaths: $excluded, projectFiles: $projectFiles,
                configFiles: $watcher?->snapshot['configFiles'],
            );

            $indexer = new ProjectIndexer(guardedBuild: $worker, workers: $workers);
            $index = $indexer->index(
                $projectRoot, $includeVendor, $containerMap, $progress, $includeTests, $useCache, $cacheDir,
                vendorDepth: $indexVendorDepth, vendorDir: $vendorDir, target: $target === '' ? null : $target, vendors: $vendors,
                projectFiles: $projectFiles,
                phpHashes: $watcher?->snapshot['phpHashes'],
                // This worker publishes once. Keep the cycle collector active during PHPStan.
                afterAnalysis: $deferCycleCollection ? gc_disable(...) : null,
            );

            if (!$sqlite && $container !== null) {
                foreach ($container->warnings($index) as $warning) {
                    $output->writeln('Warning: Symfony container may be out of date. ' . $warning, OutputInterface::OUTPUT_RAW);
                }
            }
        } catch (\RuntimeException $error) {
            $output->writeln('<error>' . OutputFormatter::escape($error->getMessage()) . '</error>');

            return $worker && $error->getCode() === IndexWatcher::TEMPORARY_FAILURE
                ? IndexWatcher::TEMPORARY_FAILURE : Command::FAILURE;
        }
        if ($run && $target !== '' && !isset($index->methods[$target])) {
            foreach ($index->methods as $id => $method) {
                if (strcasecmp($id, $target) === 0) {
                    $target = $id;
                    break;
                }
            }
            if (!isset($index->methods[$target])) {
                $this->writeMissingTarget($output, $target, $index->similarMethods($target));

                return Command::FAILURE;
            }
        }
        if ($suiteRun) {
            $publish = function () use ($writer, $evidenceDirectory, $out, $explicitTraces, $asyncMap, $traceRoot, $index, $projectRoot, $vendors, $apps, $output, $progress, $diagnose, $assertGitUnchanged, $depth): void {
                $assertGitUnchanged();
                $stored = self::storedEvidence($evidenceDirectory, null);
                if (self::matchesAnyPath($out, $stored)) {
                    throw new \RuntimeException('--out must use a path distinct from all inputs.');
                }
                $fresh = array_values(array_filter($explicitTraces, static fn (string $path): bool => !self::matchesAnyPath($path, $stored)));
                $progress('message', ['message' => 'Building adjacency lists']);
                $graph = (new CallGraphBuilder())->build($index, $fresh, $asyncMap, $traceRoot, $projectRoot, storedEvidence: $stored);
                $progress('message', ['message' => 'Writing SQLite graph and application metadata']);
                self::writeSqlite($writer, $out, $graph, $index, $vendors, $projectRoot, $apps, $output, $diagnose, $assertGitUnchanged, $depth);
            };

            try {
                return (new SuiteRunner())->run($tests, $projectRoot, $out, $index, $output, $publish, $assertGitUnchanged);
            } catch (\RuntimeException|\InvalidArgumentException $error) {
                $output->writeln('<error>' . OutputFormatter::escape($error->getMessage()) . '</error>');

                return Command::FAILURE;
            }
        }

        $traceRun = null;
        try {
            if ($run) {
                $assertGitUnchanged();
                $progress('message', ['message' => 'Running tests with Xdebug']);
                $traceRun = new TestTraceRun();
                $status = $traceRun->run($command, $projectRoot);
                if ($status !== 0) {
                    $output->writeln(sprintf('<error>Test command exited with status %d.</error>', $status));

                    return $status;
                }
                $generated = $traceRun->files();
                if ($generated === []) {
                    $output->writeln('<error>No Xdebug traces were produced. Check that the test command runs PHP with Xdebug and inherits its configuration.</error>');

                    return Command::FAILURE;
                }
                $traces = array_merge($traces, $generated);
                $assertGitUnchanged();
            }

            if ($evidenceDirectory !== null && $saveEvidence !== null
                && self::matchesAnyPath(dirname($saveEvidence), [$evidenceDirectory])
                && !is_dir($evidenceDirectory) && !@mkdir($evidenceDirectory, 0700, true) && !is_dir($evidenceDirectory)) {
                $output->writeln('<error>Cannot create the evidence directory.</error>');

                return Command::FAILURE;
            }

            $directSqlite = $sqlite && !$run && $traces === [] && $storedEvidence === []
                && $asyncMap === null && $saveEvidence === null && $indexVendorDepth <= 1;
            $graph = null;

            if ($directSqlite) {
                $progress('message', ['message' => 'Writing static calls directly to SQLite']);
            } else {
                $progress('message', ['message' => 'Building adjacency lists']);
                $compiledEdges = static function () use ($container, $generalRules, $index): iterable {
                    yield from $container?->edges($index) ?? [];
                    yield from $generalRules?->edges($index) ?? [];
                };
                $graph = (new CallGraphBuilder())->build(
                    $index, $traces, $asyncMap, $traceRoot, $projectRoot, $saveEvidence, $sqlite ? [] : $compiledEdges(),
                    $storedEvidence, $assertGitUnchanged,
                );
            }
        } finally {
            $traceRun?->close();
        }
        if ($diagnose && !$sqlite) {
            foreach ([...($container?->diagnostics() ?? []), ...($generalRules?->diagnostics() ?? [])] as $message) {
                $output->writeln($message, OutputInterface::OUTPUT_RAW);
            }
            $this->writeDiagnostics($output, $target, $index, $graph);
        }
        if (self::matchesAnyPath($out, $saveEvidence === null ? $inputPaths : [$saveEvidence, ...$inputPaths])) {
            $output->writeln('<error>--out must use a path distinct from the evidence file and all inputs.</error>');

            return Command::INVALID;
        }

        if ($sqlite) {
            $progress('message', ['message' => 'Writing SQLite graph and application metadata']);
            try {
                $beforePublish = $watcher === null ? $assertGitUnchanged : static function () use ($watcher, $indexer): void {
                    $watcher->beforePublish();
                    $indexer->commitState();
                    $watcher->checkpoint();
                };
                self::writeSqlite($writer, $out, $graph, $index, $vendors, $projectRoot, $apps, $output, $diagnose, $beforePublish, $depth);
            } catch (\RuntimeException $error) {
                $output->writeln('<error>' . OutputFormatter::escape($error->getMessage()) . '</error>');

                return $worker && $error->getCode() === IndexWatcher::TEMPORARY_FAILURE
                    ? IndexWatcher::TEMPORARY_FAILURE : Command::FAILURE;
            }

            return Command::SUCCESS;
        }

        $progress('message', ['message' => sprintf('Slicing graph around target with depth %d', $depth)]);
        $slice = GraphSlice::around($graph, $target, $depth, $showInfrastructure, $vendorDepth);
        $progress('message', ['message' => sprintf('Rendering %s output', $format)]);
        $rendered = $renderer->render($slice);

        try {
            self::prepareOutputDirectory($out);
        } catch (\RuntimeException $error) {
            $output->writeln('<error>' . OutputFormatter::escape($error->getMessage()) . '</error>');

            return Command::FAILURE;
        }

        $assertGitUnchanged();

        if (@file_put_contents($out, $rendered) !== strlen($rendered)) {
            $output->writeln('<error>Cannot write the complete graph to the output file.</error>');

            return Command::FAILURE;
        }
        $output->writeln(sprintf('<info>Written %s</info>', $out));
        $output->writeln(sprintf('Nodes: %d, edges: %d', count($slice->nodes), count($slice->edges)));

        return Command::SUCCESS;
    }

    private static function writeSqlite(
        SqliteWriter $writer,
        string $out,
        ?CallGraph $graph,
        ProjectIndex $index,
        ComposerVendors $vendors,
        string $projectRoot,
        array $apps,
        OutputInterface $output,
        bool $diagnose,
        ?callable $beforePublish,
        int $depth,
    ): void {
        $edges = $writer->write($out, $graph, $index, $vendors, $projectRoot, $apps, $beforePublish, $depth);
        foreach ($apps as $app => [, $appContainer]) {
            foreach ($appContainer->warnings($index) as $warning) {
                $output->writeln(sprintf('Warning: Symfony container for %s may be out of date. %s', $app, $warning), OutputInterface::OUTPUT_RAW);
            }
        }
        if ($diagnose) {
            foreach ($apps as $app => [, $appContainer]) {
                foreach ($appContainer->diagnostics() as $message) {
                    $output->writeln(sprintf('%s: %s', $app, $message), OutputInterface::OUTPUT_RAW);
                }
            }
        }

        $output->writeln(sprintf('<info>Written %s</info>', $out));
        $output->writeln(sprintf('Nodes: %d, edges: %d before application overlays', count($graph?->nodes ?? $index->methods), $edges));
    }

    private static function prepareOutputDirectory(string $file): void
    {
        $directory = dirname($file);

        if (!is_dir($directory) && !@mkdir($directory, 0777, true) && !is_dir($directory)) {
            throw new \RuntimeException('Cannot create the output directory.');
        }
    }

    /**
     * @param list<string> $explicit
     * @return list<string>
     */
    private static function storedEvidence(?string $directory, ?string $excluded, ?OutputInterface $output = null, array $explicit = []): array
    {
        if ($directory === null || !is_dir($directory)) {
            return [];
        }

        $paths = [];
        foreach (new \FilesystemIterator($directory) as $entry) {
            if ($entry->isFile() && $entry->getExtension() === 'pcg') {
                $paths[] = $entry->getPathname();
            }
        }
        sort($paths, SORT_STRING);
        $aliases = $excluded === null ? [] : [$excluded];
        $stored = [];
        foreach ($paths as $path) {
            if (self::matchesAnyPath($path, $aliases)) {
                continue;
            }
            $aliases[] = $path;

            if (TraceReader::evidenceVersion($path) === 1) {
                if ($output !== null && !self::matchesAnyPath($path, $explicit)) {
                    $output->writeln('Skipping legacy evidence without source hashes. Run the tests again: ' . $path, OutputInterface::OUTPUT_RAW);
                }
                continue;
            }

            $stored[] = $path;
        }

        return $stored;
    }

    /** @param list<string> $others */
    private static function matchesAnyPath(string $path, array $others): bool
    {
        $path = self::absolutePath($path);
        $stat = @stat($path);
        foreach ($others as $other) {
            $other = self::absolutePath($other);
            if ($other === $path) {
                return true;
            }
            $otherStat = $stat === false ? false : @stat($other);
            if ($otherStat !== false && $stat['dev'] === $otherStat['dev'] && $stat['ino'] === $otherStat['ino']) {
                return true;
            }
        }

        return false;
    }

    private static function absolutePath(string $path): string
    {
        return realpath($path) ?: (realpath(dirname($path)) ?: dirname($path)) . DIRECTORY_SEPARATOR . basename($path);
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
                    $before = $current;
                    $current += (int) ($context['count'] ?? 1);
                    $now = microtime(true);
                    if ($current === $total || intdiv($current, 100) > intdiv($before, 100) || ($now - $lastPlainAt) >= 5.0) {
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
                $bar->advance((int) ($context['count'] ?? 1));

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
            $this->writeMissingTarget($output, $target, $index->similarMethods($target));

            return;
        }

        $output->writeln(sprintf('<info>Target indexed: %s</info>', $target));
        $output->writeln(sprintf('Target file: %s:%d', $actualTarget->file, $actualTarget->line));
        $output->writeln(sprintf('Incoming edges: %d', count($graph->in[$target] ?? [])));
        $output->writeln(sprintf('Outgoing edges: %d', count($graph->out[$target] ?? [])));
    }

    /** @param list<string> $similar */
    private function writeMissingTarget(OutputInterface $output, string $target, array $similar): void
    {
        $output->writeln(sprintf('<error>Target is not indexed: %s</error>', $target));
        if ($similar !== []) {
            $output->writeln('Similar indexed methods:');
            foreach ($similar as $method) {
                $output->writeln('  - ' . $method);
            }
        }
    }
}
