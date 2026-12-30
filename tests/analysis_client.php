<?php

declare(strict_types=1);

use PhpCallGraph\Web\AnalysisClient;

require dirname(__DIR__) . '/vendor/autoload.php';

/** Run the client against a single HTTP response on a local socket. */
function withAnalysisResponse(string $status, string $body, int $delay, callable $check): void
{
    $server = stream_socket_server('tcp://127.0.0.1:0');

    if ($server === false) {
        throw new RuntimeException('Could not open the test HTTP port.');
    }
    $address = stream_socket_get_name($server, false);
    $pid = pcntl_fork();

    if ($pid === -1) {
        fclose($server);
        throw new RuntimeException('Could not fork the test HTTP server.');
    }

    if ($pid === 0) {
        $connection = stream_socket_accept($server, 10);

        if ($connection === false) {
            exit(1);
        }
        stream_set_timeout($connection, 10);
        while (($line = fgets($connection)) !== false && $line !== "\r\n") {
            // Read the request headers before delaying the response.
        }
        usleep($delay);
        fwrite($connection, "HTTP/1.1 $status\r\nContent-Length: " . strlen($body) . "\r\nConnection: close\r\n\r\n" . $body);
        fclose($connection);
        fclose($server);
        exit($line === false ? 1 : 0);
    }

    fclose($server);

    try {
        $check(new AnalysisClient('http://' . $address));
    } finally {
        pcntl_waitpid($pid, $result);
    }

    if (!pcntl_wifexited($result) || pcntl_wexitstatus($result) !== 0) {
        throw new RuntimeException('The test HTTP server did not complete.');
    }
}

$parameters = ['depth' => 0, 'app' => '', 'vendor' => 0, 'target' => 1];
$body = '{"entries":[],"truncated":false}';
withAnalysisResponse('200 OK', $body, 5_400_000, static function (AnalysisClient $client) use ($parameters): void {
    if ($client->query('entries', $parameters) !== ['entries' => [], 'truncated' => false]) {
        throw new RuntimeException('The client did not accept a response after a slow index load.');
    }
});

foreach (['409 Conflict' => DomainException::class, '503 Service Unavailable' => RuntimeException::class] as $status => $exception) {
    withAnalysisResponse($status, '{}', 0, static function (AnalysisClient $client) use ($parameters, $exception): void {
        try {
            $client->query('entries', $parameters);
        } catch (Throwable $error) {
            if ($error::class !== $exception) {
                throw $error;
            }

            return;
        }

        throw new LogicException('An HTTP error was accepted as an analysis response.');
    });
}

echo "Analysis HTTP client checks passed.\n";
