<?php

namespace Panneau\Tests\Unit\Upgrade;

use Illuminate\Filesystem\Filesystem;
use Panneau\Upgrade\Legacy\LaravelFolklore;
use PHPUnit\Framework\TestCase;

class LaravelFolkloreTest extends TestCase
{
    private ?string $temporary = null;

    protected function tearDown(): void
    {
        if ($this->temporary !== null) {
            (new Filesystem)->deleteDirectory($this->temporary);
        }

        parent::tearDown();
    }

    public function test_a_block_type_named_so_becomes_one_of_laravel_folklore_in_a_project_that_requires_it(): void
    {
        $folklore = 'a BlockType of the Repeater of the blocks (BlockTypes::register() of laravel-folklore 2)';
        $default = 'a BlockType of the Repeater of the blocks';
        $named = fn (string $project): string => LaravelFolklore::blockTypeTarget(false, LaravelFolklore::isRequiredBy($project));

        // #364
        $this->assertSame($folklore, $named($this->project(['require' => ['folklore/laravel-folklore' => '^1.1']])));
        $this->assertSame($folklore, $named($this->project(['require-dev' => ['folklore/laravel-folklore' => '^1.1']])));
        $this->assertSame($folklore, $named($this->project([], ['packages' => [['name' => 'folklore/laravel-folklore', 'version' => '1.1.8']]])));
        // Composer 1 doesn't wrap the packages
        $this->assertSame($folklore, $named($this->project([], [['name' => 'folklore/laravel-folklore', 'version' => '1.1.8']])));
        $this->assertSame($default, $named($this->project(['require' => ['laravel/framework' => '^13.0']])));
        $this->assertSame($default, $named($this->project([])));
        // A block type that extends BlockWithBlocks, in any project
        $this->assertSame($folklore, LaravelFolklore::blockTypeTarget(true));
    }

    /**
     * @param  array<array-key, mixed>  $composer
     * @param  array<array-key, mixed>|null  $installed
     */
    private function project(array $composer, ?array $installed = null): string
    {
        $files = new Filesystem;
        if ($this->temporary !== null) {
            $files->deleteDirectory($this->temporary);
        }
        $this->temporary = sys_get_temp_dir().'/panneau-laravel-folklore-'.bin2hex(random_bytes(4));
        $files->ensureDirectoryExists($this->temporary.'/vendor/composer');
        $files->put($this->temporary.'/composer.json', (string) json_encode($composer));
        if ($installed !== null) {
            $files->put($this->temporary.'/vendor/composer/installed.json', (string) json_encode($installed));
        }

        return $this->temporary;
    }
}
