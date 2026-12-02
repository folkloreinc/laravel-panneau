<?php

namespace Panneau\Tests\Feature\Console;

use Illuminate\Filesystem\Filesystem;
use Panneau\Rector\ProjectClasses;
use Panneau\Tests\TestCase;
use Panneau\Upgrade\Audit;
use Panneau\Upgrade\Codebase;
use Panneau\Upgrade\Extensions;
use Panneau\Upgrade\Finding;
use Panneau\Upgrade\Legacy\LaravelFolklore;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use TestApp\UpgradeExtensions\CallSyntaxExtension;
use TestApp\UpgradeExtensions\ConstructorThrowsExtension;
use TestApp\UpgradeExtensions\FolkloreExtension;
use TestApp\UpgradeExtensions\NoNamespaceExtension;
use TestApp\UpgradeExtensions\NotAConversionExtension;
use TestApp\UpgradeExtensions\ObjectArgumentExtension;
use TestApp\UpgradeExtensions\OtherWidgetsExtension;
use TestApp\UpgradeExtensions\PanneauClassExtension;
use TestApp\UpgradeExtensions\ThrowingExtension;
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
        $this->assertSame([], $extensions->errors);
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
        $this->assertSame([[self::class, 'acme/laravel-widgets', "it doesn't extend Panneau\\Upgrade\\Extension"]], $extensions->errors);
    }

    /**
     * @return array<string, array{class-string, string}>
     */
    public static function brokenExtensions(): array
    {
        return [
            'a class the autoloader can\'t load' => ['App\\Upgrade\\MissingExtension', "the project's autoloader can't load it"],
            'a constructor that throws' => [ConstructorThrowsExtension::class, 'not configured'],
            'a method that throws' => [ThrowingExtension::class, 'no fields today'],
            'fields that are not conversions' => [NotAConversionExtension::class, 'fields() is not a list'],
            'a call written as a string' => [CallSyntaxExtension::class, 'fields()[0] (Acme\\Widgets\\Fields\\Caption): calls has a key that is not a method name, "localized:false"'],
            'an argument that is not a literal' => [ObjectArgumentExtension::class, 'fields()[0] (Acme\\Widgets\\Fields\\Caption): the arguments of accept() are not a list of literals'],
            'a field class of Panneau' => [PanneauClassExtension::class, 'fields()[0] (Panneau\\Fields\\Text): class is a class of Panneau, which 1.x converts itself'],
            'a field class without a namespace' => [NoNamespaceExtension::class, 'fields()[0] (Caption): class has no namespace'],
        ];
    }

    #[DataProvider('brokenExtensions')]
    public function test_an_extension_that_cant_be_used_is_left_out_with_the_reason(string $class, string $reason): void
    {
        $project = $this->project(['packages' => [['name' => 'acme/broken', 'extra' => ['panneau' => ['upgrade' => [$class]]]]]]);
        $extensions = Extensions::of($project);

        $this->assertSame([LaravelFolklore::class], self::classes($extensions));
        $this->assertSame([[$class, 'acme/broken', $reason]], $extensions->errors);
        $finding = (new Audit(new Codebase($project, new Filesystem)))->section('packages')->find('extra.panneau.upgrade of acme/broken');
        $this->assertNotNull($finding);
        $this->assertSame("manual: the upgrade extension {$class} can't be used ({$reason}): --check goes on without it, the Rector rules stop until it is fixed or removed", $finding->target);
    }

    public function test_the_fallback_stays_when_the_extension_of_laravel_folklore_cant_be_used(): void
    {
        $extensions = Extensions::of($this->project(['packages' => [
            ['name' => 'folklore/laravel-folklore', 'extra' => ['panneau' => ['upgrade' => [ThrowingExtension::class]]]],
        ]]));

        $this->assertSame([LaravelFolklore::class], self::classes($extensions));
        $this->assertCount(1, $extensions->errors);
    }

    public function test_the_rector_rules_stop_on_an_extension_that_cant_be_used(): void
    {
        $classes = new ProjectClasses($this->project(['packages' => [
            ['name' => 'acme/broken', 'extra' => ['panneau' => ['upgrade' => [ThrowingExtension::class]]]],
        ]]));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('- '.ThrowingExtension::class.', declared by acme/broken: no fields today');
        $classes->extensions();
    }

    public function test_the_check_lists_the_fields_of_an_extension_and_their_uses(): void
    {
        $this->assertSame('the Images field of acme/laravel-widgets 2', $this->finding('fields', 'Carousel extends Gallery (gallery)')->target);
        $this->assertSame('the Images field of acme/laravel-widgets 2', $this->finding('field-uses', 'Gallery ×2 (gallery)')->target);
        // laravel-folklore's own extension replaces what the upgrade knew of laravel-folklore 1.1
        $this->assertSame('PageSlug->localized(false), as laravel-folklore converts it', $this->finding('field-uses', 'PageSlug ×1 (page-slug)')->target);
    }

    public function test_the_check_reads_the_packages_static_setters_and_block_types_of_an_extension(): void
    {
        $this->assertSame('acme/laravel-widgets ^2.0', $this->finding('packages', 'acme/laravel-widgets ^1.2')->target);
        $provider = $this->finding('providers', 'AppServiceProvider');
        $this->assertSame("'disk' in config/widgets.php", $provider->detail('Gallery::setDisk()')?->target);
        // A static setter of a package of an extension, which 5.x doesn't have
        $this->assertSame('manual: 5.x has no static configuration', $provider->detail('Gallery::setThumbnails()')?->target);
        // What laravel-folklore 1.1's fallback says of contracts is left out with it
        $this->assertSame('manual: nothing: 5.x items are any object', $this->finding('contracts', 'Post implements ResourceItem')->target);
        $this->assertSame('manual: a Widget of acme/laravel-widgets 2', $this->finding('types', 'HeroBlock (hero) of Posts')->target);
    }

    public function test_each_extension_is_read_once(): void
    {
        OtherWidgetsExtension::$calls = 0;
        Extensions::of($this->project(['packages' => [
            ['name' => 'acme/other-widgets', 'extra' => ['panneau' => ['upgrade' => [OtherWidgetsExtension::class]]]],
        ]]));

        $this->assertSame(1, OtherWidgetsExtension::$calls);
    }

    public function test_the_first_extension_that_gives_a_field_class_wins_and_check_says_so(): void
    {
        // Packages in the order of installed.json, then the project
        $project = $this->project(['packages' => [
            ['name' => 'acme/laravel-widgets', 'extra' => ['panneau' => ['upgrade' => [WidgetsExtension::class]]]],
        ]], ['extra' => ['panneau' => ['upgrade' => [OtherWidgetsExtension::class]]]]);
        $extensions = Extensions::of($project);

        $this->assertSame([['Acme\\Widgets\\Fields\\Caption', 'acme/laravel-widgets', 'acme/other-widgets']], $extensions->duplicates());
        $this->assertSame(['localized' => [false]], $extensions->conversion('Acme\\Widgets\\Fields\\Caption')['calls'] ?? null);
        $finding = (new Audit(new Codebase($project, new Filesystem)))->section('packages')->find('Acme\\Widgets\\Fields\\Caption in two upgrade extensions');
        $this->assertNotNull($finding);
        $this->assertSame('manual: the conversion of acme/laravel-widgets is used, not that of acme/other-widgets (packages in the order of vendor/composer/installed.json, then the project): remove it from one of them', $finding->target);
    }

    public function test_each_base_of_block_types_keeps_the_target_of_its_extension(): void
    {
        $extensions = new Extensions([new WidgetsExtension, new OtherWidgetsExtension]);
        $target = fn (string $extends): string => $extensions->blockTypeTarget(fn (string $base): bool => $base === $extends);

        $this->assertSame('a Widget of acme/laravel-widgets 2', $target('Acme\\Widgets\\Resources\\WidgetType'));
        $this->assertSame('an Other block of acme/other-widgets', $target('Acme\\Other\\Resources\\OtherType'));
        // A block type that its name tells apart
        $this->assertSame('a BlockType of the Repeater of the blocks', $target('App\\Panneau\\Types\\Resource'));
    }

    public function test_a_block_type_named_so_becomes_one_of_laravel_folklore_in_a_project_that_requires_it(): void
    {
        $named = fn (Extensions $extensions): string => $extensions->blockTypeTarget(fn (string $base): bool => false);
        $folklore = 'a BlockType of the Repeater of the blocks (BlockTypes::register() of laravel-folklore 2)';

        $this->assertSame($folklore, $named(Extensions::of($this->project(null, ['require' => ['folklore/laravel-folklore' => '^1.1']]))));
        $this->assertSame($folklore, $named(Extensions::of($this->project(null, ['require-dev' => ['folklore/laravel-folklore' => '^1.1']]))));
        $this->assertSame($folklore, $named(Extensions::of($this->project(['packages' => [['name' => 'folklore/laravel-folklore', 'version' => '1.1.8']]]))));
        $this->assertSame('a BlockType of the Repeater of the blocks', $named(Extensions::of($this->project(null, ['require' => ['laravel/framework' => '^13.0']]))));
        // Once laravel-folklore declares its own extension, it says what its block types become
        $this->assertSame('a BlockType of the Repeater of the blocks', $named(Extensions::of($this->project(['packages' => [
            ['name' => 'folklore/laravel-folklore', 'extra' => ['panneau' => ['upgrade' => [FolkloreExtension::class]]]],
        ]]))));
    }
}
