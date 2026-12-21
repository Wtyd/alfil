<?php

namespace Tests\Unit\Utils;

use Illuminate\Support\Facades\Storage;
use Tests\Zero\ZeroTestCase;
use Wtyd\Alfil\Utils\FileUtils;

class FileUtilsTest extends ZeroTestCase
{
    /**
     * Factor table: tests/Unit/Execution/factors-input-files.md (rows 30-45).
     *
     * @test
     * @dataProvider directoryContainsFileCases
     */
    function directoryContainsFile_compares_names_and_asks_the_disk_only_for_the_file(
        string $directory,
        string $file,
        bool $expected
    ) {
        $root = $this->projectWithEveryKindOfEntry();
        $this->detectMainBranchCwd = getcwd() ?: sys_get_temp_dir();
        chdir($root);

        $this->assertSame($expected, (new FileUtils())->directoryContainsFile($directory, $file));
    }

    public function directoryContainsFileCases(): array
    {
        return [
            'direct child'                             => ['src', 'src/Foo.php', true],
            'grandchild'                               => ['src', 'src/Sub/Deep/Foo.php', true],
            'nested directory'                         => ['src/Sub', 'src/Sub/Deep/Foo.php', true],
            'trailing slash in the directory'          => ['src/', 'src/Foo.php', true],
            'leading ./ in the directory'              => ['./src', 'src/Foo.php', true],
            'leading ./ in the file'                   => ['src', './src/Foo.php', true],
            'hidden file'                              => ['src', 'src/.hidden.php', true],
            'sibling that shares the prefix'           => ['src', 'src2/Foo.php', false],
            'the prefix further down the path'         => ['src', 'tests/src/Foo.php', false],
            'parent of the directory'                  => ['src/Sub', 'src/Foo.php', false],
            'file that is not on disk'                 => ['src', 'src/Deleted.php', false],
            'file that is not on disk, project root'   => ['.', 'src/Deleted.php', false],
            'a directory is not a file of its parent'  => ['src', 'src/Sub', false],
            'project root as .'                        => ['.', 'src/Foo.php', true],
            'project root as ./'                       => ['./', 'src/Foo.php', true],
            'project root, file in the root'           => ['.', 'root.php', true],
            'project root, absolute file'              => ['.', __FILE__, false],
            'directory that is not on disk'            => ['ghost', 'src/Foo.php', false],
        ];
    }

    /**
     * The check used to list the directory once per file. What it admits has
     * to be what that listing held, for every pair of the fixture: the listing
     * is kept here as the reference.
     *
     * @test
     */
    function directoryContainsFile_admits_what_listing_the_directory_admitted()
    {
        $root = $this->projectWithEveryKindOfEntry();
        $this->detectMainBranchCwd = getcwd() ?: sys_get_temp_dir();
        chdir($root);
        config(['filesystems.disks.reference' => ['driver' => 'local', 'root' => $root, 'links' => 'skip']]);
        $disk = Storage::disk('reference');

        $everyFile = $disk->allFiles('');
        $this->assertCount(8, $everyFile);
        $files = array_merge($everyFile, ['src/Deleted.php', 'src/Sub', 'src2', 'ghost/Foo.php']);

        $expected = [];
        $actual = [];
        $fileUtils = new FileUtils();
        foreach (['.', 'src', 'src/', './src', 'src/Sub', 'src2', 'tests', 'empty', 'ghost'] as $directory) {
            $expected[$directory] = array_values(array_intersect($files, $disk->allFiles($directory)));
            $actual[$directory] = array_values(array_filter(
                $files,
                function (string $file) use ($fileUtils, $directory): bool {
                    return $fileUtils->directoryContainsFile($directory, $file);
                }
            ));
        }

        $this->assertSame($expected, $actual);
    }

