<?php

namespace Panneau\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Panneau\Panels\Panel;
use Panneau\Panels\Panels;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The `panneau.panel` middleware (`panneau.panel:stats`): makes a panel current while the
 * request is handled, and the panel that was current before current again once the response is
 * made (decision 0033). First in the groups of the routes of a panel other than the default
 * one: without a current panel, the current panel is the default one.
 *
 * The body of a streamed response is written in the panel too. What runs after the response is
 * sent, `terminate()` of middleware and callbacks deferred after the response, runs in the
 * default panel: it calls `Panels::using()` when it needs the panel of the request.
 */
final class SetCurrentPanel
{
    public function __construct(private readonly Panels $panels) {}

    public function handle(Request $request, Closure $next, string $panel = Panel::DEFAULT): Response
    {
        $response = $this->panels->using($panel, fn (): Response => $next($request));
        // The body of a streamed response is written once the response is sent, after this
        // middleware: in the panel of the request too
        if ($response instanceof StreamedResponse && ($callback = $response->getCallback()) !== null) {
            $response->setCallback(fn (): mixed => $this->panels->using($panel, fn (): mixed => $callback()));
        }

        return $response;
    }
}
