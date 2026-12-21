<?php

namespace Panneau\Flows;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Contracts\Validation\Factory as ValidationFactory;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use LogicException;
use Panneau\Auth\Authorizer;
use Panneau\Definition\DefinitionBuilder;
use Panneau\Fields\Field;
use Panneau\Forms\Form;
use Panneau\Forms\FormMode;
use Panneau\Media\MediaReferences;
use Panneau\Operations\Concerns\ResolvesItems;
use Panneau\Operations\Concerns\ValidatesValues;
use Panneau\Operations\CreateItem;
use Panneau\Operations\DeleteItem;
use Panneau\Operations\UpdateItem;
use Panneau\Panels\Panel;
use Panneau\Panels\Panels;
use Panneau\Resources\ItemReference;
use Panneau\Resources\ItemSerializer;
use Panneau\Resources\ResourceRegistry;
use Panneau\Uploads\Uploads;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The runs of the flows (panneau-js decision 0132), as their endpoints answer them: a run is
 * started, read, its steps submitted or skipped, and cancelled, keeping or deleting what it
 * saved. A run belongs to its user: another user's run is not found. A user has at most one open
 * run of a flow.
 *
 * Each submission runs in a database transaction: a step that fails saves nothing. There is no
 * transaction over the run.
 *
 * @internal
 */
final class FlowRuns
{
    use ResolvesItems;
    use ValidatesValues;

    /**
     * The expired runs cancelled at once, when their steps declare `cancelled()`.
     */
    private const EXPIRE_CHUNK = 100;

    public function __construct(
        private readonly FlowRegistry $flows,
        private readonly FlowAbilities $abilities,
        private readonly ResourceRegistry $resources,
        private readonly Authorizer $authorizer,
        private readonly DefinitionBuilder $definition,
        private readonly ItemSerializer $serializer,
        private readonly ValidationFactory $validator,
        private readonly Uploads $uploads,
        private readonly Panels $panels,
        private readonly DatabaseManager $db,
        private readonly Config $config,
        private readonly CreateItem $createItem,
        private readonly UpdateItem $updateItem,
        private readonly DeleteItem $deleteItem,
    ) {}

    /**
     * Starts a run of a flow, or answers the user's open run of it, for a flow that can be
     * resumed. A flow that can't be resumed cancels the open run first, keeping what it saved.
     *
     * @return array{run: array<string, mixed>, created: bool}
     *
     * @throws NotFoundHttpException When the flow doesn't exist.
     * @throws AuthorizationException When the user can't start it.
     */
    public function start(?Authenticatable $user, string $flowId, Request $request): array
    {
        $userId = $this->userId($user);
        $flow = $this->findFlow($flowId);
        if (! $this->abilities->canStart($user, $flow)) {
            throw new AuthorizationException;
        }
        $open = $this->openStored($userId, $flow->id());
        if ($open !== null) {
            if ($flow->resumable()) {
                return ['run' => $this->serialize($this->runOf($open, $flow, $user, $request)), 'created' => false];
            }
            $this->cancelRun($this->runOf($open, $flow, $user, $request));
        }

        $stored = new StoredFlowRun([
            'uid' => 'run_'.Str::lower((string) Str::ulid()),
            'panel' => $this->panels->current()->id,
            'user_id' => $userId,
            'flow' => $flow->id(),
            'status' => FlowRunStatus::Open,
            'state' => ['steps' => (object) []],
        ]);
        $run = $this->runOf($stored, $flow, $user, $request);
        $first = $this->flows->steps($flow)[0]->id();
        $this->moveTo($run, $user, $this->reachable($run, $user, $first));

        return ['run' => $this->serialize($run), 'created' => true];
    }

    /**
     * A run of the user, as it stands.
     *
     * @return array<string, mixed>
     *
     * @throws NotFoundHttpException When the flow or the run doesn't exist, or the run is
     *                               another user's.
     */
    public function show(?Authenticatable $user, string $flowId, string $runId, Request $request): array
    {
        $flow = $this->findFlow($flowId);

        return $this->serialize($this->runOf($this->findStored($user, $flow, $runId), $flow, $user, $request));
    }

