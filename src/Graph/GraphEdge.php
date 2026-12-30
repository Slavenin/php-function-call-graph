<?php

declare(strict_types=1);

namespace PhpCallGraph\Graph;

final readonly class GraphEdge
{
    public function __construct(
        public string $from,
        public string $to,
        public string $label,
        public string $file,
        public int $line,
        public bool $resolved = true,
        public ?string $visualFrom = null,
        public string $evidence = 'static',
        public int $hits = 0,
        public string $kind = 'call',
        public ?string $route = null,
        public ?string $queue = null,
        public ?string $transport = null,
    ) {
    }

    public function key(): string
    {
        return self::callSiteKey($this->from, $this->to, $this->file, $this->line)
            . "\0" . $this->kind . "\0" . $this->route . "\0" . $this->queue . "\0" . $this->transport;
    }

    public static function callSiteKey(string $from, string $to, string $file, int $line): string
    {
        return $from . "\0" . $to . "\0" . $file . "\0" . $line;
    }
}
