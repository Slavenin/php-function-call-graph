<?php

declare(strict_types=1);

namespace PhpCallGraph\Web;

use DomainException;
use InvalidArgumentException;
use OutOfBoundsException;
use RuntimeException;

final class AnalysisClient
{
    private const MAX_BODY_BYTES = 16 * 1024 * 1024;
    private const RESPONSE_TIMEOUT_SECONDS = 30.0;
    private const CONNECTION_RETRY_THRESHOLD_NS = 1_500_000_000;

    public function __construct(private readonly string $baseUrl)
    {
        $parts = parse_url($baseUrl);

        if ($parts === false || !in_array($parts['scheme'] ?? '', ['http', 'https'], true) || !isset($parts['host'])
            || array_intersect(['user', 'pass', 'query', 'fragment'], array_keys($parts)) !== []) {
            throw new RuntimeException('Invalid analysis service address.');
        }
    }

    /**
     * @param array{depth: int, app: string, vendor: int, target?: int, start?: int, targetName?: string, component?: int, diffMethod?: string} $parameters
     */
    public function query(string $action, array $parameters): array
    {
        $uri = rtrim($this->baseUrl, '/') . '/query?' . http_build_query(['action' => $action] + $parameters, encoding_type: PHP_QUERY_RFC3986);
        $context = stream_context_create(['http' => [
            'method' => 'GET',
            'header' => ['Accept: application/json', 'Connection: close'],
            'timeout' => self::RESPONSE_TIMEOUT_SECONDS,
            'follow_location' => 0,
            'ignore_errors' => true,
        ]]);
        $started = hrtime(true);
        $body = @file_get_contents($uri, false, $context, 0, self::MAX_BODY_BYTES + 1);

        if ($body === false && empty($http_response_header) && hrtime(true) - $started < self::CONNECTION_RETRY_THRESHOLD_NS) {
            // The analysis container may still be importing NetworkX before it can accept connections.
            usleep(1_000_000);
            $body = @file_get_contents($uri, false, $context, 0, self::MAX_BODY_BYTES + 1);
        }
        $headers = $http_response_header ?? [];
        preg_match('~^HTTP/\S+ (\d{3})(?: |$)~', $headers[0] ?? '', $status);
        match ($status[1] ?? '') {
            '200' => null,
            '400' => throw new InvalidArgumentException('Недопустимый запрос к графу.'),
            '404' => throw new OutOfBoundsException('Приложение или метод отсутствует в выбранном графе.'),
            '409' => throw new DomainException('Индекс обновился. Найдите метод заново.'),
            default => throw new RuntimeException('The analysis service is unavailable.'),
        };

        if ($body === false || strlen($body) > self::MAX_BODY_BYTES) {
            throw new RuntimeException('The analysis response is missing or too large.');
        }

        $data = json_decode($body, true, flags: JSON_THROW_ON_ERROR);

        if (!is_bool($data['truncated'] ?? null)) {
            throw new RuntimeException('The analysis response is incomplete.');
        }

        if ($action === 'entries') {
            return ['entries' => self::listField($data, 'entries'), 'truncated' => $data['truncated']];
        }

        $target = $data['target'] ?? null;

        if (!is_string($target) || !is_bool($data['found'] ?? null)) {
            throw new RuntimeException('The analysis response lacks target information.');
        }

        if (isset($parameters['targetName']) && $parameters['targetName'] !== $target) {
            throw new DomainException('Индекс обновился. Найдите метод заново.');
        }

        $result = [
            'slice' => GraphReader::sliceFromRows($target, self::listField($data, 'methods'), self::listField($data, 'edges')),
            'found' => $data['found'],
            'truncated' => $data['truncated'],
        ];

        if ($action === 'overview' || $action === 'diff') {
            $result['entries'] = self::listField($data, 'entries');
            $result['highlighted'] = self::listField($data, 'highlighted');
        }

        if ($action === 'overview' && array_key_exists('scopes', $data)) {
            $result['scopes'] = self::listField($data, 'scopes');
        }

        if ($action === 'diff') {
            if (!is_array($data['diff'] ?? null)) {
                throw new RuntimeException('The analysis response lacks branch diff information.');
            }
            $result['diff'] = $data['diff'];
            $result['changed'] = self::listField($data, 'changed');
        }

        return $result;
    }

    private static function listField(array $data, string $key): array
    {
        $value = $data[$key] ?? null;

        if (!is_array($value) || !array_is_list($value)) {
            throw new RuntimeException('The analysis response lacks a valid ' . $key . ' list.');
        }

        return $value;
    }
}
