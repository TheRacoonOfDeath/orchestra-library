<?php

declare(strict_types=1);

namespace Orchestra\Library\Tests\Unit;

use Orchestra\Library\Download\FileStreamer;
use PHPUnit\Framework\TestCase;

final class FileStreamerTest extends TestCase
{
    private string $path;

    private string $sent = '';

    protected function setUp(): void
    {
        $this->path = (string) \tempnam(\sys_get_temp_dir(), 'orchestra-library-test-');
        \file_put_contents($this->path, 'abcdefghij');
    }

    protected function tearDown(): void
    {
        \unlink($this->path);
    }

    public function testSendsTheWholeFileInChunks(): void
    {
        $chunks = [];
        $streamer = new FileStreamer(
            function (string $chunk) use (&$chunks): void {
                $chunks[] = $chunk;
            },
            static fn (): bool => false,
            static fn (): float => 0.0,
            4
        );

        $this->assertTrue($streamer->stream($this->path));
        $this->assertSame(['abcd', 'efgh', 'ij'], $chunks);
    }

    public function testStopsWhenTheClientHasLeft(): void
    {
        $streamer = new FileStreamer($this->writer(), static fn (): bool => true, static fn (): float => 0.0, 4);

        $this->assertFalse($streamer->stream($this->path));
        $this->assertSame('abcd', $this->sent);
    }

    public function testStopsAtTheTimeLimit(): void
    {
        $time = 0.0;
        $clock = static function () use (&$time): float {
            $time += 5.0;

            return $time;
        };
        // Starts at 5, the limit is 5 + 12 = 17: chunks are sent at 10 and 15, then 20 is too late.
        $streamer = new FileStreamer($this->writer(), static fn (): bool => false, $clock, 2, 12);

        $this->assertFalse($streamer->stream($this->path));
        $this->assertSame('abcdef', $this->sent);
    }

    public function testFailsForAMissingFile(): void
    {
        $streamer = new FileStreamer($this->writer());

        $this->assertFalse(@$streamer->stream($this->path . '-missing'));
        $this->assertSame('', $this->sent);
    }

    /**
     * @return \Closure(string): void
     */
    private function writer(): \Closure
    {
        return function (string $chunk): void {
            $this->sent .= $chunk;
        };
    }
}
