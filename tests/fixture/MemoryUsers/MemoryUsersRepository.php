<?php

namespace TestApp\MemoryUsers;

use Illuminate\Contracts\Pagination\LengthAwarePaginator as LengthAwarePaginatorContract;
use Illuminate\Pagination\LengthAwarePaginator;
use InvalidArgumentException;
use LogicException;
use Panneau\Contracts\ResourceRepository;
use Panneau\Query\ResourceQuery;

/**
 * The repository of the resource of the memory users: the items are `MemoryUser` objects.
 */
class MemoryUsersRepository implements ResourceRepository
{
    public function __construct(private readonly MemoryUserDirectory $directory) {}

    public function query(ResourceQuery $query): LengthAwarePaginatorContract
    {
        $users = $this->directory->all();
        if ($query->ids !== null) {
            $users = array_values(array_filter($users, fn (MemoryUser $user): bool => in_array($user->id, $query->ids, true)));
        }

        return new LengthAwarePaginator(array_slice($users, ($query->page - 1) * $query->perPage, $query->perPage), count($users), $query->perPage, $query->page);
    }

    public function find(string $id, array $scope): ?object
    {
        return $this->directory->find($id);
    }

    public function create(array $values, array $scope): object
    {
        throw new LogicException('Memory users are invited.');
    }

    public function update(object $item, array $values): object
    {
        $user = $this->user($item);
        $this->directory->update($user->id, array_map(strval(...), array_intersect_key($values, ['name' => true, 'email' => true])));

        return $this->directory->find($user->id) ?? $user;
    }

    public function delete(object $item): void
    {
        $this->directory->delete($this->user($item)->id);
    }

    public function id(object $item): string
    {
        return $this->user($item)->id;
    }

    public function version(object $item): ?string
    {
        return null;
    }

    private function user(object $item): MemoryUser
    {
        if (! $item instanceof MemoryUser) {
            throw new InvalidArgumentException(sprintf('Expected a %s, got %s.', MemoryUser::class, $item::class));
        }

        return $item;
    }
}
