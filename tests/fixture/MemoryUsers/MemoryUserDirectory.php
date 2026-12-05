<?php

namespace TestApp\MemoryUsers;

use Illuminate\Support\Carbon;

/**
 * Where the users that aren't Eloquent models live: an array, as a repository or an API would
 * keep them. Each read makes a new `MemoryUser`, as a repository makes a new entity, so a user
 * read before a change doesn't see it.
 */
class MemoryUserDirectory
{
    /**
     * @var array<string, array{id: string, name: string, email: string, password: string, remember_token: string|null, email_verified_at: string|null}>
     */
    private array $users = [];

    private int $next = 1;

    public function add(string $name, string $email, string $password, bool $verified = true): MemoryUser
    {
        $id = (string) $this->next++;
        $this->users[$id] = [
            'id' => $id,
            'name' => $name,
            'email' => $email,
            'password' => $password,
            'remember_token' => null,
            'email_verified_at' => $verified ? Carbon::now()->toIso8601String() : null,
        ];

        return new MemoryUser($this, $this->users[$id]);
    }

    public function find(string $id): ?MemoryUser
    {
        return isset($this->users[$id]) ? new MemoryUser($this, $this->users[$id]) : null;
    }

    public function findByEmail(string $email): ?MemoryUser
    {
        foreach ($this->users as $user) {
            if (mb_strtolower($user['email']) === mb_strtolower($email)) {
                return new MemoryUser($this, $user);
            }
        }

        return null;
    }

    /**
     * @param  array<string, string|null>  $attributes
     */
    public function update(string $id, array $attributes): void
    {
        if (isset($this->users[$id])) {
            $this->users[$id] = [...$this->users[$id], ...$attributes];
        }
    }

    public function delete(string $id): void
    {
        unset($this->users[$id]);
    }

    /**
     * @return list<MemoryUser>
     */
    public function all(): array
    {
        $users = $this->users;
        ksort($users, SORT_NUMERIC);

        return array_values(array_map(fn (array $user): MemoryUser => new MemoryUser($this, $user), $users));
    }
}
