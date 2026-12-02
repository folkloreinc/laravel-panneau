<?php

namespace TestApp\UpgradeExtensions;

use Panneau\Upgrade\Extension;
use Panneau\Upgrade\FieldConversion;

/**
 * The upgrade extension of a package that had its own Panneau 1.x classes, for the tests of
 * extensions (#348): tests/fixture/upgrade/extension installs it.
 */
class WidgetsExtension extends Extension
{
    public function name(): string
    {
        return 'acme/laravel-widgets';
    }

    public function fields(): array
    {
        return [
            new FieldConversion(
                class: 'Acme\\Widgets\\Fields\\Gallery',
                component: 'gallery',
                target: 'the Images field of acme/laravel-widgets 2',
                convertTo: 'Acme\\Widgets\\Fields\\Images',
                calls: ['multiple' => [], 'accept' => [['image/*']]],
                todo: 'a gallery: check its slides',
                keeps: ['withSettings'],
            ),
            // Same name in 2.x, not localized any more
            new FieldConversion(
                class: 'Acme\\Widgets\\Fields\\Caption',
                component: 'caption',
                target: 'the Caption field of acme/laravel-widgets 2, ->localized(false)',
                calls: ['localized' => [false]],
            ),
        ];
    }

    public function namespaces(): array
    {
        return ['Acme\\Widgets'];
    }

    public function blockTypeBases(): array
    {
        return ['Acme\\Widgets\\Resources\\WidgetType'];
    }

    public function blockTypeTarget(): string
    {
        return 'a Widget of acme/laravel-widgets 2';
    }

    public function staticSetters(): array
    {
        return [
            'Acme\\Widgets\\Fields\\Gallery::setDisk' => "'disk' in config/widgets.php",
        ];
    }

    public function requires(): array
    {
        return ['acme/laravel-widgets' => '^2.0'];
    }
}
