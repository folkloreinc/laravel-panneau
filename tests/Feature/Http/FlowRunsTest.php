<?php

namespace Panneau\Tests\Feature\Http;

use Illuminate\Auth\GenericUser;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Illuminate\Testing\TestResponse;
use Panneau\Actions\FlowAction;
use Panneau\Dashboard\Widget;
use Panneau\Flows\FlowRunStatus;
use Panneau\Flows\StoredFlowRun;
use Panneau\Navigation\MenuItem;
use Panneau\Support\Facade as Panneau;
use TestApp\Models\Edition;
use TestApp\Models\Film;
use TestApp\Models\Selection;
use TestApp\Panneau\Flows\NewEditionFlow;
use TestApp\Panneau\Flows\ReviewEditionFlow;
use TestApp\Panneau\Flows\SetUpFestivalFlow;
use TestApp\Panneau\Resources\EditionsResource;
use TestApp\Panneau\Resources\FilmsResource;
use TestApp\Panneau\Resources\SelectionsResource;
use TestApp\Policies\FestivalPolicy;

/**
 * Guided flows (panneau-js decision 0132): their runs, step by step, and where the definition
 * offers them.
 */
class FlowRunsTest extends HttpTestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('panneau.flows.enabled', true);
    }

    protected function setUp(): void
    {
        parent::setUp();

        FestivalPolicy::$denied = [];
        foreach ([Edition::class, Selection::class, Film::class] as $model) {
            Gate::policy($model, FestivalPolicy::class);
        }
        Panneau::resources([EditionsResource::class, SelectionsResource::class, FilmsResource::class]);
        Panneau::flows([SetUpFestivalFlow::class, NewEditionFlow::class, ReviewEditionFlow::class]);
    }

    protected function tearDown(): void
    {
        FestivalPolicy::$denied = [];

        parent::tearDown();
    }

    private function start(string $flow = 'set-up-festival'): TestResponse
    {
        return $this->postJson(self::API.'/flows/'.$flow.'/runs');
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function submit(string $run, string $step, array $payload, string $flow = 'set-up-festival'): TestResponse
    {
        return $this->postJson(self::API.'/flows/'.$flow.'/runs/'.$run.'/steps/'.$step, $payload);
    }

    public function test_the_festival_flow_from_start_to_end(): void
    {
        $response = $this->start()->assertCreated();
        $run = $response->json('run.id');
        $this->assertMatchesRegularExpression('/^run_[0-9a-z]{26}$/', $run);
        $response
            ->assertJsonPath('run.flow', 'set-up-festival')
            ->assertJsonPath('run.status', 'open')
            ->assertJsonPath('run.step', 'edition')
            ->assertJsonPath('run.discardable', true)
            ->assertJsonPath('run.steps.0', ['id' => 'edition', 'status' => null, 'values' => []])
            // A step the run didn't reach has no values yet
            ->assertJsonPath('run.steps.1', ['id' => 'selection', 'status' => null])
            ->assertJsonPath('run.steps.2.id', 'films');

        // A required field: nothing is saved
        $this->submit($run, 'edition', ['values' => ['name' => 'Spring']])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['year']);
        $this->assertSame(0, Edition::query()->count());

        $response = $this->submit($run, 'edition', ['values' => ['name' => 'Spring', 'year' => '2027']])->assertOk();
        $edition = Edition::query()->sole();
        $response
            ->assertJsonPath('run.step', 'selection')
            ->assertJsonPath('run.steps.0.status', 'done')
            ->assertJsonPath('run.steps.0.items', [['resource' => 'editions', 'id' => (string) $edition->id, 'title' => 'Spring']])
            // The title of the selection, computed from the edition the run holds
            ->assertJsonPath('run.steps.1.values', ['title' => 'Official selection 2027']);

        // The client can't set the edition: the step sets it on the server
        $other = Edition::query()->create(['name' => 'Other', 'year' => '1999']);
        $this->submit($run, 'selection', ['values' => ['title' => 'Official selection 2027', 'edition' => (string) $other->id]])
            ->assertOk()
            ->assertJsonPath('run.step', 'films');
        $selection = Selection::query()->sole();
        $this->assertSame($edition->id, $selection->edition_id);

        $response = $this->submit($run, 'films', ['values' => ['titles' => "First film\nSecond film"]])->assertOk();
        $this->assertSame(['First film', 'Second film'], Film::query()->orderBy('id')->pluck('title')->all());
        $this->assertSame([$selection->id], Film::query()->distinct()->pluck('selection_id')->all());
        $response
            ->assertJsonPath('run.status', 'finished')
            ->assertJsonPath('run.step', null)
            ->assertJsonMissingPath('run.discardable')
            ->assertJsonPath('run.steps.2.items.1.title', 'Second film')
            ->assertJsonPath('run.result', [
                'message' => 'Spring is ready.',
                'links' => [
                    ['label' => 'Open the edition', 'to' => '/resources/editions/'.$edition->id],
                    ['label' => 'Program', 'to' => 'https://example.com/program'],
                ],
            ]);

        // A finished run is over, and the next start begins a new one
        $this->submit($run, 'films', ['values' => ['titles' => 'Third']])->assertConflict();
        $this->getJson(self::API.'/flows/set-up-festival/runs/'.$run)->assertOk()->assertJsonPath('run.status', 'finished');
        $this->assertNotSame($run, $this->start()->assertCreated()->json('run.id'));
    }

    public function test_back_and_resubmit_updates_the_item(): void
    {
        $run = $this->start()->json('run.id');
        $this->submit($run, 'edition', ['values' => ['name' => 'Spring', 'year' => '2027']])->assertOk();

        // Back: the step shows the item as it is now
        Edition::query()->sole()->update(['name' => 'Spring, renamed']);
        $this->getJson(self::API.'/flows/set-up-festival/runs/'.$run)
            ->assertJsonPath('run.step', 'selection')
            ->assertJsonPath('run.steps.0.values', ['name' => 'Spring, renamed', 'year' => '2027']);

        $this->submit($run, 'edition', ['values' => ['name' => 'Autumn', 'year' => '2028']])
            ->assertOk()
            ->assertJsonPath('run.step', 'selection')
            ->assertJsonPath('run.steps.1.values', ['title' => 'Official selection 2028']);
        $edition = Edition::query()->sole();
        $this->assertSame(['Autumn', '2028'], [$edition->name, $edition->year]);

        // A step ahead of the current one can't be submitted
        $this->submit($run, 'films', ['values' => ['titles' => 'A film']])->assertConflict();
        $this->submit($run, 'unknown', ['values' => []])->assertNotFound();
    }

    public function test_skipping_an_optional_step_finishes(): void
    {
        $run = $this->start()->json('run.id');
        $this->submit($run, 'edition', ['skip' => true])->assertConflict();
        $this->submit($run, 'edition', ['values' => ['name' => 'Spring', 'year' => '2027']]);
        $this->submit($run, 'selection', ['values' => ['title' => 'Shorts']]);

        $this->submit($run, 'films', ['skip' => true])
            ->assertOk()
            ->assertJsonPath('run.status', 'finished')
            ->assertJsonPath('run.steps.2', ['id' => 'films', 'status' => 'skipped', 'reason' => 'user', 'values' => []]);
        $this->assertSame(0, Film::query()->count());
    }

    public function test_a_step_the_user_cant_do_is_skipped_as_forbidden(): void
    {
        FestivalPolicy::$denied = ['film.create'];

        $run = $this->start()->json('run.id');
        $this->submit($run, 'edition', ['values' => ['name' => 'Spring', 'year' => '2027']]);
        $this->submit($run, 'selection', ['values' => ['title' => 'Shorts']])
            ->assertOk()
            ->assertJsonPath('run.status', 'finished')
            ->assertJsonPath('run.steps.2', ['id' => 'films', 'status' => 'skipped', 'reason' => 'forbidden']);
    }

    public function test_cancel_keeps_what_was_saved(): void
    {
        $run = $this->start()->json('run.id');
        $this->submit($run, 'edition', ['values' => ['name' => 'Spring', 'year' => '2027']]);

        $this->deleteJson(self::API.'/flows/set-up-festival/runs/'.$run)
            ->assertOk()
            ->assertJsonPath('run.status', 'cancelled');
        $this->assertSame(1, Edition::query()->count());
        $this->deleteJson(self::API.'/flows/set-up-festival/runs/'.$run)->assertConflict();
        $this->getJson(self::API.'/flows/runs?status=open')->assertExactJson(['data' => []]);
    }

    public function test_cancel_can_delete_what_was_saved(): void
    {
        $run = $this->start()->json('run.id');
        $this->submit($run, 'edition', ['values' => ['name' => 'Spring', 'year' => '2027']]);
        $this->submit($run, 'selection', ['values' => ['title' => 'Shorts']]);
        $this->submit($run, 'films', ['values' => ['titles' => 'A film']])->assertJsonPath('run.status', 'finished');

        $run = $this->start()->json('run.id');
        $this->submit($run, 'edition', ['values' => ['name' => 'Autumn', 'year' => '2028']]);
        $this->submit($run, 'selection', ['values' => ['title' => 'Shorts']])->assertJsonPath('run.discardable', true);

        $this->deleteJson(self::API.'/flows/set-up-festival/runs/'.$run.'?discard=1')
            ->assertOk()
            ->assertJsonPath('run.status', 'cancelled');
        // Only what this run saved
        $this->assertSame(['Spring'], Edition::query()->pluck('name')->all());
        $this->assertSame(1, Selection::query()->count());
        $this->assertSame(1, Film::query()->count());
    }

    public function test_a_flow_over_one_item_with_collect(): void
    {
        $response = $this->start('new-edition')->assertCreated();
        $run = $response->json('run.id');

        $this->submit($run, 'name', ['values' => ['name' => '']], 'new-edition')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['name']);
        $this->submit($run, 'name', ['values' => ['name' => 'Spring', 'year' => 'ignored']], 'new-edition')
            ->assertOk()
            ->assertJsonPath('run.step', 'year')
            ->assertJsonPath('run.steps.0', ['id' => 'name', 'status' => 'done', 'values' => ['name' => 'Spring']]);
        $this->assertSame(0, Edition::query()->count());

        $this->submit($run, 'year', ['values' => ['year' => '2027']], 'new-edition')
            ->assertOk()
            ->assertJsonPath('run.status', 'finished');
        $edition = Edition::query()->sole();
        $this->assertSame(['Spring', '2027'], [$edition->name, $edition->year]);
    }

    public function test_collect_then_back_updates_the_created_item(): void
    {
        $run = $this->start('new-edition')->json('run.id');
        $this->submit($run, 'name', ['values' => ['name' => 'Spring']], 'new-edition');
        // A flow that can't be resumed starts over, and cancels the open run
        $second = $this->start('new-edition')->assertCreated()->json('run.id');
        $this->assertNotSame($run, $second);
        $this->getJson(self::API.'/flows/new-edition/runs/'.$run)->assertJsonPath('run.status', 'cancelled');

        $this->submit($second, 'name', ['values' => ['name' => 'Spring']], 'new-edition');
        $this->submit($second, 'year', ['values' => ['year' => '2027']], 'new-edition')->assertJsonPath('run.status', 'finished');
        $this->assertSame(1, Edition::query()->count());
    }

    public function test_a_flow_over_an_existing_item(): void
    {
        $edition = Edition::query()->create(['name' => 'Spring']);
        $run = $this->start('review-edition')->json('run.id');

        // A step's own validation: a 422 keyed by its field, and nothing kept
        $this->submit($run, 'pick', ['values' => ['name' => 'Winter']], 'review-edition')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['name']);
        $this->submit($run, 'pick', ['values' => ['name' => 'Spring']], 'review-edition')
            ->assertOk()
            ->assertJsonPath('run.step', 'year')
            ->assertJsonPath('run.steps.0.items', [['resource' => 'editions', 'id' => (string) $edition->id, 'title' => 'Spring']])
            ->assertJsonPath('run.steps.1.values', ['year' => null])
            // The edition was there before the run: cancelling can't delete it
            ->assertJsonPath('run.discardable', false);
        $this->deleteJson(self::API.'/flows/review-edition/runs/'.$run.'?discard=1')->assertConflict();

        $this->submit($run, 'year', ['values' => ['year' => '2027']], 'review-edition')
            ->assertOk()
            ->assertJsonPath('run.status', 'finished');
        $this->assertSame('2027', $edition->refresh()->year);
    }

    public function test_a_step_with_nothing_to_do_is_passed_over(): void
    {
        Edition::query()->create(['name' => 'Spring', 'year' => '2027']);
        $run = $this->start('review-edition')->json('run.id');

        $this->submit($run, 'pick', ['values' => ['name' => 'Spring']], 'review-edition')
            ->assertOk()
            ->assertJsonPath('run.status', 'finished')
            ->assertJsonPath('run.steps.1', ['id' => 'year', 'status' => 'skipped', 'reason' => 'done']);
    }

    public function test_one_open_run_per_user_and_flow(): void
    {
        $run = $this->start()->assertCreated()->json('run.id');
        $this->submit($run, 'edition', ['values' => ['name' => 'Spring', 'year' => '2027']]);

        $this->start()->assertOk()->assertJsonPath('run.id', $run)->assertJsonPath('run.step', 'selection');
        $this->getJson(self::API.'/flows/runs?status=open')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $run);
        $this->getJson(self::API.'/flows/runs?status=open&flow=new-edition')->assertExactJson(['data' => []]);
    }

    public function test_another_users_run_is_not_found(): void
    {
        $run = $this->start()->json('run.id');

        $this->actingAs(new GenericUser(['id' => 2, 'name' => 'Grace', 'email' => 'grace@example.com']));
        $this->getJson(self::API.'/flows/set-up-festival/runs/'.$run)->assertNotFound();
        $this->submit($run, 'edition', ['values' => ['name' => 'Spring', 'year' => '2027']])->assertNotFound();
        $this->deleteJson(self::API.'/flows/set-up-festival/runs/'.$run)->assertNotFound();
        $this->getJson(self::API.'/flows/runs?status=open')->assertExactJson(['data' => []]);
        $this->assertNotSame($run, $this->start()->assertCreated()->json('run.id'));
        $this->assertSame(0, Edition::query()->count());

        $this->getJson(self::API.'/flows/new-edition/runs/'.$run)->assertNotFound();
        $this->postJson(self::API.'/flows/unknown/runs')->assertNotFound();
    }

    public function test_abilities_follow_the_required_steps(): void
    {
        FestivalPolicy::$denied = ['selection.create'];

        $this->start()->assertForbidden();
        $this->start('new-edition')->assertCreated();
        $flows = collect($this->getJson(self::API.'/definition')->assertOk()->json('flows'))->keyBy('id');
        $this->assertFalse($flows['set-up-festival']['abilities']['start']);
        $this->assertTrue($flows['new-edition']['abilities']['start']);

        // An optional step doesn't stop the flow
        FestivalPolicy::$denied = ['film.create'];
        $flows = collect($this->getJson(self::API.'/definition')->json('flows'))->keyBy('id');
        $this->assertTrue($flows['set-up-festival']['abilities']['start']);
    }

    public function test_the_definition(): void
    {
        $definition = $this->getJson(self::API.'/definition')->assertOk();

        $definition->assertJsonPath('flows.0', [
            'id' => 'set-up-festival',
            'label' => 'Set up a festival',
            'icon' => 'calendar-plus',
            'description' => 'An edition, its first selection and its films.',
            'steps' => [
                [
                    'id' => 'edition',
                    'label' => 'Edition',
                    'fields' => $definition->json('flows.0.steps.0.fields'),
                ],
                [
                    'id' => 'selection',
                    'label' => 'Selection',
                    'fields' => $definition->json('flows.0.steps.1.fields'),
                ],
                [
                    'id' => 'films',
                    'label' => 'Films',
                    'fields' => $definition->json('flows.0.steps.2.fields'),
                    'optional' => true,
                    'submitLabel' => 'Add the films',
                ],
            ],
            'abilities' => ['start' => true],
        ]);
        $this->assertSame(['name', 'year'], array_column($definition->json('flows.0.steps.0.fields'), 'name'));
        $this->assertSame(['title'], array_column($definition->json('flows.0.steps.1.fields'), 'name'));
        $this->assertSame(['titles'], array_column($definition->json('flows.0.steps.2.fields'), 'name'));
        $definition->assertJsonPath('flows.1.id', 'new-edition')->assertJsonPath('flows.1.resumable', false);

        $editions = collect($definition->json('resources'))->firstWhere('id', 'editions');
        $this->assertSame(['set-up-festival', 'new-edition'], $editions['createFlows']);
        $this->assertArrayNotHasKey('createFlows', collect($definition->json('resources'))->firstWhere('id', 'films'));
    }

    public function test_a_flow_action_a_menu_entry_and_a_widget(): void
    {
        Panneau::resources([FlowEditionsResource::class]);
        Panneau::menu('main', [MenuItem::flow(SetUpFestivalFlow::class)]);
        Panneau::dashboard([Widget::flow('festival', SetUpFestivalFlow::class)]);

        $definition = $this->getJson(self::API.'/definition')->assertOk();
        $this->assertContains(['type' => 'flow', 'flow' => 'set-up-festival'], $definition->json('menus.main'));
        $action = collect(collect($definition->json('resources'))->firstWhere('id', 'flow-editions')['actions'])->firstWhere('id', 'set-up');
        $this->assertSame(['id' => 'set-up', 'label' => 'Set up', 'kind' => 'flow', 'scope' => ['resource'], 'flow' => 'set-up-festival', 'abilities' => ['run' => true]], $action);
        $this->postJson(self::API.'/resources/flow-editions/actions/set-up', [])->assertNotFound();

        $widget = collect($definition->json('dashboard.widgets'))->firstWhere('id', 'festival');
        $this->assertSame('flow', $widget['type']);
        $this->assertSame(['flow' => 'set-up-festival'], $widget['settings']);
        $this->getJson(self::API.'/dashboard/widgets/festival')->assertOk()->assertExactJson(['run' => null]);

        $run = $this->start()->json('run.id');
        $this->getJson(self::API.'/dashboard/widgets/festival')
            ->assertOk()
            ->assertJsonPath('run.id', $run)
            ->assertJsonPath('run.step', 'edition')
            ->assertJsonMissingPath('run.steps');

        FestivalPolicy::$denied = ['edition.create'];
        $definition = $this->getJson(self::API.'/definition')->assertOk();
        $this->assertNull(collect($definition->json('dashboard.widgets'))->firstWhere('id', 'festival'));
        $action = collect(collect($definition->json('resources'))->firstWhere('id', 'flow-editions')['actions'])->firstWhere('id', 'set-up');
        $this->assertFalse($action['abilities']['run']);
    }

    public function test_expired_runs_are_cancelled(): void
    {
        $run = $this->start()->json('run.id');
        $this->submit($run, 'edition', ['values' => ['name' => 'Spring', 'year' => '2027']]);
        $finished = $this->start('new-edition')->json('run.id');
        $this->submit($finished, 'name', ['values' => ['name' => 'Autumn']], 'new-edition');
        $this->submit($finished, 'year', ['values' => ['year' => '2028']], 'new-edition');

        $this->assertEqualsWithDelta(
            Carbon::now()->addDays(30)->getTimestamp(),
            Carbon::parse($this->getJson(self::API.'/flows/set-up-festival/runs/'.$run)->json('run.expiresAt'))->getTimestamp(),
            5,
        );

        Carbon::setTestNow(Carbon::now()->addDays(31));
        // Read, an expired run is cancelled, and no longer offered
        $this->getJson(self::API.'/flows/runs?status=open')->assertExactJson(['data' => []]);

        $this->artisan('panneau:expire-flow-runs')->assertSuccessful();
        $this->assertSame(FlowRunStatus::Cancelled, StoredFlowRun::query()->where('uid', $run)->sole()->status);
        $this->assertNull(StoredFlowRun::query()->where('uid', $finished)->first());
        $this->assertSame(2, Edition::query()->count());
        Carbon::setTestNow();
    }
}

/**
 * The editions, with an action that starts the festival flow.
 */
class FlowEditionsResource extends EditionsResource
{
    public function id(): string
    {
        return 'flow-editions';
    }

    public function actions(): array
    {
        return [FlowAction::make('set-up')->label('Set up')->flow(SetUpFestivalFlow::class)];
    }
}
