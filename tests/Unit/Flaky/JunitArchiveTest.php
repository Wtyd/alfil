<?php

declare(strict_types=1);

namespace Tests\Unit\Flaky;

use Tests\Utils\TestCase\UnitTestCase;
use Wtyd\Alfil\Flaky\JunitArchive;

/**
 * `--keep-junit=DIR`: table D of tests/Unit/Flaky/factors.md — the state the
 * directory is found in (K3), the job names (K5) and what counts as a file
 * left by an earlier run (K6).
 */
class JunitArchiveTest extends UnitTestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/alfil-junit-archive-' . uniqid();
        mkdir($this->root, 0777, true);
    }

    protected function tearDown(): void
    {
        $this->remove($this->root);
    }

    // ── K5: job names ─────────────────────────────────────────────────────

    /**
     * @test
     * @dataProvider fileNames
     */
    public function it_names_the_file_after_the_job_and_the_pass(string $job, int $pass, string $expected): void
    {
        $this->assertSame($expected, JunitArchive::fileName($job, $pass));
    }

    /**
     * @return array<string, array{string, int, string}>
     */
    public function fileNames(): array
    {
        return [
            'plain name'                    => ['tests', 1, 'tests.pass-1.xml'],
            'a pass of two digits'          => ['tests', 10, 'tests.pass-10.xml'],
            'underscore, dash and dot stay' => ['unit_tests-8.1', 2, 'unit_tests-8.1.pass-2.xml'],
            'a space'                       => ['Phpunit Unit', 3, 'Phpunit-Unit.pass-3.xml'],
            'a path separator'              => ['api/tests', 1, 'api-tests.pass-1.xml'],
            'a backslash'                   => ['api\\tests', 1, 'api-tests.pass-1.xml'],
            'a way out of the directory'    => ['../../etc/tests', 1, '..-..-etc-tests.pass-1.xml'],
            'shell metacharacters'          => ['a;b$(c)|d', 1, 'a-b--c--d.pass-1.xml'],
            'a multibyte letter, per byte'  => ['año', 1, 'a--o.pass-1.xml'],
            'a numeric name'                => ['123', 4, '123.pass-4.xml'],
        ];
    }

    /** @test */
    public function two_jobs_that_would_share_a_file_name_are_refused_before_the_directory_is_touched(): void
    {
        $dir = $this->root . '/kept';

        $problem = (new JunitArchive($dir))->prepare(['api/tests', 'lint', 'api-tests']);

        $this->assertSame(
            "--keep-junit: jobs 'api/tests' and 'api-tests' would both be kept as 'api-tests.pass-N.xml'. Rename one of them.",
            $problem
        );
        $this->assertDirectoryDoesNotExist($dir);
    }

    /**
     * @test
     * @dataProvider distinctNames
     *
     * @param string[] $jobs
     */
    public function names_that_stay_apart_once_made_safe_are_accepted(array $jobs): void
    {
        $this->assertNull((new JunitArchive($this->root . '/kept'))->prepare($jobs));
    }

    /**
     * @return array<string, array{string[]}>
     */
    public function distinctNames(): array
    {
        return [
            'one job'                         => [['tests']],
            'one a prefix of the other'       => [['tests', 'tests-unit']],
            'differ by a kept character'      => [['a_b', 'a-b', 'a.b']],
            'numeric names'                   => [['123', '124']],
        ];
    }

    // ── K3: the state the directory is found in ───────────────────────────

    /** @test */
    public function a_missing_directory_is_created_with_its_parents(): void
    {
        $dir = $this->root . '/reports/passes';

        $this->assertNull((new JunitArchive($dir))->prepare(['tests']));
        $this->assertDirectoryExists($dir);
    }

    /** @test */
    public function an_empty_directory_is_used_as_it_is(): void
    {
        $this->assertNull((new JunitArchive($this->root))->prepare(['tests']));
        $this->assertSame([], $this->entries($this->root));
    }

    /** @test */
    public function a_regular_file_in_its_place_is_refused(): void
    {
        $file = $this->root . '/kept';
        file_put_contents($file, 'not a directory');

        $this->assertSame("--keep-junit: '$file' is not a directory.", (new JunitArchive($file))->prepare(['tests']));
        $this->assertSame('not a directory', file_get_contents($file));
    }

    /** @test */
    public function a_directory_that_cannot_be_created_is_refused(): void
    {
        file_put_contents($this->root . '/file', '');
        $dir = $this->root . '/file/kept';

        $this->assertSame("--keep-junit: cannot create directory '$dir'.", (new JunitArchive($dir))->prepare(['tests']));
    }

    /** @test */
    public function a_directory_that_cannot_be_written_to_is_refused(): void
    {
        if (DIRECTORY_SEPARATOR === '\\' || (function_exists('posix_getuid') && posix_getuid() === 0)) {
            $this->markTestSkipped('A read-only directory stops neither Windows nor root.');
        }
        $dir = $this->root . '/readonly';
        mkdir($dir, 0555);

        try {
            $problem = (new JunitArchive($dir))->prepare(['tests']);
        } finally {
            chmod($dir, 0755);
        }

        $this->assertSame("--keep-junit: directory '$dir' is not writable.", $problem);
    }

    // ── K6: what an earlier run left ──────────────────────────────────────

    /**
     * The pathogenic class: an earlier run with more passes. Its files would
     * sit beside this run's as if they were passes of it. Only what carries
     * the exact name of a pass of one of these jobs is removed.
     *
     * @test
     * @dataProvider leftovers
     */
    public function it_removes_only_the_pass_files_of_its_own_jobs(string $entry, bool $isDirectory, bool $survives): void
    {
        $path = $this->root . '/' . $entry;
        $isDirectory ? mkdir($path) : file_put_contents($path, 'earlier run');
        file_put_contents($this->root . '/notes.txt', 'mine');

        $this->assertNull((new JunitArchive($this->root))->prepare(['tests', 'api/tests', 'a.b', '123']));

        $expected = $survives ? ['notes.txt', $entry] : ['notes.txt'];
        sort($expected);
        $this->assertSame($expected, $this->entries($this->root));
    }

    /**
     * @return array<string, array{string, bool, bool}>
     */
    public function leftovers(): array
    {
        return [
            'a pass of this run'                  => ['tests.pass-1.xml', false, false],
            'a pass beyond this run'              => ['tests.pass-7.xml', false, false],
            'a pass of two digits'                => ['tests.pass-12.xml', false, false],
            'a job whose name was made safe'      => ['api-tests.pass-2.xml', false, false],
            'a job with a dot in its name'        => ['a.b.pass-1.xml', false, false],
            'a job with a numeric name'           => ['123.pass-1.xml', false, false],
            'the dot of the name is literal'      => ['aXb.pass-1.xml', false, true],
            'the dot before pass is literal'      => ['testsXpass-1.xml', false, true],
            'something before the name'           => ['xtests.pass-1.xml', false, true],
            'something after the extension'       => ['tests.pass-1.xml.bak', false, true],
            'no pass number'                      => ['tests.pass-.xml', false, true],
            'a pass that is not a number'         => ['tests.pass-one.xml', false, true],
            'another extension'                   => ['tests.pass-1.json', false, true],
            'a job that is not in this run'       => ['other.pass-1.xml', false, true],
            'a directory with the name of a pass' => ['tests.pass-3.xml', true, true],
        ];
    }

    // ── store() ───────────────────────────────────────────────────────────

    /** @test */
    public function it_copies_the_file_byte_for_byte(): void
    {
        $junit = $this->root . '/junit.xml';
        $bytes = "<testsuites>\xC3\x28 not utf-8, not xml\x00\n";
        file_put_contents($junit, $bytes);
        $archive = new JunitArchive($this->root . '/kept');
        $archive->prepare(['api/tests']);

        $this->assertTrue($archive->store('api/tests', 2, $junit));

        $this->assertSame(['api-tests.pass-2.xml'], $this->entries($this->root . '/kept'));
        $this->assertSame($bytes, file_get_contents($this->root . '/kept/api-tests.pass-2.xml'));
        $this->assertSame($bytes, file_get_contents($junit), 'the declared file stays where the tool wrote it');
    }

    /** @test */
    public function each_pass_gets_its_own_file(): void
    {
        $junit = $this->root . '/junit.xml';
        $archive = new JunitArchive($this->root . '/kept');
        $archive->prepare(['tests']);

        foreach ([1 => 'first', 2 => 'second'] as $pass => $content) {
            file_put_contents($junit, $content);
            $archive->store('tests', $pass, $junit);
        }

        $this->assertSame(
            ['first', 'second'],
            [file_get_contents($this->root . '/kept/tests.pass-1.xml'), file_get_contents($this->root . '/kept/tests.pass-2.xml')]
        );
    }

    /** @test */
    public function a_copy_that_cannot_be_made_is_reported_not_thrown(): void
    {
        $archive = new JunitArchive($this->root . '/kept');
        $archive->prepare(['tests']);

        $this->assertFalse($archive->store('tests', 1, $this->root . '/never-written.xml'));
        $this->assertSame([], $this->entries($this->root . '/kept'));
    }

    /**
     * @return string[] sorted
     */
    private function entries(string $dir): array
    {
        return array_values(array_diff(scandir($dir) ?: [], ['.', '..']));
    }

    private function remove(string $path): void
    {
        if (is_dir($path) && !is_link($path)) {
            foreach ($this->entries($path) as $entry) {
                $this->remove($path . '/' . $entry);
            }
            rmdir($path);
            return;
        }
        unlink($path);
    }
}
