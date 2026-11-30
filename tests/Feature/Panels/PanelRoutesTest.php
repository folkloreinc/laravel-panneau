<?php

namespace Panneau\Tests\Feature\Panels;

use Illuminate\Auth\GenericUser;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Laravel\Passkeys\Passkeys as LaravelPasskeys;
use LogicException;
use Panneau\Auth\PasswordConfirmation;
use Panneau\Http\Middleware\SetCurrentPanel;
use Panneau\Navigation\Navigation;
use Panneau\Navigation\Page;
use Panneau\Panels\Panels;
use Panneau\Resources\ResourceRegistry;
use Panneau\Roles\RoleManager;
use Panneau\Support\Facade as Panneau;
use Panneau\Tests\Feature\Http\HttpTestCase;
use RuntimeException;
use TestApp\Models\Author;
use TestApp\Models\User;
use TestApp\Panneau\Resources\RunsResource;

/**
 * The routes of another panel (decision 0033, #316, step 4): its path or domain, its names
 * `panneau.<id>.*`, and the middleware that makes it current.
 */
class PanelRoutesTest extends HttpTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->app['config']->set('panneau.name', 'Admin');
        $this->app['config']->set('panneau.panels', ['stats' => ['name' => 'Stats']]);
        Panneau::panel('stats')->resources([RunsResource::class])->allowWithoutPolicies();
        // The stats panel's own door: Ada (1) and a user of the stats panel only (99), whom
        // `viewPanneau` refuses
        Gate::define('viewPanneau:stats', fn ($user): bool => in_array($user->getAuthIdentifier(), [1, 99], true));
    }

    private function statsRoutes(bool $app = true): void
    {
        Panneau::panel('stats')->routes($app);
        $this->app['router']->getRoutes()->refreshNameLookups();
    }

    public function test_another_panel_has_its_routes_under_its_path_and_names(): void
    {
        $this->statsRoutes();

        $this->assertSame(url('/stats/api/definition'), route('panneau.stats.api.definition'));
        $this->assertSame(url('/stats/api/resources/runs/12'), route('panneau.stats.api.resources.show', ['resource' => 'runs', 'id' => '12']));
        $this->assertSame(url('/stats/reports'), route('panneau.stats.app', ['path' => 'reports']));
        // The default panel's are as they were
        $this->assertSame(url('/panneau/api/definition'), route('panneau.api.definition'));
        $this->assertSame(url('/panneau'), route('panneau.app'));
    }

    public function test_the_routes_of_another_panel_make_it_current_first(): void
    {
        $this->statsRoutes();
        $routes = $this->app['router']->getRoutes();

        $this->assertSame(SetCurrentPanel::class.':stats', $routes->getByName('panneau.stats.api.definition')?->middleware()[0]);
        $this->assertSame(SetCurrentPanel::class.':stats', $routes->getByName('panneau.stats.app')?->middleware()[0]);
        $this->assertNotContains(SetCurrentPanel::class.':stats', $routes->getByName('panneau.api.definition')?->middleware() ?? []);
    }

    public function test_each_panel_answers_with_its_own_definition(): void
    {
        $this->statsRoutes();

        $stats = $this->getJson('/stats/api/definition')->assertOk();
        $stats->assertJsonPath('name', 'Stats');
        $this->assertSame(['runs'], array_column($stats->json('resources'), 'id'));

        $admin = $this->getJson(self::API.'/definition')->assertOk();
        $admin->assertJsonPath('name', 'Admin');
        $this->assertSame(['posts', 'authors', 'tags'], array_column($admin->json('resources'), 'id'));
        $this->assertSame('default', $this->app->make(Panels::class)->current()->id);
    }

    public function test_the_resources_of_another_panel_are_not_served_by_the_default_one(): void
    {
        $this->statsRoutes();

        $this->getJson('/stats/api/resources/posts')->assertNotFound();
        $this->getJson(self::API.'/resources/runs')->assertNotFound();
    }

    public function test_the_page_of_the_app_of_another_panel_boots_on_its_path(): void
    {
        $this->withoutVite();
        $this->statsRoutes();

        $response = $this->get('/stats/reports')->assertOk();

        preg_match('#<script type="application/json" id="panneau-boot">(.*?)</script>#s', (string) $response->getContent(), $matches);
        $boot = json_decode($matches[1] ?? '', true);
        $this->assertIsArray($boot);
        $this->assertSame('/stats', $boot['basePath']);
        $this->assertSame('/stats/api', $boot['apiBaseUrl']);
        $this->assertSame('Stats', $boot['definition']['name']);
    }

    public function test_another_panel_can_be_on_its_own_domain_at_its_root(): void
    {
        $this->app['config']->set('panneau.panels.stats.domain', 'stats.example.com');
        $this->app['config']->set('panneau.panels.stats.path', '');
        $this->statsRoutes(app: false);

        $this->assertSame('http://stats.example.com/api/definition', route('panneau.stats.api.definition'));
        $this->getJson('http://stats.example.com/api/definition')
            ->assertOk()
            ->assertJsonPath('name', 'Stats');
        $this->getJson('http://stats.example.com/panneau/api/definition')->assertJsonPath('name', 'Admin');
    }

    public function test_two_panels_can_not_share_an_address(): void
    {
        $this->app['config']->set('panneau.panels.stats.path', 'panneau');

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('The panels "default" and "stats" both have their routes at /panneau');
        $this->statsRoutes();
    }

    public function test_resource_routes_of_another_panel_in_the_callers_group(): void
    {
        Route::prefix('reports-api')->middleware(['web'])->group(function (): void {
            Panneau::panel('stats')->resourceRoutes(['runs'], ['index']);
        });
        $this->app['router']->getRoutes()->refreshNameLookups();
        $route = $this->app['router']->getRoutes()->getByName('panneau.stats.api.resources.index');

        $this->assertNotNull($route);
        $this->assertSame('reports-api/resources/{resource}', $route->uri());
        // The panel first, before the middleware of the caller's group, which can authenticate
        $this->assertSame([SetCurrentPanel::class.':stats', 'web'], array_slice($route->middleware(), 0, 2));
        $this->getJson('/reports-api/resources/runs')->assertOk();
    }

    public function test_the_mcp_server_and_uploads_stay_on_the_default_panel(): void
    {
        $stats = Panneau::panel('stats');

        foreach ([fn () => $stats->uploadRoutes(), fn () => $stats->mcpRoutes()] as $call) {
            try {
                $call();
                $this->fail('Another panel registered the routes of the default one.');
            } catch (LogicException $exception) {
                $this->assertStringContainsString('default panel', $exception->getMessage());
            }
        }
        $this->app['config']->set('panneau.uploads.enabled', true);
        $this->statsRoutes();
        $this->assertFalse(Route::has('panneau.stats.api.uploads.sign'));
    }

    public function test_a_route_belongs_to_one_panel(): void
    {
        $this->statsRoutes();
        $routes = $this->app['router']->getRoutes();
        $panels = $this->app->make(Panels::class);

        $this->assertTrue($panels->get('stats')->owns($routes->getByName('panneau.stats.api.definition')));
        $this->assertFalse($panels->default()->owns($routes->getByName('panneau.stats.api.definition')));
        $this->assertTrue($panels->default()->owns($routes->getByName('panneau.api.definition')));
        $this->assertFalse($panels->get('stats')->owns($routes->getByName('panneau.api.definition')));
    }

    public function test_the_default_panels_declarations_are_found_from_another_panel(): void
    {
        Panneau::pages([Page::make('admin-page', 'admin-page')]);
        $panels = $this->app->make(Panels::class);
        $registry = $this->app->make(ResourceRegistry::class);
        $navigation = $this->app->make(Navigation::class);
        $read = fn (): array => [
            'posts' => Panneau::resource('posts') !== null,
            'knows' => $this->app->make(RoleManager::class)->knows('posts.view'),
            'pages' => array_keys($panels->resolve($panels->default(), Navigation::class)->declaredPages(null)),
            'registry' => $panels->resolve($panels->default(), ResourceRegistry::class) === $registry,
            'navigation' => $panels->resolve($panels->default(), Navigation::class) === $navigation,
        ];
        $expected = ['posts' => true, 'knows' => true, 'pages' => ['admin-page'], 'registry' => true, 'navigation' => true];

        $this->assertSame($expected, $panels->using('stats', $read));

        $this->statsRoutes();
        Route::get('probe-in-stats', fn (): array => $read())->middleware('panneau.panel:stats');
        $this->getJson('/probe-in-stats')->assertExactJson($expected);

        // The same instances, before and after
        $this->assertSame($registry, $this->app->make(ResourceRegistry::class));
        $this->assertSame($navigation, $this->app->make(Navigation::class));
        $this->assertSame($expected, $read());
    }

    public function test_a_streamed_response_of_another_panel_is_sent_in_that_panel(): void
    {
        Route::get('stats/export', fn (Panels $panels) => response()->stream(function () use ($panels): void {
            echo $panels->current()->id.'|'.implode(',', array_map(fn ($resource): string => $resource->id(), app(ResourceRegistry::class)->all()));
        }))->middleware('panneau.panel:stats');

        $this->assertSame('stats|runs', $this->get('/stats/export')->streamedContent());
        $this->assertSame('default', $this->app->make(Panels::class)->current()->id);
    }

    public function test_an_exception_of_another_panel_is_rendered_in_that_panel(): void
    {
        Route::get('stats/failure', function (): void {
            throw new class extends RuntimeException
            {
                public function render(): Response
                {
                    return new Response(app(Panels::class)->current()->id, 500);
                }
            };
        })->middleware('panneau.panel:stats');

        $this->assertSame('stats', $this->get('/stats/failure')->getContent());
    }

    public function test_each_panel_asks_its_own_ability(): void
    {
        $this->statsRoutes();
        $this->actingAs(new GenericUser(['id' => 99, 'name' => 'Stat', 'email' => 'stat@example.com']));

        $this->getJson('/stats/api/definition')->assertOk();
        $this->getJson(self::API.'/definition')->assertForbidden();
    }

    public function test_a_user_of_the_admin_only_is_refused_by_another_panel(): void
    {
        $this->statsRoutes();
        $this->actingAs(new GenericUser(['id' => 2, 'name' => 'Grace', 'email' => 'grace@example.com']));

        $this->getJson(self::API.'/definition')->assertOk();
        $this->getJson('/stats/api/definition')->assertForbidden();
    }

    public function test_a_panel_whose_ability_nobody_defines_is_closed(): void
    {
        $this->app['config']->set('panneau.panels.stats.gate', 'viewReports');
        $this->statsRoutes();

        $this->assertSame('viewReports', $this->app->make(Panels::class)->get('stats')->gate());
        $this->getJson('/stats/api/definition')->assertForbidden();
        Gate::define('viewReports', fn (): bool => true);
        $this->getJson('/stats/api/definition')->assertOk();
    }

    public function test_another_panel_can_have_its_own_guard(): void
    {
        $this->app['config']->set('auth.guards.stats', ['driver' => 'session', 'provider' => 'users']);
        $this->app['config']->set('panneau.panels.stats.auth', ['guard' => 'stats']);
        $this->statsRoutes();

        // Ada is logged in on the admin's guard only
        $this->getJson('/stats/api/definition')->assertUnauthorized();
        $this->getJson(self::API.'/definition')->assertOk();

        $this->actingAs(new GenericUser(['id' => 1, 'name' => 'Ada', 'email' => 'ada@example.com']), 'stats');
        $this->getJson('/stats/api/definition')->assertOk();
    }

    public function test_a_password_confirmed_in_one_panel_does_not_count_in_another(): void
    {
        $request = Request::create('/');
        $request->setLaravelSession($this->app['session.store']);
        $confirmation = $this->app->make(PasswordConfirmation::class);
        $panels = $this->app->make(Panels::class);

        $confirmation->confirm($request);

        $this->assertTrue($confirmation->confirmed($request));
        $this->assertFalse($panels->using('stats', fn (): bool => $confirmation->confirmed($request)));
        $panels->using('stats', fn () => $confirmation->confirm($request));
        $this->assertTrue($panels->using('stats', fn (): bool => $confirmation->confirmed($request)));
        $this->assertSame('panneau.stats.auth.password_confirmed_at', $panels->get('stats')->sessionKey('panneau.auth.password_confirmed_at'));
        $this->assertSame('panneau.auth.password_confirmed_at', $panels->default()->sessionKey('panneau.auth.password_confirmed_at'));
    }

    public function test_passkeys_of_another_panel_need_the_user_model_of_the_passkeys(): void
    {
        LaravelPasskeys::useUserModel(User::class);
        $this->app['config']->set('auth.providers.partners', ['driver' => 'eloquent', 'model' => Author::class]);
        $this->app['config']->set('auth.guards.partners', ['driver' => 'session', 'provider' => 'partners']);
        $this->app['config']->set('panneau.panels.stats.auth', ['mode' => 'panneau', 'guard' => 'partners', 'passkeys' => true]);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('passkeys');
        $this->statsRoutes();
    }

    public function test_passkeys_of_another_panel_on_the_user_model_of_the_passkeys(): void
    {
        LaravelPasskeys::useUserModel(User::class);
        $this->app['config']->set('auth.providers.stats', ['driver' => 'eloquent', 'model' => User::class]);
        $this->app['config']->set('auth.guards.stats', ['driver' => 'session', 'provider' => 'stats']);
        $this->app['config']->set('panneau.panels.stats.auth', ['mode' => 'panneau', 'guard' => 'stats', 'passkeys' => true]);

        $this->statsRoutes();

        $this->assertTrue(Route::has('panneau.stats.api.auth.passkeys.login'));
    }

    public function test_a_panel_without_a_domain_collides_with_one_on_a_domain_at_the_same_path(): void
    {
        // The default panel is at /panneau on every domain
        $this->app['config']->set('panneau.panels.stats.domain', 'stats.example.com');
        $this->app['config']->set('panneau.panels.stats.path', 'panneau');

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('both have their routes at stats.example.com/panneau');
        $this->statsRoutes();
    }
}
