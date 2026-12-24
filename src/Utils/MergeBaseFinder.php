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

    private const NO_SHARED_HISTORY = 'the branches share no history';

    private float $timeLimit;

    /** Why the last find() found nothing; null when it found the commit. */
    private ?string $failure = null;

    public function __construct(float $timeLimit = self::TIME_LIMIT)
    {
        $this->timeLimit = $timeLimit;
    }

    public function find(string $mainBranch): ?string
    {
        $this->failure = null;

        // The refspec is explicit because a clone of a single branch is not
        // configured to track any other: without it the fetch leaves no
        // `origin/<main>` behind.
        $refspec = "+refs/heads/$mainBranch:refs/remotes/origin/$mainBranch";

        $commit = $this->mergeBase("origin/$mainBranch")
            ?? ($this->isShallow() ? $this->deepen($mainBranch, $refspec) : $this->fetchMissing($mainBranch, $refspec))
            ?? $this->mergeBase($mainBranch);

        $this->failure = $commit === null ? $this->failure ?? self::NO_SHARED_HISTORY : null;

        return $commit;
    }

    /**
     * Why the last find() gave null, to be read after "no common ancestor with
     * origin/<main>": it is not within reach, the fetch failed or ran out of
     * time, or the histories share nothing. Null when it found the commit.
     */
    public function getFailure(): ?string
    {
        return $this->failure;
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
        if ($branch !== null || !$this->fetch([], [$refspec], microtime(true) + $this->timeLimit, $mainBranch)) {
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

            // Two fetches, not one: git 2.56 deepens only the commit ids of a
            // `--deepen` that wants them together with the main branch. A
            // server may refuse to be asked for a commit by its id: the main
            // branch alone may still be enough, so that failure is not one.
            $cut = $this->whereItIsCut('HEAD');
            $mainCut = $this->whereItIsCut("origin/$mainBranch");
            if ($cut !== []) {
                $this->fetch($depth, $cut, $deadline);
            }

            // The first step brings the main branch. After it, the main branch
            // is fetched only while its history is still cut where it was: git
            // 2.39 deepens every cut of the clone with the fetch above, and a
            // second fetch would take both branches twice as far as the step.
            $mainIsDue = $step === 0 || $this->isStillCutAt("origin/$mainBranch", $mainCut);
            if ($mainIsDue && !$this->fetch($depth, [$refspec], $deadline, $mainBranch)) {
                return null;
            }

            // A cut the server refused to serve leaves its failure behind: it
            // is not the reason when the main branch came.
            $this->failure = null;
            $commit = $this->mergeBase("origin/$mainBranch");
            if ($commit !== null || !$this->isShallow()) {
                return $commit;
            }
        }

        $this->failure = sprintf('not in the last %d commits of each branch', array_sum(self::STEPS));

        return null;
    }

    /**
     * @param string[] $cut where the branch was cut before; none when its history was complete
     */
    private function isStillCutAt(string $branch, array $cut): bool
    {
        return $cut !== [] && $this->whereItIsCut($branch) === $cut;
    }

    private function isShallow(): bool
    {
        return trim((string) $this->git(['rev-parse', '--is-shallow-repository'], self::LOCAL_TIMEOUT)) === 'true';
    }

    /**
     * The commits where the history of a branch is cut, sorted. Asking for
     * those of HEAD is what makes the current branch grow too: git only
     * deepens what leads to the commits it is asked for, and HEAD itself may be
     * a local commit the remote has never seen. A root of the history is not a
     * cut: asking for it would only deepen the main branch once more.
     *
     * @return string[]
     */
    private function whereItIsCut(string $branch): array
    {
        $oldest = trim((string) $this->git(['rev-list', '--max-parents=0', $branch], self::LOCAL_TIMEOUT));
        $shallowFile = trim((string) $this->git(['rev-parse', '--git-path', 'shallow'], self::LOCAL_TIMEOUT));
        if ($oldest === '' || $shallowFile === '' || !is_file($shallowFile)) {
            return [];
        }
        $cuts = array_intersect(explode("\n", $oldest), explode("\n", trim((string) file_get_contents($shallowFile))));
        sort($cuts);

        return $cuts;
    }

    /**
     * @param string[] $options
     * @param string[] $wanted
     */
    private function fetch(array $options, array $wanted, float $deadline, string $what = 'a cut of HEAD'): bool
    {
        $remaining = $deadline - microtime(true);
        if ($remaining <= 0) {
            $this->failure = $this->timedOut();
            return false;
        }

        // No maintenance after the fetch: recent git runs it in the background,
        // where it competes for the locks of the fetch that comes right after.
        $fetch = ['-c', 'maintenance.auto=false', 'fetch', '--quiet', '--no-tags'];
        $command = array_merge($fetch, $options, ['origin'], $wanted);

        if ($this->git($command, $remaining) !== null) {
            return true;
        }
        $this->failure = microtime(true) >= $deadline ? $this->timedOut() : "could not fetch $what from origin";

        return false;
    }

    private function timedOut(): string
    {
        return sprintf('fetching from origin took more than %ss', round($this->timeLimit, 1));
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
