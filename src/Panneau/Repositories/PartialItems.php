<?php

namespace Panneau\Repositories;

use Closure;
use Illuminate\Database\Eloquent\MissingAttributeException;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * Checks on an item read partly, such as the light read of `FindsItemHeaders` (panneau-js
 * decision 0123): an attribute that the read didn't load must not read as null, where a policy
 * like `! $item->is_private` would let it through.
 *
 * For Eloquent models, it turns on `Model::preventAccessingMissingAttributes()` for the time of
 * the checks, and puts back what it was: an attribute that wasn't selected throws, and the
 * request fails with a `LogicException` that names it, rather than being authorized. Other items
 * are checked as they are: their repository makes sure they hold what the policies read.
 *
 * @internal
 */
final class PartialItems
{
    /**
     * @template T
     *
     * @param  Closure(): T  $check
     * @return T
     *
     * @throws LogicException When an attribute that wasn't loaded is read.
     */
    public static function strictly(string $resource, Closure $check): mixed
    {
        $previous = Model::preventsAccessingMissingAttributes();
        Model::preventAccessingMissingAttributes();
        try {
            return $check();
        } catch (MissingAttributeException $exception) {
            throw new LogicException(sprintf(
                'The light read of an item of "%s" (findHeader()) didn\'t load what a check reads: %s Select it in findHeader(), with what the policies and the fields of the header read.',
                $resource,
                $exception->getMessage(),
            ), 0, $exception);
        } finally {
            Model::preventAccessingMissingAttributes($previous);
        }
    }
}
