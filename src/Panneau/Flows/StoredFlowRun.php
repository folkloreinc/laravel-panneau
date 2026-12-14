<?php

namespace Panneau\Flows;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A run of a flow as it is stored, in `panneau_flow_runs`: its user, its flow, its current step,
 * and its state, which holds the status and the values of each step, the ids of the items it
 * saved (never the items), and the values kept for a later step. Its id (`run_…`) is `uid`.
 *
 * @property string $uid
 * @property string $panel
 * @property string $user_id
 * @property string $flow
 * @property FlowRunStatus $status
 * @property string|null $step
 * @property array<string, mixed> $state
 * @property array<string, mixed>|null $result
 * @property Carbon $expires_at
 * @property Carbon|null $finished_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 *
 * @internal
 */
final class StoredFlowRun extends Model
{
    protected $table = 'panneau_flow_runs';

    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => FlowRunStatus::class,
            'state' => 'array',
            'result' => 'array',
            'expires_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    public function isOpen(): bool
    {
        return $this->status === FlowRunStatus::Open;
    }
}
