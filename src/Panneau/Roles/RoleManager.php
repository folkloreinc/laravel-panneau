<?php

namespace Panneau\Roles;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Config\Repository as Config;
use InvalidArgumentException;
use LogicException;
use Panneau\Panels\Panel;
use Panneau\Panels\Panels;
use Panneau\Resources\RequestCache;
use Panneau\Resources\Resource;
use Panneau\Resources\ResourceRegistry;
use Panneau\Roles\Contracts\RoleStore;
use Stringable;

/**
 * The roles module (decision 0014): the roles of config, the roles and grants of users, and the
 * permissions they give. The Gate asks it about the permissions of Panneau through
 * `before()`; `ResourcePolicy` through `allows()`.
 */
final class RoleManager
{
    /**
     * The permission to assign roles and grants, with the Roles and Grants fields.
     */
    public const ASSIGN = 'roles.assign';

    /**
     * The ability to invite users to the admin (decision 0038), which a role with it, or with
     * `*`, has.
     */
    public const INVITE = 'invitePanneauUsers';

    public function __construct(
        private readonly Config $config,
        private readonly RoleStore $store,
        private readonly Panels $panels,
    ) {}

    /**
     * The roles of config, by id.
     *
     * @return array<string, array{label: string, permissions: list<string>, owned: bool, twoFactor: bool, panels: list<string>}>
     */
    public function roles(): array
    {
        $roles = [];
        $configured = $this->config->get('panneau.roles.roles', []);
        foreach (is_array($configured) ? $configured : [] as $id => $role) {
            $role = is_array($role) ? $role : [];
            $permissions = is_array($role['permissions'] ?? null) ? $role['permissions'] : [];
            $panels = $this->panelsOf((string) $id, $role);
            $roles[(string) $id] = [
                'label' => is_string($role['label'] ?? null) ? $role['label'] : (string) $id,
                'permissions' => array_values(array_map(strval(...), array_filter($permissions, is_string(...)))),
                'owned' => ($role['owned'] ?? false) === true,
                'twoFactor' => ($role['two_factor'] ?? false) === true,
                'panels' => $panels,
            ];
        }

        return $roles;
    }

    /**
     * The panels a role opens: those of its `panels`, the default panel without it. Anything
     * else is an error rather than the default panel, which would open the admin to a role
     * made for another panel.
     *
     * @param  array<mixed>  $role
     * @return list<string>
     */
    private function panelsOf(string $id, array $role): array
    {
        if (! array_key_exists('panels', $role)) {
            return [Panel::DEFAULT];
        }
        $panels = $role['panels'];
        if (! is_array($panels) || ! array_is_list($panels) || array_filter($panels, fn (mixed $panel): bool => ! is_string($panel)) !== []) {
            throw new LogicException(sprintf('panneau.roles.roles.%s.panels must be a list of ids of panels, such as [\'stats\'].', $id));
        }
        foreach ($panels as $panel) {
            if (! $this->panels->has($panel)) {
                throw new LogicException(sprintf('panneau.roles.roles.%s.panels names the panel "%s", which isn\'t declared.', $id, $panel));
            }
        }

        /** @var list<string> $panels */
        return $panels;
    }

