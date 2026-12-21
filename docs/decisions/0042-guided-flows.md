# 0042: Guided flows store their runs in a table of Panneau, and each step saves through its resource

- Status: proposed
- Date: 2026-12-14
- Implements: [panneau-js decision 0132](https://github.com/folkloreinc/panneau-js/blob/v5.x/docs/decisions/0132-guided-flows.md)

## Context

[panneau-js decision 0132](https://github.com/folkloreinc/panneau-js/blob/v5.x/docs/decisions/0132-guided-flows.md) adds guided flows to the protocol: a task in several steps, such as an edition, then a selection of that edition, then its films, that the server drives. The server keeps the run of each user, decides each step's starting values and what a submission saves, and passes the ids of what a step saved to the next steps. The protocol says what the client sees; this record says how `laravel-panneau` keeps a run and saves its steps.

## Decision

- **Runs are rows of `panneau_flow_runs`,** a table of Panneau, as the uploads are ([decision 0007](0007-direct-uploads.md)): the panel, the user, the flow, the status, the current step, and a JSON state with the status and the values of each step, the ids of the items it saved (never the items) and the values kept for a later step. Not the session: a run is resumed on another device, and a user has at most one open run of a flow. Not the cache: a run lasts days.
- **Flows are off by default** (`panneau.flows.enabled`): the routes, the definition's `flows` and the migration only exist when a site turns them on. Registering flows without it is an error that names the key.
- **Runs expire** after `panneau.flows.lifetime` (30 days), counted from their last submission. An open run that expired is cancelled when it is read, keeping what it saved, and `panneau:expire-flow-runs` cancels the others and removes the runs that are over and expired.
- **A `ResourceStep` saves through the operations of the resource:** `CreateItem` and `UpdateItem`, as the resource's own endpoints, with its rules, its repository, its hooks and its policy. Its fields are picked by name from the resource; what the client sends for other fields is dropped, and `with()` sets values on the server, such as the id of an item of an earlier step. Submitted again after Back, a step that created an item updates it. `collect()` validates its fields and keeps their values for the `create()` of the same item, which saves them all at once.
- **A `FlowStep` is the site's code:** its fields, its starting values, and `handle()`, which saves what it wants and puts the items in the run with `put()`.
- **Each submission runs in a database transaction:** a step that fails saves nothing, and the run doesn't move. There is no transaction over the run: what a step saved stays saved until the run is cancelled with "Delete them".
- **Cancelling deletes only what the run created,** through `DeleteItem` for a `ResourceStep` (with the resource's policy), and through `discard()` for a `FlowStep`. A run can delete what it saved (`discardable`) when every step that saved something can undo it: a `ResourceStep` that created its item, a `FlowStep` that declares `discard()`.
- **A run that ends without finishing calls `cancelled()` on its `FlowStep`s, once** ([#467](https://github.com/folkloreinc/laravel-panneau/issues/467)): cancelled by the user (after `discard()`), expired, or replaced by a new run of a flow that can't be resumed. A step removes there what it keeps outside the database, such as a staged file. A run is cancelled only while it is still open in the database, by an update on its status: two requests, or a request and the expiry, never both cancel it, and a run that finished stays finished.
- **`abilities.start`** is computed from the steps: a required `ResourceStep` needs `create` in its resource (`viewAny` to update an item, whose own `update` is checked when it is saved), a required `FlowStep` its `authorize()`, and the flow its `can()`. An optional step the user can't do is passed over (`forbidden`).
- **A run belongs to its user:** another user's run is a `404`, as an unknown run.

## Consequences

- A site turns flows on, publishes and runs the migration (`panneau-flows-migrations`), registers its flows with `Panneau::flows()`, and schedules `panneau:expire-flow-runs`.
- The API of a flow is `Flow`, `FlowStep`, `ResourceStep`, `FlowRun`, `FlowResult` and `FlowValues`, with `FlowAction`, `MenuItem::flow()`, `Widget::flow()` and `Resource::createFlows()` for the places that start one. The engine (`FlowRuns`), the registry and the stored run are `@internal`.
