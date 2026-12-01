<?php

namespace Panneau\Upgrade\Shims;

use Illuminate\Contracts\Container\Container;

/**
 * The root of the facade while a 1.x project is upgraded: the methods of 5.x reach the
 * `panneau` instance, those it doesn't have return a `V1Nothing`.
 *
 * @internal
 */
final class V1Panneau
{
    public function __construct(private readonly Container $app) {}

    /**
     * @param  array<int|string, mixed>  $arguments
     */
    public function __call(string $method, array $arguments): mixed
    {
        $panneau = $this->app->make('panneau');

        return method_exists($panneau, $method) ? $panneau->{$method}(...$arguments) : new V1Nothing;
    }
}
