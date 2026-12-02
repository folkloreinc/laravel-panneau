<?php

namespace TestApp\UpgradeExtensions;

use Panneau\Upgrade\Extension;

/**
 * An extension that can't be used, for the tests of their checks (#348): fields() throws.
 */
class ThrowingExtension extends Extension
{
    public function name(): string
    {
        return 'acme/broken';
    }

    public function fields(): array
    {
        throw new \LogicException('no fields today');
    }
}
