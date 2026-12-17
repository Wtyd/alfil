<?php

declare(strict_types=1);

namespace Tests\Utils\Traits;

/**
 * A repository with a branch that leaves `main` one commit behind and a change
 * of every kind, whose job writes down the variables it receives.
 */
trait ExecutionModeEnvironmentTrait
{
    use GitSandboxTrait;

    private string $base = '';

    protected function repositoryWithChanges(): void
    {
        $this->setUpGitSandbox();
        file_put_contents('alfil.php', "<?php\nreturn " . var_export([
            'hooks' => ['pre-commit' => ['env'], 'pre-push' => [['job' => 'env', 'execution' => 'fast-branch']]],
            'flows' => [
                'options'      => ['main-branch' => 'main'],
                'qa'           => ['jobs' => ['env']],
                'orphan'       => ['jobs' => ['env'], 'execution' => 'fast-branch'],
                'both'         => ['jobs' => ['env', 'other'], 'options' => ['processes' => 2]],
            ],
            'jobs'  => [
                'env'   => ['type' => 'custom', 'script' => 'echo "${ALFIL_EXECUTION_MODE-none} ${ALFIL_DIFF_BASE-none}" > env.txt'],
                'other' => ['type' => 'custom', 'script' => 'true'],
            ],
        ], true) . ";\n");
        exec('git branch -M main && git add . && git commit --quiet -m main');
        $this->base = trim((string) shell_exec('git rev-parse HEAD'));
        exec('git switch --quiet -c feature && echo 1 > branch.php && git add . && git commit --quiet -m feature');
        exec('echo 1 > staged.php && git add staged.php');
    }

    /** What the job saw: mode and base. */
    protected function seen(): string
    {
        return trim((string) @file_get_contents('env.txt'));
    }
}
