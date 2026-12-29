<?php

declare(strict_types=1);

namespace Tests\Unit\Windows;

use Tests\Doubles\FileUtilsFake;
use Tests\Utils\ConfigurationFileBuilder;
use Tests\Utils\TestCase\UnitTestCase;
use Wtyd\Alfil\Configuration\ConfigurationParser;
use Wtyd\Alfil\Execution\ExecutionContext;
use Wtyd\Alfil\Execution\InputFilesResolver;
use Wtyd\Alfil\Hooks\HookInstaller;
use Wtyd\Alfil\Hooks\PatternMatcher;
use Wtyd\Alfil\Output\Concerns\RelativizesFilePath;
use Wtyd\Alfil\Utils\FileUtils;

/**
 * One file, the ways Windows lets it be named: with `\`, with `/`, with both,
 * and with the drive letter in either case.
 *
 * Factor table: factors-windows.md, section B.
 *
 * @requires OS WIN
 */
class PathsOnWindowsTest extends UnitTestCase
{
    use WindowsSandbox;

    /** The project: the sandbox, as realpath() spells it. */
    private string $project;

    private string $previousCwd;

    protected function setUp(): void
    {
        $this->project = $this->makeSandbox('alfil-paths');
        $this->write('src/Foo.php', '<?php');
        $this->write('tests/Bar.php', '<?php');
        $this->write('qa/alfil.php', (new ConfigurationFileBuilder(''))
            ->withoutDefaults()
            ->addV3Job('phpstan_src', 'phpstan', ['paths' => ['src']])
            ->buildPhp());
        mkdir($this->project . '-other/src', 0777, true);
        file_put_contents($this->project . '-other/src/Foo.php', '<?php');
        $this->previousCwd = (string) getcwd();
        chdir($this->project);
    }

    protected function tearDown(): void
    {
        chdir($this->previousCwd);
        $this->removeTree($this->project . '-other');
        $this->removeSandbox();
    }

    /**
     * The spellings of a path of the project. `{project}` is the project with
     * `\`, `{project/}` with `/`, `{PROJECT}` with the drive letter in the
     * other case.
     */
    private function spell(string $template): string
    {
        $drive = $this->project[0];
        $otherCase = (ctype_upper($drive) ? strtolower($drive) : strtoupper($drive)) . substr($this->project, 1);

        return strtr($template, [
            '{project}'  => $this->project,
            '{project/}' => str_replace('\\', '/', $this->project),
            '{PROJECT}'  => $otherCase,
        ]);
    }

    /**
     * @test
     * @dataProvider pathsOfAReport
     *
     * I3. Code Climate and SARIF name a file of the project by its path from
     * the root, with `/`.
     */
    public function a_report_names_a_file_from_the_root_of_the_project(string $printedByTheTool, string $inTheReport): void
    {
        $host = new class {
            use RelativizesFilePath;

            public function call(string $path): string
            {
                return $this->relativizePath($path);
            }
        };

        $this->assertSame($this->spell($inTheReport), $host->call($this->spell($printedByTheTool)));
    }

    /** @return array<string, array{0: string, 1: string}> */
    public function pathsOfAReport(): array
    {
        return [
            'backslashes'                    => ['{project}\\src\\Foo.php', 'src/Foo.php'],
            'slashes'                        => ['{project/}/src/Foo.php', 'src/Foo.php'],
            'mixed'                          => ['{project}/src\\Foo.php', 'src/Foo.php'],
            'drive letter in the other case' => ['{PROJECT}\\src\\Foo.php', 'src/Foo.php'],
            'relative, backslashes'          => ['src\\Foo.php', 'src/Foo.php'],
            'relative, slashes'              => ['src/Foo.php', 'src/Foo.php'],
            'sibling with the same prefix'   => ['{project}-other\\src\\Foo.php', '{project/}-other/src/Foo.php'],
            'outside the project'            => ['C:\\Windows\\win.ini', 'C:/Windows/win.ini'],
        ];
    }

    /**
     * @test
     * @dataProvider filesGivenToARun
     *
     * `--files` takes the file however it is written, and hands it on with `/`.
     */
    public function a_file_is_accepted_however_it_is_written(string $given, string $accepted): void
    {
        $resolver = new InputFilesResolver(new FileUtils(), new PatternMatcher());

        $resolution = $resolver->resolve($this->spell($given), null, null, $this->project);

        $this->assertSame([$this->spell($accepted)], $resolution->getValid());
    }

