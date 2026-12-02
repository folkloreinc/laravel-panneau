<?php

namespace TestApp\UpgradeExtensions;

use Panneau\Upgrade\Extension;

/**
 * An extension that can't be used, for the tests of their checks (#348): its constructor throws.
 */
class ConstructorThrowsExtension extends Extension
{
    public function __construct()
    {
        throw new \LogicException('not configured');
    }

    public function name(): string
    {
        return 'acme/broken';
    }

    public function fields(): array
    {
        return [];
    }
}