    private function projectWithEveryKindOfEntry(): string
    {
        $root = sys_get_temp_dir() . '/alfil-contains-' . uniqid('', true);
        foreach (['src/Sub/Deep', 'src2', 'tests/src', 'empty'] as $directory) {
            mkdir("$root/$directory", 0755, true);
        }
        $files = [
            'root.php', 'src/Foo.php', 'src/.hidden.php', 'src/Sub/Bar.php', 'src/Sub/Deep/Foo.php',
            'src/With Space (1).php', 'src2/Foo.php', 'tests/src/Foo.php',
        ];
        foreach ($files as $file) {
            file_put_contents("$root/$file", '<?php');
        }

        return $this->detectMainBranchTempDir = $root;
    }

    /** @test */
    function isSameFile_returns_true_for_identical_paths()
    {
        $fileUtils = new FileUtils();

        $this->assertTrue($fileUtils->isSameFile('src/Foo.php', 'src/Foo.php'));
    }

    /** @test */
    function isSameFile_returns_false_for_different_paths()
    {
        $fileUtils = new FileUtils();

        $this->assertFalse($fileUtils->isSameFile('src/Foo.php', 'src/Bar.php'));
    }

    /** @test */
    function isSameFile_strips_root_path_prefix_from_first_file()
    {
        $fileUtils = new FileUtils();

        $this->assertTrue($fileUtils->isSameFile('./src/Foo.php', 'src/Foo.php'));
    }

    /** @test */
    function isSameFile_strips_root_path_prefix_from_second_file()
    {
        $fileUtils = new FileUtils();

        $this->assertTrue($fileUtils->isSameFile('src/Foo.php', './src/Foo.php'));
    }

    /** @test */
    function isSameFile_strips_root_path_prefix_from_both_files()
    {
        $fileUtils = new FileUtils();

        $this->assertTrue($fileUtils->isSameFile('./src/Foo.php', './src/Foo.php'));
    }

    /** @test */
    function isSameFile_returns_false_when_base_paths_differ_with_root_prefix()
    {
        $fileUtils = new FileUtils();

        $this->assertFalse($fileUtils->isSameFile('./src/Foo.php', './tests/Foo.php'));
    }

    /** @var string[] */
    private const CI_VARS = [
        'GITHUB_BASE_REF',
        'CI_MERGE_REQUEST_TARGET_BRANCH_NAME',
        'BITBUCKET_PR_DESTINATION_BRANCH',
    ];

    /** @var string[] */
    private const GIT_ENV_VARS = [
        'GIT_DIR',
        'GIT_INDEX_FILE',
        'GIT_WORK_TREE',
        'GIT_PREFIX',
        'GIT_COMMON_DIR',
    ];

    private ?string $detectMainBranchTempDir = null;

    private ?string $detectMainBranchCwd = null;

    /** @var array<string, string|false> */
    private array $savedGitEnv = [];

    protected function tearDown(): void
    {
        foreach (self::CI_VARS as $var) {
            putenv($var);
        }
        foreach ($this->savedGitEnv as $var => $value) {
            if ($value === false) {
                putenv($var);
            } else {
                putenv("$var=$value");
            }
        }
        $this->savedGitEnv = [];
        if ($this->detectMainBranchCwd !== null) {
            chdir($this->detectMainBranchCwd);
            $this->detectMainBranchCwd = null;
        }
        if ($this->detectMainBranchTempDir !== null && is_dir($this->detectMainBranchTempDir)) {
            $this->removeRecursive($this->detectMainBranchTempDir);
            $this->detectMainBranchTempDir = null;
        }
        parent::tearDown();
    }

    /**
     * @test
     * @dataProvider ciVarProvider
     */
    function detectMainBranch_returns_value_from_ci_variable(string $ciVar, string $value)
    {
        $this->clearCiVars();
        putenv("$ciVar=$value");

        $this->assertSame($value, (new FileUtils())->detectMainBranch());
    }

    public function ciVarProvider(): array
    {
        return [
            'GITHUB_BASE_REF' => ['GITHUB_BASE_REF', 'develop'],
            'CI_MERGE_REQUEST_TARGET_BRANCH_NAME' => ['CI_MERGE_REQUEST_TARGET_BRANCH_NAME', 'main'],
            'BITBUCKET_PR_DESTINATION_BRANCH' => ['BITBUCKET_PR_DESTINATION_BRANCH', 'master'],
        ];
    }

