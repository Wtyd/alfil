<?php

declare(strict_types=1);

namespace Tests\System\Commands;

use Tests\Utils\TestCase\SystemTestCase;
use Wtyd\Alfil\Utils\FileUtils;
use Wtyd\Alfil\Utils\FileUtilsInterface;

/**
 * `--files` and `--files-from` name files, and a file can be named by more
 * than one path: with `..` in it, or through a symlink to the project. Matched
 * as typed against a job's `paths`, such a file looked like it was outside
 * them and the job was skipped ("no input files match its paths") although
 * the file it was asked to check sat right there.
 *
 * The only job is a linter over `testsDir/src` that always fails and logs its
 * arguments: the log says whether it ran and on what. The file reaches the
 * job as it was typed — the canonical name is for matching only.
 *
 * Factor table: tests/Unit/Execution/factors-input-files.md.
 */
class FilesCanonicalPathTest extends SystemTestCase
{
    private string $root;

    private string $configPath;

    private string $logPath;

    private string $link;

    protected function setUp(): void
    {
        parent::setUp();

        // The real FileUtils: the fake does not walk the directory on disk.
        $this->app->bind(FileUtilsInterface::class, FileUtils::class);

        $this->root = getcwd() . '/' . self::TESTS_PATH;
        $this->configPath = $this->root . '/githooks.php';
        $this->logPath = $this->root . '/job-args.log';
        $this->link = sys_get_temp_dir() . '/alfil-files-link-' . getmypid();

        foreach (['src', 'docs'] as $dir) {
            @mkdir($this->root . '/' . $dir, 0777, true);
        }
        file_put_contents($this->root . '/src/Ok.php', '<?php // ok');
        file_put_contents($this->root . '/docs/readme.md', '# docs');
        file_put_contents(
            $this->root . '/lint.sh',
            "for arg in \"\$@\"; do printf '%s\\n' \"\$arg\" >> $this->logPath; done\necho boom\nexit 1\n"
        );
        @unlink($this->link);
        symlink($this->root, $this->link);

        $this->configurationFileBuilder
            ->enableV3Mode()
            ->setV3Hooks([])
            ->setV3Flows([
                'options' => ['processes' => 1],
                'lint'    => ['jobs' => ['lint_src']],
            ])
            ->setV3Jobs([
                'lint_src' => [
                    'type'        => 'custom',
                    'script'      => 'sh ' . self::TESTS_PATH . '/lint.sh',
                    'paths'       => [self::TESTS_PATH . '/src'],
                    'accelerable' => true,
                ],
            ])
            ->buildInFileSystem();
    }

    protected function tearDown(): void
    {
        @unlink($this->link);
        foreach (['src/linked-dir', 'src/linked-file.php', 'src/broken-link', 'src-link'] as $inside) {
            @unlink($this->root . '/' . $inside);
        }

        parent::tearDown();
    }

    /**
     * Put a symlink inside the job's `paths` — the kind a project has without
     * anyone thinking of QA: a shared directory, a published asset folder.
     */
    private function linkInsideThePaths(string $kind): void
    {
        switch ($kind) {
            case 'directory':
                symlink($this->root . '/docs', $this->root . '/src/linked-dir');
                break;
            case 'file':
                symlink($this->root . '/src/Ok.php', $this->root . '/src/linked-file.php');
                break;
            default:
                symlink($this->root . '/nowhere', $this->root . '/src/broken-link');
        }
    }

    private function fill(string $route): string
    {
        return str_replace(
            ['{root}', '{link}', '{rel}'],
            [$this->root, $this->link, self::TESTS_PATH],
            $route
        );
    }

    /**
     * @return string[]
     */
    private function jobArguments(): array
    {
        return is_file($this->logPath)
            ? explode("\n", trim((string) file_get_contents($this->logPath)))
            : [];
    }

