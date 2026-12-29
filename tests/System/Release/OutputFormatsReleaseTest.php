<?php

declare(strict_types=1);

namespace Tests\System\Release;

use Tests\ReleaseTestCase;

/**
 * Release tests for the structured output formats added in 3.2:
 * JSON v2, JUnit, Code Climate, SARIF, plus the `--output=PATH` target
 * and the per-payload contracts (relative paths, executionMode, pretty
 * printing). Progress emission and dashboard fallback live in
 * {@see ProgressOutputReleaseTest}.
 *
 * @group release
 */
class OutputFormatsReleaseTest extends ReleaseTestCase
{
    private string $configPath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configPath = self::TESTS_PATH . '/githooks.php';
        $this->configurationFileBuilder->enableV3Mode();
    }

    /**
     * 3.7 — an unknown `--format` is an advisory, not payload. It was written to
     * stdout, so it landed in the middle of whatever the caller was capturing;
     * the diagnostic commands already routed it to stderr.
     *
     * @test
     */
    public function unknown_format_warning_goes_to_stderr_and_leaves_stdout_clean(): void
    {
        $this->configurationFileBuilder
            ->setV3Flows(['qa' => ['jobs' => ['ok_job']]])
            ->setV3Jobs(['ok_job' => ['type' => 'custom', 'script' => 'true']]);

        file_put_contents($this->configPath, $this->configurationFileBuilder->buildV3Php());

        $stdoutFile = tempnam(sys_get_temp_dir(), 'gh-out');
        $stderrFile = tempnam(sys_get_temp_dir(), 'gh-err');

        exec("$this->alfil flow qa --format=csv --config=$this->configPath > $stdoutFile 2> $stderrFile", $ignored, $exitCode);

        $stdout = (string) file_get_contents($stdoutFile);
        $stderr = (string) file_get_contents($stderrFile);
        @unlink($stdoutFile);
        @unlink($stderrFile);

        $this->assertSame(0, $exitCode, 'An unknown format falls back to text; the exit code is unaffected');
        $this->assertStringContainsString("Unknown format 'csv'", $stderr);
        $this->assertStringNotContainsString('Unknown format', $stdout);
        $this->assertStringContainsString('Results:', $stdout, 'stdout still carries the text report');
    }

    /**
     * @test
     * @dataProvider textCommands
     *
     * Text output through a pipe carries no ANSI escapes. `flow`'s own lines
     * were already clean (Symfony decorates only on a terminal) but the ones
     * the Printer writes — OK/KO, the dry-run job names, conf:check's headings
     * and errors, hook's install line — were coloured whatever stdout was. CI
     * is unset because there the binary colours on purpose, terminal or not,
     * the way `flow` forces it.
     */
    public function text_output_through_a_pipe_carries_no_ansi_escapes(string $command): void
    {
        $this->configurationFileBuilder
            ->setV3Hooks(['pre-commit' => ['qa']])
            ->setV3Flows(['qa' => ['jobs' => ['ok_job', 'ko_job']]])
            ->setV3Jobs([
                'ok_job' => ['type' => 'custom', 'script' => 'true'],
                'ko_job' => ['type' => 'custom', 'script' => 'false'],
            ]);
        file_put_contents($this->configPath, $this->configurationFileBuilder->buildV3Php());

        exec("env -u GITHUB_ACTIONS -u GITLAB_CI $this->alfil $command --config=$this->configPath 2>&1", $lines);
        $output = implode("\n", $lines);

        $this->assertNotSame('', $output);
        $this->assertStringNotContainsString("\e[", $output);
    }

    /** @return array<string, array{string}> */
    public function textCommands(): array
    {
        return [
            'flow: OK/KO lines'          => ['flow qa'],
            'flow --dry-run: job names'  => ['flow qa --dry-run'],
            'flows: OK/KO lines'         => ['flows qa'],
            'flows --dry-run: job names' => ['flows qa --dry-run'],
            'job: KO line'               => ['job ko_job'],
            'job --dry-run: job name'    => ['job ko_job --dry-run'],
            'hook:run: OK/KO lines'      => ['hook:run pre-commit'],
            'conf:check: headings'       => ['conf:check'],
            'status: legend'             => ['status'],
            'system:info: heading'       => ['system:info'],
            'hook: install line'         => ['hook'],
        ];
    }

    /** @test */
    public function json_v2_schema_includes_enriched_fields_per_job(): void
    {
        $this->configurationFileBuilder
            ->setV3Flows(['qa' => ['jobs' => ['ok_job']]])
            ->setV3Jobs([
                'ok_job' => ['type' => 'custom', 'script' => 'true', 'paths' => ['src']],
            ]);

        file_put_contents($this->configPath, $this->configurationFileBuilder->buildV3Php());

        passthru("$this->alfil flow qa --format=json --config=$this->configPath 2>/dev/null", $exitCode);

        $this->assertSame(0, $exitCode);
        $decoded = json_decode($this->getActualOutput(), true);

        $this->assertIsArray($decoded);
        $this->assertSame(2, $decoded['version']);
        $this->assertArrayHasKey('executionMode', $decoded);
        $this->assertArrayHasKey('passed', $decoded);
        $this->assertArrayHasKey('failed', $decoded);
        $this->assertArrayHasKey('skipped', $decoded);

        $job = $decoded['jobs'][0];
        $this->assertSame('ok_job', $job['name']);
        $this->assertSame('custom', $job['type']);
        $this->assertSame(0, $job['exitCode']);
        $this->assertSame(['src'], $job['paths']);
        $this->assertFalse($job['skipped']);
        $this->assertNull($job['skipReason']);
        $this->assertFalse($job['fixApplied']);
    }

    /**
     * FEAT-15 — `--format=claude-code` emits the Claude Code stop-hook protocol
     * straight from the embedded .phar: a failing flow must print a parseable
     * `{"decision":"block","reason":…}` to stdout AND exit 0 (the protocol only
     * honours the JSON on a zero exit). This guards the contract end-to-end so a
     * regression in the build/embed would fail here.
     *
     * @test
     */
    public function claude_code_format_blocks_with_exit_0_on_failure(): void
    {
        $this->configurationFileBuilder
            ->setV3Flows(['qa' => ['jobs' => ['fail_job']]])
            ->setV3Jobs([
                'fail_job' => ['type' => 'custom', 'script' => 'echo "boom" && exit 1'],
            ]);
        file_put_contents($this->configPath, $this->configurationFileBuilder->buildV3Php());

        passthru("$this->alfil flow qa --format=claude-code --config=$this->configPath 2>/dev/null", $exitCode);

        $this->assertSame(0, $exitCode, 'claude-code must exit 0 even when a job fails');

        $decoded = json_decode($this->getActualOutput(), true);
        $this->assertIsArray($decoded, 'stdout must be a single parseable JSON object');
        $this->assertSame('block', $decoded['decision']);
        $this->assertNotEmpty($decoded['reason']);
        $this->assertStringContainsString('fail_job', $decoded['reason']);
    }

    /**
     * FEAT-15 — a passing flow must produce no stdout (and exit 0) so the stop
     * hook stays silent and the agent is not blocked.
     *
     * @test
     */
    public function claude_code_format_is_silent_on_success(): void
    {
        $this->configurationFileBuilder
            ->setV3Flows(['qa' => ['jobs' => ['ok_job']]])
            ->setV3Jobs([
                'ok_job' => ['type' => 'custom', 'script' => 'true'],
            ]);
        file_put_contents($this->configPath, $this->configurationFileBuilder->buildV3Php());

        passthru("$this->alfil flow qa --format=claude-code --config=$this->configPath 2>/dev/null", $exitCode);

        $this->assertSame(0, $exitCode);
        $this->assertSame('', trim($this->getActualOutput()), 'stdout must be empty on success');
    }

    /**
     * 4.1 — `agent-hook` is the documented name of the same format. From the
     * embedded .phar both spellings must print the same bytes and exit 0 on a
     * failing flow: a build that knew only one of them would send the other to
     * the text report and exit 1, which a stop hook reads as an unexplained block.
     *
     * @test
     */
    public function agent_hook_format_is_the_same_format_as_claude_code(): void
    {
        $this->configurationFileBuilder
            ->setV3Flows(['qa' => ['jobs' => ['fail_job']]])
            ->setV3Jobs([
                'fail_job' => ['type' => 'custom', 'script' => 'echo "boom" && exit 1'],
            ]);
        file_put_contents($this->configPath, $this->configurationFileBuilder->buildV3Php());

        $runs = [];
        foreach (['agent-hook', 'claude-code'] as $format) {
            $stdout = [];
            exec("$this->alfil flow qa --format=$format --config=$this->configPath 2>/dev/null", $stdout, $exitCode);
            $runs[$format] = ['stdout' => implode("\n", $stdout), 'exitCode' => $exitCode];
        }

        $this->assertSame($runs['claude-code'], $runs['agent-hook']);
        $this->assertSame(0, $runs['agent-hook']['exitCode'], 'agent-hook must exit 0 even when a job fails');
        $this->assertSame('{"decision":"block","reason":"## fail_job\nboom"}', $runs['agent-hook']['stdout']);
    }

    /**
     * 4.2 — A run for an agent writes no report file, but one declared in the
     * config made the tools write its JSON all the same, and that is what the
     * agent received instead of what the tool says.
     *
     * @test
     * @dataProvider commandsOfAStopHook
     */
    public function agent_reads_what_the_tool_says_although_the_config_declares_a_report(string $command): void
    {
        $executable = self::TESTS_PATH . '/php-cs-fixer';
        file_put_contents($executable, "#!/bin/sh\ncase \" \$* \" in *' --format='*) echo '[{\"check_name\":\"x\"}]';;"
            . " *) echo '1) src/A.php (array_syntax)';; esac\nexit 8\n");
        chmod($executable, 0755);
        $report = self::TESTS_PATH . '/qa.sarif';
        $this->configurationFileBuilder
            ->setV3Flows(['options' => ['reports' => ['sarif' => $report]], 'qa' => ['jobs' => ['fixer_src']]])
            ->setV3Jobs(['fixer_src' => [
                'type' => 'php-cs-fixer', 'executable-path' => realpath($executable), 'dry-run' => true, 'paths' => [self::TESTS_PATH . '/src'],
            ],
            ]);
        file_put_contents($this->configPath, $this->configurationFileBuilder->buildV3Php());

        exec("$this->alfil $command --format=agent-hook --config=$this->configPath 2>/dev/null", $stdout);

        $this->assertSame('{"decision":"block","reason":"## fixer_src\n1) src/A.php (array_syntax)"}', implode("\n", $stdout));
        $this->assertFileDoesNotExist($report);
    }

    /** @return array<string, array{0: string}> */
    public function commandsOfAStopHook(): array
    {
        return ['flow' => ['flow qa'], 'job' => ['job fixer_src']];
    }

    /**
     * 4.1 — `--hook-event=pre-tool-use` answers a PreToolUse hook in its own
     * shape. A .phar that declared the option without carrying it to the
     * payload would print the Stop shape and still exit 0, so only the exact
     * stdout tells the two apart. A value that is not an event must stop the
     * binary before the job runs.
     *
     * @test
     */
    public function hook_event_shapes_the_agent_hook_payload(): void
    {
        $marker = self::TESTS_PATH . '/job-ran.marker';
        $this->configurationFileBuilder
            ->setV3Flows(['qa' => ['jobs' => ['fail_job']]])
            ->setV3Jobs([
                'fail_job' => ['type' => 'custom', 'script' => "touch $marker; echo boom; exit 1"],
            ]);
        file_put_contents($this->configPath, $this->configurationFileBuilder->buildV3Php());

        $stdout = [];
        exec("$this->alfil flow qa --format=agent-hook --hook-event=pre-tool-use --config=$this->configPath 2>/dev/null", $stdout, $exitCode);

        $this->assertSame(0, $exitCode);
        $this->assertSame(
            '{"hookSpecificOutput":{"hookEventName":"PreToolUse","permissionDecision":"deny",'
                . '"permissionDecisionReason":"## fail_job\nboom"}}',
            implode("\n", $stdout)
        );
        $this->assertFileExists($marker);

        unlink($marker);
        $stdout = [];
        exec("$this->alfil flow qa --format=agent-hook --hook-event=PreToolUse --config=$this->configPath 2>&1", $stdout, $exitCode);

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString(
            "--hook-event expects one of: stop, pre-tool-use, post-tool-use; got 'PreToolUse'.",
            implode("\n", $stdout)
        );
        $this->assertFileDoesNotExist($marker, 'a refused invocation must not run the job');
    }

    /**
     * 4.1 — `--hook-input` reads the agent's hook event from stdin. Only the
     * binary can prove the real pipe: every other test serves the event through
     * a stand-in. The same failing flow is run three times — once the agent is
     * continuing from a stop hook (nothing runs, nothing is said), on a first
     * stop (the job runs and blocks), and with nothing piped (refused).
     *
     * @test
     */
    public function hook_input_reads_the_agent_event_from_a_real_pipe(): void
    {
        $marker = self::TESTS_PATH . '/job-ran.marker';
        $this->configurationFileBuilder
            ->setV3Flows(['qa' => ['jobs' => ['fail_job']]])
            ->setV3Jobs([
                'fail_job' => ['type' => 'custom', 'script' => "touch $marker; echo boom; exit 1"],
            ]);
        file_put_contents($this->configPath, $this->configurationFileBuilder->buildV3Php());
        $command = "$this->alfil flow qa --format=agent-hook --hook-input --config=$this->configPath";

        $stdout = [];
        exec("echo '{\"hook_event_name\":\"Stop\",\"stop_hook_active\":true}' | $command 2>/dev/null", $stdout, $exitCode);

        $this->assertSame([0, ''], [$exitCode, implode("\n", $stdout)]);
        $this->assertFileDoesNotExist($marker, 'an agent already continuing from a stop hook must not trigger a run');

        $stdout = [];
        exec("echo '{\"hook_event_name\":\"Stop\",\"stop_hook_active\":false}' | $command 2>/dev/null", $stdout, $exitCode);

        $this->assertSame([0, '{"decision":"block","reason":"## fail_job\nboom"}'], [$exitCode, implode("\n", $stdout)]);
        $this->assertFileExists($marker);

        unlink($marker);
        $stdout = [];
        exec("$command < /dev/null 2>&1", $stdout, $exitCode);

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString(
            "--hook-input expects the agent's hook event as JSON on stdin, but stdin is empty.",
            implode("\n", $stdout)
        );
        $this->assertFileDoesNotExist($marker);
    }

    /**
     * 4.1 — the file an agent names is matched against the job's `paths` under
     * its canonical path. An agent that reaches the project through a symlink,
     * or sends `..` in the path, used to get a hook that skipped the job and
     * said nothing. The job logs its arguments: it must have run, on that file.
     *
     * @test
     */
    public function hook_input_checks_a_file_named_by_a_roundabout_path(): void
    {
        $root = getcwd() . '/' . self::TESTS_PATH;
        $log = "$root/job-args.log";
        @mkdir("$root/src", 0777, true);
        file_put_contents("$root/src/Ok.php", '<?php // ok');
        file_put_contents("$root/lint.sh", "for arg in \"\$@\"; do printf '%s\\n' \"\$arg\" >> $log; done\necho boom\nexit 1\n");
        $this->configurationFileBuilder
            ->setV3Flows(['qa' => ['jobs' => ['lint_src']]])
            ->setV3Jobs([
                'lint_src' => [
                    'type'        => 'custom',
                    'script'      => 'sh ' . self::TESTS_PATH . '/lint.sh',
                    'paths'       => [self::TESTS_PATH . '/src'],
                    'accelerable' => true,
                ],
            ]);
        file_put_contents($this->configPath, $this->configurationFileBuilder->buildV3Php());

        $event = (string) json_encode(['tool_input' => ['file_path' => "$root/src/../src/Ok.php"]]);
        $stdout = [];
        exec(
            'echo ' . escapeshellarg($event)
                . " | $this->alfil job lint_src --format=agent-hook --hook-input --config=$this->configPath 2>/dev/null",
            $stdout,
            $exitCode
        );

        $this->assertSame([0, '{"decision":"block","reason":"## lint_src\nboom"}'], [$exitCode, implode("\n", $stdout)]);
        $this->assertSame("$root/src/Ok.php", trim((string) file_get_contents($log)));
    }

    /**
     * 4.1 — stdout carries the payload byte for byte. A job's output can read
     * like console markup (`<info>`) or carry an escaped bracket (`Foo\<T\>`):
     * written as a console message it lost the tags and the backslash, and
     * `…Bar\<T\>…` inside a JSON string is an illegal escape — no parser
     * accepted stdout, and an agent's hook failed open. `-q` swallowed the
     * payload altogether, and `-vv` put Box's requirements report before it.
     *
     * @test
     * @dataProvider payloadsAndVerbosity
     */
    public function stdout_is_the_payload_whatever_the_job_prints_and_the_verbosity(string $format, string $flag): void
    {
        $said = '<info>verde</info> <fg=red>x</> Foo\\Bar\\<T\\> /\\<\\?php/';
        $this->configurationFileBuilder
            ->setV3Flows(['qa' => ['jobs' => ['noisy']]])
            ->setV3Jobs([
                'noisy' => ['type' => 'custom', 'script' => "printf '%s\\n' " . escapeshellarg($said) . '; exit 1'],
            ]);
        file_put_contents($this->configPath, $this->configurationFileBuilder->buildV3Php());

        $stdout = [];
        exec("$this->alfil flow qa --format=$format $flag --config=$this->configPath 2>/dev/null", $stdout, $exitCode);
        $decoded = json_decode(implode("\n", $stdout), true);

        $this->assertIsArray($decoded, "stdout must be one JSON document, got:\n" . implode("\n", $stdout));
        $this->assertSame(
            $format === 'json' ? $said : "## noisy\n$said",
            $format === 'json' ? trim($decoded['jobs'][0]['output']) : $decoded['reason']
        );
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public function payloadsAndVerbosity(): array
    {
        return [
            'json'                    => ['json', ''],
            'agent-hook'              => ['agent-hook', ''],
            'json, quiet'             => ['json', '-q'],
            'agent-hook, quiet'       => ['agent-hook', '-q'],
            'json, very verbose'      => ['json', '-vv'],
            'agent-hook, debug'       => ['agent-hook', '-vvv'],
        ];
    }

    /**
     * Whatever else the run has to say, stdout is the report, byte for byte, and
     * stderr has only what was asked for. PHP without a php.ini, as in its Docker
     * images, shows its own warnings: one of the binary would land in stdout.
     *
     * @test
     * @dataProvider channels
     */
    public function stdout_is_the_report_and_stderr_only_what_was_asked_for(
        string $format,
        string $environment,
        string $flags,
        string $expectedStderr
    ): void {
        $this->configureAToolWithIssuesAndANoisyJob();
        [$stdout, $stderr, $report] = [self::TESTS_PATH . '/stdout', self::TESTS_PATH . '/stderr', self::TESTS_PATH . '/report'];

        exec(
            "env -u GITHUB_ACTIONS -u GITLAB_CI $environment $this->alfil flow qa --format=$format --report-$format=$report"
                . " $flags --config=$this->configPath > $stdout 2> $stderr"
        );

        $this->assertStringContainsString('UndefinedVariable', (string) file_get_contents($report));
        $this->assertFileEquals($report, $stdout);
        $this->assertMatchesRegularExpression(
            '~\A' . $expectedStderr . 'Report written to: ' . $report . '\n\z~',
            (string) file_get_contents($stderr)
        );
    }

    /**
     * Factor table: factors-reports.md, section 2.
     *
     * @return array<string, array{0: string, 1: string, 2: string, 3: string}>
     */
    public function channels(): array
    {
        $everything = '--show-progress --stats --diag --processes=4 --no-ansi';
        $block = '(  [a-z].*\n)+';
        $progress = '(  KO (tool|noisy) \([\d.]+m?s\)  \[[12]/2\]\n){2}Done\. 2/2 completed\.\n';
        $everythingSaid = "alfil .*\n{$block}Settings:\n$block$progress";
        $phpShowsItsWarnings = PHP_BINARY . ' -d display_errors=1 -d error_reporting=-1';

        return [
            'json · no CI'                           => ['json', '', '', ''],
            'sarif · GitHub'                         => ['sarif', 'GITHUB_ACTIONS=true', '', ''],
            'codeclimate · GitLab'                   => ['codeclimate', 'GITLAB_CI=true', '', ''],
            'json · GitHub, every option'            => ['json', 'GITHUB_ACTIONS=true', $everything, $everythingSaid],
            'junit · GitLab, every option'           => ['junit', 'GITLAB_CI=true', $everything, $everythingSaid],
            'codeclimate · GitHub, every option'     => ['codeclimate', 'GITHUB_ACTIONS=true', $everything, $everythingSaid],
            'sarif · GitLab, every option'           => ['sarif', 'GITLAB_CI=true', $everything, $everythingSaid],
            // An Xdebug with an old configuration also speaks up.
            'json · PHP shows its warnings'          => ['json', $phpShowsItsWarnings, '', '(Xdebug: .*\n)*'],
        ];
    }

    /** The issues of a tool, which are all that two of the formats take, and a job whose output reads like console markup. */
    private function configureAToolWithIssuesAndANoisyJob(): void
    {
        $executable = self::TESTS_PATH . '/phpmd';
        $printed = getcwd() . '/tests/fixtures/tool-outputs/phpmd/F_json_errors.stdout';
        file_put_contents($executable, "#!/bin/sh\ncat '$printed'\nexit 2\n");
        chmod($executable, 0755);
        $this->configurationFileBuilder
            ->setV3GlobalOptions(['processes' => 1, 'fail-fast' => false])
            ->setV3Flows(['qa' => ['jobs' => ['tool', 'noisy']]])
            ->setV3Jobs([
                'tool'  => ['type' => 'phpmd', 'executable-path' => realpath($executable), 'paths' => ['src']],
                'noisy' => ['type' => 'custom', 'script' => "echo '<info>Foo</info>'; echo '<fg=red>Bar</>' >&2; exit 1"],
            ]);
        file_put_contents($this->configPath, $this->configurationFileBuilder->buildV3Php());
    }

    /**
     * 4.1 — a job that fails without a word, or that only its own `fail-after`
     * failed, still gives the agent a reason. The section was the bare heading:
     * a block with nothing to act on.
     *
     * @test
     */
    public function agent_hook_explains_a_job_that_did_not_fail_by_what_it_printed(): void
    {
        $this->configurationFileBuilder
            ->setV3GlobalOptions(['processes' => 1, 'fail-fast' => false])
            ->setV3Flows(['qa' => ['jobs' => ['mute', 'slow']]])
            ->setV3Jobs([
                'mute' => ['type' => 'custom', 'script' => 'exit 3'],
                'slow' => ['type' => 'custom', 'script' => 'sleep 1', 'fail-after' => 1],
            ]);
        file_put_contents($this->configPath, $this->configurationFileBuilder->buildV3Php());

        $stdout = [];
        exec("$this->alfil flow qa --format=agent-hook --config=$this->configPath 2>/dev/null", $stdout, $exitCode);
        $decoded = json_decode(implode("\n", $stdout), true);

        $this->assertSame(0, $exitCode);
        $this->assertIsArray($decoded);
        $this->assertMatchesRegularExpression(
            '/^## mute\nNo output \(exit code 3\)\n\n## slow\nJob time threshold exceeded: took 1\.\ds, fail-after 1s$/',
            $decoded['reason']
        );
    }

    /**
     * 4.1 — a stdin that cannot be read (here, a directory) is an empty stdin:
     * refused with its message on stderr. The failed read used to surface as an
     * uncaught exception, with its trace on stdout.
     *
     * @test
     */
    public function hook_input_refuses_a_stdin_that_cannot_be_read(): void
    {
        $marker = self::TESTS_PATH . '/job-ran.marker';
        $this->configurationFileBuilder
            ->setV3Flows(['qa' => ['jobs' => ['fail_job']]])
            ->setV3Jobs([
                'fail_job' => ['type' => 'custom', 'script' => "touch $marker; echo boom; exit 1"],
            ]);
        file_put_contents($this->configPath, $this->configurationFileBuilder->buildV3Php());
        $stderrFile = (string) tempnam(sys_get_temp_dir(), 'alfil-stdin-');

        try {
            $stdout = [];
            exec(
                "$this->alfil flow qa --format=agent-hook --hook-input --config=$this->configPath < "
                    . escapeshellarg(sys_get_temp_dir()) . " 2> $stderrFile",
                $stdout,
                $exitCode
            );

            $this->assertSame([1, ''], [$exitCode, implode("\n", $stdout)]);
            $this->assertStringContainsString(
                "--hook-input expects the agent's hook event as JSON on stdin, but stdin is empty.",
                (string) file_get_contents($stderrFile)
            );
            $this->assertFileDoesNotExist($marker);
        } finally {
            @unlink($stderrFile);
        }
    }

    /** @test */
    public function codeclimate_format_emits_valid_json_array_to_stdout(): void
    {
        $this->configurationFileBuilder
            ->setV3Flows(['qa' => ['jobs' => ['ok_job']]])
            ->setV3Jobs([
                'ok_job' => ['type' => 'custom', 'script' => 'true'],
            ]);

        file_put_contents($this->configPath, $this->configurationFileBuilder->buildV3Php());

        passthru("$this->alfil flow qa --format=codeclimate --config=$this->configPath 2>/dev/null", $exitCode);

        $decoded = json_decode($this->getActualOutput(), true);
        $this->assertIsArray($decoded, 'Code Climate output must be a JSON array');
    }

    /** @test */
    public function sarif_format_emits_valid_2_1_0_report_to_stdout(): void
    {
        $this->configurationFileBuilder
            ->setV3Flows(['qa' => ['jobs' => ['ok_job']]])
            ->setV3Jobs([
                'ok_job' => ['type' => 'custom', 'script' => 'true'],
            ]);

        file_put_contents($this->configPath, $this->configurationFileBuilder->buildV3Php());

        passthru("$this->alfil flow qa --format=sarif --config=$this->configPath 2>/dev/null", $exitCode);

        $decoded = json_decode($this->getActualOutput(), true);
        $this->assertIsArray($decoded);
        $this->assertSame('2.1.0', $decoded['version'] ?? null);
        $this->assertArrayHasKey('runs', $decoded);
        $this->assertArrayHasKey('$schema', $decoded);
    }

    /**
     * FEAT-13 (3.4) — when a job declares `execution: fast-dirty` and is
     * invoked via `githooks job X` with no CLI mode flag, the JSON envelope
     * must report `executionMode: "fast-dirty"` and
     * `effectiveOptions.executionMode.source: "jobs.X.execution"`. The actual
     * file-set filtering always honoured the job-declared mode
     * (FlowPreparer::resolveMode), but pre-3.4.1 the envelope reported
     * `"full"/"default"` — consumers (CI, AI tools) saw the wrong mode.
     *
     * @test
     */
    public function json_envelope_reflects_job_level_execution_when_job_command_is_used(): void
    {
        $this->configurationFileBuilder
            ->setV3Flows(['qa' => ['jobs' => ['lint_dirty']]])
            ->setV3Jobs([
                'lint_dirty' => [
                    'type'      => 'custom',
                    'script'    => 'true',
                    'execution' => 'fast-dirty',
                    'paths'     => ['.'],
                ],
            ]);
        file_put_contents($this->configPath, $this->configurationFileBuilder->buildV3Php());

        passthru(
            "$this->alfil job lint_dirty --format=json --config=$this->configPath 2>/dev/null",
            $exitCode
        );

        $this->assertSame(0, $exitCode);
        $decoded = json_decode($this->getActualOutput(), true);
        $this->assertIsArray($decoded);
        $this->assertSame(
            'fast-dirty',
            $decoded['executionMode'],
            'top-level executionMode must reflect jobs.X.execution'
        );
        $this->assertSame(
            'fast-dirty',
            $decoded['effectiveOptions']['executionMode']['value']
        );
        $this->assertSame(
            'jobs.lint_dirty.execution',
            $decoded['effectiveOptions']['executionMode']['source']
        );
    }

    /** @test */
    public function json_executionMode_reflects_the_cli_flag(): void
    {
        $this->configurationFileBuilder
            ->setV3Flows(['qa' => ['jobs' => ['ok_job']]])
            ->setV3Jobs(['ok_job' => ['type' => 'custom', 'script' => 'true']]);
        file_put_contents($this->configPath, $this->configurationFileBuilder->buildV3Php());

        $cmd = "$this->alfil flow qa --format=json --config=$this->configPath 2>/dev/null";

        $full = json_decode((string) shell_exec($cmd), true);
        $fast = json_decode((string) shell_exec(str_replace('--format', '--fast --format', $cmd)), true);
        $branch = json_decode((string) shell_exec(str_replace('--format', '--fast-branch --format', $cmd)), true);

        $this->assertSame('full', $full['executionMode']);
        $this->assertSame('fast', $fast['executionMode']);
        $this->assertSame('fast-branch', $branch['executionMode']);
    }

    /** @test */
    public function codeclimate_location_path_is_relative_to_cwd(): void
    {
        $srcDir = self::TESTS_PATH . '/src';
        @mkdir($srcDir, 0777, true);
        file_put_contents(
            "$srcDir/Bad.php",
            "<?php\nclass Bad { public \$x; }\n"
        );

        $this->configurationFileBuilder
            ->setV3Flows(['qa' => ['jobs' => ['phpcs_job']]])
            ->setV3Jobs([
                'phpcs_job' => [
                    'type'     => 'phpcs',
                    'standard' => 'PSR12',
                    'paths'    => [$srcDir],
                ],
            ]);
        file_put_contents($this->configPath, $this->configurationFileBuilder->buildV3Php());

        passthru("$this->alfil flow qa --format=codeclimate --config=$this->configPath 2>/dev/null", $exitCode);

        $decoded = json_decode($this->getActualOutput(), true);
        $this->assertIsArray($decoded);
        $this->assertNotEmpty($decoded, 'phpcs should have emitted at least one issue');

        foreach ($decoded as $issue) {
            $path = $issue['location']['path'];
            $this->assertStringStartsNotWith('/', $path, "location.path must be relative, got: $path");
        }
    }

    /** @test */
    public function sarif_artifactLocation_uri_is_relative_to_cwd(): void
    {
        $srcDir = self::TESTS_PATH . '/src';
        @mkdir($srcDir, 0777, true);
        file_put_contents(
            "$srcDir/Bad.php",
            "<?php\nclass Bad { public \$x; }\n"
        );

        $this->configurationFileBuilder
            ->setV3Flows(['qa' => ['jobs' => ['phpcs_job']]])
            ->setV3Jobs([
                'phpcs_job' => [
                    'type'     => 'phpcs',
                    'standard' => 'PSR12',
                    'paths'    => [$srcDir],
                ],
            ]);
        file_put_contents($this->configPath, $this->configurationFileBuilder->buildV3Php());

        passthru("$this->alfil flow qa --format=sarif --config=$this->configPath 2>/dev/null", $exitCode);

        $decoded = json_decode($this->getActualOutput(), true);
        $this->assertIsArray($decoded);

        $sawIssue = false;
        foreach ($decoded['runs'] as $run) {
            foreach ($run['results'] ?? [] as $result) {
                foreach ($result['locations'] ?? [] as $location) {
                    $uri = $location['physicalLocation']['artifactLocation']['uri'] ?? '';
                    $this->assertStringStartsNotWith('/', $uri, "artifactLocation.uri must be relative, got: $uri");
                    $sawIssue = true;
                }
            }
        }
        $this->assertTrue($sawIssue, 'SARIF report should contain at least one result with a location');
    }

    /**
     * The same file as `--report-*`, in place of whatever was there, and nothing
     * is left for stdout.
     *
     * @test
     */
    public function output_flag_writes_payload_to_file_for_each_structured_format(): void
    {
        $this->configureAToolWithIssuesAndANoisyJob();
        [$output, $report] = [self::TESTS_PATH . '/output', self::TESTS_PATH . '/report'];

        foreach (['json', 'junit', 'codeclimate', 'sarif'] as $format) {
            file_put_contents($output, str_repeat("of an older and longer run\n", 1000));
            file_put_contents($report, str_repeat("of an older and longer run\n", 1000));

            $stdout = (string) shell_exec(
                "$this->alfil flow qa --format=$format --output=$output --report-$format=$report --config=$this->configPath 2>/dev/null"
            );

            $written = (string) file_get_contents($output);
            $this->assertStringContainsString('UndefinedVariable', $written, $format);
            $this->assertStringNotContainsString('of an older', $written, $format);
            $this->assertFileEquals($report, $output, $format);
            $this->assertSame('', $stdout, $format);
        }
    }

    /** @test */
    public function junit_skipped_element_is_emitted_for_skipped_jobs(): void
    {
        $this->configurationFileBuilder
            ->setV3Flows(['qa' => ['jobs' => ['fail_job', 'never_job']]])
            ->setV3Jobs([
                'fail_job'  => ['type' => 'custom', 'script' => 'exit 1'],
                'never_job' => ['type' => 'custom', 'script' => 'echo never'],
            ]);
        file_put_contents($this->configPath, $this->configurationFileBuilder->buildV3Php());

        $output = (string) shell_exec(
            "$this->alfil flow qa --fail-fast --format=junit --config=$this->configPath 2>/dev/null"
        );

        $this->assertStringContainsString('<?xml', $output);
        $this->assertStringContainsString('<skipped', $output);
        $this->assertStringContainsString('never_job', $output);
    }

    /** @test */
    public function fail_fast_cancelled_jobs_appear_as_skipped_in_json(): void
    {
        $this->configurationFileBuilder
            ->setV3Flows(['qa' => ['jobs' => ['fail_job', 'never_job', 'also_never_job']]])
            ->setV3Jobs([
                'fail_job'        => ['type' => 'custom', 'script' => 'exit 1'],
                'never_job'       => ['type' => 'custom', 'script' => 'echo never'],
                'also_never_job'  => ['type' => 'custom', 'script' => 'echo also'],
            ]);
        file_put_contents($this->configPath, $this->configurationFileBuilder->buildV3Php());

        passthru("$this->alfil flow qa --fail-fast --format=json --config=$this->configPath 2>/dev/null", $exitCode);

        $decoded = json_decode($this->getActualOutput(), true);
        $this->assertIsArray($decoded);

        $names = array_column($decoded['jobs'], 'name');
        $this->assertSame(['fail_job', 'never_job', 'also_never_job'], $names, 'jobs[] must contain the full plan');

        $skipped = array_values(array_filter($decoded['jobs'], fn($j) => $j['skipped'] === true));
        $this->assertCount(2, $skipped);
        foreach ($skipped as $job) {
            $this->assertSame('skipped by fail-fast', $job['skipReason']);
        }

        $this->assertSame(2, $decoded['skipped']);
    }

    /** @test */
    public function junit_failure_pretty_prints_phpstan_compact_json_output(): void
    {
        $srcDir = self::TESTS_PATH . '/src';
        @mkdir($srcDir, 0777, true);
        $phpstanFile = $this->phpFileBuilder->buildWithErrors([\Tests\Utils\PhpFileBuilder::PHPSTAN]);
        file_put_contents("$srcDir/Bad.php", $phpstanFile);

        $junitPath = self::TESTS_PATH . '/qa.junit.xml';
        $codeclimatePath = self::TESTS_PATH . '/qa.cc.json';
        @unlink($junitPath);
        @unlink($codeclimatePath);

        $this->configurationFileBuilder
            ->setV3Flows(['qa' => ['jobs' => ['phpstan_src']]])
            ->setV3Jobs([
                'phpstan_src' => ['type' => 'phpstan', 'level' => 0, 'paths' => [$srcDir]],
            ]);
        file_put_contents($this->configPath, $this->configurationFileBuilder->buildV3Php());

        // structuredFormat must be active so phpstan emits JSON. Triggered via
        // --report-codeclimate (typical GitLab pipeline shape: JUnit + CC
        // generated together).
        shell_exec(
            "$this->alfil flow qa --format=junit --output=$junitPath"
            . " --report-codeclimate=$codeclimatePath --config=$this->configPath 2>/dev/null"
        );

        $this->assertFileExists($junitPath);
        $dom = new \DOMDocument();
        $this->assertTrue($dom->load($junitPath), 'junit output must be valid XML');

        $failures = $dom->getElementsByTagName('failure');
        $this->assertGreaterThan(0, $failures->length, 'phpstan errors must produce a <failure> element');

        $failureText = $failures->item(0)->textContent;
        $bodyNewlines = substr_count(trim($failureText), "\n");
        $this->assertGreaterThan(
            5,
            $bodyNewlines,
            'phpstan JSON inside <failure> must be pretty-printed (>5 newlines); got ' . $bodyNewlines
        );

        $jsonEnd = strrpos($failureText, '}');
        $jsonOnly = substr($failureText, 0, $jsonEnd + 1);
        $decoded = json_decode(trim($jsonOnly), true);
        $this->assertIsArray($decoded);
        $this->assertArrayHasKey('files', $decoded);

        @unlink($junitPath);
        @unlink($codeclimatePath);
    }


    /**
     * 4.0 — the SARIF driver is named `alfil`: GitHub Code Scanning keys its
     * alerts by tool name, so the rename closes and reopens them once. A clean
     * run is the one run the binary itself signs (a tool with issues gets a
     * run of its own, named after the tool).
     *
     * @test
     */
    public function sarif_names_alfil_as_the_driver_of_a_clean_run(): void
    {
        $this->configurationFileBuilder
            ->setV3Flows(['qa' => ['jobs' => ['ok_job']]])
            ->setV3Jobs(['ok_job' => ['type' => 'custom', 'script' => 'true']]);
        file_put_contents($this->configPath, $this->configurationFileBuilder->buildV3Php());

        passthru("$this->alfil flow qa --format=sarif --config=$this->configPath 2>/dev/null", $exitCode);

        $decoded = json_decode($this->getActualOutput(), true);
        $this->assertSame(0, $exitCode);
        $this->assertSame(['alfil'], array_column(array_column(array_column($decoded['runs'], 'tool'), 'driver'), 'name'));
    }

    /**
     * A linter shows the line that fails, and in many old projects it is in
     * latin-1. One byte left the whole run without its report, and the agent
     * blocked with no reason.
     *
     * @test
     */
    public function phar_reports_the_run_when_a_tool_prints_bytes_that_are_not_utf8(): void
    {
        $this->configurationFileBuilder
            ->setV3Flows(['qa' => ['jobs' => ['latin1', 'other']]])
            ->setV3Jobs([
                'latin1' => ['type' => 'custom', 'script' => "printf 'Espa\\361a'; exit 1"],
                'other'  => ['type' => 'custom', 'script' => 'echo boom; exit 1'],
            ]);
        file_put_contents($this->configPath, $this->configurationFileBuilder->buildV3Php());
        $junit = self::TESTS_PATH . '/junit.xml';

        $json = (string) shell_exec("$this->alfil flow qa --format=json --report-junit=$junit --config=$this->configPath 2>/dev/null");
        $agent = (string) shell_exec("$this->alfil flow qa --format=agent-hook --config=$this->configPath 2>/dev/null");

        $said = ["Espa\u{FFFD}a", 'boom'];
        $this->assertSame($said, array_map('trim', array_column(json_decode($json, true)['jobs'] ?? [], 'output')), $json);
        $xml = @simplexml_load_string((string) file_get_contents($junit));
        $this->assertNotFalse($xml, 'The JUnit report cannot be read');
        $this->assertSame($said, array_map('trim', array_map('strval', $xml->xpath('//failure'))));
        $this->assertSame("## latin1\n$said[0]\n\n## other\n$said[1]", json_decode($agent, true)['reason'], $agent);
    }
}
