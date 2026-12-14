<?php

namespace TestApp\Policies;

use Illuminate\Contracts\Auth\Authenticatable;

/**
 * The policy of the editions, the selections and the films of the guided flows' tests.
 */
class FestivalPolicy
{
    /**
     * Abilities denied by the current test, as `model.ability`: `film.create`.
     *
     * @var list<string>
     */
    public static array $denied = [];

    public function viewAny(Authenticatable $user): bool
    {
        return true;
    }

    public function view(Authenticatable $user, object $item): bool
    {
        return true;
    }

    public function create(Authenticatable $user, ?string $class = null): bool
    {
        return true;
    }

    public function update(Authenticatable $user, object $item): bool
    {
        return true;
    }

    public function delete(Authenticatable $user, object $item): bool
    {
        return true;
    }

    public function before(Authenticatable $user, string $ability, mixed $item = null): ?bool
    {
        $class = is_object($item) ? $item::class : $item;
        $model = is_string($class) ? strtolower(class_basename($class)) : null;

        return $model !== null && in_array($model.'.'.$ability, self::$denied, true) ? false : null;
    }
}