    /**
     * @test
     * @dataProvider commandsAndRoutesInsideThePaths
     */
    public function a_file_inside_the_paths_is_checked_whatever_route_names_it(string $command, string $route): void
    {
        $file = $this->fill($route);

        $this->artisan("$command --files=$file --config=$this->configPath")
            ->assertExitCode(1)
            ->notContainsStringInOutput('no input files match its paths');

        $this->assertSame([$file], $this->jobArguments());
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public function commandsAndRoutesInsideThePaths(): array
    {
        $routes = [
            'relative (control)'                 => '{rel}/src/Ok.php',
            'absolute (control)'                 => '{root}/src/Ok.php',
            'relative with dot-dot'              => '{rel}/src/../src/Ok.php',
            'relative, dot-dot from outside'     => '{rel}/docs/../src/Ok.php',
            'absolute with dot-dot'              => '{root}/src/../src/Ok.php',
            'through a symlink to the project'   => '{link}/src/Ok.php',
            'symlink and dot-dot'                => '{link}/docs/../src/Ok.php',
        ];

        $cases = [];
        foreach (['flow' => 'flow lint', 'flows' => 'flows lint', 'job' => 'job lint_src'] as $label => $command) {
            foreach ($routes as $routeLabel => $route) {
                $cases["$label · $routeLabel"] = [$command, $route];
            }
        }

        return $cases;
    }

    /**
     * @test
     * @dataProvider commandsAndRoutesOutsideThePaths
     *
     * The same routes, ending outside the job's path: the job is skipped.
     */
    public function a_file_outside_the_paths_is_still_outside(string $command, string $route): void
    {
        $file = $this->fill($route);

        $this->artisan("$command --files=$file --config=$this->configPath")
            ->assertExitCode(0);

        $this->assertFileDoesNotExist($this->logPath);
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public function commandsAndRoutesOutsideThePaths(): array
    {
        $routes = [
            'relative (control)'              => '{rel}/docs/readme.md',
            'dot-dot walking out of the paths' => '{rel}/src/../docs/readme.md',
            'through the symlink'             => '{link}/docs/readme.md',
        ];

        $cases = [];
        foreach (['flow' => 'flow lint', 'flows' => 'flows lint', 'job' => 'job lint_src'] as $label => $command) {
            foreach ($routes as $routeLabel => $route) {
                $cases["$label · $routeLabel"] = [$command, $route];
            }
        }

        return $cases;
    }

    /**
     * @test
     * @dataProvider commandsAndLinkKinds
     *
     * Matching a file against a job's path used to list that directory, and the
     * listing threw on the first symlink it met: any run that filters files
     * died with a filesystem exception, whichever file had been asked for.
     */
    public function a_symlink_inside_the_paths_does_not_break_the_run(string $command, string $kind): void
    {
        $this->linkInsideThePaths($kind);
        $file = self::TESTS_PATH . '/src/Ok.php';

        $this->artisan("$command --files=$file --config=$this->configPath")
            ->assertExitCode(1)
            ->notContainsStringInOutput('Links are not supported')
            ->notContainsStringInOutput('Unable to list contents');

        $this->assertSame([$file], $this->jobArguments());
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public function commandsAndLinkKinds(): array
    {
        $cases = [];
        foreach (['flow' => 'flow lint', 'flows' => 'flows lint', 'job' => 'job lint_src'] as $label => $command) {
            foreach (['directory', 'file', 'broken'] as $kind) {
                $cases["$label · link to a $kind"] = [$command, $kind];
            }
        }

        return $cases;
    }

    /**
     * @test The link is skipped, not followed: a file reached only through it is
     *       the file it points to, and that one lives outside the job's path.
     */
    public function a_file_reached_through_a_link_inside_the_paths_is_where_the_link_points(): void
    {
        $this->linkInsideThePaths('directory');

        $this->artisan('flow lint --files=' . self::TESTS_PATH . "/src/linked-dir/readme.md --config=$this->configPath")
            ->assertExitCode(0)
            ->notContainsStringInOutput('Links are not supported')
            ->notContainsStringInOutput('Unable to list contents');

        $this->assertFileDoesNotExist($this->logPath);
    }

    /**
     * @test
     * @dataProvider filesOutsideTheProject
     *
     * A file that is not under the project is in no job path of the project,
     * however it is named. Named with `..` it ended the run with an uncaught
     * filesystem exception.
     */
    public function a_file_outside_the_project_is_in_no_job_path(string $jobPath, string $route): void
    {
        $outside = $this->link . '-outside';
        @mkdir($outside);
        file_put_contents("$outside/Other.php", '<?php');
        symlink($outside, $this->root . '/src/linked-dir');
        $this->jobPathIs($this->fill($jobPath));
        $upToRoot = str_repeat('../', substr_count($this->root, '/'));
        $file = str_replace(['{outside}', '{up}'], [$outside, $upToRoot], $this->fill($route));

        try {
            $this->artisan("job lint_src --files=$file --config=$this->configPath")
                ->assertExitCode(0)
                ->notContainsStringInOutput('outside of the defined root');

            $this->assertFileDoesNotExist($this->logPath);
        } finally {
            unlink("$outside/Other.php");
            rmdir($outside);
        }
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public function filesOutsideTheProject(): array
    {
        return [
            'absolute'                                    => ['{rel}/src', '{outside}/Other.php'],
            'absolute, the job path is the project'       => ['.', '{outside}/Other.php'],
            'dot-dot'                                     => ['{rel}/src', '{up}{outside}/Other.php'],
            'dot-dot, the job path is the project'        => ['.', '{up}{outside}/Other.php'],
            'dot-dot that starts inside the job path'     => ['{rel}/src', '{rel}/src/../../{up}{outside}/Other.php'],
            'through a link inside the job path'          => ['{rel}/src', '{rel}/src/linked-dir/Other.php'],
            'through a link, the job path is the project' => ['.', '{rel}/src/linked-dir/Other.php'],
        ];
    }

    /**
     * Rewrite the configuration with the job's `paths` spelled another way.
     */
    private function jobPathIs(string $path): void
    {
        $this->configurationFileBuilder
            ->setV3Jobs([
                'lint_src' => [
                    'type'        => 'custom',
                    'script'      => 'sh ' . self::TESTS_PATH . '/lint.sh',
                    'paths'       => [$path],
                    'accelerable' => true,
                ],
            ])
            ->buildInFileSystem();
    }

    /**
     * @test
     * @dataProvider jobPathsAndRoutesInside
     *
     * The other side of the comparison: the job's own path. Written absolute,
     * or as a symlink to the directory, it never matched a file — the file was
     * reduced to its canonical name and the path was not — and the job was
     * skipped with exit 0 although the full run checked that very directory.
     */
    public function a_job_path_is_matched_whatever_route_names_it(string $jobPath, string $route): void
    {
        symlink($this->root . '/src', $this->root . '/src-link');
        $this->jobPathIs($this->fill($jobPath));
        $file = $this->fill($route);

        $this->artisan("job lint_src --files=$file --config=$this->configPath")
            ->assertExitCode(1)
            ->notContainsStringInOutput('no input files match its paths');

        $this->assertSame([$file], $this->jobArguments());
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public function jobPathsAndRoutesInside(): array
    {
        return [
            // job path as written,                              file as named
            'relative (control)'                              => ['{rel}/src', '{rel}/src/Ok.php'],
            'leading dot'                                     => ['./{rel}/src', '{rel}/src/Ok.php'],
            'trailing slash'                                  => ['{rel}/src/', '{rel}/src/Ok.php'],
            'absolute · relative file'                        => ['{root}/src', '{rel}/src/Ok.php'],
            'absolute · absolute file'                        => ['{root}/src', '{root}/src/Ok.php'],
            'absolute through the project symlink'            => ['{link}/src', '{rel}/src/Ok.php'],
            'symlink to the directory · file under the link'  => ['{rel}/src-link', '{rel}/src-link/Ok.php'],
            'symlink to the directory · file by its real name' => ['{rel}/src-link', '{rel}/src/Ok.php'],
            'symlink to the directory · absolute file'        => ['{rel}/src-link', '{root}/src/Ok.php'],
            'the file itself, absolute'                       => ['{root}/src/Ok.php', '{rel}/src/Ok.php'],
        ];
    }

    /**
     * @test
     * @dataProvider jobPathsThatDoNotHoldTheFile
     */
    public function a_roundabout_job_path_still_leaves_other_files_out(string $jobPath): void
    {
        symlink($this->root . '/src', $this->root . '/src-link');
        $this->jobPathIs($this->fill($jobPath));

        $this->artisan('job lint_src --files=' . self::TESTS_PATH . "/docs/readme.md --config=$this->configPath")
            ->assertExitCode(0);

        $this->assertFileDoesNotExist($this->logPath);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public function jobPathsThatDoNotHoldTheFile(): array
    {
        return [
            'absolute'                 => ['{root}/src'],
            'symlink to the directory' => ['{rel}/src-link'],
        ];
    }

    /** @test The manifest of `--files-from` goes through the same matcher. */
    public function files_from_matches_a_roundabout_route_too(): void
    {
        $manifest = $this->root . '/changed.txt';
        $route = $this->fill('{link}/docs/../src/Ok.php');
        file_put_contents($manifest, "$route\n");

        $this->artisan("flow lint --files-from=$manifest --config=$this->configPath")
            ->assertExitCode(1);

        $this->assertSame([$route], $this->jobArguments());
    }
}
