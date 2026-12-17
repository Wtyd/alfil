<?php

declare(strict_types=1);

namespace Tests\Utils\Traits;

/**
 * A project in the middle of a merge, ready to be committed: `theirs.php`
 * comes as it is from the other branch and `conflict.php` had a conflict,
 * resolved with the version of the other branch. The only job prints the files
 * it receives.
 */
trait MergeInProgressTrait
{
    use GitSandboxTrait;

    protected function mergeInProgress(string $mergeFiles = ''): void
    {
        $this->setUpGitSandbox();
        $options = $mergeFiles === '' ? [] : ['options' => ['merge-files' => $mergeFiles]];
        mkdir('src');
        file_put_contents('alfil.php', "<?php\nreturn " . var_export([
            'hooks' => [
                'pre-commit' => [['flow' => 'qa', 'execution' => 'fast', 'only-files' => ['src/conflict.php']]],
                'pre-push'   => [['flow' => 'qa', 'execution' => 'fast', 'only-files' => ['src/theirs.php']]],
            ],
            'flows' => $options + ['qa' => ['jobs' => ['seen']]],
            'jobs'  => ['seen' => ['type' => 'custom', 'executable-path' => 'echo files:', 'paths' => ['src'], 'accelerable' => true]],
        ], true) . ";\n");
        $this->commitVersion('base', ['conflict']);
        exec('git branch -M main && git switch --quiet -c theirs');
        $this->commitVersion('theirs', ['conflict', 'theirs']);
        exec('git switch --quiet main');
        $this->commitVersion('ours', ['conflict']);
        exec('git merge --quiet theirs 2>&1; git checkout --quiet --theirs src/conflict.php && git add .');
    }

    /** @param string[] $files */
    private function commitVersion(string $content, array $files): void
    {
        foreach ($files as $file) {
            file_put_contents("src/$file.php", "<?php // $content\n");
        }
        exec("git add . && git commit --quiet -m $content");
    }
}