    /** @test */
    function detectMainBranch_skips_empty_ci_variable_and_uses_next()
    {
        $this->clearCiVars();
        putenv('GITHUB_BASE_REF=');
        putenv('CI_MERGE_REQUEST_TARGET_BRANCH_NAME=stable');

        $this->assertSame('stable', (new FileUtils())->detectMainBranch());
    }

    /** @test */
    function detectMainBranch_prefers_earlier_ci_variables_in_the_list()
    {
        $this->clearCiVars();
        putenv('GITHUB_BASE_REF=gh-base');
        putenv('CI_MERGE_REQUEST_TARGET_BRANCH_NAME=gl-base');

        $this->assertSame('gh-base', (new FileUtils())->detectMainBranch());
    }

    /**
     * Integration: inits a real git repo on disk (initGitRepoWithMainBranch).
     *
     * @test
     * @group git
     */
    function detectMainBranch_returns_branch_from_git_symbolic_ref()
    {
        $this->clearCiVars();
        $this->initGitRepoWithMainBranch('custom-main');
        shell_exec(sprintf(
            'git -C %s symbolic-ref refs/remotes/origin/HEAD refs/remotes/origin/custom-main 2>&1',
            escapeshellarg($this->detectMainBranchTempDir)
        ));

        $this->assertSame('custom-main', (new FileUtils())->detectMainBranch());
    }

    /**
     * Integration: inits a real git repo on disk (initGitRepoWithMainBranch).
     *
     * @test
     * @group git
     */
    function detectMainBranch_falls_back_to_master_when_no_ci_and_no_symbolic_ref()
    {
        $this->clearCiVars();
        $this->initGitRepoWithMainBranch('master');

        $this->assertSame('master', (new FileUtils())->detectMainBranch());
    }

    /**
     * Integration: inits a real git repo on disk (initGitRepoWithMainBranch).
     *
     * @test
     * @group git
     */
    function detectMainBranch_falls_back_to_main_when_master_not_present()
    {
        $this->clearCiVars();
        $this->initGitRepoWithMainBranch('main');

        $this->assertSame('main', (new FileUtils())->detectMainBranch());
    }

    /**
     * Integration: creates a temp dir, isolates git env and shells out to git.
     *
     * @test
     * @group git
     */
    function detectMainBranch_returns_null_when_no_detection_succeeds()
    {
        $this->clearCiVars();
        $this->isolateFromParentGitEnv();
        $this->detectMainBranchTempDir = sys_get_temp_dir() . '/githooks_nobranch_' . uniqid();
        mkdir($this->detectMainBranchTempDir, 0755, true);
        $this->detectMainBranchCwd = getcwd() ?: sys_get_temp_dir();
        chdir($this->detectMainBranchTempDir);

        $this->assertNull((new FileUtils())->detectMainBranch());
    }

    private function clearCiVars(): void
    {
        foreach (self::CI_VARS as $var) {
            putenv($var);
        }
    }

    private function isolateFromParentGitEnv(): void
    {
        foreach (self::GIT_ENV_VARS as $var) {
            if (!array_key_exists($var, $this->savedGitEnv)) {
                $this->savedGitEnv[$var] = getenv($var);
            }
            putenv($var);
        }
    }

    private function initGitRepoWithMainBranch(string $branchName): void
    {
        $this->isolateFromParentGitEnv();
        $this->detectMainBranchTempDir = sys_get_temp_dir() . '/githooks_branch_' . uniqid();
        mkdir($this->detectMainBranchTempDir, 0755, true);
        $dir = escapeshellarg($this->detectMainBranchTempDir);
        shell_exec("git -C $dir init --quiet -b $branchName 2>&1 || git -C $dir init --quiet 2>&1");
        shell_exec("git -C $dir checkout -b $branchName 2>&1 || true");
        shell_exec("git -C $dir config user.email test@example.com 2>&1");
        shell_exec("git -C $dir config user.name Test 2>&1");
        file_put_contents($this->detectMainBranchTempDir . '/README', 'x');
        shell_exec("git -C $dir add README 2>&1");
        shell_exec("git -C $dir commit --quiet -m initial 2>&1");
        $this->detectMainBranchCwd = getcwd() ?: sys_get_temp_dir();
        chdir($this->detectMainBranchTempDir);
    }

