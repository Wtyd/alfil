<?php

declare(strict_types=1);

namespace Tests\System\Docs;

use Illuminate\Contracts\Console\Kernel;
use Tests\Doubles\FileUtilsFake;
use Tests\Utils\TestCase\SystemTestCase;
use Tests\Utils\Traits\DocExampleTrait;
use Wtyd\Alfil\App\Commands\HookRunCommand;
use Wtyd\Alfil\Hooks\HookRunner;
use Wtyd\Alfil\Utils\FileUtilsInterface;

/**
 * The fragments of configuration of the pages about hooks do what the page
 * says of them. The examples that need the binary, a shell and git are in
 * tests/System/Release/DocExamplesReleaseTest.php.
 *
 * Factor table: tests/System/Docs/factors-hook-examples.md
 */
class HookExamplesTest extends SystemTestCase
{
    use DocExampleTrait;

    private const FLOWS = ['qa', 'lint', 'test', 'heavy', 'ci', 'fullAnalysis', 'full', 'php-qa', 'deploy'];
    private const JOBS = ['audit', 'phpcs', 'eslint'];

    private string $configPath;

    private string $log;

    private FileUtilsFake $fileUtils;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configPath = getcwd() . '/' . self::TESTS_PATH . '/alfil.php';
        $this->log = getcwd() . '/' . self::TESTS_PATH . '/ran.log';
        $this->fileUtils = new FileUtilsFake();
        $this->app->instance(FileUtilsInterface::class, $this->fileUtils);
        // The command and its runner, a singleton, have had the real git since the application started.
        $this->app->forgetInstance(HookRunner::class);
        $this->app->make(Kernel::class)->registerCommand($this->app->make(HookRunCommand::class));
    }

    /**
     * @test
     * @dataProvider situations
     */
    public function the_refs_of_an_example_run_when_the_page_says(
        string $page,
        string $after,
        string $event,
        string $branch,
        string $staged,
        string $expected
    ): void {
        $this->configure($this->docExample($page, $after), 'echo %s >> ' . $this->log);
        $this->fileUtils->setCurrentBranch($branch);
        $this->fileUtils->setModifiedfiles([$staged]);

        [$exitCode, $output] = $this->alfil('hook:run', ['event' => $event]);

        $this->assertSame([0, $expected], [$exitCode, $this->ran()], $output);
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string, 3: string, 4: string, 5: string}>
     */
    public function situations(): array
    {
        $examples = [
            // page => text before the example => event, branch, staged file, what runs
            'configuration/hooks.md' => [
                '## Basic syntax' => [
                    ['pre-commit', 'main', 'src/User.php', 'qa'],
                    ['pre-push', 'main', 'src/User.php', 'lint test'],
                ],
                '## Conditional execution' => [
                    ['pre-commit', 'main', 'src/User.php', 'qa heavy ci audit phpcs'],
                    ['pre-commit', 'main', 'README.md', 'qa heavy ci'],
                    ['pre-commit', 'main', 'src/Generated/Api.php', 'qa heavy ci audit'],
                    ['pre-commit', 'develop', 'README.md', 'qa heavy ci'],
                    ['pre-commit', 'other', 'index.php', 'qa ci audit'],
                    ['pre-commit', 'other', 'src/Models/User.php', 'qa ci audit'],
                    ['pre-commit', 'GH-12', 'src/User.php', 'qa audit phpcs'],
                    ['pre-commit', 'temp/try', 'README.md', 'qa'],
                    ['pre-push', 'release/2.0', 'src/User.php', 'fullAnalysis'],
                    ['pre-push', 'main', 'src/User.php', ''],
                ],
                '### Combining conditions' => [
                    ['pre-commit', 'release/1.0', 'src/User.php', 'deploy ci deploy'],
                    ['pre-commit', 'release/1.0', 'README.md', 'ci deploy'],
                    ['pre-commit', 'release/beta-1', 'src/User.php', 'deploy ci'],
                    ['pre-commit', 'main', 'src/User.php', 'ci'],
                    ['pre-commit', 'main', 'src/Generated/Api.php', ''],
                    ['pre-commit', 'GH-1', 'src/User.php', ''],
                ],
            ],
            'how-to/conditional-hooks.md' => [
                '## Run only on specific branches' => [
                    ['pre-push', 'main', 'src/User.php', 'full'],
                    ['pre-push', 'develop', 'src/User.php', 'full'],
                    ['pre-push', 'other', 'src/User.php', ''],
                ],
                '## Skip on feature branches' => [
                    ['pre-commit', 'main', 'src/User.php', 'qa heavy'],
                    ['pre-commit', 'GH-9', 'src/User.php', 'qa'],
                    ['pre-commit', 'temp/try', 'src/User.php', 'qa'],
                ],
                '## Run only when PHP files are staged' => [
                    ['pre-commit', 'main', 'src/User.php', 'php-qa'],
                    ['pre-commit', 'main', 'resources/js/ui/app.js', 'eslint'],
                    ['pre-commit', 'main', 'README.md', ''],
                ],
                '## Combine conditions' => [
                    ['pre-commit', 'release/1.0', 'src/User.php', 'deploy'],
                    ['pre-commit', 'release/1.0', 'README.md', ''],
                    ['pre-commit', 'main', 'src/User.php', ''],
                ],
                '## Exclude prevails over include' => [
                    ['pre-commit', 'release/1.0', 'src/User.php', 'deploy phpcs'],
                    ['pre-commit', 'release/beta-1', 'src/User.php', 'phpcs'],
                    ['pre-commit', 'release/beta-1', 'src/Generated/Api.php', ''],
                ],
            ],
        ];

        $rows = [];
        foreach ($examples as $page => $situations) {
            foreach ($situations as $after => $cases) {
                foreach ($cases as [$event, $branch, $staged, $expected]) {
                    $rows["$page, $after: $event, $branch, $staged"] = [$page, $after, $event, $branch, $staged, $expected];
                }
            }
        }

        return $rows;
    }

    /**
     * @test
     * @dataProvider executions
     */
    public function a_ref_runs_in_the_execution_mode_of_the_example(string $event, string $expected): void
    {
        $this->configure(
            $this->docExample('configuration/hooks.md', '## Hook ref execution mode'),
            'echo %s "$ALFIL_EXECUTION_MODE" >> ' . $this->log
        );
        $this->fileUtils->setModifiedfiles(['src/User.php']);
        $this->fileUtils->setDetectedMainBranch('main');
        $this->fileUtils->setBranchDiffFiles(['src/User.php']);

        [$exitCode, $output] = $this->alfil('hook:run', ['event' => $event]);

        $this->assertSame([0, $expected], [$exitCode, $this->ran()], $output);
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public function executions(): array
    {
        return [
            'configuration/hooks.md, ## Hook ref execution mode: pre-commit' => ['pre-commit', 'qa fast'],
            'configuration/hooks.md, ## Hook ref execution mode: pre-push'   => ['pre-push', 'qa fast-branch'],
        ];
    }

    /**
     * @test
     * @dataProvider messages
     */
    public function the_rules_of_an_example_judge_a_message_as_the_page_says(
        string $after,
        string $message,
        int $verdict,
        string $says
    ): void {
        $example = $this->docExample('tools/commit-msg.md', $after);
        // The whole file or, without the `return`, the entry of the job.
        strpos($example, 'return [') === 0
            ? $this->configurationFileBuilder->setBody($example)
            : $this->configurationFileBuilder->withoutDefaults()->setV3Jobs($this->docFragment($example));
        $this->configurationFileBuilder->setName('alfil.php')->buildInFileSystem();

        [$exitCode, $output] = $this->alfil('job', ['name' => 'commit-format', '--message' => $message]);

        $this->assertSame($verdict, $exitCode, $output);
        $this->assertStringContainsString($says, $output);
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: int, 3: string}>
     */
    public function messages(): array
    {
        $passes = 'commit-format - OK';
        $examples = [
            // text before the example => which message, the message, exit code, what is said of it
            '## Quick start (preset)' => [
                'the message of the page' => ['feat(api): add user endpoint', 0, $passes],
                'the one it rejects'      => ['Add stuff.', 1, "failed rule 'pattern'"],
            ],
            '### Preset + override' => [
                '120 characters'       => ['feat: ' . str_repeat('a', 114), 0, $passes],
                '121 characters'       => ['feat: ' . str_repeat('a', 115), 1, "failed rule 'max-length'"],
                'a capital letter'     => ['feat(api): Add Endpoint', 0, $passes],
                'the pattern it keeps' => ['add user endpoint', 1, "failed rule 'pattern'"],
            ],
            '### Rules only' => [
                'the message of the page' => ['feat (backend) PROJ-42 add user endpoint', 0, $passes],
                'Conventional Commits'    => ['feat(api): add user endpoint', 1, 'Format: tipo (team) ID-Task title.'],
                '15 characters'           => ['fix (a) B-1 abc', 0, $passes],
                '14 characters'           => ['fix (a) B-1 ab', 1, "failed rule 'min-length'"],
                'a merge'                 => ["Merge branch 'side'", 0, 'merge or fixup commit'],
            ],
        ];

        $rows = [];
        foreach ($examples as $after => $messages) {
            foreach ($messages as $which => $row) {
                $rows["tools/commit-msg.md, $after: $which"] = array_merge([$after], $row);
            }
        }

        return $rows;
    }

    /**
     * An example is a `hooks` section or, without it, the refs of one event.
     * The flows and jobs it names do nothing but `$script`, with their name.
     */
    private function configure(string $example, string $script): void
    {
        $fragment = $this->docFragment($example);
        $this->configurationFileBuilder->withoutDefaults()->setV3Hooks($fragment['hooks'] ?? ['pre-commit' => $fragment]);
        foreach (self::FLOWS as $flow) {
            $this->configurationFileBuilder
                ->addV3Flow($flow, ["job of $flow"])
                ->addV3Job("job of $flow", 'custom', ['script' => sprintf($script, $flow)]);
        }
        foreach (self::JOBS as $job) {
            $this->configurationFileBuilder->addV3Job($job, 'custom', ['script' => sprintf($script, $job)]);
        }

        $this->configurationFileBuilder->setName('alfil.php')->buildInFileSystem();
    }

    /**
     * @param array<string, string> $arguments
     * @return array{0: int, 1: string} exit code and output
     */
    private function alfil(string $command, array $arguments): array
    {
        ob_start();
        $exitCode = $this->artisan($command, $arguments + ['--config' => $this->configPath])->run();

        return [$exitCode, (string) ob_get_clean()];
    }

    /** What ran, in order. */
    private function ran(): string
    {
        return is_file($this->log) ? str_replace("\n", ' ', trim((string) file_get_contents($this->log))) : '';
    }
}
