<?php

namespace Tests\Doubles;

use Wtyd\Alfil\Utils\FileUtils;

class FileUtilsFake extends FileUtils
{
    protected array $modifiedFiles = [];

    protected string $currentBranch = 'main';

    protected array $filesThatShouldBeFoundInDirectories = [];

    public function getModifiedFiles(): array
    {
        return $this->modifiedFiles;
    }

    public function setModifiedfiles(array $modifiedFiles): void
    {
        $this->modifiedFiles = $modifiedFiles;
    }

    public function setFilesThatShouldBeFoundInDirectories(array $filesThatShouldBeFoundInDirectories): void
    {
        $this->filesThatShouldBeFoundInDirectories = $filesThatShouldBeFoundInDirectories;
    }

    public function directoryContainsFile(string $directory, string $file): bool
    {
        if (in_array($file, $this->filesThatShouldBeFoundInDirectories)) {
            return true;
        }
        return false;
    }

    public function getCurrentBranch(): string
    {
        return $this->currentBranch;
    }

    public function setCurrentBranch(string $branch): void
    {
        $this->currentBranch = $branch;
    }

    /** @var string[]|null */
    protected ?array $branchDiffFiles = null;

    protected ?string $detectedMainBranch = null;

    public function setBranchDiffFiles(?array $files): void
    {
        $this->branchDiffFiles = $files;
    }

    public function getBranchBase(string $mainBranch): ?string
    {
        return $this->branchDiffFiles === null ? null : "base-of-$mainBranch";
    }

    /** @var string[] main branches a diff was asked for */
    public array $diffedAgainst = [];

    public function getBranchDiffFiles(string $mainBranch): ?array
    {
        $this->diffedAgainst[] = $mainBranch;
        return $this->branchDiffFiles;
    }

    protected ?string $branchDiffFailure = null;

    /** The reason given when the branch diff is null; without one, a plain "no common ancestor". */
    public function setBranchDiffFailure(?string $reason): void
    {
        $this->branchDiffFailure = $reason;
    }

    public function getBranchDiffFailure(string $mainBranch): ?string
    {
        if ($this->branchDiffFiles !== null) {
            return null;
        }

        return $this->branchDiffFailure ?? "no common ancestor with origin/$mainBranch";
    }

    public function setDetectedMainBranch(?string $branch): void
    {
        $this->detectedMainBranch = $branch;
    }

    public function detectMainBranch(): ?string
    {
        return $this->detectedMainBranch;
    }

    /** @var string[] */
    protected array $mergedFilesLeftOut = [];

    /**
     * What a merge in progress brings as it is: the lists come without it.
     *
     * @param string[] $files
     */
    public function setMergedFilesLeftOut(array $files): void
    {
        $this->mergedFilesLeftOut = $files;
    }

    public function getMergedFilesLeftOut(): array
    {
        return $this->mergedFilesLeftOut;
    }

    /** @var string[]|null  null=fallback (signal "not a git repo"), array=set */
    protected ?array $worktreeDiffFiles = null;

    public function setWorktreeDiffFiles(?array $files): void
    {
        $this->worktreeDiffFiles = $files;
    }

    public function getWorktreeDiffFiles(): ?array
    {
        return $this->worktreeDiffFiles;
    }

    /** @var array<string, string[]> */
    protected array $directoryExpansions = [];

    /**
     * @param string[] $files
     */
    public function setDirectoryExpansion(string $directory, array $files): void
    {
        $this->directoryExpansions[$directory] = $files;
    }

    /**
     * @inheritDoc
     */
    public function expandDirectory(string $directory, array $extensions): array
    {
        $files = $this->directoryExpansions[$directory] ?? [];

        if (empty($extensions)) {
            return $files;
        }

        $extSet = array_flip(array_map('strtolower', $extensions));

        return array_values(array_filter($files, static function (string $file) use ($extSet): bool {
            $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
            return $ext !== '' && isset($extSet[$ext]);
        }));
    }
}