    private function removeRecursive(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = scandir($dir);
        if ($items === false) {
            return;
        }
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . DIRECTORY_SEPARATOR . $item;
            if (is_dir($path) && !is_link($path)) {
                $this->removeRecursive($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }

    /**
     * @test
     *
     * Drive with an UPPERCASE extension in the filter and a lowercase file
     * on disk. Without the strtolower over the filter set, the lookup
     * `extSet['php']` would miss because `extSet` only contains 'PHP'.
     */
    public function expand_directory_filter_is_lowercased_for_lookup(): void
    {
        $dir = sys_get_temp_dir() . '/expand-dir-' . uniqid('', true);
        mkdir($dir, 0755, true);
        try {
            file_put_contents($dir . '/lower.php', '<?php');
            file_put_contents($dir . '/ignored.txt', 'x');

            $utils = new \Wtyd\Alfil\Utils\FileUtils();
            $found = $utils->expandDirectory($dir, ['PHP']); // uppercase filter

            $this->assertCount(1, $found, 'lower.php matches the PHP filter (case-insensitive)');
            $this->assertStringEndsWith('/lower.php', $found[0]);
        } finally {
            $this->removeRecursive($dir);
        }
    }

    /**
     * @test
     *
     * Drive with a lowercase filter and an UPPERCASE file extension on
     * disk. Without strtolower over the entry extension, the lookup
     * `extSet['PHP']` would miss because `extSet` only contains 'php'.
     */
    public function expand_directory_entry_extension_is_lowercased_for_lookup(): void
    {
        $dir = sys_get_temp_dir() . '/expand-dir-' . uniqid('', true);
        mkdir($dir, 0755, true);
        try {
            // Filesystem on linux preserves filename case.
            file_put_contents($dir . '/UPPER.PHP', '<?php');
            file_put_contents($dir . '/ignored.txt', 'x');

            $utils = new \Wtyd\Alfil\Utils\FileUtils();
            $found = $utils->expandDirectory($dir, ['php']); // lowercase filter

            $this->assertCount(1, $found, 'UPPER.PHP matches the php filter (case-insensitive)');
            $this->assertStringEndsWith('/UPPER.PHP', $found[0]);
        } finally {
            $this->removeRecursive($dir);
        }
    }
    /**
     * @test
     *
     * The files come back sorted by path, whatever order the filesystem lists
     * them in. The fixture is created in an order that is neither ascending nor
     * descending, so a filesystem that lists by creation order, or by its
     * reverse, does not hand it back sorted by accident.
     */
    public function expand_directory_returns_the_files_sorted_by_path(): void
    {
        // With `/` on Windows too, as the files come back.
        $dir = str_replace('\\', '/', sys_get_temp_dir()) . '/expand-dir-' . uniqid('', true);
        mkdir($dir . '/sub', 0755, true);
        try {
            foreach (['d.php', 'a.php', 'sub/c.php', 'b.php', 'f.php', 'sub/e.php'] as $name) {
                file_put_contents($dir . '/' . $name, '<?php');
            }

            $found = (new \Wtyd\Alfil\Utils\FileUtils())->expandDirectory($dir, []);

            $this->assertSame(
                [
                    $dir . '/a.php',
                    $dir . '/b.php',
                    $dir . '/d.php',
                    $dir . '/f.php',
                    $dir . '/sub/c.php',
                    $dir . '/sub/e.php',
                ],
                $found
            );
        } finally {
            $this->removeRecursive($dir);
        }
    }
}
