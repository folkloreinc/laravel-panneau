<?php

namespace TestApp\Panneau\Flows;

use Illuminate\Support\Facades\Storage;
use Panneau\Flows\FlowRun;
use Panneau\Flows\FlowStep;
use Panneau\Flows\FlowValues;
use RuntimeException;

/**
 * Confirms the import, and removes the staged file.
 */
class ConfirmImportStep extends FlowStep
{
    /**
     * Whether `cancelled()` fails.
     */
    public static bool $fails = false;

    public function handle(FlowValues $values, FlowRun $run): void
    {
        Storage::disk('local')->delete(StageFileStep::path($run->id()));
    }

    public function cancelled(FlowRun $run): void
    {
        if (self::$fails) {
            throw new RuntimeException('The import can\'t be cleaned up.');
        }
    }
}
