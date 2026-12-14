<?php

namespace Panneau\Flows;

/**
 * Where a run of a flow stands (panneau-js decision 0132).
 */
enum FlowRunStatus: string
{
    case Open = 'open';
    case Finished = 'finished';
    case Cancelled = 'cancelled';
}
