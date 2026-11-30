<?php

namespace Panneau\Panels;

/**
 * The panel of the current request, bound as a scoped instance: Octane flushes it between
 * requests, and the queue worker before each job. Read it through `Panels::current()`, which
 * gives the default panel when none is set.
 *
 * @internal
 */
final class CurrentPanel
{
    private ?Panel $panel = null;

    public function get(): ?Panel
    {
        return $this->panel;
    }

    public function set(?Panel $panel): void
    {
        $this->panel = $panel;
    }
}
