<?php

declare(strict_types=1);

namespace Tests\Unit\Build;

use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Tests\Utils\TestCase\UnitTestCase;

class ShippedCodeTest extends UnitTestCase
{
    /**
     * @test
     *
     * The .phar carries the directories box.json lists, and tests/ is not one
     * of them. A class of the tests named in any of those works for as long as
     * the suite is what runs the code, and is missing in the binary: the
     * doubles of the suite are put in by the tests (CreatesApplication), not
     * by the application.
     */
    public function what_the_phar_carries_does_not_name_the_tests(): void
    {
        $project = dirname(__DIR__, 3);
        $box = json_decode((string) file_get_contents($project . '/box.json'), true);
        $directories = array_values(array_diff($box['directories'], ['vendor']));

        $this->assertSame(['app', 'bootstrap', 'compat', 'config', 'src'], $directories);

        $naming = [];
        foreach ($directories as $directory) {
            $files = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($project . '/' . $directory, RecursiveDirectoryIterator::SKIP_DOTS)
            );
            foreach ($files as $file) {
                if (
                    $file->getExtension() === 'php'
                    && preg_match('/(?<![\w\\\\])Tests\\\\\w/', (string) file_get_contents($file->getPathname())) === 1
                ) {
                    $naming[] = $directory . substr($file->getPathname(), strlen($project . '/' . $directory));
                }
            }
        }

        $this->assertSame([], $naming);
    }
}
