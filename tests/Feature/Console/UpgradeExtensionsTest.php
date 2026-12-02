<?php

namespace Panneau\Tests\Feature\Console;

use Illuminate\Filesystem\Filesystem;
use Panneau\Tests\TestCase;
use Panneau\Upgrade\Audit;
use Panneau\Upgrade\Codebase;
use Panneau\Upgrade\Extensions;
use Panneau\Upgrade\Finding;
use Panneau\Upgrade\Legacy\LaravelFolklore;
use TestApp\UpgradeExtensions\FolkloreExtension;
use TestApp\UpgradeExtensions\WidgetsExtension;

/**
 * Extensions of the upgrade (#348): `--check` reads what the packages a project installed
 * declare under `extra.panneau.upgrade` (tests/fixture/upgrade/extension).
 */
class UpgradeExtensionsTest extends TestCase
{
    private const PROJECT = __DIR__.'/../../fixture/upgrade/extension';

    private string $temporary;

    protected function tearDown(): void
    {
        if (isset($this->temporary)) {
            (new Filesystem)->deleteDirectory($this->temporary);
        }

        parent::tearDown();
    }

    private function audit(): Audit
    {
        return new Audit(new Codebase(self::PROJECT, new Filesystem));
    }

    private function finding(string $section, string $subject): Finding
    {
        $finding = $this->audit()->section($section)->find($subject);
        $this->assertNotNull($finding, sprintf('No "%s" in %s.', $subject, $section));

        return $finding;
    }

    /**
     * A project with these `composer.json` and `vendor/composer/installed.json`.
     *
     * @param  array<array-key, mixed>|null  $installed
     * @param  array<string, mixed>  $composer
     */
    private function project(?array $installed, array $composer = []): string
    {
        $this->temporary = sys_get_temp_dir().'/panneau-extensions-'.bin2hex(random_bytes(4));
        $files = new Filesystem;
        $files->ensureDirectoryExists($this->temporary.'/vendor/composer');
        $files->put($this->temporary.'/composer.json', (string) json_encode($composer));
        if ($installed !== null) {
            $files->put($this->temporary.'/vendor/composer/installed.json', (string) json_encode($installed));
        }

        return $this->temporary;
    }

    /**
     * @return list<class-string>
     */
    private static function classes(Extensions $extensions): array
    {
        return array_map(fn (object $extension): string => $extension::class, $extensions->extensions);
    }

    public function test_the_extensions_of_the_installed_packages_and_of_the_project_are_found(): void
    {
        $extensions = Extensions::of(self::PROJECT);

        $this->assertSame([WidgetsExtension::class, FolkloreExtension::class], self::classes($extensions));
        $this->assertSame([['App\\Upgrade\\MissingExtension', 'example/widgets-site']], $extensions->errors);
    }

    public function test_laravel_folklore_1_1_is_converted_as_before_until_laravel_folklore_declares_an_extension(): void
    {
        $this->assertSame([LaravelFolklore::class], self::classes(Extensions::of($this->project(null))));
        $this->assertSame([LaravelFolklore::class], self::classes(Extensions::of($this->project(['packages' => [['name' => 'folklore/laravel-folklore']]]))));
    }

    public function test_composer_1_lists_the_packages_without_a_wrapper(): void
    {
        $extensions = Extensions::of($this->project([
            ['name' => 'acme/laravel-widgets', 'extra' => ['panneau' => ['upgrade' => [WidgetsExtension::class]]]],
        ]));

        $this->assertSame([WidgetsExtension::class, LaravelFolklore::class], self::classes($extensions));
    }

    public function test_a_project_declares_its_own_extensions(): void
    {
        $extensions = Extensions::of($this->project(null, ['extra' => ['panneau' => ['upgrade' => WidgetsExtension::class]]]));

        $this->assertSame([WidgetsExtension::class, LaravelFolklore::class], self::classes($extensions));
    }

    public function test_a_class_that_is_not_an_extension_is_an_error(): void
    {
        $extensions = Extensions::of($this->project(['packages' => [
            ['name' => 'acme/laravel-widgets', 'extra' => ['panneau' => ['upgrade' => [self::class]]]],
        ]]));

        $this->assertSame([LaravelFolklore::class], self::classes($extensions));
        $this->assertSame([[self::class, 'acme/laravel-widgets']], $extensions->errors);
    }

    public function test_the_check_lists_the_fields_of_an_extension_and_their_uses(): void
    {
        $this->assertSame('the Images field of acme/laravel-widgets 2', $this->finding('fields', 'Carousel extends Gallery (gallery)')->target);
        $this->assertSame('the Images field of acme/laravel-widgets 2', $this->finding('field-uses', 'Gallery ×2 (gallery)')->target);
        // laravel-folklore's own extension replaces what the upgrade knew of laravel-folklore 1.1
        $this->assertSame('PageSlug->localized(false), as laravel-folklore converts it', $this->finding('field-uses', 'PageSlug ×1 (page-slug)')->target);
    }

    public function test_the_check_reads_the_packages_resolvers_contracts_and_block_types_of_an_extension(): void
    {
        $this->assertSame('acme/laravel-widgets ^2.0: its widgets are 5.x block types', $this->finding('packages', 'acme/laravel-widgets ^1.2')->target);
        $this->assertStringContainsString('App\\Upgrade\\MissingExtension is not a Panneau\\Upgrade\\Extension', $this->finding('packages', 'extra.panneau.upgrade of example/widgets-site')->target);
        $provider = $this->finding('providers', 'AppServiceProvider');
        $this->assertSame("'disk' in config/widgets.php", $provider->detail('Gallery::setDisk()')?->target);
        // A static setter of a package of an extension, which 5.x doesn't have
        $this->assertSame('manual: 5.x has no static configuration', $provider->detail('Gallery::setThumbnails()')?->target);
        $this->assertSame('manual: remove it: Item, which the class implements too, declares id()', $this->finding('contracts', 'Post implements ResourceItem')->target);
        $this->assertSame('manual: a Widget of acme/laravel-widgets 2', $this->finding('types', 'HeroBlock (hero) of Posts')->target);
    }
}
