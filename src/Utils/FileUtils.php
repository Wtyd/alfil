<?php

namespace Wtyd\Alfil\Utils;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

class FileUtils implements FileUtilsInterface
{
    /** The prefix a tool may put in front of a path it reports as the project root. */
    private const ROOT_PATH = './';

    private bool $reviewWholeMerge = false;

    /** @var string[] */
    private array $mergedFilesLeftOut = [];

    /** @var array<string, ?string> main branch => commit; finding it may fetch from the remote */
    private array $branchBases = [];

    /** @var array<string, ?string> main branch => why its merge base was not found */
    private array $branchBaseFailures = [];

    /** @var array<string, ?string> main branch => why its branch diff failed */
    private array $branchDiffFailures = [];

    /**
     * @return array Files modified and staged since last commit.
     */
    public function getModifiedFiles(): array
    {
        $modifiedFiles = [];
        exec('git diff --cached --name-only --diff-filter=ACMR', $modifiedFiles);
        //git diff --cached --name-status

        return $this->withoutMergedAsIs($modifiedFiles, '--cached');
    }

    /**
     * @inheritDoc
     */
    public function setReviewWholeMerge(bool $wholeMerge): void
    {
        $this->reviewWholeMerge = $wholeMerge;
    }

    /**
     * @inheritDoc
     */
    public function getMergedFilesLeftOut(): array
    {
        return $this->mergedFilesLeftOut;
    }

    /**
     * @param string[] $files what differs from HEAD
     * @param string $scope see {@see MergeFilter::ownFiles()}
     * @return string[]
     */
    private function withoutMergedAsIs(array $files, string $scope): array
    {
        $own = $this->reviewWholeMerge ? null : (new MergeFilter())->ownFiles($files, $scope);
        if ($own === null) {
            return $files;
        }

        $leftOut = array_diff($files, $own);
        // Once per run: more than one list may leave the same files out.
        if ($leftOut !== [] && $this->mergedFilesLeftOut === []) {
            $this->emitNotice(
                'ℹ Merge in progress: ' . count($leftOut) . ' of ' . count($files) . ' changed files come as they are from the branch'
                . " being merged and are not reviewed ('merge-files' => 'all' reviews them)"
            );
        }
        $this->mergedFilesLeftOut = array_values(array_unique(array_merge($this->mergedFilesLeftOut, $leftOut)));
        return $own;
    }

    /** Seam for tests: production writes to STDERR. */
    protected function emitNotice(string $message): void
    {
        fwrite(STDERR, $message . PHP_EOL);
    }

    /**
     * Check if two files are the same file. The problem comes when the configuration file file is preceded by the string
     * ROOT_PATH.
     *
     * @param string $file1
     * @param string $file2
     * @return boolean
     */
    public function isSameFile(string $file1, string $file2): bool
    {
        $file1 = explode(self::ROOT_PATH, $file1);
        $file1 = count($file1) > 1 ? $file1[1] : $file1[0];

        $file2 = explode(self::ROOT_PATH, $file2);
        $file2 = count($file2) > 1 ? $file2[1] : $file2[0];

        return $file1 === $file2;
    }

    /**
     * Whether $file is a file on disk under $directory, at any depth. Both are
     * compared as names, so the cost does not depend on what the directory
     * holds: the caller passes canonical ones ({@see ExecutionContext}).
     *
     * A file that is not there (deleted) is in no directory, and neither is
     * what git lists without being a file (a submodule, a link to a directory).
     * The project root holds every file named relative to it.
     *
     * @param string $directory
     * @param string $file
     * @return boolean
     */
    public function directoryContainsFile(string $directory, string $file): bool
    {
        if (!is_file($file)) {
            return false;
        }

        $directory = rtrim($this->withoutRootPrefix($directory), '/');
        if ($directory === '' || $directory === '.') {
            return preg_match('~^(/|[A-Za-z]:)~', $file) === 0;
        }

        // The trailing slash keeps `src` away from its sibling `src2/`.
        return strpos($this->withoutRootPrefix($file), $directory . '/') === 0;
    }

    private function withoutRootPrefix(string $path): string
    {
        return strpos($path, self::ROOT_PATH) === 0 ? substr($path, strlen(self::ROOT_PATH)) : $path;
    }

    public function getCurrentBranch(): string
    {
        $output = [];
        $silent = Platform::stderrRedirect();
        exec("git rev-parse --abbrev-ref HEAD $silent", $output);
        return $output[0] ?? '';
    }

    /**
     * @inheritDoc
     */
    public function getBranchBase(string $mainBranch): ?string
    {
        if (!array_key_exists($mainBranch, $this->branchBases)) {
            $finder = new MergeBaseFinder();
            $this->branchBases[$mainBranch] = $finder->find($mainBranch);
            $this->branchBaseFailures[$mainBranch] = $finder->getFailure();
        }
        return $this->branchBases[$mainBranch];
    }

