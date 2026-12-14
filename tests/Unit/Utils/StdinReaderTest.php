<?php

declare(strict_types=1);

namespace Tests\Unit\Utils;

use Tests\Utils\TestCase\UnitTestCase;
use Wtyd\Alfil\Utils\Platform;
use Wtyd\Alfil\Utils\StdinReader;

/**
 * `--hook-input` reads what an agent pipes to the command. The stream is
 * whatever the caller connected: a pipe, a file, nothing, or something that
 * cannot be read at all (a directory, a closed descriptor). The last kind made
 * `stream_get_contents()` raise a warning that surfaced as an uncaught
 * exception, with its trace on stdout.
 *
 * | stream                         | read() |
 * |--------------------------------|--------|
 * | no stdin (constant undefined)  | ''     |
 * | readable, with content         | content|
 * | readable, empty                | ''     |
 * | cannot be read (write-only)    | ''     |
 * | cannot be read (a directory)   | ''     |
 */
class StdinReaderTest extends UnitTestCase
{
    /** @var resource[] */
    private array $streams = [];

    private string $file = '';

    protected function tearDown(): void
    {
        foreach ($this->streams as $stream) {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
        if ($this->file !== '' && is_file($this->file)) {
            unlink($this->file);
        }
    }

    /**
     * @param resource|null $stream
     */
    private function readerOn($stream): StdinReader
    {
        if ($stream !== null) {
            $this->streams[] = $stream;
        }

        return new class ($stream) extends StdinReader {
            /** @var resource|null */
            private $stream;

            /** @param resource|null $stream */
            public function __construct($stream)
            {
                $this->stream = $stream;
            }

            protected function stdin()
            {
                return $this->stream;
            }
        };
    }

    /** @return resource */
    private function streamWith(string $content)
    {
        $stream = fopen('php://memory', 'r+');
        $this->assertIsResource($stream);
        fwrite($stream, $content);
        rewind($stream);

        return $stream;
    }

    /** @test */
    public function it_reads_everything_that_was_piped()
    {
        $event = "{\"stop_hook_active\":true}\n";

        $this->assertSame($event, $this->readerOn($this->streamWith($event))->read());
    }

    /** @test */
    public function it_reads_an_empty_stream_as_an_empty_string()
    {
        $this->assertSame('', $this->readerOn($this->streamWith(''))->read());
    }

    /** @test */
    public function it_reads_nothing_when_the_process_has_no_stdin()
    {
        $this->assertSame('', $this->readerOn(null)->read());
    }

    /**
     * @test A descriptor opened for writing only fails the read the way a
     *       closed stdin (`<&-`) does: "Bad file descriptor".
     */
    public function it_reads_a_stream_that_cannot_be_read_as_an_empty_string()
    {
        $this->file = (string) tempnam(sys_get_temp_dir(), 'alfil-stdin-');
        $writeOnly = fopen($this->file, 'w');
        $this->assertIsResource($writeOnly);

        $this->assertSame('', $this->readerOn($writeOnly)->read());
    }

    /** @test `alfil … --hook-input < some-directory`: the open succeeds, the read does not. */
    public function it_reads_a_directory_as_an_empty_string()
    {
        if (Platform::isWindows()) {
            $this->markTestSkipped('A directory cannot be opened as a stream on Windows.');
        }
        $directory = fopen(sys_get_temp_dir(), 'r');
        $this->assertIsResource($directory);

        $this->assertSame('', $this->readerOn($directory)->read());
    }

    /** @test The failed read is silenced: no PHP warning reaches the standard handler. */
    public function it_raises_no_php_warning_on_a_stream_that_cannot_be_read()
    {
        $this->file = (string) tempnam(sys_get_temp_dir(), 'alfil-stdin-');
        $writeOnly = fopen($this->file, 'w');
        $this->assertIsResource($writeOnly);
        error_clear_last();

        $this->readerOn($writeOnly)->read();

        $this->assertNull(error_get_last());
    }

    /** @test The error handler in place while reading is put back afterwards. */
    public function it_leaves_the_error_handler_as_it_found_it()
    {
        $mine = static function (): bool {
            return true;
        };
        set_error_handler($mine);

        try {
            $this->readerOn($this->streamWith('x'))->read();
            $current = set_error_handler(null);
            restore_error_handler();
        } finally {
            restore_error_handler();
        }

        $this->assertSame($mine, $current);
    }
}
