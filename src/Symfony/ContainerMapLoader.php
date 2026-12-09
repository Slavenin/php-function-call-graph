<?php

declare(strict_types=1);

namespace PhpCallGraph\Symfony;

use Symfony\Component\Finder\Finder;

final class ContainerMapLoader
{
    /**
     * @param null|callable(string, array<string, mixed>): void $progress
     * @param list<string> $vendorExcludedPaths
     * @return array<string, string>
     */
    public function load(string $projectRoot, ?callable $progress = null, bool $includeTests = false, array $vendorExcludedPaths = []): array
    {
        $map = [];
        $progress?->__invoke('message', ['message' => 'Scanning Symfony service metadata']);

        $configFiles = [];
        foreach ($this->serviceConfigDirectories($projectRoot, $includeTests, $vendorExcludedPaths) as $directory) {
            $finder = Finder::create()
                ->files()
                ->name('*.xml')
                ->name('*.yml')
                ->name('*.yaml')
                ->exclude('vendor')
                ->in($directory);

            $prefix = substr($directory, strlen($projectRoot) + 1) . '/';
            foreach ($vendorExcludedPaths as $path) {
                if (str_starts_with($path, $prefix)) {
                    $finder->exclude(substr($path, strlen($prefix)));
                }
            }

            foreach ($finder as $file) {
                $configFiles[$file->getPathname()] = true;
            }
        }

        $progress?->__invoke('start', ['phase' => 'Symfony service configs', 'total' => count($configFiles)]);
        foreach (array_keys($configFiles) as $path) {
            $services = str_ends_with($path, '.xml') ? $this->loadXml($path) : $this->loadYaml($path);
            foreach ($services as $id => $class) {
                $this->record($map, (string) $id, $class);
            }
            $progress?->__invoke('advance', ['file' => $path]);
        }
        $progress?->__invoke('finish', ['phase' => 'Symfony service configs']);

        $unambiguous = array_filter($map, 'is_string');
        $progress?->__invoke('message', [
            'message' => sprintf('Discovered %d Symfony service mappings (%d ambiguous)', count($unambiguous), count($map) - count($unambiguous)),
        ]);

        return $unambiguous;
    }

    /** @param array<string, string|null> $map */
    private function record(array &$map, string $id, ?string $class): void
    {
        if (!array_key_exists($id, $map)) {
            $map[$id] = $class;
        } elseif ($map[$id] !== null && ($class === null || strcasecmp($map[$id], $class) !== 0)) {
            $map[$id] = null;
        }
    }

    /**
     * @param list<string> $vendorExcludedPaths
     * @return list<string>
     */
    private function serviceConfigDirectories(string $projectRoot, bool $includeTests, array $vendorExcludedPaths): array
    {
        $directories = [];
        $finder = Finder::create()
            ->directories()
            ->ignoreDotFiles(true)
            ->ignoreVCS(true)
            ->exclude(['vendor', 'node_modules', ...$vendorExcludedPaths])
            ->notPath('#(^|/)var/cache(/|$)#')
            ->notPath('#(^|/)var/log(/|$)#')
            ->path('#(^|/)Resources(/config)?$#')
            ->in($projectRoot);

        if (!$includeTests) {
            $finder
                ->notPath('#(^|/)(tests?|Tests?)(/|$)#')
                ->notPath('#(^|/)src/Resources/config/(test|tests|dev|phpunit)(/|$)#')
                ->notPath('#(^|/)(config|app/config)/(packages/)?(test|tests|dev)(/|$)#');
        }

        foreach ($finder as $directory) {
            $directories[] = $directory->getPathname();
        }

        foreach ([
            $projectRoot . '/app/config',
            $projectRoot . '/config',
        ] as $directory) {
            $relative = substr($directory, strlen($projectRoot) + 1);
            $isVendor = false;
            foreach ($vendorExcludedPaths as $path) {
                if (str_starts_with($relative . '/', $path . '/')) {
                    $isVendor = true;
                    break;
                }
            }

            if (!$isVendor && is_dir($directory)) {
                $directories[] = $directory;
            }
        }

        return array_values(array_unique($directories));
    }

    /** @return list<string> */
    public function compiledContainerFiles(string $projectRoot): array
    {
        $cacheDir = $projectRoot . '/var/cache';
        if (!is_dir($cacheDir)) {
            return [];
        }

        $files = [];
        $finder = Finder::create()
            ->files()
            ->name('*Container.xml')
            ->name('*DebugContainer.xml')
            ->ignoreDotFiles(true)
            ->ignoreVCS(true)
            ->in($cacheDir);

        foreach ($finder as $file) {
            $files[] = $file->getPathname();
        }

        sort($files);

        return $files;
    }

    /** @return array<string, string|null> */
    private function loadXml(string $file): array
    {
        $xml = @simplexml_load_file($file);
        if ($xml === false) {
            return [];
        }

        $map = [];
        $services = $xml->xpath('//*[local-name()="services"]/*[local-name()="service"][@id]') ?: [];
        foreach ($services as $service) {
            $id = (string) $service['id'];
            $class = (string) $service['class'];
            if ($id !== '' && $class !== '') {
                $this->record($map, $id, ltrim($class, '\\'));
            }
        }

        foreach ($services as $service) {
            $id = (string) $service['id'];
            $alias = (string) $service['alias'];
            if ($id !== '' && $alias !== '' && array_key_exists($alias, $map)) {
                $this->record($map, $id, $map[$alias]);
            }
        }

        return $map;
    }

    /** @return array<string, string|null> */
    private function loadYaml(string $file): array
    {
        $lines = @file($file, FILE_IGNORE_NEW_LINES);
        if ($lines === false) {
            return [];
        }

        $map = [];
        $currentId = null;
        $inServices = false;
        $serviceIndent = null;
        foreach ($lines as $line) {
            $line = preg_replace('/\s+#.*$/', '', $line) ?? $line;
            if (trim($line) === '' || str_starts_with(ltrim($line), '#')) {
                continue;
            }
            if ($line[0] !== ' ') {
                $inServices = rtrim($line) === 'services:';
                $serviceIndent = null;
                $currentId = null;
                continue;
            }
            if (!$inServices) {
                continue;
            }
            $indent = strspn($line, ' ');
            $serviceIndent ??= $indent;
            if ($indent === $serviceIndent) {
                $currentId = null;
            }
            if ($indent === $serviceIndent && preg_match('/^\s+([A-Za-z0-9_.\\\\:-]+):\s*(?:\{.*class:\s*([A-Za-z0-9_\\\\]+).*\})?\s*$/', $line, $match)) {
                $currentId = trim($match[1], '\'"');
                if (isset($match[2]) && $match[2] !== '') {
                    $this->record($map, $currentId, ltrim($match[2], '\\'));
                }
                continue;
            }

            if ($currentId !== null && preg_match('/^\s+class:\s*["\']?([A-Za-z0-9_\\\\]+)["\']?/', $line, $match)) {
                $this->record($map, $currentId, ltrim($match[1], '\\'));
            }
        }

        return $map;
    }
}
