<?php

namespace Panneau\Tests\Feature\Panels;

use Illuminate\Auth\GenericUser;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Panneau\Contracts\EmbedResolver;
use Panneau\Dashboard\Widget;
use Panneau\Definition\DefinitionBuilder;
use Panneau\Panels\Panels;
use Panneau\Resources\ResourceRegistry;
use Panneau\Support\Facade as Panneau;
use Panneau\Tests\Feature\Http\HttpTestCase;
use TestApp\Panneau\Resources\RunsResource;

/**
 * What one panel must never get from another (decision 0033): cached data, the door of the
 * routes registered in a group of the project, the URL of the API, and services in a sandbox of
 * the app, as Octane serves requests.
 */
class PanelIsolationTest extends HttpTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->app['config']->set('panneau.panels', ['stats' => []]);
        Gate::define('viewPanneau:stats', fn ($user): bool => in_array($user->getAuthIdentifier(), [1, 99], true));
    }

    public function test_cached_widgets_of_two_panels_are_kept_apart(): void
    {
        Panneau::dashboard([Widget::stat('revenue')->label('Revenue')->cache(60)->using(fn (): array => ['value' => 1])]);
        Panneau::panel('stats')
            ->dashboard([Widget::stat('revenue')->label('Revenue')->cache(60)->using(fn (): array => ['value' => 2])])
            ->routes();

        $admin = $this->getJson(self::API.'/dashboard/widgets/revenue')->assertOk()->json();
        $stats = $this->getJson('/stats/api/dashboard/widgets/revenue')->assertOk()->json();

        $this->assertNotSame($admin, $stats);
    }

    public function test_embeds_resolved_in_two_panels_are_cached_apart(): void
    {
        Http::fake(['*' => Http::response(['type' => 'video', 'title' => 'A video', 'html' => '<iframe></iframe>'])]);
        $url = 'https://www.youtube.com/watch?v=abc';
        $resolve = fn (): ?array => $this->app->make(EmbedResolver::class)->resolve($url);

        $resolve();
        $this->app->make(Panels::class)->using('stats', $resolve);
        $resolve();

        Http::assertSentCount(2);
    }

    public function test_resource_routes_of_another_panel_under_the_projects_auth_ask_its_door(): void
    {
        Panneau::panel('stats')->resources([RunsResource::class])->allowWithoutPolicies();
        Route::prefix('reports')->middleware(['web', 'panneau.auth'])->group(function (): void {
            Panneau::panel('stats')->resourceRoutes(['runs'], ['index']);
        });

        // A user of the stats panel only, whom `viewPanneau` refuses
        $this->actingAs(new GenericUser(['id' => 99, 'name' => 'Stat', 'email' => 'stat@example.com']));
        $this->getJson('/reports/resources/runs')->assertOk();
        // A user of the admin only
        $this->actingAs(new GenericUser(['id' => 2, 'name' => 'Grace', 'email' => 'grace@example.com']));
        $this->getJson('/reports/resources/runs')->assertForbidden();
    }

    public function test_another_panel_does_not_inherit_the_url_of_the_api(): void
    {
        $this->app['config']->set('panneau.api.base_url', 'https://admin.example.com/panneau/api');
        $definition = $this->app->make(DefinitionBuilder::class);

        $this->assertSame('https://admin.example.com/panneau/api', $definition->apiBaseUrl());
        $this->assertSame('/stats/api', $this->app->make(Panels::class)->using('stats', fn (): string => $definition->apiBaseUrl()));
    }

    public function test_a_sandbox_of_the_app_gets_the_services_of_the_current_panel(): void
    {
        Panneau::resources([RunsResource::class]);
        Panneau::panel('stats')->resources([RunsResource::class]);
        $base = $this->app;
        $default = $base->make(ResourceRegistry::class);
        $stats = $base->make(Panels::class)->resolve($base->make(Panels::class)->get('stats'), ResourceRegistry::class);

        // What Octane does for each request: a clone of the app, made the current container
        $sandbox = clone $base;
        Container::setInstance($sandbox);
        try {
            $inStats = $sandbox->make(Panels::class)->using('stats', fn (): ResourceRegistry => $sandbox->make(ResourceRegistry::class));
            $this->assertSame($stats, $inStats);
            $this->assertSame($default, $sandbox->make(ResourceRegistry::class));
        } finally {
            Container::setInstance($base);
        }
        // The app itself is untouched
        $this->assertSame($default, $base->make(ResourceRegistry::class));
        $this->assertSame('default', $base->make(Panels::class)->current()->id);
    }
}
