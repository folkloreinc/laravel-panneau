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
 * the checks, without the handler the app may give Eloquent (`handleMissingAttributeViolationUsing()`,
 * which may only log), and puts both back after, also when a check throws. A plain read of an
 * attribute that wasn't loaded (`$item->body`, `$item['body']`) throws, and the request fails
 * with a `LogicException` that names it, rather than being authorized.
 *
 * Any other read may see it as missing, without throwing: `isset()`, `??`, `empty()`,
 * `data_get()`, `getAttributes()`, `toArray()`, `getOriginal()`, a class cast, an accessor that
 * reads `$attributes`. A light read must load every column that a check reads, which
 * `EloquentRepository::findWithout()` does unless the column is named. Other items are checked
 * as they are: their repository makes sure they hold what the policies read.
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
        $handler = self::handler();
        Model::preventAccessingMissingAttributes();
        Model::handleMissingAttributeViolationUsing(null);
        try {
            return $check();
        } catch (MissingAttributeException $exception) {
            throw new LogicException(sprintf(
                'The light read of an item of "%s" (findHeader()) didn\'t load what a check reads: %s Load it in findHeader(), with what the policies and the fields of the header read.',
                $resource,
                $exception->getMessage(),
            ), 0, $exception);
        } finally {
            Model::preventAccessingMissingAttributes($previous);
            Model::handleMissingAttributeViolationUsing($handler);
        }
    }

    /**
     * The handler of missing attributes that the app gave Eloquent: Eloquent has no getter.
     */
    private static function handler(): ?callable
    {
        /** @var Closure(): (callable|null) $read */
        $read = Closure::bind(static fn (): mixed => Model::$missingAttributeViolationCallback, null, Model::class);

        return $read();
    }
}
