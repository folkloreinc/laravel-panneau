<?php

namespace Panneau\Actions;

use Closure;
use DateTimeInterface;

/**
 * The result of an action: what happened to each item, a message, what to refresh, and an
 * optional redirect or download.
 *
 * Items are counted as succeeded unless they are reported as failed or skipped.
 */
final class ActionResult
{
    /**
     * @var array<string, true>
     */
    private array $succeeded = [];

    /**
     * Items that did not succeed, keyed by id.
     *
     * @var array<string, array{id: string, status: 'failed'|'skipped', message?: string, reason?: string}>
     */
    private array $results = [];

    private ?string $message = null;

    private ?ActionRefresh $refresh = null;

    /**
     * @var string|array{route: string, params?: array<string, string|int>}|null
     */
    private string|array|null $redirect = null;

    /**
     * @var array{url: string, filename?: string, expiresAt?: string}|null
     */
    private ?array $download = null;

    /**
     * @var array{action: string, params: array<string, mixed>}|null
     */
    private ?array $undo = null;

    /**
     * The groups of items the run also ran on (panneau-js decision 0137).
     *
     * @var list<array<string, mixed>>
     */
    private array $related = [];

    /**
     * The related items the undo puts back, by group.
     *
     * @var array<string, list<string>>
     */
    private array $undoRelated = [];

    /**
     * @param  Closure(object): string  $idOf  Gives the public id of an item.
     */
    public function __construct(private Closure $idOf) {}

    /**
     * @param  object|string  $item  An item, or its id.
     */
    public function succeeded(object|string $item): self
    {
        $id = $this->idOf($item);
        unset($this->results[$id]);
        $this->succeeded[$id] = true;

        return $this;
    }

    public function failed(object|string $item, ?string $message = null): self
    {
        $id = $this->idOf($item);
        unset($this->succeeded[$id]);
        $this->results[$id] = array_filter(
            ['id' => $id, 'status' => 'failed', 'message' => $message],
            fn (?string $value): bool => $value !== null,
        );

        return $this;
    }

    /**
     * @param  string  $reason  `forbidden`, `not_found`, `unchanged`, or another reason.
     */
    public function skipped(object|string $item, string $reason = 'unchanged', ?string $message = null): self
    {
        $id = $this->idOf($item);
        unset($this->succeeded[$id]);
        $this->results[$id] = array_filter(
            ['id' => $id, 'status' => 'skipped', 'reason' => $reason, 'message' => $message],
            fn (?string $value): bool => $value !== null,
        );

        return $this;
    }

    public function message(string $message): self
    {
        $this->message = $message;

        return $this;
    }

    public function refresh(ActionRefresh $refresh): self
    {
        $this->refresh = $refresh;

        return $this;
    }

    /**
     * Sends the user to a path, or to a named route of the definition.
     *
     * @param  array<string, string|int>  $params
     */
    public function redirect(string $path, ?string $route = null, array $params = []): self
    {
        $this->redirect = $route !== null
            ? array_filter(['route' => $route, 'params' => count($params) > 0 ? $params : null])
            : $path;

        return $this;
    }

    /**
     * A short-lived URL that the UI opens.
     */
    public function download(string $url, ?string $filename = null, ?DateTimeInterface $expiresAt = null): self
    {
        $this->download = array_filter([
            'url' => $url,
            'filename' => $filename,
            'expiresAt' => $expiresAt?->format(DateTimeInterface::ATOM),
        ], fn (?string $value): bool => $value !== null);

        return $this;
    }

    /**
     * Whether an item was reported as failed or skipped.
     */
    public function reported(object|string $item): bool
    {
        return isset($this->results[$this->idOf($item)]);
    }

    /**
     * Says how to undo the run: the action of the same resource to run on the items that
     * succeeded, with its parameters. Left out of the result when no item succeeded, or when more
     * than `Action::UNDO_LIMIT` did.
     *
     * @param  array<string, mixed>  $params
     */
    public function undo(string $action, array $params = []): self
    {
        $this->undo = ['action' => $action, 'params' => $params];

        return $this;
    }

    /**
     * A group of items that went with the items of the run, as the protocol has it, with the
     * ids of its items to put back with the undo, when it can.
     *
     * @internal
     *
     * @param  array<string, mixed>  $group
     * @param  list<string>  $undo
     */
    public function related(array $group, array $undo = []): self
    {
        $this->related[] = $group;
        if (count($undo) > 0 && is_string($group['id'] ?? null)) {
            $this->undoRelated[$group['id']] = $undo;
        }

        return $this;
    }

    /**
     * The result in the protocol's form.
     *
     * @param  list<string>  $ids  The ids of the items the action ran on: those not reported
     *                             as failed or skipped count as succeeded.
     * @return array<string, mixed>
     */
    public function toArray(array $ids = []): array
    {
        $undoItems = $this->succeededIds($ids);
        $statuses = array_count_values(array_map(fn (array $result): string => $result['status'], $this->results));
        $undo = $this->undo !== null && count($undoItems) > 0 && count($undoItems) <= Action::UNDO_LIMIT
            ? array_filter([
                'action' => $this->undo['action'],
                'items' => $undoItems,
                'params' => $this->undo['params'] !== [] ? $this->undo['params'] : null,
                'related' => $this->undoRelated !== [] ? $this->undoRelated : null,
            ], fn (mixed $value): bool => $value !== null)
            : null;

        return array_filter([
            'message' => $this->message,
            'summary' => [
                'succeeded' => count($undoItems),
                'failed' => $statuses['failed'] ?? 0,
                'skipped' => $statuses['skipped'] ?? 0,
            ],
            'results' => array_values($this->results),
            'refresh' => $this->refresh?->value,
            'redirect' => $this->redirect,
            'download' => $this->download,
            'related' => $this->related !== [] ? $this->related : null,
            'undo' => $undo,
        ], fn (mixed $value): bool => $value !== null);
    }

    /**
     * The ids of the items that succeeded.
     *
     * @param  list<string>  $ids  The ids of the items the action ran on, as for toArray().
     * @return list<string>
     */
    public function succeededIds(array $ids = []): array
    {
        $succeeded = $this->succeeded;
        foreach ($ids as $id) {
            if (! isset($this->results[$id])) {
                $succeeded[$id] = true;
            }
        }

        return array_map(strval(...), array_keys($succeeded));
    }

    private function idOf(object|string $item): string
    {
        return is_string($item) ? $item : ($this->idOf)($item);
    }
}
