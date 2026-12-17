<?php

declare(strict_types=1);

namespace Tests\System\Release;

use Tests\ReleaseTestCase;

/**
 * Release tests for the explicit-files execution mode introduced in 3.3:
 * `--files`, `--files-from`, `--exclude-pattern`. Covers the JSON v2
 * `inputFiles` block and the mutual-exclusion contract between the two
 * file-listing flags.
 *
 * @group release
 */
class FilesModeReleaseTest extends ReleaseTestCase
{
    private string $configPath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configPath = self::TESTS_PATH . '/githooks.php';
        $this->configurationFileBuilder->enableV3Mode();

        $this->configurationFileBuilder
            ->setV3Hooks([])
            ->setV3Flows(['qa' => ['jobs' => ['lint_src']]])
            ->setV3Jobs([
                'lint_src' => [
                    'type'        => 'custom',
                    'script'      => 'true',
                    'paths'       => [self::TESTS_PATH . '/src'],
                    'accelerable' => true,
                ],
            ]);

        file_put_contents($this->configPath, $this->configurationFileBuilder->buildV3Php());
        file_put_contents(self::TESTS_PATH . '/src/User.php', '<?php');
    }

    /** @test */
    public function phar_runs_flow_with_files_and_emits_input_files_block(): void
    {
        $cmd = sprintf(
            '%s flow qa --files=%s/src/User.php --format=json --config=%s 2>/dev/null',
            $this->alfil,
            self::TESTS_PATH,
            $this->configPath
        );

        passthru($cmd, $exitCode);

        $this->assertSame(0, $exitCode);
        $decoded = json_decode($this->getActualOutput(), true);

        $this->assertIsArray($decoded);
        $this->assertSame('files', $decoded['executionMode']);
        $this->assertArrayHasKey('inputFiles', $decoded);
        $this->assertSame('cli', $decoded['inputFiles']['source']);
        $this->assertSame(1, $decoded['inputFiles']['totalValid']);
    }

    /** @test */
    public function phar_rejects_mutually_exclusive_files_flags(): void
    {
        $manifest = self::TESTS_PATH . '/list.txt';
        file_put_contents($manifest, self::TESTS_PATH . "/src/User.php\n");

        $cmd = sprintf(
            '%s flow qa --files=%s/src/User.php --files-from=%s --config=%s 2>&1',
            $this->alfil,
            self::TESTS_PATH,
            $manifest,
            $this->configPath
        );

        passthru($cmd, $exitCode);

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('mutually exclusive', $this->getActualOutput());
    }

    /** @test */
    public function phar_rejects_exclude_pattern_without_input(): void
    {
        $cmd = sprintf(
            '%s flow qa --exclude-pattern=**/*Test.php --config=%s 2>&1',
            $this->alfil,
            $this->configPath
        );

        passthru($cmd, $exitCode);

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('--exclude-pattern requires --files or --files-from', $this->getActualOutput());
    }

    /**
     * 4.1 — a file inside a job's `paths` is matched whatever route names it.
     * With `..` in the path, or through a symlink to the project, the name did
     * not match the path as a string and the job was skipped with "no input
     * files match its paths".
     *
     * @test
     * @dataProvider roundaboutRoutes
     */
    public function phar_matches_a_file_named_by_a_roundabout_route(string $route): void
    {
        $link = sys_get_temp_dir() . '/alfil-release-link-' . getmypid();
        @unlink($link);
        symlink((string) realpath(self::TESTS_PATH), $link);

        try {
            $file = str_replace(['{rel}', '{link}'], [self::TESTS_PATH, $link], $route);
            $stdout = [];
            exec("$this->alfil flow qa --files=$file --format=json --config=$this->configPath 2>/dev/null", $stdout, $exitCode);
            $decoded = json_decode(implode("\n", $stdout), true);

            $this->assertSame(0, $exitCode);
            $this->assertIsArray($decoded);
            $this->assertSame(
                ['lint_src', false, null, [$file]],
                [
                    $decoded['jobs'][0]['name'],
                    $decoded['jobs'][0]['skipped'],
                    $decoded['jobs'][0]['skipReason'],
                    $decoded['jobs'][0]['paths'],
                ]
            );
        } finally {
            @unlink($link);
        }
    }

    /**
     * 4.1 — a symlink under a job's `paths` used to break every run that
     * filters files: matching lists the directory, and the listing threw on the
     * link ("Links are not supported" with flysystem 1, "Unable to list
     * contents" with flysystem 3). The two tiers embed different flysystem
     * majors, so this is the test that has to pass on both builds.
     *
     * @test
     * @dataProvider linkKinds
     */
    public function phar_runs_files_mode_with_a_symlink_inside_the_paths(string $kind): void
    {
        $src = (string) realpath(self::TESTS_PATH . '/src');
        $link = "$src/a-link";
        @unlink($link);
        symlink($kind === 'directory' ? sys_get_temp_dir() : "$src/User.php", $link);

        try {
            $stdout = [];
            exec(
                sprintf('%s flow qa --files=%s/src/User.php --format=json --config=%s 2>&1', $this->alfil, self::TESTS_PATH, $this->configPath),
                $stdout,
                $exitCode
            );
            $output = implode("\n", $stdout);
            $decoded = json_decode($output, true);

            $this->assertSame(0, $exitCode, $output);
            $this->assertIsArray($decoded, $output);
            $this->assertSame(['lint_src', false], [$decoded['jobs'][0]['name'], $decoded['jobs'][0]['skipped']]);
        } finally {
            @unlink($link);
        }
    }

    /**
     * 4.1 — the job's own path is matched under its canonical name too. A path
     * written absolute, or as a symlink to the directory, never matched a file:
     * the job was skipped with exit 0 in every mode that filters files although
     * the full run checked that very directory. With the symlink this was a
     * regression of 4.1: 4.0 matched `link/User.php` against `link` as strings.
     *
     * @test
     * @dataProvider roundaboutJobPaths
     */
    public function phar_matches_a_job_path_named_by_a_roundabout_route(string $jobPath, string $route): void
    {
        $root = (string) realpath(self::TESTS_PATH);
        $link = "$root/src-link";
        @unlink($link);
        symlink("$root/src", $link);
        $fill = static fn(string $path): string => str_replace(['{rel}', '{root}'], [self::TESTS_PATH, $root], $path);

        $this->configurationFileBuilder->setV3Jobs([
            'lint_src' => [
                'type'        => 'custom',
                'script'      => 'true',
                'paths'       => [$fill($jobPath)],
                'accelerable' => true,
            ],
        ]);
        file_put_contents($this->configPath, $this->configurationFileBuilder->buildV3Php());

        try {
            $file = $fill($route);
            $stdout = [];
            exec("$this->alfil flow qa --files=$file --format=json --config=$this->configPath 2>/dev/null", $stdout, $exitCode);
            $decoded = json_decode(implode("\n", $stdout), true);

            $this->assertSame(0, $exitCode);
            $this->assertIsArray($decoded);
            $this->assertSame(
                ['lint_src', false, null, [$file]],
                [
                    $decoded['jobs'][0]['name'],
                    $decoded['jobs'][0]['skipped'],
                    $decoded['jobs'][0]['skipReason'],
                    $decoded['jobs'][0]['paths'],
                ]
            );
        } finally {
            @unlink($link);
        }
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public function roundaboutJobPaths(): array
    {
        return [
            'absolute path'                                => ['{root}/src', '{rel}/src/User.php'],
            'symlink to the directory, file under the link' => ['{rel}/src-link', '{rel}/src-link/User.php'],
            'symlink to the directory, file by its real name' => ['{rel}/src-link', '{rel}/src/User.php'],
        ];
    }

    /**
     * 4.1 — the name of a file of the run enters the job's command line as one
     * quoted argument. It used to go in as it came: a file called
     * `q$(touch x).php` ran `touch x`, and one with a space or a parenthesis
     * broke the command. The job logs its arguments; the witness is what an
     * executed name would leave behind.
     *
     * @test
     * @dataProvider hostileFileNames
     */
    public function phar_hands_a_hostile_file_name_to_the_tool_as_one_argument(string $name): void
    {
        $root = (string) realpath(self::TESTS_PATH);
        $log = "$root/job-args.log";
        $witness = getcwd() . '/alfil-release-file-name-witness';
        $file = self::TESTS_PATH . '/src/' . str_replace('{witness}', basename($witness), $name);
        file_put_contents($file, '<?php');
        file_put_contents("$root/lint.sh", "for arg in \"\$@\"; do printf '%s\\n' \"\$arg\" >> $log; done\n");
        $this->configurationFileBuilder->setV3Jobs([
            'lint_src' => [
                'type'        => 'custom',
                'script'      => 'sh ' . self::TESTS_PATH . '/lint.sh',
                'paths'       => [self::TESTS_PATH . '/src'],
                'accelerable' => true,
            ],
        ]);
        file_put_contents($this->configPath, $this->configurationFileBuilder->buildV3Php());

        $output = [];

        try {
            // As `--files` and as the file of an agent's hook event.
            exec(
                "$this->alfil job lint_src --files=" . escapeshellarg($file) . " --config=$this->configPath 2>&1",
                $output,
                $exitCode
            );
            $event = (string) json_encode(['tool_input' => ['file_path' => getcwd() . "/$file"]]);
            exec(
                'echo ' . escapeshellarg($event)
                    . " | $this->alfil job lint_src --format=agent-hook --hook-input --config=$this->configPath 2>&1",
                $output,
                $hookExitCode
            );

            $this->assertSame([0, 0], [$exitCode, $hookExitCode], implode("\n", $output));
            $this->assertSame([$file, getcwd() . "/$file"], explode("\n", trim((string) file_get_contents($log))));
            $this->assertFileDoesNotExist($witness, 'The file name was executed by the shell.');
        } finally {
            @unlink($witness);
        }
    }

    /**
     * @return array<string, array{0: string}>
     */
    public function hostileFileNames(): array
    {
        return [
            'command substitution' => ['q$(touch {witness}).php'],
            'semicolons'           => ['a;touch {witness};b.php'],
            'space and parentheses' => ['Foo (copy).php'],
            'single quote'         => ["it's.php"],
        ];
    }

    /**
     * @return array<string, array{0: string}>
     */
    public function linkKinds(): array
    {
        return [
            'link to a directory' => ['directory'],
            'link to a file'      => ['file'],
        ];
    }

    /**
     * @return array<string, array{0: string}>
     */
    public function roundaboutRoutes(): array
    {
        return [
            'dot-dot inside the path'          => ['{rel}/src/../src/User.php'],
            'through a symlink to the project' => ['{link}/src/User.php'],
        ];
    }

    /**
     * 4.2 — matching listed the job's directory once per file, so the cost grew
     * with files × directory size: these 400 files over 4000 took 23
     * seconds before the first job started. Compared as names it is constant.
     * The limit is far from both sides so a slow machine does not trip it.
     *
     * @test
     */
    public function phar_matches_many_files_without_listing_the_directory_for_each(): void
    {
        $files = [];
        foreach (range(1, 40) as $dir) {
            mkdir(self::TESTS_PATH . "/src/d$dir");
            foreach (range(1, 100) as $number) {
                $files[] = $file = self::TESTS_PATH . "/src/d$dir/f$number.php";
                touch($file);
            }
        }
        file_put_contents(self::TESTS_PATH . '/list.txt', implode("\n", array_slice($files, 0, 400)) . "\n");

        $start = microtime(true);
        $stdout = [];
        exec(
            "$this->alfil flow qa --dry-run --files-from=" . self::TESTS_PATH . "/list.txt --format=json"
            . " --config=$this->configPath 2>/dev/null",
            $stdout,
            $exitCode
        );
        $elapsed = microtime(true) - $start;
        $decoded = json_decode(implode("\n", $stdout), true);

        $this->assertSame(0, $exitCode);
        $this->assertCount(400, $decoded['jobs'][0]['paths']);
        $this->assertLessThan(5.0, $elapsed);
    }

    /**
     * 4.2 — a file outside the project named with `..` ended the run with an
     * uncaught filesystem exception instead of matching no job.
     *
     * @test
     */
    public function phar_skips_the_job_for_a_file_outside_the_project(): void
    {
        $outside = sys_get_temp_dir() . '/alfil-release-outside-' . getmypid() . '.php';
        file_put_contents($outside, '<?php');
        $file = str_repeat('../', substr_count((string) getcwd(), '/')) . $outside;

        try {
            $stdout = [];
            exec("$this->alfil flow qa --files=$file --format=json --config=$this->configPath 2>/dev/null", $stdout, $exitCode);
            $decoded = json_decode(implode("\n", $stdout), true);

            $this->assertSame(0, $exitCode);
            $this->assertIsArray($decoded);
            $this->assertTrue($decoded['jobs'][0]['skipped']);
        } finally {
            unlink($outside);
        }
    }
}