    /** @return array<string, array{0: string, 1: string}> */
    public function filesGivenToARun(): array
    {
        return [
            'absolute, backslashes' => ['{project}\\src\\Foo.php', '{project/}/src/Foo.php'],
            'absolute, slashes'     => ['{project/}/src/Foo.php', '{project/}/src/Foo.php'],
            'absolute, mixed'       => ['{project}/src\\Foo.php', '{project/}/src/Foo.php'],
            'relative, backslashes' => ['src\\Foo.php', 'src/Foo.php'],
            'relative, slashes'     => ['src/Foo.php', 'src/Foo.php'],
            'relative, with a dot'  => ['.\\src\\Foo.php', './src/Foo.php'],
        ];
    }

    /**
     * @test
     * @dataProvider filesAgainstTheJobPaths
     *
     * I2. A file is under the `paths` of a job whatever spelling names it.
     */
    public function a_file_is_under_a_job_path_whatever_spelling_names_it(string $file, string $cwd, bool $matches): void
    {
        $file = $this->spell($file);
        $fileUtils = new FileUtilsFake();
        $fileUtils->setModifiedfiles([$file]);
        $fileUtils->setFilesThatShouldBeFoundInDirectories(['src/Foo.php']);

        $context = ExecutionContext::forFastMode($fileUtils)->withCwd($this->spell($cwd));

        $this->assertSame($matches ? [$file] : [], $context->filterFilesForPaths(['src']));
    }

    /** @return array<string, array{0: string, 1: string, 2: bool}> */
    public function filesAgainstTheJobPaths(): array
    {
        return [
            'backslashes'                          => ['{project}\\src\\Foo.php', '{project}', true],
            'slashes'                              => ['{project/}/src/Foo.php', '{project}', true],
            'mixed'                                => ['{project}/src\\Foo.php', '{project}', true],
            'dot-dot with backslashes'             => ['{project}\\tests\\..\\src\\Foo.php', '{project}', true],
            'drive letter in the other case'       => ['{PROJECT}\\src\\Foo.php', '{project}', true],
            'working directory in the other case'  => ['{project}\\src\\Foo.php', '{PROJECT}', true],
            'working directory with slashes'       => ['{project}\\src\\Foo.php', '{project/}', true],
            'relative, backslashes'                => ['src\\Foo.php', '{project}', true],
            'outside the path'                     => ['{project}\\tests\\Bar.php', '{project}', false],
            'sibling project with the same prefix' => ['{project}-other\\src\\Foo.php', '{project}', false],
            'dot-dot walking out'                  => ['{project}\\src\\..\\tests\\Bar.php', '{project}', false],
        ];
    }

    /**
     * @test
     * @dataProvider configArguments
     */
    public function the_configuration_file_is_found_however_config_names_it(string $argument): void
    {
        $result = (new ConfigurationParser($this->project))->parse($this->spell($argument));

        $this->assertSamePath($this->project . '/qa/alfil.php', $result->getFilePath());
        $this->assertSame([], $result->getValidation()->getErrors());
    }

    /** @return array<string, array{0: string}> */
    public function configArguments(): array
    {
        return [
            'absolute, backslashes' => ['{project}\\qa\\alfil.php'],
            'absolute, slashes'     => ['{project/}/qa/alfil.php'],
            'relative, backslashes' => ['qa\\alfil.php'],
            'relative, slashes'     => ['qa/alfil.php'],
        ];
    }

    /**
     * @test
     * @dataProvider configsOfAHook
     *
     * The path a hook script carries runs under Git's `sh`: inside the project
     * it is relative and written with `/`.
     */
    public function a_hook_names_its_configuration_for_sh(string $given, string $inTheScript): void
    {
        $this->assertSame(
            $this->spell($inTheScript),
            (new HookInstaller($this->project))->scriptConfigPath($this->spell($given))
        );
    }

    /** @return array<string, array{0: string, 1: string}> */
    public function configsOfAHook(): array
    {
        return [
            'relative, slashes'           => ['qa/alfil.php', 'qa/alfil.php'],
            'relative, backslashes'       => ['qa\\alfil.php', 'qa/alfil.php'],
            'absolute, inside'            => ['{project}\\qa\\alfil.php', 'qa/alfil.php'],
            'absolute, inside, slashes'   => ['{project/}/qa/alfil.php', 'qa/alfil.php'],
            'absolute, the other case'    => ['{PROJECT}\\qa\\alfil.php', 'qa/alfil.php'],
        ];
    }
}
