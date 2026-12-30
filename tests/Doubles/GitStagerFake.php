<?php

declare(strict_types=1);

namespace Tests\Doubles;

use Wtyd\Alfil\Utils\GitStagerInterface;

class GitStagerFake implements GitStagerInterface
{
    private int $timesCalled = 0;

    private int $snapshotsTaken = 0;

    /** @var array<string, string> */
    private array $stagedFiles = [];

    /** @var array<int, array<string, string>> */
    private array $snapshotsReceived = [];

    /**
     * @param array<string, string> $stagedFiles what snapshotStagedFiles() reports
     */
    public function setStagedFiles(array $stagedFiles): void
    {
        $this->stagedFiles = $stagedFiles;
    }

    /**
     * @return array<string, string>
     */
    public function snapshotStagedFiles(): array
    {
        $this->snapshotsTaken++;

        return $this->stagedFiles;
    }

    /**
     * Does not execute git commands. Records the call: "the executor
     * re-staged" is what the assertions check.
     *
     * @param array<string, string> $snapshot
     * @return void
     */
    public function stageModifiedSince(array $snapshot): void
    {
        $this->timesCalled++;
        $this->snapshotsReceived[] = $snapshot;
    }

    /**
     * @return array<int, array<string, string>> the snapshot of each call to stageModifiedSince()
     */
    public function getSnapshotsReceived(): array
    {
        return $this->snapshotsReceived;
    }

    public function getSnapshotsTaken(): int
    {
        return $this->snapshotsTaken;
    }

    /**
     * @return int
     */
    public function getTimesCalled(): int
    {
        return $this->timesCalled;
    }

    /**
     * @return bool
     */
    public function wasCalled(): bool
    {
        return $this->timesCalled > 0;
    }
}
