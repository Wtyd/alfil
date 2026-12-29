<?php

declare(strict_types=1);

namespace Tests\Unit\Output;

use Tests\Utils\TestCase\UnitTestCase;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\StreamOutput;
use Symfony\Component\Console\Style\SymfonyStyle;
use Wtyd\Alfil\Execution\Diagnostics;
use Wtyd\Alfil\Output\DiagnosticsHeaderEmitter;
use Wtyd\Alfil\Output\HeaderOptions;

class DiagnosticsHeaderEmitterTest extends UnitTestCase
{
    private DiagnosticsHeaderEmitter $emitter;

    private const TS = '2026-05-13T14:23:08+00:00';

    protected function setUp(): void
    {
        $this->emitter = new DiagnosticsHeaderEmitter();
    }

    private function inCi(): Diagnostics
    {
        return new Diagnostics('3.5.0', 'linux', 'gitlab-ci', 32, null, 1240, 65536, 2.0, 1.5, 1.0);
    }

    private function local(): Diagnostics
    {
        return new Diagnostics('3.5.0', 'linux', null, 8, null, 12000, 16000, 1.2, 0.8, 0.5);
    }

    /** @test */
    public function in_ci_text_emits_multiline_to_stdout(): void
    {
        $out = new BufferedOutput();
        $this->emitter->emit($this->inCi(), self::TS, false, new HeaderOptions('text', false), $out);

        $text = $out->fetch();
        $this->assertStringContainsString('alfil 3.5.0 on linux · gitlab-ci · ' . self::TS, $text);
        $this->assertStringContainsString('cpus', $text);
        $this->assertStringContainsString("\n", $text); // multiline
    }

    /** @test */
    public function local_with_diag_flag_emits_compact_single_line(): void
    {
        $out = new BufferedOutput();
        $this->emitter->emit($this->local(), self::TS, true, new HeaderOptions('text', false), $out);

        $text = trim($out->fetch());
        $this->assertStringStartsWith('alfil 3.5.0 · linux · cpus=8', $text);
        $this->assertStringNotContainsString("\n", $text); // single line
    }

    /** @test */
    public function local_without_diag_flag_emits_nothing(): void
    {
        $out = new BufferedOutput();
        $this->emitter->emit($this->local(), self::TS, false, new HeaderOptions('text', false), $out);

        $this->assertSame('', $out->fetch());
    }

    /** @test */
    public function structured_format_without_show_progress_is_suppressed(): void
    {
        $out = new BufferedOutput();
        // In CI, json format, no --show-progress → suppressed (clean stdout, BUG-5).
        $this->emitter->emit($this->inCi(), self::TS, false, new HeaderOptions('json', false), $out);

        $this->assertSame('', $out->fetch());
    }

    /**
     * @test
     * @dataProvider structuredFormatOnSymfonyStyle
     * On a SymfonyStyle a structured format has an error side to write to,
     * but the header goes there only with --show-progress: without it stderr
     * stays silent (the contract for runs from CI, pipes and agents), although
     * --diag asks for the block.
     */
    public function structured_format_on_symfony_style_writes_to_stderr_only_with_show_progress(
        Diagnostics $diagnostics,
        bool $diag,
        bool $showProgress,
        string $expectedHeader
    ): void {
        $stream = fopen('php://memory', 'w+');
        $this->assertIsResource($stream);
        $style = new SymfonyStyle(new ArrayInput([]), new StreamOutput($stream));

        $this->emitter->emit($diagnostics, self::TS, $diag, new HeaderOptions('json', $showProgress), $style);

        rewind($stream);
        $captured = (string) stream_get_contents($stream);
        $this->assertSame($expectedHeader, strtok($captured, "\r\n") ?: '');
    }

    /** @return array<string, array{Diagnostics, bool, bool, string}> */
    public function structuredFormatOnSymfonyStyle(): array
    {
        $inCi = 'alfil 3.5.0 on linux · gitlab-ci · ' . self::TS;
        $local = 'alfil 3.5.0 · linux · cpus=8 (cgroup limit: none) · mem=12000 MB / 16000 MB · load=1.20 / 0.80 / 0.50 · ' . self::TS;
        return [
            'without --show-progress → silent'               => [$this->inCi(), false, false, ''],
            'with --show-progress → stderr'                  => [$this->inCi(), false, true, $inCi],
            'local, --diag, without --show-progress → silent' => [$this->local(), true, false, ''],
            'local, --diag, with --show-progress → stderr'   => [$this->local(), true, true, $local],
        ];
    }
}
