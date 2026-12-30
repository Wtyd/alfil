<?php

namespace Wtyd\Alfil\Utils;

interface FileUtilsInterface
{
    /**
     * @return array Files modified and staged since last commit. While a merge is in progress, only
     *               the ones the merge itself changes ({@see MergeFilter}), unless told otherwise.
     */
    public function getModifiedFiles(): array;

    /**
     * Whether getModifiedFiles() and getWorktreeDiffFiles() return, while a merge is in progress,
     * everything that comes from the branch being merged (`merge-files: all`). Default false.
     */
    public function setReviewWholeMerge(bool $wholeMerge): void;

    /**
     * What those two have left out because a merge in progress brings it as it is: it is not
     * reviewed, but it did change. Empty until one of them is called.
     *
     * @return string[]
     */
    public function getMergedFilesLeftOut(): array;

    /**
     * Check if two files are the same file. The problem comes when the configuration file file is preceded by the string
     * ROOT_PATH.
     *
     * @param string $file1
     * @param string $file2
     * @return boolean
     */
    public function isSameFile(string $file1, string $file2): bool;

    /**
     * If the $directory is root of work directory it is sure that the modified file is in $directory.
     *
     * @param string $directory
     * @param string $file
     * @return boolean
     */
    public function directoryContainsFile(string $directory, string $file): bool;

    /**
     * @return string Current git branch name, or empty string if not in a git repo.
     */
    public function getCurrentBranch(): string;

    /**
     * The commit where the current branch left the main one, which is what getBranchDiffFiles()
     * compares with.
     *
     * @return string|null Null if unable to compute (shallow clone, missing ref, etc.)
     */
    public function getBranchBase(string $mainBranch): ?string;

    /**
     * Get files that differ between the current branch and the main branch.
     * Includes staged files (union, deduplicated).
     *
     * @return string[]|null Null if unable to compute (shallow clone, missing ref, etc.)
     */
    public function getBranchDiffFiles(string $mainBranch): ?array;

    /**
     * Why getBranchDiffFiles() gave null, as a phrase that follows "fast-branch: "
     * (`no common ancestor with origin/main (could not fetch main from origin)`).
     * Null when it gave the files, or was not called.
     */
    public function getBranchDiffFailure(string $mainBranch): ?string;

    /**
     * FEAT-13: get the unified set of files in the dirty working tree.
     * Set = `git diff --diff-filter=ACMR HEAD` ∪ `git ls-files --others --exclude-standard`.
     * That is: tracked files with staged or unstaged changes (excluding Deleted) ∪
     * untracked files that are not gitignored.
     *
     * The filter ACMR guarantees that every returned path exists in the filesystem.
     *
     * @return string[]|null Null if unable to compute (not a git repo, fresh init without HEAD, etc.)
     */
    public function getWorktreeDiffFiles(): ?array;

    /**
     * Auto-detect the main branch name.
     * Checks CI env vars (GITHUB_BASE_REF, CI_MERGE_REQUEST_TARGET_BRANCH_NAME,
     * BITBUCKET_PR_DESTINATION_BRANCH), then git symbolic-ref, then tries master/main.
     *
     * @return string|null Null if unable to detect.
     */
    public function detectMainBranch(): ?string;

    /**
     * Recursively list files under $directory, keeping only those whose extension
     * (without the leading dot) is in $extensions. Returned paths are project-relative
     * and use forward slashes. Used by --files=<directory> expansion (REQ-013).
     *
     * @param string[] $extensions  E.g. ['php', 'phtml']. Empty array = no filter.
     * @return string[]
     */
    public function expandDirectory(string $directory, array $extensions): array;
}
