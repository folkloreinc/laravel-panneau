<?php

namespace TestApp\UpgradeExtensions;

use Panneau\Upgrade\Extension;
use Panneau\Upgrade\FieldConversion;

/**
 * An extension that can't be used, for the tests of their checks (#348): a field class without a
 * namespace.
 */
class NoNamespaceExtension extends Extension
{
    public function name(): string
    {
        return 'acme/broken';
    }

    public function fields(): array
    {
        return [new FieldConversion(class: 'Caption', component: 'caption', target: 'a Caption')];
    }
}
