<?php

declare(strict_types=1);

use PhpCallGraph\Output\GraphScripts;

require dirname(__DIR__) . '/vendor/autoload.php';

$file = $_GET['file'] ?? '';
$path = is_string($file) ? GraphScripts::assetPath($file) : null;

if ($path === null || !is_readable($path)) {
    http_response_code(404);
    return;
}

if (!in_array($_SERVER['REQUEST_METHOD'], ['GET', 'HEAD'], true)) {
    http_response_code(405);
    header('Allow: GET, HEAD');
    return;
}

header('Content-Type: application/javascript; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: public, max-age=31536000, immutable');
header('Content-Length: ' . filesize($path));

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    readfile($path);
}
