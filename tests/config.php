<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use Symfony\Component\Yaml\Yaml;

function expect(bool $passed, string $message): void
{
    if (!$passed) {
        throw new RuntimeException($message);
    }
}

$root = sys_get_temp_dir() . '/call-graph-config-' . bin2hex(random_bytes(6));
$project = $root . '/project';
$settings = $root . '/settings';
mkdir($project, 0700, true);
mkdir($settings, 0700);

try {
    $from = 'YamlFixture\Workflow::run';
    $to = 'YamlFixture\Workflow::first';
    $source = <<<'PHP'
        <?php
        namespace YamlFixture;
        final class Workflow
        {
            public function run(): void { $this->first(); }
            private function first(): void { $this->leaf(); }
            private function leaf(): void {}
        }
        PHP;
    file_put_contents($project . '/Workflow.php', $source);
    $record = static fn (int $hits): string => "PHP Call Graph evidence v1\n"
        . json_encode([$from, $to, $project . '/Workflow.php', 5, $hits], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
    $snapshotRecord = static fn (int $hits): string => "PHP Call Graph evidence v2\n"
        . json_encode([$project . '/Workflow.php' => hash('sha256', $source)], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n"
        . explode("\n", $record($hits), 2)[1];
    file_put_contents($root . '/observed.pcg', $record(7));

    $run = static function (array $args, ?string $cwd = null) use ($root): array {
        $command = [PHP_BINARY, dirname(__DIR__) . '/bin/php-call-graph', ...$args];
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes, $cwd ?? $root);
        expect(is_resource($process), 'Could not start CLI.');
        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);

        return [proc_close($process), $output];
    };
    $yaml = $settings . '/sample.yaml';
    file_put_contents($yaml, Yaml::dump([
        'project' => '../project',
        'format' => 'json',
        'method' => $from,
        'out' => 'graph.json',
        'depth' => 3,
        'trace' => ['../missing.pcg'],
        'progress' => false,
        'cache' => false,
    ]));
    file_put_contents($settings . '/sample.local.yaml', "depth: 1\ntrace: []\nvendor_dir: missing\n");
    file_put_contents($settings . '/call-graph.local.yaml', "different_config: true\n");
    $graph = static fn (string $file): array => json_decode(file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);

    [$status, $output] = $run(['-csettings/sample.yaml', '--no-include-vendor']);
    expect($status === 0, 'Use config and its matching overlay from another directory: ' . $output);
    $data = $graph($settings . '/graph.json');
    expect($data['target'] === $from && count($data['nodes']) === 2, 'Local depth and relative paths should apply.');
    expect($data['edges'][0]['evidence'] === 'static', 'An empty local trace list should clear the inherited list.');

    [$status, $output] = $run(['--config=' . $yaml, '--depth=0', '-odepth-zero.json', '--no-include-vendor']);
    expect($status === 0 && count($graph($root . '/depth-zero.json')['nodes']) === 1,
        'An explicit zero depth overrides YAML: ' . $output);
    file_put_contents($settings . '/sample.local.yaml', "depth: -1\ntrace: []\nvendor_dir: missing\n");
    [$status, $output] = $run(['--config=' . $yaml, '--no-include-vendor']);
    expect($status === 0 && count($graph($settings . '/graph.json')['nodes']) === 3,
        'Unlimited local depth overrides a finite shared depth: ' . $output);

    foreach (['-2', '1.5', 'many'] as $invalidDepth) {
        [$status, $output] = $run(['--config=' . $yaml, '--depth=' . $invalidDepth]);
        expect($status === 2 && str_contains($output, '--depth requires an integer'), 'Invalid CLI depth should fail: ' . $output);
    }

    [$status, $output] = $run(['--config=' . $yaml, '--format=sqlite', '--out=settings/depth.sqlite', '--no-include-vendor']);
    $reader = new \PhpCallGraph\Web\GraphReader($settings . '/depth.sqlite');
    expect($status === 0 && $reader->defaultDepth() === -1, 'SQLite should publish the local depth: ' . $output);
    [$status, $output] = $run(['--config=' . $yaml, '--format=sqlite', '--out=settings/depth.sqlite', '--depth=40', '--no-include-vendor']);
    expect($status === 0 && (new \PhpCallGraph\Web\GraphReader($settings . '/depth.sqlite'))->defaultDepth() === 40,
        'The next SQLite publication should apply the CLI depth: ' . $output);
    expect($reader->defaultDepth() === -1, 'An open reader retains the previous depth until it reopens the index.');

    [$status, $output] = $run(['--config=' . $yaml, $to, '-d2', '-ooverride.json', '-fjson', '--trace=observed.pcg', '--no-include-vendor']);
    expect($status === 0, 'CLI options and target should override YAML: ' . $output);
    $data = $graph($root . '/override.json');
    expect($data['target'] === $to && count($data['nodes']) === 3, 'CLI target and depth should apply.');
    expect(in_array('confirmed', array_column($data['edges'], 'evidence'), true), 'Explicit trace should replace the local list and resolve from cwd.');

    [$status, $output] = $run(['--config=' . $yaml, '--out=' . $yaml, '--no-include-vendor']);
    expect($status === 2 && str_contains($output, 'distinct from all inputs'), 'A graph cannot overwrite its configuration.');

    $sqliteConfig = $settings . '/sqlite.yaml';
    $sqliteOut = $settings . '/protected.sqlite';
    file_put_contents($sqliteOut, 'old graph');
    file_put_contents($sqliteConfig, Yaml::dump([
        'project' => '../project', 'format' => 'sqlite', 'out' => 'protected.sqlite',
        'app_containers' => ['app' => 'missing.xml'],
    ]));
    [$status, $output] = $run(['--config=' . $sqliteConfig, '-fjson', $from]);
    $data = $graph($root . '/call-graph.html');
    expect($status === 0 && $data['target'] === $from && file_get_contents($sqliteOut) === 'old graph',
        'Switching output format skips SQLite-only settings and preserves SQLite output: ' . $output);

    $auto = $project . '/call-graph.yaml';
    $local = $project . '/call-graph.local.yaml';
    file_put_contents($local, Yaml::dump(['format' => 'json', 'method' => $from, 'out' => 'local.json']));
    [$status, $output] = $run(['--project=' . $project]);
    expect($status === 0 && $graph($project . '/local.json')['target'] === $from,
        'The ignored local file also works without a shared config: ' . $output);
    expect(count($graph($project . '/local.json')['nodes']) === 3, 'A config without a depth defaults to unlimited.');
    [$status, $output] = $run(['--config=' . $auto]);
    expect($status === 2 && str_contains($output, 'Cannot read config file'), 'An explicit missing config must not fall back to local settings.');
    unlink($local);

    file_put_contents($auto, "unrecognized: true\n");
    [$status, $output] = $run(['--project=' . $project]);
    expect($status === 2 && str_contains($output, 'Unknown config option: unrecognized'), 'Invalid automatic config in --project should fail.');
    [$status, $output] = $run(['--project=' . $project, '--no-config', '--format=json', '--out=no-config.json', $from]);
    expect($status === 0 && is_file($root . '/no-config.json'), '--no-config restores CLI-only behavior: ' . $output);

    file_put_contents($auto, "format: json\nwatch:\n  enabled: true\n  interval: 3\n  local_changes: true\n");
    [$status, $output] = $run(['--project=' . $project, $from]);
    expect($status === 2 && str_contains($output, '--watch requires --format=sqlite'), 'Watch must reject non-SQLite output.');
    [$status, $output] = $run(['--project=' . $project, '--no-watch', '--out=no-watch.json', $from]);
    expect($status === 0 && is_file($root . '/no-watch.json'), '--no-watch must override YAML: ' . $output);
    file_put_contents($auto, "watch:\n  interval: 0\n");
    [$status, $output] = $run(['--project=' . $project, $from]);
    expect($status === 2 && str_contains($output, 'watch.interval'), 'Watch interval must be a positive integer.');

    file_put_contents($auto, "format: json\nworkers: 17\n");
    [$status, $output] = $run(['--project=' . $project, $from]);
    expect($status === 2 && str_contains($output, 'integer from 1 to 16'), 'YAML workers must stay within the supported range.');
    [$status, $output] = $run(['--project=' . $project, '--workers=1', $from]);
    expect($status === 0, 'CLI workers must override YAML: ' . $output);
    [$status, $output] = $run(['--project=' . $project, '--workers=0', $from]);
    expect($status === 2 && str_contains($output, 'integer from 1 to 16'), 'CLI workers must stay within the supported range.');

    $ruleConfig = ['format' => 'sqlite', 'cache' => false, 'progress' => false, 'out' => 'transitions.sqlite',
        'app_rules' => ['' => ['transitions' => [['from' => $from, 'to' => $to, 'route' => 'default']]]]];
    file_put_contents($auto, Yaml::dump($ruleConfig, 6));
    $ruleConfig['app_rules']['']['transitions'][0]['route'] = 'override';
    file_put_contents($local, Yaml::dump(['app_rules' => $ruleConfig['app_rules']], 6));
    [$status, $output] = $run(['--project=' . $project]);
    $db = new PDO('sqlite:' . $project . '/transitions.sqlite');
    expect($status === 0 && $db->query('SELECT app, route FROM async')->fetchAll(PDO::FETCH_NUM) === [['', 'override']],
        'A local overlay replaces the transition list in a project without Symfony: ' . $output);
    expect($db->query('SELECT COUNT(*) FROM apps')->fetchColumn() === 0, 'Common transitions do not create an app.');
    $db = null;
    unlink($local);

    $script = <<<'PHP'
        <?php
        if ($argv[1] !== 'with spaces') {
            exit(9);
        }
        $directories = explode(PATH_SEPARATOR, getenv('PHP_INI_SCAN_DIR'));
        file_put_contents('ran-tests', 'yes');
        file_put_contents(end($directories) . '/trace.xt', $argv[2]);
        PHP;
    file_put_contents($project . '/trace.php', $script);
    file_put_contents($local, Yaml::dump([
        'format' => 'sqlite',
        'out' => 'graph.sqlite',
        'progress' => false,
        'cache' => false,
        'tests' => ['enabled' => true, 'command' => [PHP_BINARY, '-n', 'trace.php', 'with spaces', $record(3)]],
    ]));
    unlink($auto);
    $marker = $project . '/ran-tests';
    [$status, $output] = $run([], $project);
    expect($status === 2 && str_contains($output, 'Use --run') && !is_file($marker), 'Automatic discovery must not run a project command.');
    file_put_contents($auto, "tests:\n  enabled: false\n");
    [$status, $output] = $run(['--no-run'], $project);
    expect($status === 0 && !is_file($marker), 'Explicit --no-run builds the static graph: ' . $output);
    [$status, $output] = $run(['--config=' . $auto]);
    expect($status === 0 && is_file($marker), 'Explicit config may run its argv list in the project directory: ' . $output);
    $snapshot = $project . '/graph.sqlite.evidence/run.pcg';
    expect(file_get_contents($snapshot) === $snapshotRecord(3), 'The configured test run publishes a snapshot.');

    [$status, $output] = $run(['--config=' . $auto, '--run', '--', PHP_BINARY, '-n', 'trace.php', 'with spaces', $record(7)]);
    expect($status === 0 && file_get_contents($snapshot) === $snapshotRecord(7), 'A custom command after -- overrides configured argv without an empty method: ' . $output);
} finally {
    $entries = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($entries as $entry) {
        $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
    }
    rmdir($root);
}

echo "YAML config checks passed.\n";
