<?php

namespace TestApp\Panneau\Flows;

use Panneau\Flows\Flow;

/**
 * An import in two steps: the first one stages a file, the second one confirms it. A run that
 * is cancelled removes the staged file.
 */
class ImportFilmsFlow extends Flow
{
    public function resumable(): bool
    {
        return false;
    }

    public function steps(): array
    {
        return [
            StageFileStep::make('file'),
            ConfirmImportStep::make('confirm'),
        ];
    }
}
