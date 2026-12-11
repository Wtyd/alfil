<?php

declare(strict_types=1);

namespace Wtyd\Alfil\History;

use DateTime;
use DateTimeImmutable;
use Exception;
use Wtyd\Alfil\Execution\FlowResult;
use Wtyd\Alfil\Output\JsonResultFormatter;
use Wtyd\Alfil\Utils\Storage;

/**
 * Persists the JSON v2 payload of a run under `.alfil/history/` and keeps a
 * FIFO window of the most recent runs per flow (FEAT-5). The activation decision
 * (--save-history OR history-size > 0, never on dry-run) is resolved by the
 * caller and handed in as `$enabled`; the store only honours it.
 *
 * Until 4.0 the history lived in `.githooks/history/`. That location is no
 * longer written to, but it is still read and rotated, so a history recorded
 * before the move stays in `profile` and drains as its runs leave the window
 * (tests/Unit/History/factors.md).
 */
class RunHistoryStore
{
    public const HISTORY_DIR = '.alfil/history';

    /** Where the history was written until 4.0: read and rotated, never written. */
    public const LEGACY_HISTORY_DIR = '.githooks/history';

    private JsonResultFormatter $formatter;

    public function __construct(?JsonResultFormatter $formatter = null)
    {
        $this->formatter = $formatter ?? new JsonResultFormatter();
    }

    /**
     * Write the run to disk and rotate the flow's window. No-op (returns null)
     * when persistence is disabled or the window size is non-positive. Returns
     * the relative path written so callers/tests can assert on it.
     */
    public function persist(FlowResult $result, string $startedAt, bool $enabled, int $historySize): ?string
    {
        if (!$enabled || $historySize <= 0) {
            return null;
        }

        $slug = self::slug($result->getFlowName());
        $path = $this->uniquePath($slug, self::timestamp($startedAt));

        Storage::put($path, $this->formatter->format($result));
        $this->ignoreInGit();
        $this->rotate($slug, $historySize);

        return $path;
    }

    /**
     * The runs of a flow in both locations, oldest first. The same file name
     * in both is one run, and the one of `.alfil/history/` is the one read.
     *
     * @return array<string, string> file name => path of the copy to read
     */
    public static function runsOf(string $slug): array
    {
        $runs = [];
        foreach ([self::LEGACY_HISTORY_DIR, self::HISTORY_DIR] as $dir) {
            foreach (Storage::files($dir) as $file) {
                if (self::matchesFlow(basename($file), $slug)) {
                    $runs[basename($file)] = $file;
                }
            }
        }
        ksort($runs);

        return $runs;
    }

    /**
     * The history keeps itself out of version control: a `.gitignore` that
     * ignores everything in the directory, itself included, so git lists
     * nothing of it and the rest of `.alfil/` stays committable. One that is
     * already there is left as it is.
     */
    private function ignoreInGit(): void
    {
        $gitignore = self::HISTORY_DIR . '/.gitignore';
        if (!Storage::exists($gitignore)) {
            Storage::put($gitignore, "*\n");
        }
    }

    /**
     * Filesystem-safe slug for a flow name. Multi-flow run identifiers (`a+b`)
     * and unusual names collapse to `[A-Za-z0-9_+-]`, so each name keeps its own
     * history series without breaking on exotic filesystems.
     */
    public static function slug(string $flowName): string
    {
        $slug = (string) preg_replace('/[^A-Za-z0-9_+-]/', '-', $flowName);
        return $slug === '' ? 'flow' : $slug;
    }

    /**
     * Whether a history filename belongs to the given flow slug. Matches both
     * `<ts>-<slug>.json` and the anti-collision `<ts>-<slug>-<n>.json` variants.
     */
    public static function matchesFlow(string $basename, string $slug): bool
    {
        $pattern = '/^\d{8}-\d{6}-' . preg_quote($slug, '/') . '(-\d+)?\.json$/';
        return preg_match($pattern, $basename) === 1;
    }

    /**
     * Derive a sortable, filesystem-safe `Ymd-His` timestamp from the run's
     * ISO-8601 startedAt. Falls back to the current wall-clock when the input
     * is not parseable.
     */
    private static function timestamp(string $startedAt): string
    {
        $parsed = DateTimeImmutable::createFromFormat(DateTime::ATOM, $startedAt);
        if ($parsed === false) {
            // startedAt carries millisecond precision (...T..:..:..,SSS+..:..);
            // ATOM has no fractional seconds, so retry tolerantly before giving up.
            try {
                $parsed = new DateTimeImmutable($startedAt);
            } catch (Exception $e) {
                return date('Ymd-His');
            }
        }
        return $parsed->format('Ymd-His');
    }

    /**
     * Resolve a non-colliding path for this run. Same-second runs of the same
     * flow get a `-1`, `-2`… suffix so no payload is overwritten. A name taken
     * in the legacy location counts too: the same name in both locations reads
     * as one run.
     */
    private function uniquePath(string $slug, string $timestamp): string
    {
        $name = "$timestamp-$slug.json";
        $suffix = 1;
        while (Storage::exists(self::HISTORY_DIR . "/$name") || Storage::exists(self::LEGACY_HISTORY_DIR . "/$name")) {
            $name = "$timestamp-$slug-$suffix.json";
            $suffix++;
        }
        return self::HISTORY_DIR . "/$name";
    }

    /**
     * FIFO rotation: keep the $historySize most recent runs of the flow,
     * delete the rest. Ordering is lexicographic over the filename, which the
     * `Ymd-His` prefix makes chronological. The window counts the runs of
     * both locations, and a run that leaves it is deleted from both: a copy
     * left in one of them would come back as a run of its own.
     */
    private function rotate(string $slug, int $historySize): void
    {
        $stale = [];
        foreach (self::staleFiles(array_keys(self::runsOf($slug)), $historySize) as $name) {
            foreach ([self::HISTORY_DIR, self::LEGACY_HISTORY_DIR] as $dir) {
                if (Storage::exists("$dir/$name")) {
                    $stale[] = "$dir/$name";
                }
            }
        }
        if ($stale === []) {
            return;
        }

        Storage::delete($stale);
    }

    /**
     * The files that fall outside the retention window, oldest first.
     *
     * `Storage::files()` carries no ordering guarantee — Flysystem walks the
     * directory with DirectoryIterator, which yields entries in whatever order
     * the filesystem hands out — so the chronological order has to be
     * re-established here from the `Ymd-His` filename prefix before slicing.
     * Exposed as a pure function because the ordering bug is invisible through
     * `rotate()`: it only shows up when the directory happens to enumerate out
     * of order, which no test can force.
     *
     * @param string[] $files
     * @return string[]
     */
    public static function staleFiles(array $files, int $historySize): array
    {
        if (count($files) <= $historySize) {
            return [];
        }

        sort($files);

        return array_slice($files, 0, count($files) - $historySize);
    }
}
