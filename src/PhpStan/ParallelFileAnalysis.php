<?php

declare(strict_types=1);

namespace PhpCallGraph\PhpStan;

use Closure;
use RuntimeException;

final class ParallelFileAnalysis
{
    /** @param list<list<string>> $chunks */
    public function run(array $chunks, Closure $analyse, ?callable $progress): array
    {
        if (!function_exists('pcntl_fork') || !function_exists('posix_kill')) {
            throw new RuntimeException('Parallel PHPStan requires pcntl and posix. Rebuild the CLI image with docker compose build php.');
        }

        $signal = null;
        $previousAsync = pcntl_async_signals(true);
        $handlers = [SIGINT => pcntl_signal_get_handler(SIGINT), SIGTERM => pcntl_signal_get_handler(SIGTERM)];
        $stop = static function (int $received) use (&$signal): void {
            $signal ??= $received;
        };
        foreach ($handlers as $number => $handler) {
            pcntl_signal($number, $stop, false);
        }

        $children = [];
        $streams = [];
        $buffers = [];
        $results = [];
        $positions = array_fill(0, count($chunks), 0);

        try {
            foreach ($chunks as $i => $files) {
                if ($signal !== null) {
                    break;
                }

                [$pid, $stream] = $this->start($files, $analyse, $streams);
                $children[$i] = $pid;
                $streams[$i] = $stream;
                $buffers[$i] = '';
                $results[$i] = PhpStanCallCollector::emptyResult();
            }

            while ($signal === null && ($children !== [] || $streams !== [])) {
                $read = $streams;
                $write = $except = [];

                if ($read !== []) {
                    // pcntl signals can interrupt stream_select.
                    if (@stream_select($read, $write, $except, 0, 100000) === false) {
                        if ($signal === null) {
                            throw new RuntimeException('Could not monitor the PHPStan worker streams.');
                        }

                        break;
                    }

                    foreach ($read as $i => $stream) {
                        $data = fread($stream, 65536);

                        if ($data === false) {
                            throw new RuntimeException('Could not read the PHPStan worker result.');
                        }

                        $buffers[$i] .= $data;
                        $this->receive($buffers[$i], $results[$i], $chunks[$i], $positions[$i], $progress);

                        if (feof($stream)) {
                            if ($buffers[$i] !== '' || $positions[$i] !== count($chunks[$i])) {
                                throw new RuntimeException('PHPStan worker returned an incomplete result.');
                            }
                            fclose($stream);
                            unset($streams[$i], $buffers[$i]);
                        }
                    }
                } else {
                    usleep(10000);
                }

                foreach ($children as $i => $pid) {
                    $waited = pcntl_waitpid($pid, $status, WNOHANG);

                    if ($waited === 0 || ($waited === -1 && pcntl_get_last_error() === PCNTL_EINTR)) {
                        continue;
                    }

                    unset($children[$i]);

                    if ($signal === null && ($waited !== $pid || !pcntl_wifexited($status) || pcntl_wexitstatus($status) !== 0)) {
                        throw new RuntimeException('PHPStan worker exited unsuccessfully.');
                    }
                }
            }
        } catch (\Throwable $error) {
            if ($signal === null) {
                throw $error;
            }
        } finally {
            foreach ($children as $pid) {
                @posix_kill($pid, SIGKILL);
            }
            foreach ($children as $pid) {
                do {
                    $waited = pcntl_waitpid($pid, $status);
                } while ($waited === -1 && pcntl_get_last_error() === PCNTL_EINTR);
            }
            foreach ($streams as $stream) {
                fclose($stream);
            }
            foreach ($handlers as $number => $handler) {
                pcntl_signal($number, $handler);
            }
            pcntl_async_signals($previousAsync);
        }

        if ($signal !== null) {
            $handler = $handlers[$signal];

            if (is_callable($handler)) {
                $handler($signal);
            }

            // The watcher observes its signal at each progress callback.
            $progress?->__invoke('interrupt', []);
            throw new RuntimeException(sprintf('PHPStan analysis interrupted by signal %d.', $signal));
        }

        $result = PhpStanCallCollector::emptyResult();
        foreach ($results as $i => $part) {
            PhpStanCallCollector::appendResult($result, $part);
            unset($results[$i]);
        }

        return $result;
    }

    /** @param list<string> $files */
    private function start(array $files, Closure $analyse, array $openStreams): array
    {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);

        if ($pair === false) {
            throw new RuntimeException('Could not open a PHPStan worker stream.');
        }

        [$reader, $writer] = $pair;
        $pid = pcntl_fork();

        if ($pid === 0) {
            pcntl_signal(SIGINT, SIG_DFL);
            pcntl_signal(SIGTERM, SIG_DFL);
            fclose($reader);
            foreach ($openStreams as $stream) {
                fclose($stream);
            }

            try {
                foreach ($files as $file) {
                    $payload = serialize($analyse($file));
                    $packet = pack('N', strlen($payload)) . $payload;
                    $length = strlen($packet);
                    $written = 0;
                    while ($written < $length) {
                        $size = @fwrite($writer, substr($packet, $written, 65536));

                        if ($size === false || $size === 0) {
                            exit(1);
                        }
                        $written += $size;
                    }
                }
            } catch (\Throwable $error) {
                fwrite(STDERR, 'PHPStan worker: ' . $error->getMessage() . PHP_EOL);
                exit(1);
            }

            fclose($writer);
            exit(0);
        }

        fclose($writer);

        if ($pid < 0) {
            fclose($reader);
            throw new RuntimeException('Could not fork a PHPStan worker.');
        }

        stream_set_blocking($reader, false);

        return [$pid, $reader];
    }

    private function receive(string &$buffer, array &$result, array $files, int &$position, ?callable $progress): void
    {
        $offset = 0;
        $available = strlen($buffer);
        while ($available - $offset >= 4) {
            $size = unpack('N', $buffer, $offset)[1];

            if ($available - $offset - 4 < $size) {
                break;
            }

            $file = $files[$position] ?? null;
            $part = @unserialize(substr($buffer, $offset + 4, $size), ['allowed_classes' => [CallRecord::class]]);

            if ($file === null || !is_array($part) || ($part['file'] ?? null) !== $file
                || !is_array($part['calls'] ?? null) || !is_array($part['completed'] ?? null)
                || !is_array($part['dependencies'] ?? null) || !is_array($part['ancestry'] ?? null)
                || !array_key_exists('diagnostic', $part) || ($part['diagnostic'] !== null && !is_string($part['diagnostic']))) {
                throw new RuntimeException('PHPStan worker returned an invalid result.');
            }

            $progress?->__invoke('current', ['file' => $file]);

            if ($part['diagnostic'] !== null) {
                $progress?->__invoke('message', ['message' => $part['diagnostic']]);
            }

            PhpStanCallCollector::appendResult($result, $part);
            $progress?->__invoke('advance', ['file' => $file]);
            $offset += 4 + $size;
            ++$position;
        }

        if ($offset > 0) {
            $buffer = (string) substr($buffer, $offset);
        }
    }
}
