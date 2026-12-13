<?php

namespace App\Sandbox;

/**
 * What one sandboxed run produced. The outputs are already cut to the configured limit.
 */
final readonly class RunResult
{
    public function __construct(
        public string $stdout,
        public string $stderr,
        public ?int $exitCode,
        public int $durationMs,
        public bool $timedOut,
        public bool $outputTruncated,
    ) {}

    public function succeeded(): bool
    {
        return ! $this->timedOut && ! $this->outputTruncated && $this->exitCode === 0;
    }
}
