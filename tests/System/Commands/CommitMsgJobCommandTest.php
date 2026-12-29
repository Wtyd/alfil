<?php

declare(strict_types=1);

namespace Tests\System\Commands;

use Symfony\Component\Process\Process;
use Tests\Utils\TestCase\SystemTestCase;
use Wtyd\Alfil\Jobs\CommitMessage\MessageFileResolver;

/**
 * End-to-end coverage of the `commit-msg` job through `githooks job` (FEAT-16):
 * --message / --message-file, mutual exclusion, JSON envelope and conf:check,
 * plus ALFIL_COMMIT_MSG_FILE through `flow` (4.0). Uses --message (GUD-003)
 * so the tests never touch a real .git/COMMIT_EDITMSG.
 */
class CommitMsgJobCommandTest extends SystemTestCase
{
    private string $configPath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configPath = getcwd() . '/' . self::TESTS_PATH . '/githooks.php';
        $this->configurationFileBuilder
            ->enableV3Mode()
            ->addV3Job('commit-format', 'commit-msg', ['preset' => 'conventional-commits'])
            ->buildInFileSystem();
    }

    protected function tearDown(): void
    {
        putenv(MessageFileResolver::ENV_MESSAGE_FILE);
        parent::tearDown();
    }

    /** In a process of its own: what goes to the real STDERR ({@see EmitsStderr}) never reaches the test buffer. */
    private function jobInSubprocess(string ...$arguments): Process
    {
        $process = new Process(array_merge(
            [PHP_BINARY, getcwd() . '/alfil', 'job'],
            $arguments,
            ['--format=json', "--config=$this->configPath"]
        ));
        $process->run();

        return $process;
    }

    /** @test AC-001 */
    public function valid_message_passes(): void
    {
        $this->artisan('job', [
            'name'        => 'commit-format',
            '--message'   => 'feat(api): add user endpoint',
            '--format'    => 'json',
            '--config'    => $this->configPath,
        ])
            ->assertExitCode(0)
            ->containsStringInOutput('"success": true');
    }

    /** @test AC-002 */
    public function invalid_message_fails_on_pattern(): void
    {
        $this->artisan('job', [
            'name'      => 'commit-format',
            '--message' => 'Add stuff.',
            '--format'  => 'json',
            '--config'  => $this->configPath,
        ])
            ->assertExitCode(1)
            ->containsStringInOutput('"success": false');
    }

    /** @test */
    public function invalid_message_text_shows_human_block(): void
    {
        $this->artisan('job', [
            'name'      => 'commit-format',
            '--message' => 'Add stuff.',
            '--config'  => $this->configPath,
        ])
            ->assertExitCode(1)
            ->containsStringInOutput("subject failed rule 'pattern'")
            ->containsStringInOutput('feat(api): add user endpoint');
    }

    /** @test AC-015. Both messages are valid: only the guard can reject the run, and stdout is left empty. */
    public function message_and_message_file_are_mutually_exclusive(): void
    {
        $messageFile = getcwd() . '/' . self::TESTS_PATH . '/message.txt';
        file_put_contents($messageFile, "feat(core): wire commit-msg job\n");

        $process = $this->jobInSubprocess(
            'commit-format',
            '--message=feat(api): add user endpoint',
            "--message-file=$messageFile"
        );

        $this->assertSame(
            [1, '', '--message and --message-file are mutually exclusive.'],
            [$process->getExitCode(), $process->getOutput(), trim($process->getErrorOutput())]
        );
    }

    /** @test The flags mean nothing to any other job: it runs all the same, and the warning stays out of the JSON. */
    public function a_message_for_a_job_of_another_type_is_ignored_with_a_warning(): void
    {
        $marker = getcwd() . '/' . self::TESTS_PATH . '/lint-ran';
        $this->configurationFileBuilder->addV3Job('lint', 'custom', ['script' => "touch $marker"])->buildInFileSystem();

        $process = $this->jobInSubprocess('lint', '--message=Add stuff.');
        $payload = json_decode($process->getOutput(), true);

        $this->assertSame([0, true], [$process->getExitCode(), $payload['success'] ?? $process->getOutput()]);
        $this->assertFileExists($marker);
        $this->assertStringContainsString(
            "flag --message-file/--message ignored: target job 'lint' is not commit-msg.",
            $process->getErrorOutput()
        );
    }

    /** @test */
    public function message_file_source_is_validated(): void
    {
        $messageFile = tempnam(sys_get_temp_dir(), 'commitmsgsys-');
        file_put_contents($messageFile, "feat(core): wire commit-msg job\n");

        $this->artisan('job', [
            'name'           => 'commit-format',
            '--message-file' => $messageFile,
            '--format'       => 'json',
            '--config'       => $this->configPath,
        ])
            ->assertExitCode(0)
            ->containsStringInOutput('"success": true');

        unlink($messageFile);
    }

    /** @test AC-003 */
    public function merge_commit_is_skipped(): void
    {
        $this->artisan('job', [
            'name'      => 'commit-format',
            '--message' => "Merge branch 'feature/foo'",
            '--format'  => 'json',
            '--config'  => $this->configPath,
        ])
            ->assertExitCode(0)
            ->containsStringInOutput('"skipped": true');
    }

    /**
     * @test
     *
     * 4.0: inside `flow` there is no hook argument and no --message-file, so
     * ALFIL_COMMIT_MSG_FILE is the only way to hand the job its file. The run
     * starts from the repository root, where .git/COMMIT_EDITMSG may well exist
     * and be valid, so the env file carries an invalid subject: only a job that
     * read the variable can echo that subject back.
     */
    public function flow_reads_the_message_file_from_the_environment(): void
    {
        $this->configurationFileBuilder->addV3Flow('commit-checks', ['commit-format'])->buildInFileSystem();
        $messageFile = tempnam(sys_get_temp_dir(), 'commitmsgsys-');
        file_put_contents($messageFile, "Add stuff.\n");
        putenv(MessageFileResolver::ENV_MESSAGE_FILE . "=$messageFile");

        $this->artisan("flow commit-checks --config=$this->configPath")
            ->assertExitCode(1)
            ->containsStringInOutput('Subject:   Add stuff.');

        unlink($messageFile);
    }

    /** @test A job with a complaint in its row would not change the exit code. */
    public function conf_check_accepts_commit_msg_job(): void
    {
        $this->artisan('conf:check', ['--config' => $this->configPath])
            ->assertExitCode(0)
            ->containsStringInOutput('| commit-format |         | ✔      |');
    }
}
