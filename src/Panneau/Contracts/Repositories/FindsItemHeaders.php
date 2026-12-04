<?php

namespace Panneau\Contracts\Repositories;

use Panneau\Fields\Field;

/**
 * A repository that finds an item for the header of its page, and for the data of the widgets
 * of that page, more cheaply than `find()` (panneau-js decision 0123): without the relations,
 * long texts or values computed from other stores that the whole item reads.
 *
 * `GET /resources/{resource}/{id}/header` and `GET /resources/{resource}/{id}/widgets/{widget}`
 * use it in place of `find()`. What it returns goes through the same checks as the whole item:
 * the policy's `view` decides whether the user sees it and its widgets, and the abilities of the
 * header are those the policies give it. So:
 *
 * - **Start from the scope**, as `find()` does: it is where tenants and owners are kept apart.
 *   An `EloquentRepository` calls `findWithColumns($id, $scope, [...])`, which builds on its
 *   scoped query and only needs the columns.
 * - **Load what the policies read** (an owner, a status, a flag), and the values of `$fields`.
 *   With Eloquent, an attribute that wasn't selected throws while the item is checked, instead
 *   of reading as null: the request fails rather than being authorized. Another kind of item
 *   must hold every value its policies read.
 *
 * Without it, both routes use `find()`.
 */
interface FindsItemHeaders
{
    /**
     * Finds an item by its public id, within the scope, as `find()` does, with at least the
     * values of `$fields` and what the policies read. Returns null when the item doesn't exist
     * or is outside the scope.
     *
     * @param  array<string, mixed>  $scope  The scope of the resource, as `find()` gets it.
     * @param  list<Field>  $fields  The fields the header reads: the title of the item and the
     *                               fields that the URLs of its link actions name.
     */
    public function findHeader(string $id, array $scope, array $fields): ?object;
}
