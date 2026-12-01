<?php

namespace Panneau\Tests\Feature\Console;

use App\Boot\Media;
use Error;
use Panneau\Support\Facade as Panneau;
use Panneau\Tests\TestCase;
use Panneau\Upgrade\Shims\V1Nothing;
use Panneau\Upgrade\Shims\V1Shims;
use Panneau\Upgrade\V1;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * A 1.x project boots while it is upgraded, so that `--check` can run (#192, #196): each test
 * runs in its own process, since the shims declare interfaces.
 */
#[RunTestsInSeparateProcesses]
class UpgradeBootTest extends TestCase
{
    protected function setUp(): void
    {
        $_SERVER['argv'] = $this->name() === 'test_nothing_is_shimmed_otherwise'
            ? ['artisan', 'serve']
            : ['artisan', 'panneau:install', '--upgrade', '--check'];

        parent::setUp();
    }

    public function test_the_1x_contracts_load_while_the_project_is_upgraded(): void
    {
        require __DIR__.'/../../fixture/upgrade/boot/Media.php';

        $this->assertInstanceOf('Panneau\\Contracts\\ResourceItem', new Media);
        foreach (array_keys(V1::CONTRACTS) as $contract) {
            $this->assertTrue(interface_exists($contract), $contract);
        }
    }

    public function test_the_1x_routes_load_while_the_project_is_upgraded(): void
    {
        require __DIR__.'/../../fixture/upgrade/v1.3/routes/panneau.php';

        $this->assertInstanceOf(V1Nothing::class, Panneau::router());
        $this->assertNull(Panneau::resource('nothing'));
        $this->assertFalse($this->app['router']->has('panneau.home'));
    }

    public function test_nothing_is_shimmed_otherwise(): void
    {
        $this->assertFalse(interface_exists('Panneau\\Contracts\\ResourceItem'));
        $this->expectException(Error::class);
        Panneau::router();
    }

    public function test_the_command_lines_that_turn_the_shims_on(): void
    {
        $this->assertTrue(V1Shims::requested(['artisan', 'panneau:install', '--upgrade']));
        $this->assertTrue(V1Shims::requested(['artisan', 'panneau:install', '--check', '--upgrade']));
        $this->assertFalse(V1Shims::requested(['artisan', 'panneau:install']));
        $this->assertFalse(V1Shims::requested(['artisan', 'migrate', '--check']));
        // composer require, before the upgrade: a 1.x config
        $this->assertTrue(V1Shims::requested(['artisan', 'package:discover', '--ansi'], ['routes' => ['prefix' => 'panneau']]));
        $this->assertFalse(V1Shims::requested(['artisan', 'package:discover', '--ansi'], ['path' => 'panneau']));
        $this->assertFalse(V1Shims::requested([]));
    }

    public function test_the_shims_declare_every_1x_contract(): void
    {
        $code = (string) file_get_contents(__DIR__.'/../../../src/Panneau/Upgrade/Shims/v1-contracts.php');
        preg_match_all('/^    interface (\w+) \{\}$/m', $code, $matches);

        $this->assertEqualsCanonicalizing(
            array_map(fn (string $contract): string => class_basename($contract), array_keys(V1::CONTRACTS)),
            $matches[1],
        );
    }
}
