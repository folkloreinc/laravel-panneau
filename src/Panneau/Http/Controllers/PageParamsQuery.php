<?php

namespace Panneau\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * The values of the params of a dashboard page in a query string, `params[content]=42`
 * (panneau-js decision 0120), as `readPageParams()` of `@panneau/protocol` reads them: each one
 * once, with a value of at most 255 characters (code points). Keys that only start with `params`,
 * such as `paramsFoo`, are not params.
 *
 * @internal
 */
final class PageParamsQuery
{
    /**
     * The longest value of a param, as `PAGE_PARAM_MAX_LENGTH` of `@panneau/protocol`.
     */
    public const MAX_LENGTH = 255;

    /**
     * @return array<string, string>
     *
     * @throws ValidationException For params that aren't names with a value each, once.
     */
    public static function read(Request $request): array
    {
        if (! $request->query->has('params')) {
            return [];
        }
        // A param given twice, which PHP would read as its last value: each pair on its own, as
        // PHP reads names (`+`, spaces, what follows `]`)
        $seen = [];
        foreach (explode('&', (string) $request->server('QUERY_STRING')) as $pair) {
            if ($pair === '') {
                continue;
            }
            parse_str($pair, $parsed);
            if (! array_key_exists('params', $parsed)) {
                continue;
            }
            if (! is_array($parsed['params'])) {
                self::fail();
            }
            foreach (array_keys($parsed['params']) as $name) {
                if (isset($seen[$name])) {
                    self::fail();
                }
                $seen[$name] = true;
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
