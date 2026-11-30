<?php

namespace Panneau\Tests\Feature\Panels;

use Illuminate\Auth\GenericUser;
use Illuminate\Cache\RateLimiter;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Container\Container;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use LogicException;
use Panneau\Auth\Authorizer;
use Panneau\Context\ContextParam;
use Panneau\Context\ContextRegistry;
use Panneau\Dashboard\Dashboard;
use Panneau\Definition\DefinitionBuilder;
use Panneau\Http\Controllers\SearchController;
use Panneau\Navigation\Navigation;
use Panneau\Navigation\Page;
use Panneau\Panels\Panel;
use Panneau\Panels\Panels;
use Panneau\Resources\RequestCache;
use Panneau\Resources\ResourceRegistry;
use Panneau\Roles\RoleManager;
use Panneau\Support\Facade as Panneau;
use Panneau\Tests\TestCase;
use RuntimeException;
use TestApp\Panneau\Resources\ReportsResource;
use TestApp\Panneau\Resources\RunsResource;
use TestApp\Panneau\Resources\TagsResource;

/**
 * Several panels per app (decision 0033, #316): the config of another panel, and the current
 * panel.
 */
class PanelsTest extends TestCase
{
    private function panels(): Panels
    {
        return $this->app->make(Panels::class);
    }

    private function configureStats(): void
    {
        $this->app['config']->set('panneau.name', 'Admin');
        $this->app['config']->set('panneau.domain', 'admin.example.com');
        $this->app['config']->set('panneau.pages', ['reports' => ['title' => 'Reports', 'component' => 'reports']]);
        $this->app['config']->set('panneau.auth.mode', 'external');
        $this->app['config']->set('panneau.auth.guard', 'web');
        $this->app['config']->set('panneau.auth.login_url', '/login');
        $this->app['config']->set('panneau.auth.providers', ['google' => [], 'github' => []]);
        $this->app['config']->set('panneau.list.per_page', 20);
        $this->app['config']->set('panneau.panels', [
            'stats' => [
                'name' => 'Stats',
                'auth' => ['guard' => 'stats', 'providers' => ['google' => []]],
            ],
        ]);
    }

    public function test_the_default_panel_reads_the_root_of_the_config(): void
    {
        $this->configureStats();
        $panel = $this->panels()->current();

        $this->assertSame(Panel::DEFAULT, $panel->id);
        $this->assertTrue($panel->isDefault());
        $this->assertSame('Admin', $this->panels()->config('name'));
        $this->assertSame('web', $this->panels()->config('auth.guard'));
        $this->assertSame('panneau', $this->panels()->config('path'));
        $this->assertSame(config('panneau.auth'), $this->panels()->config('auth'));
        $this->assertSame('fallback', $this->panels()->config('nothing.here', 'fallback'));
    }

    public function test_another_panel_reads_what_it_sets(): void
    {
        $this->configureStats();
        $stats = $this->panels()->get('stats');

        $this->assertSame('Stats', $stats->config('name'));
        $this->assertSame('stats', $stats->config('auth.guard'));
    }

    public function test_another_panel_inherits_what_it_does_not_set(): void
    {
        $this->configureStats();
        $stats = $this->panels()->get('stats');

        // A section is merged key by key with the root's
        $this->assertSame('external', $stats->config('auth.mode'));
        $this->assertSame('/login', $stats->config('auth.login_url'));
        $this->assertSame(20, $stats->config('list.per_page'));
        $auth = $stats->config('auth');
        $this->assertIsArray($auth);
        $this->assertSame('stats', $auth['guard']);
        $this->assertSame('external', $auth['mode']);
        // A runtime change of the root is seen
        $this->app['config']->set('panneau.list.per_page', 50);
        $this->assertSame(50, $stats->config('list.per_page'));
    }

    public function test_a_value_inside_a_section_replaces_the_roots_whole(): void
    {
        $this->configureStats();
        $stats = $this->panels()->get('stats');

        $this->assertSame(['google' => []], $stats->config('auth.providers'));
        $this->assertNull($stats->config('auth.providers.github'));
    }

