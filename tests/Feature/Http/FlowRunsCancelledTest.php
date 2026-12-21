<?php

namespace Panneau\Tests\Feature\Http;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Panneau\Flows\FlowRunStatus;
use Panneau\Flows\StoredFlowRun;
use Panneau\Support\Facade as Panneau;
use RuntimeException;
use TestApp\Models\Edition;
use TestApp\Models\Film;
use TestApp\Models\Selection;
use TestApp\Panneau\Flows\ConfirmImportStep;
use TestApp\Panneau\Flows\ImportFilmsFlow;
use TestApp\Panneau\Flows\SetUpFestivalFlow;
use TestApp\Panneau\Flows\StageFileStep;
use TestApp\Panneau\Resources\EditionsResource;
use TestApp\Panneau\Resources\FilmsResource;
use TestApp\Panneau\Resources\SelectionsResource;
use TestApp\Policies\FestivalPolicy;

/**
 * `FlowStep::cancelled()`: called whenever a run ends without finishing, so that a step removes
 * what it keeps outside the database.
 */
class FlowRunsCancelledTest extends HttpTestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('panneau.flows.enabled', true);
    }

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        StageFileStep::$cancelled = [];
        StageFileStep::$calls = [];
        ConfirmImportStep::$fails = false;
        FestivalPolicy::$denied = [];
        foreach ([Edition::class, Selection::class, Film::class] as $model) {
            Gate::policy($model, FestivalPolicy::class);
        }
        Panneau::resources([EditionsResource::class, SelectionsResource::class, FilmsResource::class]);
        Panneau::flows([SetUpFestivalFlow::class]);
    }

    private function withImport(): void
    {
        Panneau::flows([ImportFilmsFlow::class]);
    }

    protected function tearDown(): void
    {
        StageFileStep::$cancelled = [];
        StageFileStep::$calls = [];
        ConfirmImportStep::$fails = false;
        StoredFlowRun::flushEventListeners();
        Carbon::setTestNow();

        parent::tearDown();
    }

    /**
     * Starts an import and stages its file: the id of the run.
     */
    private function stage(): string
    {
        $run = $this->postJson(self::API.'/flows/import-films/runs')->assertCreated()->json('run.id');
        $this->submitStep($run, 'file', ['values' => ['content' => "A film\nAnother film"]])
            ->assertOk()
            ->assertJsonPath('run.step', 'confirm');
        Storage::disk('local')->assertExists(StageFileStep::path($run));

        return $run;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function submitStep(string $run, string $step, array $payload): TestResponse
    {
        return $this->postJson(self::API.'/flows/import-films/runs/'.$run.'/steps/'.$step, $payload);
    }

    public function test_cancel_keeping_what_was_saved_calls_it(): void
    {
        $this->withImport();
        $run = $this->stage();

        $this->deleteJson(self::API.'/flows/import-films/runs/'.$run)
            ->assertOk()
            ->assertJsonPath('run.status', 'cancelled');
        Storage::disk('local')->assertMissing(StageFileStep::path($run));
        $this->assertSame([[$run, 1]], StageFileStep::$cancelled);
    }

    public function test_cancel_deleting_what_was_saved_calls_it(): void
    {
        $this->withImport();
        $run = $this->stage();

        $this->deleteJson(self::API.'/flows/import-films/runs/'.$run.'?discard=1')
            ->assertOk()
            ->assertJsonPath('run.status', 'cancelled');
        Storage::disk('local')->assertMissing(StageFileStep::path($run));
        $this->assertSame([[$run, 1]], StageFileStep::$cancelled);
        // What the run saved is deleted first
        $this->assertSame(['discard', 'cancelled'], StageFileStep::$calls);
    }

    public function test_starting_a_flow_that_cant_be_resumed_again_calls_it(): void
    {
        $this->withImport();
        $run = $this->stage();

        $other = $this->postJson(self::API.'/flows/import-films/runs')->assertCreated()->json('run.id');
        $this->assertNotSame($run, $other);
        $this->assertSame(FlowRunStatus::Cancelled, StoredFlowRun::query()->where('uid', $run)->sole()->status);
        Storage::disk('local')->assertMissing(StageFileStep::path($run));
        $this->assertSame([[$run, 1]], StageFileStep::$cancelled);
    }

    public function test_an_expired_run_read_calls_it(): void
    {
        $this->withImport();
        $run = $this->stage();

        Carbon::setTestNow(Carbon::now()->addDays(31));
        $this->getJson(self::API.'/flows/import-films/runs/'.$run)
            ->assertOk()
            ->assertJsonPath('run.status', 'cancelled');
        Storage::disk('local')->assertMissing(StageFileStep::path($run));
        $this->assertSame([[$run, 1]], StageFileStep::$cancelled);

        // Once
        $this->getJson(self::API.'/flows/import-films/runs/'.$run)->assertOk();
        $this->artisan('panneau:expire-flow-runs')->assertSuccessful();
        $this->assertCount(1, StageFileStep::$cancelled);
    }

    public function test_the_expiry_command_calls_it_without_a_user(): void
    {
        $this->withImport();
        $finished = $this->stage();
        $this->submitStep($finished, 'confirm', [])->assertJsonPath('run.status', 'finished');
        $run = $this->stage();
        $festival = $this->postJson(self::API.'/flows/set-up-festival/runs')->json('run.id');

        Carbon::setTestNow(Carbon::now()->addDays(31));
        $this->artisan('panneau:expire-flow-runs')
            ->expectsOutputToContain('Cancelled 2 expired runs, removed 1.')
            ->assertSuccessful();

        // The run of a flow without the hook is cancelled too, in the bulk update
        $this->assertSame(FlowRunStatus::Cancelled, StoredFlowRun::query()->where('uid', $run)->sole()->status);
        $this->assertSame(FlowRunStatus::Cancelled, StoredFlowRun::query()->where('uid', $festival)->sole()->status);
        $this->assertNull(StoredFlowRun::query()->where('uid', $finished)->first());
        Storage::disk('local')->assertMissing(StageFileStep::path($run));
        $this->assertSame([[$run, null]], StageFileStep::$cancelled);
    }

    public function test_the_expiry_command_cancels_in_chunks(): void
    {
        $this->withImport();
        $runs = [];
        for ($index = 0; $index < 130; $index++) {
            $runs[] = $this->storedRun('default')->uid;
        }

        Carbon::setTestNow(Carbon::now()->addDays(31));
        $this->artisan('panneau:expire-flow-runs')
            ->expectsOutputToContain('Cancelled 130 expired runs, removed 0.')
            ->assertSuccessful();

        $this->assertSame($runs, array_column(StageFileStep::$cancelled, 0));
        $this->assertSame(0, StoredFlowRun::query()->where('status', FlowRunStatus::Open->value)->count());
        $this->assertSame([], Storage::disk('local')->allFiles('staged'));
    }

    public function test_the_expiry_command_calls_it_in_the_panel_of_the_run(): void
    {
        // The default panel doesn't have the import; the other panel has it
        Panneau::panel('archive')->resources([EditionsResource::class])->flows([ImportFilmsFlow::class]);
        $inPanel = $this->storedRun('archive');
        $inDefault = $this->storedRun('default');
        $gone = $this->storedRun('gone');

        Carbon::setTestNow(Carbon::now()->addDays(31));
        $this->artisan('panneau:expire-flow-runs')
            ->expectsOutputToContain('Cancelled 3 expired runs, removed 0.')
            ->assertSuccessful();

        $this->assertSame([[$inPanel->uid, null]], StageFileStep::$cancelled);
        Storage::disk('local')->assertMissing(StageFileStep::path($inPanel->uid));
        Storage::disk('local')->assertExists(StageFileStep::path($inDefault->uid));
        Storage::disk('local')->assertExists(StageFileStep::path($gone->uid));
        $this->assertSame(0, StoredFlowRun::query()->where('status', FlowRunStatus::Open->value)->count());
    }

    public function test_a_failing_hook_is_reported_and_the_others_are_called(): void
    {
        $this->withImport();
        Exceptions::fake();
        ConfirmImportStep::$fails = true;
        $run = $this->stage();

        $this->deleteJson(self::API.'/flows/import-films/runs/'.$run)
            ->assertOk()
            ->assertJsonPath('run.status', 'cancelled');
        Storage::disk('local')->assertMissing(StageFileStep::path($run));
        Exceptions::assertReported(RuntimeException::class);
    }

    public function test_a_run_cancelled_by_two_requests_at_once_calls_it_once(): void
    {
        $this->withImport();
        $run = $this->stage();
        Carbon::setTestNow(Carbon::now()->addDays(31));

        // While a request reads the expired run, the expiry cancels it
        $this->whileRead($run, function (): void {
            $this->artisan('panneau:expire-flow-runs')->assertSuccessful();
        });
        $this->getJson(self::API.'/flows/import-films/runs/'.$run)
            ->assertOk()
            ->assertJsonPath('run.status', 'cancelled');

        $this->assertSame([[$run, null]], StageFileStep::$cancelled);
        $this->assertSame(FlowRunStatus::Cancelled, StoredFlowRun::query()->where('uid', $run)->sole()->status);
    }

    public function test_a_cancel_while_the_run_finishes_leaves_it_finished(): void
    {
        $this->withImport();
        $run = $this->stage();

        // While the cancel reads the open run, the last step finishes it
        $this->whileRead($run, function () use ($run): void {
            StoredFlowRun::query()->where('uid', $run)->update(['status' => FlowRunStatus::Finished->value, 'step' => null]);
        });
        $this->deleteJson(self::API.'/flows/import-films/runs/'.$run.'?discard=1')->assertConflict();

        $this->assertSame(FlowRunStatus::Finished, StoredFlowRun::query()->where('uid', $run)->sole()->status);
        $this->assertSame([], StageFileStep::$calls);
    }

    public function test_a_flow_started_again_while_its_run_expires_calls_it_once(): void
    {
        $this->withImport();
        $run = $this->stage();

        // The open run is found, then the expiry cancels it before it is replaced
        $this->whileRead($run, function (): void {
            Carbon::setTestNow(Carbon::now()->addDays(31));
            $this->artisan('panneau:expire-flow-runs')->assertSuccessful();
        });
        $this->postJson(self::API.'/flows/import-films/runs')->assertCreated();

        $this->assertSame([[$run, null]], StageFileStep::$cancelled);
    }

    /**
     * Runs a callback once, as another request would, right after the run is first read from
     * the database.
     */
    private function whileRead(string $run, \Closure $callback): void
    {
        $done = false;
        StoredFlowRun::retrieved(function (StoredFlowRun $stored) use ($run, $callback, &$done): void {
            if ($done || $stored->uid !== $run) {
                return;
            }
            $done = true;
            $callback();
        });
    }

    public function test_a_finished_run_doesnt_call_it(): void
    {
        $this->withImport();
        $run = $this->stage();

        $this->submitStep($run, 'confirm', [])->assertJsonPath('run.status', 'finished');
        Storage::disk('local')->assertMissing(StageFileStep::path($run));
        $this->assertSame([], StageFileStep::$cancelled);
    }

    /**
     * An open run of the import, stored in a panel, with its staged file.
     */
    private function storedRun(string $panel): StoredFlowRun
    {
        $uid = 'run_'.Str::lower((string) Str::ulid());
        Storage::disk('local')->put(StageFileStep::path($uid), 'A film');

        return StoredFlowRun::query()->create([
            'uid' => $uid,
            'panel' => $panel,
            'user_id' => '1',
            'flow' => 'import-films',
            'status' => FlowRunStatus::Open,
            'step' => 'confirm',
            'state' => [
                'steps' => ['file' => ['status' => 'done', 'reason' => null, 'values' => ['content' => 'A film']]],
                'remembered' => ['file' => ['path' => StageFileStep::path($uid)]],
            ],
            'expires_at' => Carbon::now()->addDays(30),
        ]);
    }
}
