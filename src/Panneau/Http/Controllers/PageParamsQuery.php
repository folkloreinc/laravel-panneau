<?php

namespace Panneau\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * The values of the params of a dashboard page in a query string, `params[content]=42`
 * (panneau-js decision 0118), as `readPageParams()` of `@panneau/protocol` reads them: each one
 * once, with a value of at most 255 characters.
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
    /**
     * The longest value of a param, as `PAGE_PARAM_MAX_LENGTH` of `@panneau/protocol`.
     */
    public const MAX_LENGTH = 255;

    public static function read(Request $request): array
    {
        if (! $request->query->has('params')) {
            return [];
        }
        // A param given twice, which PHP would read as its last value
        $seen = [];
        foreach (explode('&', (string) $request->server('QUERY_STRING')) as $pair) {
            $key = urldecode(explode('=', $pair, 2)[0]);
            if (str_starts_with($key, 'params[')) {
                if (isset($seen[$key])) {
                    self::fail();
                }
                $seen[$key] = true;
            }
        }
        $params = $request->query('params');
        if (! is_array($params)) {
            self::fail();
        }
        $values = [];
        foreach ($params as $name => $value) {
            // An empty value is null after the middleware that converts empty strings
            if (! is_string($name) || preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $name) !== 1 || ! is_string($value) || $value === '' || mb_strlen($value) > self::MAX_LENGTH) {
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