    /**
     * @inheritDoc
     */
    public function getBranchDiffFiles(string $mainBranch): ?array
    {
        $this->branchDiffFailures[$mainBranch] = null;
        $baseCommit = $this->getBranchBase($mainBranch);
        if ($baseCommit === null) {
            $reason = $this->branchBaseFailures[$mainBranch] ?? null;
            $this->branchDiffFailures[$mainBranch] = "no common ancestor with origin/$mainBranch"
                . ($reason !== null ? " ($reason)" : '');
            return null;
        }

        // Use the platform-portable null device so stderr is silenced on
        // Windows too — `2>/dev/null` is bash-only and on cmd.exe it tries
        // to create a literal `dev\null` file relative to the cwd, which
        // either fails or pollutes the working tree.
        $silent = Platform::stderrRedirect();

        $diffFiles = [];
        $returnCode = 0;
        exec("git diff --name-only --diff-filter=ACMR {$baseCommit}...HEAD $silent", $diffFiles, $returnCode);

        if ($returnCode !== 0) {
            $this->branchDiffFailures[$mainBranch] = "git diff against the common ancestor with origin/$mainBranch failed";
            return null;
        }

        // Union with staged files (dedup)
        $stagedFiles = $this->getModifiedFiles();
        return array_values(array_unique(array_merge($diffFiles, $stagedFiles)));
    }

    /**
     * @inheritDoc
     */
    public function getBranchDiffFailure(string $mainBranch): ?string
    {
        return $this->branchDiffFailures[$mainBranch] ?? null;
    }

    /**
     * FEAT-13: unified working-tree set.
     * Returns the union of:
     *   - tracked files with A/C/M/R differences vs HEAD (staged or unstaged),
     *   - untracked files that are not gitignored.
     * Deleted entries (D) are excluded by --diff-filter=ACMR so the returned
     * paths always exist on disk. Renamed entries surface as the destination.
     *
     * Returns null when the cwd is not a git repository or HEAD does not
     * resolve (fresh init without a commit, etc.). Callers treat null as
     * "set empty" via {@see ExecutionContext::isEffectiveSetEmpty()}.
     *
     * @return string[]|null
     */
    public function getWorktreeDiffFiles(): ?array
    {
        $silent = Platform::stderrRedirect();

        // First gate: we must be inside a git work tree.
        $isInsideWorkTree = [];
        $returnCode = 0;
        exec("git rev-parse --is-inside-work-tree $silent", $isInsideWorkTree, $returnCode);
        if ($returnCode !== 0 || ($isInsideWorkTree[0] ?? '') !== 'true') {
            return null;
        }

        // Second gate: HEAD must resolve so `git diff HEAD` has a baseline.
        $headRev = [];
        exec("git rev-parse --verify HEAD $silent", $headRev, $returnCode);
        if ($returnCode !== 0) {
            return null;
        }

        // Tracked: union of staged+unstaged vs HEAD, excluding D.
        $tracked = [];
        exec("git diff --name-only --diff-filter=ACMR HEAD $silent", $tracked, $returnCode);
        if ($returnCode !== 0) {
            return null;
        }

        $tracked = $this->withoutMergedAsIs($tracked, '');

        // Untracked, respecting .gitignore.
        $untracked = [];
        exec("git ls-files --others --exclude-standard $silent", $untracked, $returnCode);
        if ($returnCode !== 0) {
            return null;
        }

        return array_values(array_unique(array_merge($tracked, $untracked)));
    }

    /**
     * @inheritDoc
     */
    public function detectMainBranch(): ?string
    {
        // 1. CI environment variables
        $ciVars = [
            'GITHUB_BASE_REF',
            'CI_MERGE_REQUEST_TARGET_BRANCH_NAME',
            'BITBUCKET_PR_DESTINATION_BRANCH',
        ];

        foreach ($ciVars as $var) {
            $value = getenv($var);
            if ($value !== false && $value !== '') {
                return $value;
            }
        }

        // 2. git symbolic-ref (local, no network)
        $silent = Platform::stderrRedirect();
        $output = [];
        exec("git symbolic-ref refs/remotes/origin/HEAD $silent", $output);
        if (!empty($output[0])) {
            // Output is like "refs/remotes/origin/master"
            $parts = explode('/', $output[0]);
            return end($parts);
        }

        // 3. Try common branch names
        foreach (['master', 'main'] as $candidate) {
            $refs = [];
            $returnCode = 0;
            exec("git show-ref --verify refs/heads/$candidate $silent", $refs, $returnCode);
            if ($returnCode === 0) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * @inheritDoc
     */
    public function expandDirectory(string $directory, array $extensions): array
    {
        if (!is_dir($directory)) {
            return [];
        }

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS)
        );

        $hasFilter = !empty($extensions);
        $extSet = array_flip(array_map('strtolower', $extensions));

        $files = [];
        /** @var SplFileInfo $entry */
        foreach ($iterator as $entry) {
            if (!$entry->isFile()) {
                continue;
            }
            if ($hasFilter && !isset($extSet[strtolower($entry->getExtension())])) {
                continue;
            }
            $files[] = str_replace('\\', '/', $entry->getPathname());
        }

        sort($files);

        return $files;
    }
}
