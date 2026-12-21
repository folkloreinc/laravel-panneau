<?php

namespace Panneau\Console;

use Illuminate\Console\Command;
use Panneau\Flows\FlowRuns;

/**
 * Cancels the open runs of flows that expired, keeping what they saved, and calls the
 * `cancelled()` of their steps, then removes the finished and cancelled runs that expired
 * (panneau-js decision 0132). Schedule it:
 * `Schedule::command('panneau:expire-flow-runs')->daily()->withoutOverlapping()->onOneServer()`.
 */
final class ExpireFlowRunsCommand extends Command
{
    protected $signature = 'panneau:expire-flow-runs';

    protected $description = 'Cancel the open runs of flows that expired, and remove the old ones';

    public function handle(FlowRuns $runs): int
    {
        $counts = $runs->expire();
        $this->components->info(sprintf(
            'Cancelled %d expired %s, removed %d.',
            $counts['cancelled'],
            $counts['cancelled'] === 1 ? 'run' : 'runs',
            $counts['removed'],
        ));

        return self::SUCCESS;
    }
}
