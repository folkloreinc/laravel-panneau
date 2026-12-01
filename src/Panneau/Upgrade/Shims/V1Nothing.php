<?php

namespace Panneau\Upgrade\Shims;

/**
 * What a 1.x method returns while a project is upgraded: every call returns it again, and
 * nothing runs, not even the closure of `Panneau::router()->group()`.
 *
 * @internal
 */
final class V1Nothing
{
    /**
     * @param  array<int|string, mixed>  $arguments
     */
    public function __call(string $method, array $arguments): self
    {
        return $this;
    }
}
