<?php

namespace TestApp\UpgradeExtensions;

use Panneau\Upgrade\Extension;
use Panneau\Upgrade\FieldConversion;

/**
 * An extension that can't be used, for the tests of their checks (#348): an argument that isn't a literal.
 */
class ObjectArgumentExtension extends Extension
{
    public function name(): string
    {
        return 'acme/broken';
    }

    public function fields(): array
    {
        return [new FieldConversion('Acme\\Widgets\\Fields\\Caption', 'caption', 'Caption', calls: ['accept' => [new \stdClass]])];
    }
}
