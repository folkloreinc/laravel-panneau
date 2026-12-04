<?php

namespace Panneau\Roles;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Config\Repository as Config;
use InvalidArgumentException;

/**
 * Sets the roles and the grants of a user, after checking them: the roles module must be on, the
 * roles defined in `panneau.roles.roles`, and the grants listed in `panneau.roles.grantable`.
 * `panneau:user` uses it, as will the invitations.
 *
 * @internal
 */
final class RoleAssignment
{
    public function __construct(
        private readonly RoleManager $roles,
        private readonly Config $config,
    ) {}

    public function enabled(): bool
    {
        return $this->config->get('panneau.roles.enabled') === true;
    }

    /**
     * Refuses roles and grants that can't be given, before anything is saved.
     *
     * @param  list<string>  $roles
     * @param  list<string>  $grants
     *
     * @throws InvalidArgumentException
     */
    public function check(array $roles, array $grants): void
    {
        if ($roles === [] && $grants === []) {
            return;
        }
        if (! $this->enabled()) {
            throw new InvalidArgumentException('Roles and grants need the roles module: set panneau.roles.enabled to true.');
        }
        $unknown = [
            ...array_diff($roles, array_keys($this->roles->roles())),
            ...array_diff($grants, $this->roles->grantable()),
        ];
        if ($unknown !== []) {
            throw new InvalidArgumentException(sprintf('Unknown roles or permissions: %s.', implode(', ', $unknown)));
        }
    }

    /**
     * Replaces the roles of a user, and their grants. An empty list leaves them as they are.
     *
     * @param  list<string>  $roles
     * @param  list<string>  $grants
     *
     * @throws InvalidArgumentException
     */
    public function assign(Authenticatable $user, array $roles, array $grants): void
    {
        $this->check($roles, $grants);
        if ($roles !== []) {
            $this->roles->syncRoles($user, $roles);
        }
        if ($grants !== []) {
            $this->roles->syncGrants($user, $grants);
        }
    }

    /**
     * Takes away the roles and the grants of a user, before they are deleted.
     */
    public function revoke(Authenticatable $user): void
    {
        if ($this->enabled()) {
            $this->roles->syncRoles($user, []);
            $this->roles->syncGrants($user, []);
        }
    }

    /**
     * @return list<string>
     */
    public function rolesOf(Authenticatable $user): array
    {
        return $this->enabled() ? $this->roles->rolesOf($user) : [];
    }

    /**
     * @return list<string>
     */
    public function grantsOf(Authenticatable $user): array
    {
        return $this->enabled() ? $this->roles->grantsOf($user) : [];
    }
}
