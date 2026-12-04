<?php

namespace Panneau\Resources;

use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Panneau\Http\Controllers\ResourceController;
use Panneau\Panels\Panel;

/**
 * Which routes of `ResourceController` a panel has for a resource: `Panneau::routes()` registers
 * them all, `Panneau::resourceRoutes()` some, for some resources. Kept for the life of the
 * process, since it only depends on the routes, and found again when routes are added.
 *
 * @internal
 */
final class ResourceRoutes
{
    /**
     * Whether each resource has each method, with the collection and the number of routes it
     * was found with.
     *
     * @var array<string, array{string, bool}>
     */
    private array $found = [];

    public function __construct(
        private readonly ?Router $router,
        private readonly ?Panel $panel,
    ) {}

    /**
     * Whether a route of the panel runs a method of `ResourceController` for a resource. Without a
     * router (outside HTTP), it is assumed.
     */
    public function has(Resource $resource, string $method): bool
    {
        if ($this->router === null) {
            return true;
        }
        $collection = $this->router->getRoutes();
        $routes = $collection->getRoutes();
        $key = $method.'|'.$resource->id();
        $state = spl_object_id($collection).'|'.count($routes);
        [$found, $routed] = $this->found[$key] ?? ['', false];
        if ($found === $state) {
            return $routed;
        }
        $routed = false;
        foreach ($routes as $route) {
            if ($this->runs($route, $method) && $this->matches($route, $resource)) {
                $routed = true;

                break;
            }
        }
        $this->found[$key] = [$state, $routed];

        return $routed;
    }

    /**
     * Whether the panel has a route of `ResourceController` at all: none when the project
     * registers no resource routes, or the definition is built outside HTTP.
     */
    public function any(): bool
    {
        if ($this->router === null) {
            return false;
        }
        foreach ($this->router->getRoutes()->getRoutes() as $route) {
            if (str_starts_with($route->getActionName(), ResourceController::class.'@') && $this->owned($route)) {
                return true;
            }
        }

        return false;
    }

    private function runs(Route $route, string $method): bool
    {
        return $route->getActionName() === ResourceController::class.'@'.$method && $this->owned($route);
    }

    private function owned(Route $route): bool
    {
        return $this->panel === null || $this->panel->owns($route);
    }

    private function matches(Route $route, Resource $resource): bool
    {
        $pattern = $route->wheres['resource'] ?? null;

        return $pattern === null || preg_match('#^(?:'.$pattern.')$#', $resource->id()) === 1;
    }
}
