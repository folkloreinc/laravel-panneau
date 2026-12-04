<?php

namespace Panneau\Auth;

use Illuminate\Contracts\Routing\UrlGenerator;
use Panneau\Panels\Panels;

/**
 * The URLs of the auth pages of the app, which the links of the emails open (panneau-js decision
 * 0048): `{path}/auth/reset-password`, `{path}/auth/verify-email` and `{path}/auth/invitation`,
 * outside the context.
 *
 * @internal
 */
final class AuthPages
{
    public const RESET_PASSWORD = 'auth/reset-password';

    public const VERIFY_EMAIL = 'auth/verify-email';

    public const INVITATION = 'auth/invitation';

    public function __construct(
        private readonly Panels $panels,
        private readonly UrlGenerator $url,
    ) {}

    /**
     * @param  array<string, string>  $query
     */
    public function url(string $page, array $query): string
    {
        $path = trim((string) $this->panels->config('path', 'panneau'), '/');

        return $this->url->to(($path !== '' ? $path.'/' : '').$page).'?'.http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }
}