    /**
     * Submits a step of a run, `{ "values": { … } }`, or skips it, `{ "skip": true }`, and moves
     * the run to its next step, or finishes it.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     *
     * @throws NotFoundHttpException When the flow, the run or the step doesn't exist.
     * @throws ConflictHttpException When the run is not open, the step can't be reached yet,
     *                               or a required step is skipped.
     */
    public function submit(?Authenticatable $user, string $flowId, string $runId, string $stepId, array $payload, Request $request): array
    {
        $flow = $this->findFlow($flowId);
        $stored = $this->findStored($user, $flow, $runId);
        $run = $this->runOf($stored, $flow, $user, $request);
        if (! $stored->isOpen()) {
            throw new ConflictHttpException(__('This run is over.'));
        }
        $step = $this->step($flow, $stepId) ?? throw new NotFoundHttpException;
        if (! $this->canReach($run, $step)) {
            throw new ConflictHttpException(__('This step can\'t be done yet.'));
        }

        if (filter_var($payload['skip'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            if (! $step->isOptional()) {
                throw new ConflictHttpException(__('This step can\'t be skipped.'));
            }
            $run->setStep($step->id(), FlowRun::SKIPPED, FlowRun::USER, $run->values($step->id()));
        } else {
            $values = is_array($payload['values'] ?? null) ? $payload['values'] : [];
            $this->db->transaction(function () use ($run, $step, $user, $values, $request): void {
                $run->submitting($step->id());
                try {
                    $kept = $this->handle($run, $step, $user, $values, $request);
                } finally {
                    $run->submitting(null);
                }
                $run->setStep($step->id(), FlowRun::DONE, null, $kept);
                $stored = $run->stored();
                $stored->expires_at = $this->expiry();
                $stored->save();
            });
        }

        $next = $flow->next($run, $step->id());
        if ($next !== null && $this->step($flow, $next) === null) {
            throw new LogicException(sprintf('The flow "%s" goes from the step "%s" to "%s", which it doesn\'t have.', $flow->id(), $step->id(), $next));
        }
        $this->moveTo($run, $user, $next !== null ? $this->reachable($run, $user, $next) : null);

        return $this->serialize($run);
    }

    /**
     * Cancels a run, keeping what its steps saved, or deleting it with `$discard`, when every
     * step that saved something can (`discardable`).
     *
     * @return array<string, mixed>
     *
     * @throws ConflictHttpException When the run is not open, or can't delete what it saved.
     */
    public function cancel(?Authenticatable $user, string $flowId, string $runId, bool $discard, Request $request): array
    {
        $flow = $this->findFlow($flowId);
        $stored = $this->findStored($user, $flow, $runId);
        $run = $this->runOf($stored, $flow, $user, $request);
        if (! $stored->isOpen()) {
            throw new ConflictHttpException(__('This run is over.'));
        }
        if ($discard && ! $this->discardable($run)) {
            throw new ConflictHttpException(__('What this run saved can\'t be deleted.'));
        }
        // The run is cancelled, then what it saved deleted, in one transaction: a run that
        // another request finished or cancelled in the meantime is left as it is
        $cancelled = $this->db->transaction(function () use ($run, $discard, $user, $request): bool {
            if (! $this->markCancelled($run->stored())) {
                return false;
            }
            if ($discard) {
                $this->discard($run, $user, $request);
                $run->stored()->save();
            }

            return true;
        });
        if (! $cancelled) {
            throw new ConflictHttpException(__('This run is over.'));
        }
        $this->callCancelled($run);

        return $this->serialize($run);
    }

    /**
     * The user's open runs, of every flow or of one, newest first: those of the flows that can
     * be resumed and that they can still start.
     *
     * @return list<array<string, mixed>>
     */
    public function open(?Authenticatable $user, ?string $flowId, Request $request): array
    {
        return $this->list($user, FlowRunStatus::Open, $flowId, $request);
    }

    /**
     * The user's runs in a state, of every flow or of one, newest first, without their steps:
     * the open runs of the flows that can be resumed, and those that didn't expire.
     *
     * @return list<array<string, mixed>>
     */
    public function list(?Authenticatable $user, FlowRunStatus $status, ?string $flowId, Request $request): array
    {
        $userId = $this->userId($user);
        $flows = array_filter(
            $this->flows->all(),
            fn (Flow $flow): bool => ($status !== FlowRunStatus::Open || $flow->resumable()) && ($flowId === null || $flow->id() === $flowId),
        );
        if ($flows === []) {
            return [];
        }
        $runs = StoredFlowRun::query()
            ->where('panel', $this->panels->current()->id)
            ->where('user_id', $userId)
            ->whereIn('flow', array_keys($flows))
            ->where('status', $status->value)
            ->where('expires_at', '>', Carbon::now())
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->get();

        return array_values(array_map(
            fn (StoredFlowRun $stored): array => $this->summary($this->runOf($stored, $flows[$stored->flow], $user, $request)->stored()),
            $runs->all(),
        ));
    }

    /**
     * The data of a `flow` widget: the user's open run of the flow, or null.
     *
     * @return array{run: array<string, mixed>|null}
     */
    public function widgetData(?Authenticatable $user, string $flowId, Request $request): array
    {
        return ['run' => $this->open($user, $flowId, $request)[0] ?? null];
    }

    /**
     * Cancels the open runs that expired, keeping what they saved, and removes the finished and
     * cancelled runs that expired. The runs of the flows whose steps declare `cancelled()` are
     * cancelled one by one, in chunks, to call it; the others in one update.
     *
     * @return array{cancelled: int, removed: int}
     */
    public function expire(): array
    {
        $now = Carbon::now();
        $removed = StoredFlowRun::query()
            ->where('status', '!=', FlowRunStatus::Open->value)
            ->where('expires_at', '<=', $now)
            ->delete();
        $expired = fn (): Builder => StoredFlowRun::query()
            ->where('status', FlowRunStatus::Open->value)
            ->where('expires_at', '<=', $now);

        $cancelled = 0;
        foreach ($expired()->distinct()->pluck('panel') as $panel) {
            if (! is_string($panel) || ! $this->panels->has($panel)) {
                continue;
            }
            $cancelled += $this->panels->using($panel, fn (Panel $current): int => $this->expireWithHooks($current, $expired()->where('panel', $panel)));
        }
        $cancelled += $expired()->update([
            'status' => FlowRunStatus::Cancelled->value,
            'step' => null,
            'finished_at' => $now,
            'expires_at' => $this->expiry(),
        ]);

        return ['cancelled' => $cancelled, 'removed' => (int) $removed];
    }

    /**
     * Cancels the expired open runs of a panel, current, whose flow has a step that declares
     * `cancelled()`, and calls it, without a user.
     *
     * @param  Builder<StoredFlowRun>  $query
     */
    private function expireWithHooks(Panel $panel, Builder $query): int
    {
        $flows = $this->panels->resolve($panel, FlowRegistry::class);
        $resources = $this->panels->resolve($panel, ResourceRegistry::class);
        $hooked = array_filter($flows->all(), fn (Flow $flow): bool => $this->cancelledSteps($flows->steps($flow)) !== []);
        if ($hooked === []) {
            return 0;
        }

        $cancelled = 0;
        $request = Request::create('/');
        $query->whereIn('flow', array_keys($hooked))->chunkById(
            self::EXPIRE_CHUNK,
            function (Collection $runs) use ($hooked, $flows, $resources, $request, &$cancelled): void {
                foreach ($runs as $stored) {
                    $flow = $hooked[$stored->flow];
                    if ($this->cancelRun(new FlowRun($stored, $flow, $flows->steps($flow), null, $request, $resources), $flows)) {
                        $cancelled++;
                    }
                }
            },
        );

        return $cancelled;
    }

    /**
     * A run in the protocol: where it stands, and its steps.
     *
     * @return array<string, mixed>
     */
    public function serialize(FlowRun $run): array
    {
        $stored = $run->stored();
        $steps = [];
        foreach ($this->flows->steps($run->flow()) as $step) {
            $status = $run->status($step->id());
            $entry = ['id' => $step->id(), 'status' => $status];
            $reason = $run->reason($step->id());
            if ($status === FlowRun::SKIPPED && $reason !== null) {
                $entry['reason'] = $reason;
            }
            // The steps the user reached have their values: those of their form. Not the steps
            // the server passed over
            if ($step->id() === $stored->step || $status === FlowRun::DONE || $reason === FlowRun::USER) {
                $entry['values'] = (object) ($stored->isOpen() ? $this->valuesOf($run, $step) : $run->values($step->id()));
            }
            $items = $this->itemsOf($run, $step);
            if ($items !== []) {
                $entry['items'] = $items;
            }
            $steps[] = $entry;
        }

        $definition = [...$this->summary($stored), 'steps' => $steps];
        if ($stored->isOpen()) {
            $definition['discardable'] = $this->discardable($run);
        }
        if ($stored->status === FlowRunStatus::Finished) {
            $definition['result'] = (object) ($stored->result ?? []);
        }

        return $definition;
    }

    /**
     * A run without its steps, for the places that offer to continue it.
     *
     * @return array<string, mixed>
     */
    private function summary(StoredFlowRun $stored): array
    {
        return [
            'id' => $stored->uid,
            'flow' => $stored->flow,
            'status' => $stored->status->value,
            'step' => $stored->isOpen() ? $stored->step : null,
            'createdAt' => $stored->created_at?->toIso8601String(),
            'updatedAt' => $stored->updated_at?->toIso8601String(),
            'expiresAt' => $stored->expires_at->toIso8601String(),
        ];
    }

    /**
     * Saves a step, or keeps its values, and answers the values it keeps for Back: those of its
     * fields, as submitted.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function handle(FlowRun $run, Step $step, ?Authenticatable $user, array $input, Request $request): array
    {
        if ($step instanceof ResourceStep) {
            return $this->handleResourceStep($run, $step, $user, $input, $request);
        }
        if (! $step instanceof FlowStep) {
            throw new LogicException(sprintf('The step "%s" is not a %s nor a %s.', $step->id(), ResourceStep::class, FlowStep::class));
        }
        $fields = $step->fields();
        $uploads = $this->uploadResolver($user);
        $values = $fields === [] && $step->component() !== null
            ? $input
            : Form::validate(
                $this->validator,
                $fields,
                $input,
                $this->validationContext($user, $request, FormMode::Create, uploads: $uploads),
                $step->layout(),
            );
        $step->handle(new FlowValues($values, $uploads), $run);

        return $this->onlyFields($input, $fields, $fields === []);
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function handleResourceStep(FlowRun $run, ResourceStep $step, ?Authenticatable $user, array $input, Request $request): array
    {
        $resource = $this->abilities->resourceOf($step);
        // Only the fields of the step: the client can't set the others
        $input = $this->onlyFields($input, $this->abilities->fields($step));
        $hidden = $step->hiddenValues($run);
        $existing = $run->itemId($step->item());

        if ($step->mode() === ResourceStep::UPDATE || $existing !== null) {
            if ($existing === null) {
                throw new LogicException(sprintf('The step "%s" updates the item "%s" of the run, which no earlier step put in it.', $step->id(), $step->item()));
            }
            $this->updateItem->handle($user, $resource, $existing, [...$input, ...$hidden], null, $request);
            if ($step->mode() !== ResourceStep::UPDATE) {
                $run->collect($step->item(), $step->id(), $input);
            }
            $run->setUpdated($step->id(), $step->item());

            return $input;
        }
        if ($step->mode() === ResourceStep::COLLECT) {
            Form::validate(
                $this->validator,
                $this->abilities->writableFields($user, $step),
                $input,
                $this->validationContext($user, $request, FormMode::Create, uploads: $this->uploadResolver($user)),
            );
            $run->collect($step->item(), $step->id(), $input);

            return $input;
        }
        $item = $this->createItem->handle($user, $resource, [...$run->collected($step->item()), ...$input, ...$hidden], $request)['item'];
        $run->putCreated($step->item(), $item, $resource);

        return $input;
    }

    /**
     * Deletes what the steps of a run saved, the last first: the items that its `ResourceStep`s
     * created, and what its `FlowStep`s discard.
     */
    private function discard(FlowRun $run, ?Authenticatable $user, Request $request): void
    {
        $entries = $run->entries();
        foreach (array_reverse($this->flows->steps($run->flow())) as $step) {
            if ($run->status($step->id()) !== FlowRun::DONE) {
                continue;
            }
            if ($step instanceof FlowStep && $step->discards()) {
                $step->discard($run);

                continue;
            }
            foreach ($entries as $key => $entry) {
                if ($entry['created'] && $entry['step'] === $step->id()) {
                    foreach ($entry['ids'] as $id) {
                        $this->deleteItem->handle($user, $entry['resource'], $id, $request);
                    }
                    $run->forget($key);
                }
            }
        }
    }

    /**
     * Whether every step that saved something can delete it: a `ResourceStep` that created its
     * item, or that updated an item the run created, and a `FlowStep` that declares `discard()`
     * or put nothing in the run.
     */
    private function discardable(FlowRun $run): bool
    {
        $entries = $run->entries();
        foreach ($this->flows->steps($run->flow()) as $step) {
            if ($run->status($step->id()) !== FlowRun::DONE) {
                continue;
            }
            if ($step instanceof FlowStep) {
                if ($step->discards()) {
                    continue;
                }
                foreach ($entries as $entry) {
                    if ($entry['step'] === $step->id()) {
                        return false;
                    }
                }

                continue;
            }
            if ($step instanceof ResourceStep && $run->updated($step->id()) !== null) {
                $entry = $entries[$step->item()] ?? null;
                if ($entry === null || ! $entry['created']) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * Moves an open run to a step, or finishes it when there is none, and saves it.
     */
    private function moveTo(FlowRun $run, ?Authenticatable $user, ?string $step): void
    {
        $stored = $run->stored();
        $stored->expires_at = $this->expiry();
        if ($step !== null) {
            $stored->step = $step;
            $stored->save();

            return;
        }
        $stored->status = FlowRunStatus::Finished;
        $stored->step = null;
        $stored->finished_at = Carbon::now();
        $stored->result = $run->flow()->finished($run, new FlowResult(fn (object $item): ?array => $run->locate($item)))->toArray();
        $stored->save();
    }

    /**
     * The first step from this one that the run doesn't pass over: an optional step the user
     * can't do (`forbidden`), and a step that has nothing to do (`done`) are skipped. Null when
     * none is left: the run finishes.
     */
    private function reachable(FlowRun $run, ?Authenticatable $user, string $candidate): ?string
    {
        $flow = $run->flow();
        $seen = [];
        $next = $candidate;
        while ($next !== null && ! isset($seen[$next])) {
            $seen[$next] = true;
            $step = $this->step($flow, $next) ?? throw new LogicException(sprintf('The flow "%s" has no step "%s".', $flow->id(), $next));
            $passedOver = $run->reason($step->id()) === FlowRun::NOTHING_TO_DO;
            if ($step->isOptional() && ! $this->abilities->allowsStep($user, $step)) {
                $run->setStep($step->id(), FlowRun::SKIPPED, FlowRun::FORBIDDEN);
            } elseif (($run->status($step->id()) === null || $passedOver) && $this->skips($run, $step)) {
                $run->setStep($step->id(), FlowRun::SKIPPED, FlowRun::NOTHING_TO_DO);
            } else {
                // A step passed over before, which has something to do now that an earlier step
                // changed (Back)
                if ($passedOver) {
                    $run->setStep($step->id(), null);
                }

                return $next;
            }
            $next = $flow->next($run, $step->id());
        }

        // None left, or a loop of steps that pass over each other: the run finishes
        return null;
    }

    private function skips(FlowRun $run, Step $step): bool
    {
        return match (true) {
            $step instanceof FlowStep => $step->skip($run),
            $step instanceof ResourceStep => $step->shouldSkip($run),
            default => false,
        };
    }

    /**
     * Whether the user can submit a step now: the current one, one done or skipped by the user
     * (Back), or one before it. Never a step the server passed over.
     */
    private function canReach(FlowRun $run, Step $step): bool
    {
        if (in_array($run->reason($step->id()), [FlowRun::FORBIDDEN, FlowRun::NOTHING_TO_DO], true)) {
            return false;
        }
        $current = $run->stored()->step;
        if ($step->id() === $current || $run->status($step->id()) !== null) {
            return true;
        }
        $ids = array_map(fn (Step $candidate): string => $candidate->id(), $this->flows->steps($run->flow()));

        return $current !== null && array_search($step->id(), $ids, true) < array_search($current, $ids, true);
    }

    /**
     * The values a step's form starts with: for a `ResourceStep`, those of its closure, then the
     * values it kept, then those of its item once saved, read again (someone may have changed
     * it); for a `FlowStep`, its `values()`.
     *
     * @return array<string, mixed>
     */
    private function valuesOf(FlowRun $run, Step $step): array
    {
        if ($step instanceof FlowStep) {
            return $step->values($run);
        }
        if (! $step instanceof ResourceStep) {
            return [];
        }
        $values = [...$step->startingValues($run), ...$run->values($step->id())];
        $item = $run->item($step->item());
        if ($item === null) {
            return $values;
        }
        $resource = $this->abilities->resourceOf($step);
        $names = $step->fieldNames();
        $serialized = $this->serializer->serialize(
            $resource,
            $item,
            $names,
            references: new MediaReferences($this->resources, $run->request()),
            hidden: $this->authorizer->hiddenFields($run->user(), $resource),
        );

        return [...$values, ...array_intersect_key($serialized, array_flip($names))];
    }

    /**
     * The items that a step saved, with their titles.
     *
     * @return list<array{resource: string, id: string, title?: string}>
     */
    private function itemsOf(FlowRun $run, Step $step): array
    {
        $items = [];
        foreach ($run->entries() as $key => $entry) {
            if ($entry['step'] !== $step->id()) {
                continue;
            }
            $resource = $this->resources->find($entry['resource']);
            foreach ($run->items($key) as $item) {
                $reference = $resource !== null ? ItemReference::of($this->resources, $resource, $item) : null;
                if ($reference === null) {
                    continue;
                }
                $items[] = array_filter([
                    'resource' => $entry['resource'],
                    'id' => $reference['id'],
                    'title' => $reference['label'] ?? null,
                ], fn (?string $value): bool => $value !== null);
            }
        }

        return $items;
    }

    /**
     * The values of the fields of a step, from an input: those a step keeps for Back.
     *
     * @param  array<string, mixed>  $input
     * @param  list<Field>  $fields
     * @return array<string, mixed>
     */
    private function onlyFields(array $input, array $fields, bool $all = false): array
    {
        if ($all) {
            return $input;
        }
        $names = array_map(fn (Field $field): string => $field->name(), $fields);

        return array_intersect_key($input, array_flip($names));
    }

    private function runOf(StoredFlowRun $stored, Flow $flow, ?Authenticatable $user, Request $request): FlowRun
    {
        $run = new FlowRun($stored, $flow, $this->flows->steps($flow), $user, $request, $this->resources);
        // An open run that expired is cancelled when it is read, keeping what it saved
        if ($stored->exists && $stored->isOpen() && $stored->expires_at->isPast()) {
            $this->cancelRun($run);
        }

        return $run;
    }

    /**
     * Cancels a run that is still open, then calls `cancelled()` on its steps. Whether it
     * cancelled it: false when another request or the expiry finished or cancelled it first.
     */
    private function cancelRun(FlowRun $run, ?FlowRegistry $flows = null): bool
    {
        if (! $this->markCancelled($run->stored())) {
            return false;
        }
        $this->callCancelled($run, $flows);

        return true;
    }

    /**
     * Saves a run as cancelled, only while it is open in the database: an update on its status,
     * so that two requests, or a request and the expiry, never both cancel it, and a run that
     * finished stays finished. Otherwise, the run is read again, as it is now.
     */
    private function markCancelled(StoredFlowRun $stored): bool
    {
        $now = Carbon::now();
        $attributes = [
            'status' => FlowRunStatus::Cancelled,
            'step' => null,
            'finished_at' => $now,
            'expires_at' => $this->expiry(),
            'updated_at' => $now,
        ];
        $updated = StoredFlowRun::query()
            ->whereKey($stored->getKey())
            ->where('status', FlowRunStatus::Open->value)
            ->toBase()
            ->update([...$attributes, 'status' => FlowRunStatus::Cancelled->value]);
        if ($updated === 0) {
            $stored->refresh();

            return false;
        }
        $stored->forceFill($attributes)->syncOriginalAttributes(array_keys($attributes));

        return true;
    }

    /**
     * Calls `cancelled()` on the steps of a run that declare it, the last first. An exception of
     * one is reported: the run stays cancelled, and the others are called.
     */
    private function callCancelled(FlowRun $run, ?FlowRegistry $flows = null): void
    {
        foreach (array_reverse($this->cancelledSteps(($flows ?? $this->flows)->steps($run->flow()))) as $step) {
            rescue(fn () => $step->cancelled($run));
        }
    }

    /**
     * The steps that declare `cancelled()`.
     *
     * @param  list<Step>  $steps
     * @return list<FlowStep>
     */
    private function cancelledSteps(array $steps): array
    {
        return array_values(array_filter($steps, fn (Step $step): bool => $step instanceof FlowStep && $step->hasCancelled()));
    }

    private function openStored(string $userId, string $flow): ?StoredFlowRun
    {
        return StoredFlowRun::query()
            ->where('panel', $this->panels->current()->id)
            ->where('user_id', $userId)
            ->where('flow', $flow)
            ->where('status', FlowRunStatus::Open->value)
            ->where('expires_at', '>', Carbon::now())
            ->latest('id')
            ->first();
    }

    /**
     * A run of the user, of the flow, in the current panel.
     */
    private function findStored(?Authenticatable $user, Flow $flow, string $runId): StoredFlowRun
    {
        return StoredFlowRun::query()
            ->where('uid', $runId)
            ->where('panel', $this->panels->current()->id)
            ->where('user_id', $this->userId($user))
            ->where('flow', $flow->id())
            ->first() ?? throw new NotFoundHttpException;
    }

    private function findFlow(string $flowId): Flow
    {
        return $this->flows->find($flowId) ?? throw new NotFoundHttpException;
    }

    private function step(Flow $flow, string $id): ?Step
    {
        foreach ($this->flows->steps($flow) as $step) {
            if ($step->id() === $id) {
                return $step;
            }
        }

        return null;
    }

    private function userId(?Authenticatable $user): string
    {
        $id = $user?->getAuthIdentifier();
        if (! is_scalar($id)) {
            throw new AuthenticationException;
        }

        return (string) $id;
    }

    private function expiry(): Carbon
    {
        $lifetime = $this->config->get('panneau.flows.lifetime', 30 * 86400);

        return Carbon::now()->addSeconds(is_numeric($lifetime) ? (int) $lifetime : 30 * 86400);
    }
}
