<?php

namespace TestApp\UpgradeExtensions;

use Panneau\Upgrade\Extension;
use Panneau\Upgrade\FieldConversion;

/**
 * An extension that can't be used, for the tests of their checks (#348): it converts a field
 * class of Panneau, which would make the rules take 5.x code for 1.x.
 */
class PanneauClassExtension extends Extension
{
    public function name(): string
    {
        return 'acme/broken';
    }

    public function fields(): array
    {
        return [new FieldConversion(class: 'Panneau\\Fields\\Text', component: 'text', target: 'a Text', calls: ['localized' => [false]])];
    }
}
