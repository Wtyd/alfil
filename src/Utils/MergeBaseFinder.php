<?php

declare(strict_types=1);

namespace Wtyd\Alfil\Utils;

use Symfony\Component\Process\Exception\ExceptionInterface;
use Symfony\Component\Process\Process;

/**
 * Finds the commit where the current branch left the main one.
 *
 * A CI runner usually works on a shallow clone of one branch: `origin/<main>`
 * is not there and neither is the history that leads to the common commit. The
 * missing part is fetched in steps until it shows up, up to a depth and a time
 * limit. A clone that already has what it needs is never fetched, and whatever
 * goes wrong on the way (no remote, no network, no permission) is "not found",
 * never an error: the caller has a fallback for it.
 */
class MergeBaseFinder
{
    /** Commits each step adds to both branches; their sum is how far it looks. */
    private const STEPS = [50, 200, 1000];

    /** Seconds all the fetches may take together. */
    private const TIME_LIMIT = 60.0;

    /** Seconds for a command that does not leave the machine. */
    private const LOCAL_TIMEOUT = 30.0;

    private float $timeLimit;

    public function __construct(float $timeLimit = self::TIME_LIMIT)
    {
        $this->timeLimit = $timeLimit;
    }

    public function find(string $mainBranch): ?string
    {
        // The refspec is explicit because a clone of a single branch is not
        // configured to track any other: without it the fetch leaves no
        // `origin/<main>` behind.
        $refspec = "+refs/heads/$mainBranch:refs/remotes/origin/$mainBranch";

        return $this->mergeBase("origin/$mainBranch")
            ?? ($this->isShallow() ? $this->deepen($mainBranch, $refspec) : $this->fetchMissing($mainBranch, $refspec))
            ?? $this->mergeBase($mainBranch);
    }

    private function mergeBase(string $branch): ?string
    {
        $commit = trim((string) $this->git(['merge-base', $branch, 'HEAD'], self::LOCAL_TIMEOUT));

        return $commit === '' ? null : $commit;
    }

    /** A complete clone only lacks the main branch when it was made of another one. */
    private function fetchMissing(string $mainBranch, string $refspec): ?string
    {
        $branch = $this->git(['rev-parse', '--verify', '--quiet', "origin/$mainBranch"], self::LOCAL_TIMEOUT);
        if ($branch !== null || !$this->fetch([], [$refspec], microtime(true) + $this->timeLimit)) {
            return null;
        }

        return $this->mergeBase("origin/$mainBranch");
    }

    private function deepen(string $mainBranch, string $refspec): ?string
    {
        $deadline = microtime(true) + $this->timeLimit;

        foreach (self::STEPS as $step => $commits) {
            // The first step counts from the tips: what is asked for may not
            // be here yet, and `--deepen` only extends what is.
            $depth = [($step === 0 ? '--depth=' : '--deepen=') . $commits];

            $fetched = $this->fetch($depth, array_merge([$refspec], $this->oldestCommitsOfHead()), $deadline)
                // A server may refuse to be asked for a commit by its id.
                || $this->fetch($depth, [$refspec], $deadline);
            if (!$fetched) {
                return null;
            }

            $commit = $this->mergeBase("origin/$mainBranch");
            if ($commit !== null || !$this->isShallow()) {
                return $commit;
            }
        }

        return null;
    }

    private function isShallow(): bool
    {
        return trim((string) $this->git(['rev-parse', '--is-shallow-repository'], self::LOCAL_TIMEOUT)) === 'true';
    }

    /**
     * Where the history of HEAD is cut. Asking for these commits is what makes
     * the current branch grow too: git only deepens what leads to the commits
     * it is asked for, and HEAD itself may be a local commit the remote has
     * never seen.
     *
     * @return string[]
     */
    private function oldestCommitsOfHead(): array
    {
        $commits = trim((string) $this->git(['rev-list', '--max-parents=0', 'HEAD'], self::LOCAL_TIMEOUT));

        return $commits === '' ? [] : explode("\n", $commits);
    }

    /**
     * @param string[] $options
     * @param string[] $wanted
     */
    private function fetch(array $options, array $wanted, float $deadline): bool
    {
        $remaining = $deadline - microtime(true);
        if ($remaining <= 0) {
            return false;
        }

        $command = array_merge(['fetch', '--quiet', '--no-tags'], $options, ['origin'], $wanted);

        return $this->git($command, $remaining) !== null;
    }

    /**
     * @param string[] $arguments
     * @return string|null What it printed, or null when it failed or ran out of time.
     */
    private function git(array $arguments, float $timeout): ?string
    {
        try {
            // Without a terminal prompt, missing credentials are a failure
            // instead of a question nobody is there to answer.
            $process = new Process(array_merge(['git'], $arguments), null, ['GIT_TERMINAL_PROMPT' => '0']);
            $process->setTimeout($timeout);
            $process->run();
        } catch (ExceptionInterface $e) {
            return null;
        }

        return $process->isSuccessful() ? $process->getOutput() : null;
    }
}