    public function test_another_panel_does_not_inherit_its_path_domain_or_content(): void
    {
        $this->configureStats();
        $stats = $this->panels()->get('stats');

        $this->assertSame('stats', $stats->config('path'));
        $this->assertNull($stats->config('domain'));
        $this->assertSame([], $stats->config('pages'));
        $this->assertSame([], $stats->config('menus'));
        $this->assertSame([], $stats->config('resources'));
        $this->assertNull($stats->config('gate'));

        $this->app['config']->set('panneau.panels.stats.path', '');
        $this->app['config']->set('panneau.panels.stats.domain', 'stats.example.com');
        $this->assertSame('', $stats->config('path'));
        $this->assertSame('stats.example.com', $stats->config('domain'));
    }

    public function test_app_wide_keys_are_read_from_the_root(): void
    {
        $this->configureStats();
        $this->app['config']->set('panneau.roles.enabled', true);

        $this->assertTrue($this->panels()->get('stats')->config('roles.enabled'));
    }

    public function test_an_app_wide_key_under_a_panel_is_an_error(): void
    {
        $this->app['config']->set('panneau.panels', ['stats' => ['roles' => ['enabled' => true]]]);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('panneau.panels.stats sets "roles"');
        $this->panels()->get('stats')->config('name');
    }

    public function test_panels_are_declared_by_the_config_or_by_panneau_panel(): void
    {
        $this->app['config']->set('panneau.panels', ['stats' => []]);
        $this->assertFalse($this->panels()->has('reports'));

        $reports = Panneau::panel('reports');

        $this->assertNotSame(Panneau::getFacadeRoot(), $reports);
        $this->assertSame(['default', 'reports', 'stats'], array_keys($this->panels()->all()));
        $this->assertSame('reports', $this->panels()->get('reports')->config('path'));
    }

    public function test_an_undeclared_panel_is_an_error_not_the_default_panel(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('No panel "stats"');
        $this->panels()->get('stats');
    }