    /**
     * Whether a role of the user opens a panel (decision 0033): a role lists the panels it opens
     * in `panels`, and a role without `panels` opens the default panel only.
     */
    public function opens(?Authenticatable $user, Panel $panel): bool
    {
        $roles = $this->roles();
        foreach ($this->rolesOf($user) as $role) {
            if (in_array($panel->id, $roles[$role]['panels'] ?? [], true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a role of the user requires two-factor authentication (`two_factor`, panneau-js
     * decision 0049).
     */
    public function requiresTwoFactor(?Authenticatable $user): bool
    {
        $roles = $this->roles();
        foreach ($this->rolesOf($user) as $role) {
            if (($roles[$role]['twoFactor'] ?? false) === true) {
                return true;
            }
        }

        return false;
    }

    /**
     * The permissions that can be granted to one user.
     *
     * @return list<string>
     */
    public function grantable(): array
    {
        return $this->names('panneau.roles.grantable');
    }

    /**
     * The roles of a user that config defines.
     *
     * @return list<string>
     */
    public function rolesOf(?Authenticatable $user): array
    {
        return $user !== null ? $this->read($user)['roles'] : [];
    }

    /**
     * The grants of a user that `grantable` lists.
     *
     * @return list<string>
     */
    public function grantsOf(?Authenticatable $user): array
    {
        return $user !== null ? $this->read($user)['grants'] : [];
    }

    /**
     * Replaces the roles of a user. Roles that config doesn't define are refused.
     *
     * @param  list<string>  $roles
     */
    public function syncRoles(Authenticatable $user, array $roles): void
    {
        $this->store->syncRoles($user, array_values(array_intersect($roles, array_keys($this->roles()))));
        RequestCache::forgetInRequest($user);
    }

    /**
     * Replaces the grants of a user. Permissions that `grantable` doesn't list are refused.
     *
     * @param  list<string>  $permissions
     */
    public function syncGrants(Authenticatable $user, array $permissions): void
    {
        $this->store->syncGrants($user, array_values(array_intersect($permissions, $this->grantable())));
        RequestCache::forgetInRequest($user);
    }

    /**
     * Removes the roles and the grants of a user that is deleted: the resource of users of
     * `panneau:install --users` calls it from its `deleted()` hook, and `panneau:user delete`
     * through `AdminUsers`. A new user with the same id would otherwise get them.
     */
    public function forget(Authenticatable $user): void
    {
        $this->store->syncRoles($user, []);
        $this->store->syncGrants($user, []);
        RequestCache::forgetInRequest($user);
    }

    /**
     * The roles that config doesn't define, and the permissions that `grantable` doesn't list,
     * among those given: what `assign()` refuses.
     *
     * @param  list<string>  $roles
     * @param  list<string>  $grants
     * @return list<string>
     */
    public function unknown(array $roles, array $grants = []): array
    {
        return [
            ...array_values(array_diff($roles, array_keys($this->roles()))),
            ...array_values(array_diff($grants, $this->grantable())),
        ];
    }

    /**
     * Replaces the roles of a user, and their grants, as `panneau:user` does: null leaves them as
     * they are. Nothing is changed when a role or a permission is unknown.
     *
     * @param  list<string>|null  $roles
     * @param  list<string>|null  $grants
     *
     * @throws InvalidArgumentException a role or a permission is unknown
     */
    public function assign(Authenticatable $user, ?array $roles, ?array $grants = null): void
    {
        $unknown = $this->unknown($roles ?? [], $grants ?? []);
        if ($unknown !== []) {
            throw new InvalidArgumentException(sprintf('Unknown roles or permissions: %s.', implode(', ', $unknown)));
        }
        if ($roles !== null) {
            $this->syncRoles($user, $roles);
        }
        if ($grants !== null) {
            $this->syncGrants($user, $grants);
        }
    }

    /**
     * Whether the user has a permission, through a role or a grant: `contests.update` is given
     * by `contests.update`, `contests.*` or `*`.
     */
    public function allows(?Authenticatable $user, string $permission): bool
    {
        if ($user === null) {
            return false;
        }
        $roles = $this->roles();
        $patterns = $this->grantsOf($user);
        foreach ($this->rolesOf($user) as $role) {
            array_push($patterns, ...($roles[$role]['permissions'] ?? []));
        }
        foreach ($patterns as $pattern) {
            if ($pattern === '*' || $pattern === $permission
                || (str_ends_with($pattern, '.*') && str_starts_with($permission, substr($pattern, 0, -1)))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether an ability is a permission of Panneau: `{resource}.{ability}` of a resource
     * registered in any panel (roles are the app's, decision 0033), the permissions to assign
     * roles and to invite users, or a name of `permissions` or `grantable`.
     * The Gate leaves the others to the project's own gates and policies.
     */
    public function knows(string $ability): bool
    {
        if ($ability === self::ASSIGN || $ability === self::INVITE || in_array($ability, [...$this->names('panneau.roles.permissions'), ...$this->grantable()], true)) {
            return true;
        }
        $dot = strpos($ability, '.');
        if ($dot === false) {
            return false;
        }
        $resource = substr($ability, 0, $dot);
        foreach ($this->panels->all() as $panel) {
            if ($this->panels->resolve($panel, ResourceRegistry::class)->find($resource) !== null) {
                return true;
            }
        }

        return false;
    }

    /**
     * The answer of the Gate before its gates and policies: `true` when the user has the
     * permission, nothing otherwise, so the project's own gates still apply.
     */
    public function before(?Authenticatable $user, string $ability): ?bool
    {
        // The door of another panel is opened by `panels` only, never by a permission
        foreach ($this->panels->all() as $panel) {
            if (! $panel->isDefault() && $panel->gate() === $ability) {
                if ($this->knows($ability)) {
                    throw new LogicException(sprintf('The ability of the panel "%s", "%s", is a permission of the roles, which any role with it, or with *, would have: give the panel another `gate`.', $panel->id, $ability));
                }

                return null;
            }
        }

        return $this->knows($ability) && $this->allows($user, $ability) ? true : null;
    }

    /**
     * Whether the user reaches only the items they own: they have roles, and all are `owned`.
     */
    public function ownsOnly(?Authenticatable $user): bool
    {
        $roles = $this->roles();
        $assigned = $this->rolesOf($user);

        // Not array_all(): PHP 8.3
        return $assigned !== []
            && array_filter($assigned, fn (string $role): bool => ! ($roles[$role]['owned'] ?? false)) === [];
    }

    /**
     * The scope of a resource for the user: with the owner scope of an `OwnedResource` for a
     * user who owns only their items.
     *
     * @param  array<string, mixed>  $scope
     * @return array<string, mixed>
     */
    public function scope(Resource $resource, ?Authenticatable $user, array $scope): array
    {
        if ($user === null || ! $resource instanceof OwnedResource || ! $this->ownsOnly($user)) {
            return $scope;
        }

        return [...$scope, ...$resource->ownerScope($user)];
    }

    /**
     * Whether the user can reach an item: always, unless they own only their items; then, the
     * item must be in the owner scope of its resource, which must say what users own.
     */
    public function owns(?Authenticatable $user, Resource $resource, ?object $item = null): bool
    {
        if (! $this->ownsOnly($user)) {
            return true;
        }
        if ($user === null || ! $resource instanceof OwnedResource) {
            return false;
        }
        if ($item === null) {
            return true;
        }
        foreach ($resource->ownerScope($user) as $column => $expected) {
            $actual = data_get($item, $column);
            $accepted = is_array($expected) && array_is_list($expected) ? $expected : [$expected];
            if (! in_array(self::comparable($actual), array_map(self::comparable(...), $accepted), true)) {
                return false;
            }
        }

        return true;
    }

    private static function comparable(mixed $value): mixed
    {
        return is_int($value) || is_float($value) || $value instanceof Stringable ? (string) $value : $value;
    }

    /**
     * @return array{roles: list<string>, grants: list<string>}
     */
    private function read(Authenticatable $user): array
    {
        // Once per request (#245): a user object kept by a long-lived process reads them again
        return RequestCache::rememberInRequest($user, 'roles.user', fn (): array => [
            'roles' => array_values(array_intersect($this->store->roles($user), array_keys($this->roles()))),
            'grants' => array_values(array_intersect($this->store->grants($user), $this->grantable())),
        ]);
    }

    /**
     * @return list<string>
     */
    private function names(string $key): array
    {
        $names = $this->config->get($key, []);

        return is_array($names) ? array_values(array_filter($names, is_string(...))) : [];
    }
}
