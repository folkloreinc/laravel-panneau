<?php

namespace Panneau\Tests\Unit\Rector;

use Iterator;
use PHPUnit\Framework\Attributes\DataProvider;
use Rector\Testing\PHPUnit\AbstractRectorTestCase;

/**
 * The rules, run in a project that installed packages with extensions of the upgrade
 * (tests/fixture/upgrade/extension, #348): they convert the classes of those packages as the
 * extensions say.
 */
class RectorRulesWithExtensionsTest extends AbstractRectorTestCase
{
    private string $cwd;

    protected function setUp(): void
    {
        $this->cwd = (string) getcwd();
        chdir(__DIR__.'/../../fixture/upgrade/extension');

        parent::setUp();
    }

    protected function tearDown(): void
    {
        chdir($this->cwd);

        parent::tearDown();
    }

    #[DataProvider('provideData')]
    public function test(string $filePath): void
    {
        $this->doTestFile($filePath);
    }

    public static function provideData(): Iterator
    {
        return self::yieldFilesFromDirectory(__DIR__.'/ExtensionFixture');
    }

    public function provideConfigFilePath(): string
    {
        return __DIR__.'/../../../rector.php';
    }
}
