<?php

declare(strict_types=1);

namespace Orchestra\Library\Download;

use Closure;

/**
 * Sends a file to the client in chunks and stops in time.
 *
 * PHP's `max_execution_time` does not count the time spent waiting for a slow client, so a plain
 * `readfile()` keeps a PHP process busy for as long as the transfer takes. This stops as soon as
 * the client has left, and at the latest after {@see TIME_LIMIT} seconds.
 */
final class FileStreamer
{
    public const CHUNK_SIZE = 1024 * 1024;
    public const TIME_LIMIT = 600;

    /** @var Closure(string): void */
    private readonly Closure $write;
    /** @var Closure(): bool */
    private readonly Closure $aborted;
    /** @var Closure(): float */
    private readonly Closure $now;

    /**
     * @param (Closure(string): void)|null $write Sends a chunk; by default to the output, flushed
     * @param (Closure(): bool)|null $aborted Whether the client has left
     * @param (Closure(): float)|null $now The current time in seconds
     */
    public function __construct(
        ?Closure $write = null,
        ?Closure $aborted = null,
        ?Closure $now = null,
        private readonly int $chunkSize = self::CHUNK_SIZE,
        private readonly int $timeLimit = self::TIME_LIMIT,
    ) {
        $this->write = $write ?? self::writeToOutput(...);
        $this->aborted = $aborted ?? static fn (): bool => \connection_aborted() === 1;
        $this->now = $now ?? static fn (): float => \microtime(true);
    }

    /**
     * @return bool Whether the whole file was sent
     */
    public function stream(string $path): bool
    {
        $handle = \fopen($path, 'rb');
        if ($handle === false) {
            return false;
        }

        $deadline = ($this->now)() + $this->timeLimit;
        try {
            while (true) {
                $chunk = \fread($handle, \max(1, $this->chunkSize));
                if ($chunk === false) {
                    return false;
                }
                if ($chunk === '') {
                    return true;
                }
                ($this->write)($chunk);
                if (\feof($handle)) {
                    return true;
                }
                if (($this->aborted)() || ($this->now)() >= $deadline) {
                    return false;
                }
            }
        } finally {
            \fclose($handle);
        }
    }

    private static function writeToOutput(string $chunk): void
    {
        static $output = null;
        $output ??= \fopen('php://output', 'wb');
        if ($output !== false) {
            \fwrite($output, $chunk);
        }
        \flush();
    }
}
