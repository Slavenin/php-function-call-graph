<?php

declare(strict_types=1);

namespace PhpCallGraph\Output;

use RuntimeException;

final class GraphScripts
{
    private const FILES = [
        '3d' => ['3d-force-graph-1.80.3.min.js'],
        '2d' => ['cytoscape-3.35.0.min.js', 'dagre-0.8.5.min.js', 'cytoscape-dagre-2.5.0.js'],
    ];

    public static function render(string $format, bool $web = false): string
    {
        $scripts = [];
        foreach (self::FILES[$format] as $file) {
            if ($web) {
                $scripts[] = '<script src="graph-script.php?file=' . rawurlencode($file) . '"></script>';
                continue;
            }

            $source = self::read($file);
            $name = preg_replace('~(?:\.min)?\.js$~', '', $file);
            $notices = self::read($name . '.LICENSE');

            if (is_file(self::directory() . $name . '.NOTICES')) {
                $notices .= "\n" . self::read($name . '.NOTICES');
            }
            $source = '/*' . "\n" . str_replace('*/', '* /', $notices) . "*/\n" . $source;

            if (preg_match('~<!--|</script~i', $source)) {
                throw new RuntimeException('Cannot embed JavaScript asset ' . $file . '.');
            }
            $scripts[] = "<script>\n" . $source . "\n</script>";
        }

        return implode("\n", $scripts);
    }

    public static function assetPath(string $file): ?string
    {
        return in_array($file, array_merge(...array_values(self::FILES)), true)
            ? self::directory() . $file
            : null;
    }

    private static function read(string $file): string
    {
        $source = file_get_contents(self::directory() . $file);

        if ($source === false) {
            throw new RuntimeException('Cannot read JavaScript asset ' . $file . '.');
        }

        return $source;
    }

    private static function directory(): string
    {
        return dirname(__DIR__, 2) . '/public/assets/';
    }
}
