<?php

declare(strict_types=1);

namespace Tests\Support;

/**
 * Runs a test as if the suite were not on a CI runner.
 *
 * On GitHub Actions or GitLab CI the commands add a diagnostics header to
 * their output — the time, the free memory, the load average — which no two
 * runs share. A test that compares the whole output of two runs passes on a
 * developer's machine and fails on the runner, for nothing the code did.
 *
 * Call {@see leaveCi()} in `setUp()` and {@see returnToCi()} in `tearDown()`.
 */
trait OutsideCiTrait
{
    /** @var array<string, string|false> the markers as they were found */
    private array $ciMarkers = [];

    protected function leaveCi(): void
    {
        foreach (['GITHUB_ACTIONS', 'GITLAB_CI'] as $marker) {
            $this->ciMarkers[$marker] = getenv($marker);
            putenv($marker);
        }
    }

    protected function returnToCi(): void
    {
        foreach ($this->ciMarkers as $marker => $value) {
            putenv($value === false ? $marker : "$marker=$value");
        }
        $this->ciMarkers = [];
    }
}
