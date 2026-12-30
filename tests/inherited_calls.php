<?php

declare(strict_types=1);

use PhpCallGraph\Analysis\ProjectIndex;
use PhpCallGraph\Analysis\ProjectIndexer;

require dirname(__DIR__) . '/vendor/autoload.php';

$project = sys_get_temp_dir() . '/pcg-inherited-' . bin2hex(random_bytes(6));
mkdir($project, 0700);
$cache = $project . '/cache';
$base = <<<'PHP'
    <?php
    namespace Fixture;

    class Base
    {
        public function forLoan(): void { $this->create(); }
        public function forCustomer(): void { $this->rates(); }
        private function rates(): void { $this->create(); }
        public function onOther(Base $other): void { $other->create(); }
        public function mixed(Base $other): void { $this->create(); $other->create(); }
        public function secretCall(): void { $this->secret(); }
        public function replaceCaller(): void { $this->create(); }
        public function sealedCall(): void { $this->sealed(); }
        protected function create(): void {}
        private function secret(): void {}
        final protected function sealed(): void {}
    }
    PHP;
file_put_contents($project . '/Base.php', $base);
file_put_contents($project . '/Child.php', <<<'PHP'
    <?php
    namespace Fixture;

    class Child extends Base
    {
        protected function create(): void { parent::create(); }
        public function replaceCaller(): void {}
        private function rates(): void {}
        public function secret(): void {}
    }

    final class Grandchild extends Child {}
    PHP);

$build = static function () use ($project, $cache): array {
    $messages = [];
    $index = (new ProjectIndexer())->index(
        $project,
        false,
        [],
        static function (string $event, array $context = []) use (&$messages): void {
            if ($event === 'message') {
                $messages[] = $context['message'];
            }
        },
        cacheDir: $cache,
    );

    return [$index, $messages];
};

function targets(ProjectIndex $index, string $caller, array $expected): void
{
    $id = 'Fixture\\' . $caller;
    $actual = array_column($index->methods[$id]->calls, 'callee');
    sort($actual);
    $expected = array_map(static fn (string $method): string => 'Fixture\\' . $method, $expected);
    sort($expected);

    if ($expected !== $actual) {
        throw new RuntimeException($caller . ': ' . var_export([$expected, $actual], true));
    }
}

try {
    [$cold] = $build();
    $cacheFile = glob($cache . '/index-*/index.sqlite')[0];
    $db = new PDO('sqlite:' . $cacheFile);
    $db->exec("UPDATE resolved SET fingerprint = 'previous-dispatch'");
    unset($db);
    [$migrated, $migrationMessages] = $build();
    [$warm, $warmMessages] = $build();

    foreach ([$cold, $migrated, $warm] as $index) {
        targets($index, 'Base::forLoan', ['Base::create', 'Child::create']);
        targets($index, 'Base::rates', ['Base::create', 'Child::create']);
        targets($index, 'Base::onOther', ['Base::create']);
        targets($index, 'Base::mixed', ['Base::create', 'Base::create']);
        targets($index, 'Base::secretCall', ['Base::secret']);
        targets($index, 'Base::replaceCaller', ['Base::create']);
        targets($index, 'Base::sealedCall', ['Base::sealed']);
        targets($index, 'Child::create', ['Base::create']);
    }

    if (!in_array('All files served from cache; skipping PHPStan pass', $migrationMessages, true)
        || !in_array('Raw PHPStan cache: 0 files loaded', $warmMessages, true)) {
        throw new RuntimeException(var_export([$migrationMessages, $warmMessages], true));
    }

    $changed = str_replace(
        ['function forLoan(): void { $this->create(); }', 'protected function create()'],
        ['function forLoan(Base $other): void { $other->create(); }', 'private function create()'],
        $base,
    );
    file_put_contents($project . '/Base.php', $changed);
    [$changedIndex] = $build();
    targets($changedIndex, 'Base::forLoan', ['Base::create']);
    targets($changedIndex, 'Base::rates', ['Base::create']);
    file_put_contents($project . '/Base.php', str_replace('private function create()', 'protected function create()', $changed));
    [$protectedIndex] = $build();
    targets($protectedIndex, 'Base::forLoan', ['Base::create']);
    targets($protectedIndex, 'Base::rates', ['Base::create', 'Child::create']);
} finally {
    $paths = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($project, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($paths as $path) {
        $path->isDir() ? rmdir($path->getPathname()) : unlink($path->getPathname());
    }
    rmdir($project);
}

echo "Inherited receiver checks passed.\n";
