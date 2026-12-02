<?php

namespace Panneau\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * The values of the params of a dashboard page in a query string, `params[content]=42`
 * (panneau-js decision 0118), as `readPageParams()` of `@panneau/protocol` reads them.
 *
 * @internal
 */
final class PageParamsQuery
{
    /**
     * @return array<string, string>
     *
     * @throws ValidationException For params that aren't names with a value each.
     */
    public static function read(Request $request): array
    {
        if (! $request->query->has('params')) {
            return [];
        }
        $params = $request->query('params');
        if (! is_array($params)) {
            self::fail();
        }
        $values = [];
        foreach ($params as $name => $value) {
            // An empty value is null after the middleware that converts empty strings
            if (! is_string($name) || preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $name) !== 1 || ! is_string($value) || $value === '') {
                self::fail();
            }
            $values[$name] = $value;
        }

        return $values;
    }

    private static function fail(): never
    {
        throw ValidationException::withMessages(['params' => [__('Each param of the page once, with a value: params[name]=value.')]]);
    }
}
