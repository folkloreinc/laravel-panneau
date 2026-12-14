<?php

namespace Panneau\Tests\Feature\Http;

use LogicException;
use Panneau\Definition\DefinitionBuilder;
use Panneau\Support\Facade as Panneau;
use TestApp\Panneau\Flows\NewEditionFlow;
use TestApp\Panneau\Resources\EditionsResource;

/**
 * Flows are off by default (panneau-js decision 0132): no routes, no `flows` in the definition.
 */
class FlowsDisabledTest extends HttpTestCase
{
    public function test_no_routes_and_no_flows_in_the_definition(): void
    {
        $this->getJson(self::API.'/definition')->assertOk()->assertJsonMissingPath('flows');
        $names = array_filter(array_map(fn ($route): ?string => $route->getName(), $this->app['router']->getRoutes()->getRoutes()));
        $this->assertNotEmpty(array_filter($names, fn (string $name): bool => str_ends_with($name, 'api.definition')));
        $this->assertEmpty(array_filter($names, fn (string $name): bool => str_contains($name, 'flows.')));
    }

    public function test_registered_flows_need_the_option(): void
    {
        Panneau::resources([EditionsResource::class]);
        Panneau::flows([NewEditionFlow::class]);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('panneau.flows.enabled');
        $this->app->make(DefinitionBuilder::class)->flows(null);
    }
}
