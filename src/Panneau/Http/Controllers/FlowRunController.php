<?php

namespace Panneau\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Panneau\Flows\FlowRuns;
use Panneau\Flows\FlowRunStatus;
use Panneau\Http\Controllers\Concerns\ReadsRouteParameters;

/**
 * The runs of the flows (panneau-js decision 0132): `POST /flows/{flow}/runs` starts one (or
 * answers the user's open run), `GET /flows/{flow}/runs/{run}` reads it,
 * `POST /flows/{flow}/runs/{run}/steps/{step}` submits or skips a step,
 * `DELETE /flows/{flow}/runs/{run}` cancels it, and `GET /flows/runs` lists the user's open runs.
 *
 * @internal
 */
final class FlowRunController
{
    use ReadsRouteParameters;

    public function __construct(private readonly FlowRuns $runs) {}

    public function index(Request $request): JsonResponse
    {
        $flow = $request->query('flow');
        $status = $request->query('status', FlowRunStatus::Open->value);
        $status = is_string($status) ? FlowRunStatus::tryFrom($status) : null;
        if ($status === null) {
            throw ValidationException::withMessages(['status' => [__('The status is open, finished or cancelled.')]]);
        }

        return new JsonResponse(['data' => $this->runs->list($request->user(), $status, is_string($flow) && $flow !== '' ? $flow : null, $request)]);
    }

    public function store(Request $request): JsonResponse
    {
        $started = $this->runs->start($request->user(), $this->routeParameter($request, 'flow'), $request);

        return new JsonResponse(['run' => $started['run']], $started['created'] ? 201 : 200);
    }

    public function show(Request $request): JsonResponse
    {
        return new JsonResponse(['run' => $this->runs->show(
            $request->user(),
            $this->routeParameter($request, 'flow'),
            $this->routeParameter($request, 'run'),
            $request,
        )]);
    }

    public function submit(Request $request): JsonResponse
    {
        return new JsonResponse(['run' => $this->runs->submit(
            $request->user(),
            $this->routeParameter($request, 'flow'),
            $this->routeParameter($request, 'run'),
            $this->routeParameter($request, 'step'),
            $request->all(),
            $request,
        )]);
    }

    public function destroy(Request $request): JsonResponse
    {
        return new JsonResponse(['run' => $this->runs->cancel(
            $request->user(),
            $this->routeParameter($request, 'flow'),
            $this->routeParameter($request, 'run'),
            filter_var($request->input('discard', $request->query('discard', false)), FILTER_VALIDATE_BOOLEAN),
            $request,
        )]);
    }
}
