<?php

namespace TestApp\UpgradeExtensions;

use Panneau\Upgrade\Extension;
use Panneau\Upgrade\FieldConversion;

/**
 * A second package of widgets, for the tests of extensions (#348): it gives a field class that
 * acme/laravel-widgets gives too, and a base of block types of its own. It counts the calls of
 * its methods.
 */
class OtherWidgetsExtension extends Extension
{
    public static int $calls = 0;

    public function name(): string
    {
        return 'acme/other-widgets';
    }

    public function fields(): array
    {
        self::$calls++;

        return [new FieldConversion(class: 'Acme\\Widgets\\Fields\\Caption', component: 'caption', target: 'the Caption of acme/other-widgets')];
    }

    public function blockTypeBases(): array
    {
        return ['Acme\\Other\\Resources\\OtherType'];
    }

    public function blockTypeTarget(): string
    {
        return 'an Other block of acme/other-widgets';
    }
}
