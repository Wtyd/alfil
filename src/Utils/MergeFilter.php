<?php

declare(strict_types=1);

namespace Wtyd\Alfil\Utils;

/**
 * Tells, while a merge is being committed, what the merge itself changes from
 * what comes as it is from the branch being merged and was reviewed there.
 *
 * A file is the merge's own when it differs from every parent (edited by hand,
 * or with changes of both sides in it), or when it had a conflict, whatever it
 * was resolved with. Git keeps the list of conflicts already resolved in the
 * index (`--resolve-undo`), also for `git commit -a`.
 */
class MergeFilter
{
    /**
     * @param string[] $files what differs from HEAD
     * @param string $scope `--cached` for the index, '' for the working tree
     * @return string[]|null the merge's own files; null when no merge is in progress
     */
    public function ownFiles(array $files, string $scope): ?array
    {
        $heads = $this->mergeHeads();
        if ($heads === []) {
            return null;
        }

        $own = $files;
        $touched = $files;
        foreach ($heads as $head) {
            $differing = $this->git("diff $scope --name-only --diff-filter=ACMR $head");
            $own = array_intersect($own, $differing);
            $touched = array_merge($touched, $differing);
        }

        // Only those that differ from a parent: that leaves out the deleted ones.
        $conflicts = array_intersect($this->conflicts(), $touched);

        return array_values(array_unique(array_merge($own, $conflicts)));
    }

    /**
     * The commits being merged, several in an octopus. `--git-path` finds the
     * file in a linked worktree too.
     *
     * @return string[]
     */
    private function mergeHeads(): array
    {
        $file = $this->git('rev-parse --git-path MERGE_HEAD')[0] ?? '';
        if ($file === '' || !is_file($file)) {
            return [];
        }
        preg_match_all('/^[0-9a-f]{40,64}$/m', (string) file_get_contents($file), $heads);
        return $heads[0];
    }

    /**
     * Files with a conflict, resolved or not.
     *
     * @return string[]
     */
    private function conflicts(): array
    {
        $entries = array_merge(
            $this->git('ls-files --full-name --unmerged'),
            $this->git('ls-files --full-name --resolve-undo')
        );
        return array_map(static function (string $entry): string {
            return substr((string) strstr($entry, "\t"), 1);
        }, $entries);
    }

    /** @return string[] */
    private function git(string $arguments): array
    {
        $output = [];
        exec("git $arguments " . Platform::stderrRedirect(), $output);
        return $output;
    }
}
