<?php

namespace TestApp\UpgradeExtensions;

use Panneau\Upgrade\Extension;

/**
 * An extension that can't be used, for the tests of their checks (#348): fields() gives something else than conversions.
 */
class NotAConversionExtension extends Extension
{
    public function name(): string
    {
        return 'acme/broken';
    }

    public function fields(): array
    {
        return ['Acme\\Widgets\\Fields\\Gallery' => ['gallery', 'Images']];
    }
}
