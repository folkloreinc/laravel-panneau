<?php

namespace TestApp\Panneau\Flows;

use Illuminate\Support\Facades\Storage;
use Panneau\Fields\Textarea;
use Panneau\Flows\FlowRun;
use Panneau\Flows\FlowStep;
use Panneau\Flows\FlowValues;

/**
 * Stages the content of the import in a file, outside the database, until the run is over.
 */
class StageFileStep extends FlowStep
{
    /**
     * The runs whose `cancelled()` was called, with their user's id.
     *
     * @var list<array{0: string, 1: mixed}>
     */
    public static array $cancelled = [];

    /**
     * The hooks called, in order: `discard` and `cancelled`.
     *
     * @var list<string>
     */
    public static array $calls = [];

    public static function path(string $run): string
    {
        return 'staged/'.$run.'.txt';
    }

    public function fields(): array
    {
        return [Textarea::make('content')->required()];
    }

    public function handle(FlowValues $values, FlowRun $run): void
    {
        Storage::disk('local')->put(self::path($run->id()), $values->string('content'));
        $run->remember(['path' => self::path($run->id())]);
    }

    public function discard(FlowRun $run): void
    {
        self::$calls[] = 'discard';
    }

    public function cancelled(FlowRun $run): void
    {
        self::$calls[] = 'cancelled';
        self::$cancelled[] = [$run->id(), $run->user()?->getAuthIdentifier()];
        $path = $run->remembered($this->id())['path'] ?? null;
        if (is_string($path)) {
            Storage::disk('local')->delete($path);
        }
    }
}
