<?php

namespace Panneau\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Panneau\Panels\Panel;
use Panneau\Panels\Panels;
use Symfony\Component\HttpFoundation\Response;

/**
 * The `panneau.panel` middleware (`panneau.panel:stats`): makes a panel current while the
 * request is handled, and the panel that was current before current again once the response is
 * made (decision 0033). First in the groups of the routes of a panel other than the default
 * one: without a current panel, the current panel is the default one.
 */
final class SetCurrentPanel
{
    public function __construct(private readonly Panels $panels) {}

    public function handle(Request $request, Closure $next, string $panel = Panel::DEFAULT): Response
    {
        return $this->panels->using($panel, fn (): Response => $next($request));
    }
}
