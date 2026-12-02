<?php

namespace TestApp\UpgradeExtensions;

use Panneau\Upgrade\Extension;
use Panneau\Upgrade\FieldConversion;

/**
 * An extension that can't be used, for the tests of their checks (#348): a call written as a string.
 */
class CallSyntaxExtension extends Extension
{
    public function name(): string
    {
        return 'acme/broken';
    }

    public function fields(): array
    {
        return [new FieldConversion('Acme\\Widgets\\Fields\\Caption', 'caption', 'Caption', calls: ['localized:false' => []])];
    }
}
