<?php

namespace Tests\Doubles;

use PHPUnit\Framework\TestCase;
use Tests\Utils\Traits\FileSystemTrait;

/**
 * A test the way the system ones are, for another test to run: it makes its
 * folder, leaves a file in it and ends the way its method says.
 */
class TestInAFolder extends TestCase
{
    use FileSystemTrait;

    /**
     * @param int|string $dataName
     */
    public function __construct(string $method, $dataName, string $path)
    {
        parent::__construct($method, [], $dataName);

        $this->path = $path;
    }

    protected function setUp(): void
    {
        $this->deleteDirStructure();
        $this->createDirStructure();

        file_put_contents($this->path . '/witness', '');
    }

    protected function tearDown(): void
    {
        $this->deleteOrKeepDirStructure();
    }

    public function passes(): void
    {
        $this->assertFileExists($this->path . '/witness');
    }

    public function fails(): void
    {
        $this->fail('On purpose.');
    }

    public function throws(): void
    {
        throw new \RuntimeException('On purpose.');
    }

    public function skips(): void
    {
        $this->markTestSkipped('On purpose.');
    }
}
