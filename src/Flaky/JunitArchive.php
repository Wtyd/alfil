<?php

declare(strict_types=1);

namespace Wtyd\Alfil\Flaky;

/**
 * The directory `flow --repeat --keep-junit=DIR` copies each job's junit file
 * to after every pass, as `<job>.pass-<N>.xml`. Between passes the declared
 * junit files are removed, so without it only the last pass's file survives.
 *
 * It never takes part in the classification: the runner reads the pass's
 * reports first and copies afterwards (tests/Unit/Flaky/factors.md, table D).
 */
final class JunitArchive
{
    private string $dir;

    public function __construct(string $dir)
    {
        $this->dir = $dir;
    }

    /**
     * Make the directory ready before the first pass: create it when missing
     * and remove the files an earlier run left for these jobs, so what is in
     * it afterwards was written by this run and no other.
     *
     * @param string[] $jobs names of the jobs that declare a junit file
     * @return string|null why the directory cannot be used; null when it is ready
     */
    public function prepare(array $jobs): ?string
    {
        // The file names are the values: a numeric one would come back from
        // an array key as an int.
        $safeNames = [];
        foreach ($jobs as $job) {
            $safe = self::safeName($job);
            $twin = array_search($safe, $safeNames, true);
            if ($twin !== false) {
                return "--keep-junit: jobs '$twin' and '$job' would both be kept as "
                    . "'$safe.pass-N.xml'. Rename one of them.";
            }
            $safeNames[$job] = $safe;
        }

        return $this->ensureWritableDirectory() ?? $this->removeLeftovers(array_values($safeNames));
    }

    /**
     * Copy the junit file a job wrote in a pass.
     *
     * @return bool false when the copy could not be made
     */
    public function store(string $job, int $pass, string $junitFile): bool
    {
        try {
            return copy($junitFile, $this->dir . DIRECTORY_SEPARATOR . self::fileName($job, $pass));
        } catch (\Throwable $e) {
            return false;
        }
    }

    public static function fileName(string $job, int $pass): string
    {
        return self::safeName($job) . ".pass-$pass.xml";
    }

    /**
     * A job name is any array key of the configuration file; a file name is
     * not. Same reduction as the run history's slug, plus the dot.
     */
    private static function safeName(string $job): string
    {
        return (string) preg_replace('/[^A-Za-z0-9_.-]/', '-', $job);
    }

    private function ensureWritableDirectory(): ?string
    {
        if (!is_dir($this->dir)) {
            if (file_exists($this->dir)) {
                return "--keep-junit: '$this->dir' is not a directory.";
            }
            try {
                $created = mkdir($this->dir, 0777, true);
            } catch (\Throwable $e) {
                $created = false;
            }
            if (!$created) {
                return "--keep-junit: cannot create directory '$this->dir'.";
            }
        }

        return is_writable($this->dir) ? null : "--keep-junit: directory '$this->dir' is not writable.";
    }

    /**
     * @param string[] $safeNames
     */
    private function removeLeftovers(array $safeNames): ?string
    {
        $names = implode('|', array_map(static function (string $name): string {
            return preg_quote($name, '/');
        }, $safeNames));

        foreach (scandir($this->dir) ?: [] as $entry) {
            $path = $this->dir . DIRECTORY_SEPARATOR . $entry;
            if (preg_match("/^($names)\\.pass-\\d+\\.xml$/", $entry) !== 1 || !is_file($path)) {
                continue;
            }
            try {
                $removed = unlink($path);
            } catch (\Throwable $e) {
                $removed = false;
            }
            if (!$removed) {
                return "--keep-junit: cannot remove '$path', left by an earlier run.";
            }
        }

        return null;
    }
}
