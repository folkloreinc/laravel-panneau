<?php

namespace TestApp\UpgradeExtensions;

use Panneau\Upgrade\Extension;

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
            'Acme\\Widgets\\Fields\\Gallery' => ['gallery', 'the Images field of acme/laravel-widgets 2'],
        ];
    }

    public function fieldCalls(): array
    {
        return [
            'Acme\\Widgets\\Fields\\Gallery' => ['Acme\\Widgets\\Fields\\Images', ['multiple'], 'a gallery: check its slides'],
        ];
    }

    public function keptMethods(): array
    {
        return [
            'Acme\\Widgets\\Fields\\Images' => ['withSettings'],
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

    public function resolvers(): array
    {
        return [
            'Acme\\Widgets\\Fields\\Gallery::setDisk' => "'disk' in config/widgets.php",
        ];
    }

    public function contracts(): array
    {
        return [
            'Panneau\\Contracts\\ResourceItem' => 'Acme\\Widgets\\Item in projects of acme/laravel-widgets',
        ];
    }

    public function contractsWith(): array
    {
        return [
            'Panneau\\Contracts\\ResourceItem' => ['Acme\\Widgets\\Item' => 'remove it: Item, which the class implements too, declares id()'],
        ];
    }

    public function packages(): array
    {
        return [
            'acme/laravel-widgets' => [2, 'acme/laravel-widgets ^2.0: its widgets are 5.x block types'],
        ];
    }
}
