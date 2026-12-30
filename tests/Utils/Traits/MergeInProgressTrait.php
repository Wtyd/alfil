<?php

declare(strict_types=1);

namespace Tests\Utils\Traits;

use Tests\Utils\ConfigurationFileBuilder;

/**
 * A project in the middle of a merge, ready to be committed: `theirs.php`
 * comes as it is from the other branch and `conflict.php` had a conflict,
 * resolved with the version of the other branch. The job of `qa` prints the
 * files it receives; `all` has one more, that takes none.
 */
trait MergeInProgressTrait
{
    use GitSandboxTrait;

    /** @param bool $conflict without it, the merge brings every file as it is */
    protected function mergeInProgress(string $mergeFiles = '', bool $conflict = true): void
    {
        $this->setUpGitSandbox();
        // Declared, or `fast-branch` would take the one of the pull request in CI.
        $options = ['main-branch' => 'main'] + ($mergeFiles === '' ? [] : ['merge-files' => $mergeFiles]);
        mkdir('src');
        file_put_contents('alfil.php', (new ConfigurationFileBuilder(''))
            ->withoutDefaults()
            ->setV3Hooks([
                'pre-commit' => [['flow' => 'qa', 'execution' => 'fast', 'only-files' => ['src/conflict.php']]],
                'pre-push' => [['flow' => 'qa', 'execution' => 'fast', 'only-files' => ['src/theirs.php']]],
                'post-commit' => [['flow' => 'qa', 'execution' => 'fast', 'only-files' => ['src/conflict.txt']]],
            ])
            ->setV3Flows([
                'options' => $options,
                'qa' => ['jobs' => ['seen']],
                'all' => ['jobs' => ['seen', 'tests']],
            ])
            ->addV3Job('seen', 'custom', [
                'executable-path' => 'echo files:',
                'paths' => ['src'],
                'accelerable' => true,
            ])
            ->addV3Job('tests', 'custom', ['script' => 'echo tests'])
            ->buildPhp());
        $this->commitVersion('base', ['conflict']);
        exec('git branch -M main && git switch --quiet -c theirs');
        $this->commitVersion('theirs', $conflict ? ['conflict', 'theirs'] : ['theirs']);
        exec('git switch --quiet main');
        if (!$conflict) {
            exec('git merge --quiet --no-ff --no-commit theirs 2>&1');
            return;
        }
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