    public function test_reserved_and_malformed_ids_are_refused(): void
    {
        foreach (['api', 'app', 'mcp', 'Stats', '1stats', 'stats.portal', ''] as $id) {
            try {
                Panneau::panel($id);
                $this->fail(sprintf('"%s" names a panel.', $id));
            } catch (LogicException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_the_default_panel_can_not_be_configured_under_panels(): void
    {
        $this->app['config']->set('panneau.panels', ['default' => ['name' => 'Other']]);

        $this->expectException(LogicException::class);
        $this->panels()->has('stats');
    }

    public function test_each_panel_has_its_own_resources(): void
    {
        $this->app['config']->set('panneau.panels', ['stats' => ['resources' => [ReportsResource::class]]]);
        Panneau::resources([TagsResource::class]);
        Panneau::panel('stats')->resources([RunsResource::class]);

        $this->assertNotNull(Panneau::resource('tags'));
        $this->assertNull(Panneau::resource('reports'));
        $this->assertNull(Panneau::resource('runs'));
        $stats = Panneau::panel('stats');
        $this->assertNull($stats->resource('tags'));
        $this->assertNotNull($stats->resource('reports'));
        $this->assertNotNull($stats->resource('runs'));
        $this->assertSame(['reports', 'runs'], $this->panels()->using('stats', fn (): array => array_map(
            fn ($resource): string => $resource->id(),
            $this->app->make(ResourceRegistry::class)->all(),
        )));
    }

    public function test_each_panel_has_its_own_pages_menus_dashboard_and_context(): void
    {
        Panneau::pages([Page::make('admin-page', 'admin-page')]);
        Panneau::menu('main', [['type' => 'link', 'label' => 'Site', 'url' => '/']]);
        Panneau::context([ContextParam::make('season')->options(['2026' => 'Season 2026'])]);
        $stats = Panneau::panel('stats');
        $stats->pages([Page::make('stats-page', 'stats-page')]);

        $this->assertSame(['admin-page'], array_keys($this->app->make(Navigation::class)->declaredPages(null)));
        $this->assertSame(['main'], array_keys($this->app->make(Navigation::class)->menus()));
        $this->assertTrue($this->app->make(ContextRegistry::class)->declared());
        $this->panels()->using('stats', function (): void {
            $this->assertSame(['stats-page'], array_keys($this->app->make(Navigation::class)->declaredPages(null)));
            $this->assertSame([], $this->app->make(Navigation::class)->menus());
            $this->assertFalse($this->app->make(ContextRegistry::class)->declared());
            $this->assertNotSame($this->app->make(Dashboard::class), $this->panels()->resolve($this->panels()->default(), Dashboard::class));
        });
    }

    public function test_allowing_resources_without_policies_is_per_panel(): void
    {
        Panneau::panel('stats')->allowWithoutPolicies();
        $authorizer = fn (): Authorizer => $this->app->make(Authorizer::class);
        $user = new GenericUser(['id' => 1]);
        $tags = new TagsResource;

        $this->assertFalse($authorizer()->allowsResource($user, $tags, 'viewAny'));
        $this->assertTrue($this->panels()->using('stats', fn (): bool => $authorizer()->allowsResource($user, $tags, 'viewAny')));
    }

    public function test_the_default_panels_services_are_the_containers_and_come_back_after_another_panel(): void
    {
        $registry = $this->app->make(ResourceRegistry::class);
        $this->app['config']->set('panneau.panels', ['stats' => []]);

        $inStats = $this->panels()->using('stats', fn (): ResourceRegistry => $this->app->make(ResourceRegistry::class));

        $this->assertNotSame($registry, $inStats);
        $this->assertSame($registry, $this->app->make(ResourceRegistry::class));
        $this->assertSame($inStats, $this->panels()->resolve($this->panels()->get('stats'), ResourceRegistry::class));
        // Forgetting the instance still gives a new registry of the default panel, as it always did
        $this->app->forgetInstance(ResourceRegistry::class);
        $this->assertNotSame($registry, $this->app->make(ResourceRegistry::class));
        $this->assertSame($inStats, $this->panels()->using('stats', fn (): ResourceRegistry => $this->app->make(ResourceRegistry::class)));
    }

    public function test_a_request_of_another_panel_gets_its_services_and_leaves_the_default_ones(): void
    {
        Panneau::resources([TagsResource::class]);
        Panneau::panel('stats')->resources([RunsResource::class]);
        $registry = $this->app->make(ResourceRegistry::class);
        Route::get('stats-resources', fn (ResourceRegistry $resources): array => array_map(fn ($resource): string => $resource->id(), $resources->all()))
            ->middleware('panneau.panel:stats');

        $this->getJson('/stats-resources')->assertExactJson(['runs']);

        $this->assertSame($registry, $this->app->make(ResourceRegistry::class));
    }

    public function test_the_definition_of_each_panel_has_its_own_resources(): void
    {
        Panneau::resources([TagsResource::class])->allowWithoutPolicies();
        Panneau::panel('stats')->resources([RunsResource::class])->allowWithoutPolicies();
        $user = new GenericUser(['id' => 1]);

        $ids = fn (array $definition): array => array_column($definition['resources'], 'id');

        $this->assertSame(['tags'], $ids(Panneau::definition($user)));
        $this->assertSame(['runs'], $ids(Panneau::panel('stats')->definition($user)));
    }

    public function test_what_is_built_once_per_request_is_kept_per_panel(): void
    {
        $this->app['config']->set('panneau.panels', ['stats' => []]);
        $cache = $this->app->make(RequestCache::class);
        $owner = new TagsResource;

        $this->assertSame('admin', $cache->remember($owner, 'fields', fn (): string => 'admin'));
        $this->assertSame('stats', $this->panels()->using('stats', fn (): string => $cache->remember($owner, 'fields', fn (): string => 'stats')));
        $this->assertSame('admin', $cache->remember($owner, 'fields', fn (): string => 'again'));
    }

    public function test_permissions_of_the_resources_of_every_panel_are_known_to_the_roles(): void
    {
        Panneau::resources([TagsResource::class]);
        Panneau::panel('stats')->resources([RunsResource::class]);
        $roles = $this->app->make(RoleManager::class);

        $this->assertTrue($roles->knows('tags.view'));
        $this->assertTrue($roles->knows('runs.view'));
        $this->assertFalse($roles->knows('reports.view'));
    }

    public function test_using_runs_in_a_panel_and_restores_the_previous_one(): void
    {
        $this->configureStats();
        $definition = $this->app->make(DefinitionBuilder::class);

        $read = $this->panels()->using('stats', fn (): array => [
            $definition->name(),
            $definition->apiBaseUrl(),
            $this->panels()->current()->id,
        ]);

        $this->assertSame(['Stats', '/stats/api', 'stats'], $read);
        $this->assertSame('default', $this->panels()->current()->id);
        $this->assertSame('Admin', $definition->name());
        $this->assertSame('/panneau/api', $definition->apiBaseUrl());
    }

    public function test_using_restores_the_previous_panel_when_the_closure_throws(): void
    {
        $this->configureStats();

        try {
            $this->panels()->using('stats', fn () => throw new RuntimeException('Failed'));
        } catch (RuntimeException) {
        }

        $this->assertSame('default', $this->panels()->current()->id);
    }

    public function test_the_code_reads_the_config_of_the_current_panel(): void
    {
        $this->configureStats();
        $this->app['config']->set('panneau.panels.stats.auth.mode', 'panneau');
        $definition = $this->app->make(DefinitionBuilder::class);

        $this->assertSame('external', $definition->auth()['mode']);
        $this->assertSame('panneau', $this->panels()->using('stats', fn (): string => $definition->auth()['mode']));
    }

    public function test_uploads_and_agents_are_the_default_panels(): void
    {
        $this->configureStats();
        $this->app['config']->set('panneau.uploads.enabled', true);
        $user = new GenericUser(['id' => 1]);

        $admin = Panneau::definition($user);
        $stats = Panneau::panel('stats')->definition($user);

        $this->assertArrayHasKey('uploads', $admin);
        $this->assertArrayNotHasKey('uploads', $stats);
        // Nor does it get the pages of the root's config
        $this->assertArrayHasKey('reports', $admin['pages'] ?? []);
        $this->assertArrayNotHasKey('reports', $stats['pages'] ?? []);
    }

    public function test_an_instance_answers_for_its_own_panel_whichever_panel_is_current(): void
    {
        $this->configureStats();
        $user = new GenericUser(['id' => 1]);

        [$facade, $stats, $current] = $this->panels()->using('stats', fn (): array => [
            Panneau::bootConfig($user, false),
            Panneau::panel('stats')->bootConfig($user, false),
            Panneau::current()->bootConfig($user, false),
        ]);

        $this->assertSame('/panneau', $facade['basePath']);
        $this->assertSame('/panneau/api', $facade['apiBaseUrl']);
        $this->assertSame('/stats', $stats['basePath']);
        $this->assertSame('/stats/api', $stats['apiBaseUrl']);
        $this->assertSame($stats, $current);
        // Outside a request of a panel, the current one is the default panel
        $this->assertSame($facade, Panneau::current()->bootConfig($user, false));
        $this->assertSame(Panneau::getFacadeRoot(), Panneau::current());
    }

    public function test_the_middleware_sets_the_panel_of_the_request_and_restores_it(): void
    {
        $this->configureStats();
        Route::get('stats-probe', fn (Panels $panels, DefinitionBuilder $definition): array => [
            'panel' => $panels->current()->id,
            'name' => $definition->name(),
            'guard' => $panels->config('auth.guard'),
        ])->middleware('panneau.panel:stats');
        Route::get('admin-probe', fn (Panels $panels, DefinitionBuilder $definition): array => [
            'panel' => $panels->current()->id,
            'name' => $definition->name(),
            'guard' => $panels->config('auth.guard'),
        ]);

        $this->getJson('/stats-probe')->assertExactJson(['panel' => 'stats', 'name' => 'Stats', 'guard' => 'stats']);
        // The current panel doesn't survive the request
        $this->assertSame('default', $this->panels()->current()->id);
        $this->getJson('/admin-probe')->assertExactJson(['panel' => 'default', 'name' => 'Admin', 'guard' => 'web']);
    }

    public function test_the_middleware_restores_the_panel_when_the_request_fails(): void
    {
        $this->configureStats();
        Route::get('stats-failure', fn () => throw new RuntimeException('Failed'))->middleware('panneau.panel:stats');

        $this->getJson('/stats-failure')->assertServerError();

        $this->assertSame('default', $this->panels()->current()->id);
    }

    public function test_the_current_panel_of_a_sandbox_is_not_the_apps(): void
    {
        $this->configureStats();
        $base = $this->app;
        // What Octane does for each request: a clone of the app, made the current container
        $sandbox = clone $base;
        Container::setInstance($sandbox);
        try {
            $seen = $this->panels()->using('stats', function () use ($base, $sandbox): array {
                $inSandbox = $this->panels()->current()->id;
                // The app, and any other clone of it, doesn't see the panel of this one
                Container::setInstance($base);
                $inBase = $this->panels()->current()->id;
                Container::setInstance($sandbox);

                return [$inSandbox, $inBase];
            });
        } finally {
            Container::setInstance($base);
        }

        $this->assertSame(['stats', 'default'], $seen);
        $this->assertSame('default', $this->panels()->current()->id);
    }

    public function test_flushing_the_scoped_instances_inside_another_panel_keeps_it_and_the_default_ones(): void
    {
        $this->configureStats();
        Panneau::resources([TagsResource::class]);
        $registry = $this->app->make(ResourceRegistry::class);

        $this->panels()->using('stats', function (): void {
            // A queue worker run inside a request, or a test
            $this->app->forgetScopedInstances();
            $this->assertSame('stats', $this->panels()->current()->id);
            $this->assertNull($this->app->make(ResourceRegistry::class)->find('tags'));
        });

        $this->assertSame($registry, $this->app->make(ResourceRegistry::class));
        $this->assertSame($registry, $this->panels()->using('stats', fn () => $this->panels()->resolve($this->panels()->default(), ResourceRegistry::class)));
    }

    public function test_switching_back_builds_nothing(): void
    {
        $this->configureStats();
        $this->app->make(ResourceRegistry::class);
        $armed = false;
        $this->app->resolving(ResourceRegistry::class, function () use (&$armed): void {
            if ($armed) {
                throw new RuntimeException('A registry was built while switching panels.');
            }
        });

        $this->panels()->using('stats', function () use (&$armed): void {
            $this->panels()->using('default', function () use (&$armed): void {
                // The default panel's registry is forgotten: switching back must not build it again
                $this->app->forgetInstance(ResourceRegistry::class);
                $armed = true;
            });
        });
        $armed = false;

        $this->assertSame('default', $this->panels()->current()->id);
    }

    public function test_a_null_path_is_the_id_of_the_panel(): void
    {
        $this->app['config']->set('panneau.panels', ['stats' => ['path' => null]]);

        $this->assertSame('stats', $this->panels()->get('stats')->config('path'));
    }

    public function test_a_section_that_is_not_an_array_is_an_error(): void
    {
        $this->app['config']->set('panneau.panels', ['stats' => ['search' => false]]);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('panneau.panels.stats.search');
        $this->panels()->get('stats')->config('search.enabled', true);
    }

    public function test_a_value_that_is_not_a_section_is_replaced_whole(): void
    {
        $this->app['config']->set('panneau.theme', ['primary' => 'red', 'radius' => 4]);
        $this->app['config']->set('panneau.interface_locales', ['fr' => 'Français', 'en' => 'English']);
        $this->app['config']->set('panneau.panels', ['stats' => ['theme' => ['primary' => 'blue'], 'interface_locales' => []]]);
        $stats = $this->panels()->get('stats');

        $this->assertSame(['primary' => 'blue'], $stats->config('theme'));
        $this->assertSame([], $stats->config('interface_locales'));
    }

    public function test_ids_used_by_the_session_are_reserved(): void
    {
        foreach (['locale', 'auth'] as $id) {
            try {
                Panneau::panel($id);
                $this->fail(sprintf('"%s" names a panel.', $id));
            } catch (LogicException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_the_rate_limits_of_another_panel_count_apart(): void
    {
        $this->configureStats();
        $request = Request::create('/search');
        $request->setUserResolver(fn (): GenericUser => new GenericUser(['id' => 1]));
        $limit = fn (): Limit => $this->app->make(RateLimiter::class)->limiter(SearchController::RATE_LIMITER)($request);

        $this->assertSame('user:1', $limit()->key);
        $this->assertSame('panel:stats|user:1', $this->panels()->using('stats', $limit)->key);
    }
}
