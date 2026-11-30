<?php

namespace Panneau\Tests\Feature\Panels;

use Illuminate\Auth\GenericUser;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Gate;
use LogicException;
use Panneau\Roles\Contracts\RoleStore;
use Panneau\Support\Facade as Panneau;
use Panneau\Tests\TestCase;
use TestApp\Panneau\Resources\TagsResource;

/**
 * The roles module and the panels (decision 0033, #316, step 5): a role opens the panels it
 * lists, and a role without `panels` opens the default panel only, as before.
 */
class PanelRolesTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        $app['config']->set('panneau.roles.enabled', true);
        $app['config']->set('panneau.roles.roles', [
            'admin' => ['label' => 'Admin', 'permissions' => ['*']],
            'analyst' => ['label' => 'Analyst', 'permissions' => [], 'panels' => ['stats']],
            'both' => ['label' => 'Both', 'permissions' => [], 'panels' => ['default', 'stats']],
        ]);
        $app['config']->set('panneau.panels', ['stats' => []]);
        $app->instance(RoleStore::class, new class implements RoleStore
        {
            /** @var array<string, list<string>> */
            private array $roles = ['1' => ['admin'], '2' => ['analyst'], '3' => ['both'], '4' => []];

            public function roles(Authenticatable $user): array
            {
                return $this->roles[(string) $user->getAuthIdentifier()] ?? [];
            }

            public function grants(Authenticatable $user): array
            {
                return [];
            }

            public function syncRoles(Authenticatable $user, array $roles): void
            {
                $this->roles[(string) $user->getAuthIdentifier()] = array_values($roles);
            }

            public function syncGrants(Authenticatable $user, array $permissions): void {}
        });
    }

    private function allows(int $id, string $ability): bool
    {
        return Gate::forUser(new GenericUser(['id' => $id]))->allows($ability);
    }

    public function test_a_role_without_panels_opens_the_default_panel_only(): void
    {
        $this->assertTrue($this->allows(1, 'viewPanneau'));
        $this->assertFalse($this->allows(1, 'viewPanneau:stats'));
    }

    public function test_a_role_opens_the_panels_it_lists(): void
    {
        $this->assertFalse($this->allows(2, 'viewPanneau'));
        $this->assertTrue($this->allows(2, 'viewPanneau:stats'));
        $this->assertTrue($this->allows(3, 'viewPanneau'));
        $this->assertTrue($this->allows(3, 'viewPanneau:stats'));
        $this->assertFalse($this->allows(4, 'viewPanneau'));
        $this->assertFalse($this->allows(4, 'viewPanneau:stats'));
    }

    public function test_a_panel_declared_after_the_gate_is_answered_too(): void
    {
        $this->app['config']->set('panneau.roles.roles.analyst.panels', ['reports']);
        $this->assertFalse($this->allows(2, 'viewPanneau:reports'));

        Panneau::panel('reports');

        $this->assertTrue($this->allows(2, 'viewPanneau:reports'));
    }

    public function test_the_project_defines_the_ability_of_a_panel_itself(): void
    {
        Gate::define('viewPanneau:stats', fn (): bool => false);

        $this->assertFalse($this->allows(2, 'viewPanneau:stats'));
    }

    public function test_panels_that_are_not_a_list_are_an_error_not_the_default_panel(): void
    {
        $this->app['config']->set('panneau.roles.roles.analyst.panels', 'stats');

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('panels');
        $this->allows(2, 'viewPanneau');
    }

    public function test_a_panel_that_does_not_exist_in_a_role_is_an_error(): void
    {
        $this->app['config']->set('panneau.roles.roles.analyst.panels', ['statz']);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('statz');
        $this->allows(2, 'viewPanneau:stats');
    }

    public function test_the_ability_of_a_panel_can_not_be_a_permission(): void
    {
        Panneau::resources([TagsResource::class]);
        $this->app['config']->set('panneau.panels.stats.gate', 'tags.view');

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('tags.view');
        // An admin has `*`, which must not open the stats panel
        $this->allows(1, 'tags.view');
    }
}
