<?php

namespace Panneau\Tests\Feature\Http;

use Illuminate\Support\Collection;
use Illuminate\Testing\TestResponse;
use Panneau\Actions\Action;
use Panneau\Actions\ActionResult;
use Panneau\Actions\ActionScope;
use Panneau\Actions\ActionValues;
use Panneau\Http\Problem;
use Panneau\Support\Facade as Panneau;
use TestApp\Models\Post;
use TestApp\Panneau\Resources\PostsResource;
use TestApp\Panneau\Resources\PostsWithHiddenTabResource;
use TestApp\Policies\PostPolicy;

class ActionEndpointTest extends HttpTestCase
{
    private function runAction(string $action, array $payload): TestResponse
    {
        return $this->postJson(self::API.'/resources/posts/actions/'.$action, $payload);
    }

    public function test_a_selection_of_ids(): void
    {
        $first = $this->createPost(['title' => 'First']);
        $second = $this->createPost(['title' => 'Second']);
        $archived = $this->createPost(['title' => 'Archived', 'status' => 'archived']);
        $other = $this->createPost(['title' => 'Other team', 'team_id' => 2]);

        $response = $this->runAction('publish-posts', [
            'selection' => ['ids' => [(string) $first->id, (string) $second->id, (string) $archived->id, (string) $other->id, '999']],
            'values' => ['notify' => true],
        ])->assertOk();

        $response->assertExactJson([
            'message' => '2 posts published.',
            'summary' => ['succeeded' => 2, 'failed' => 0, 'skipped' => 3],
            'results' => [
                ['id' => (string) $archived->id, 'status' => 'skipped', 'reason' => 'forbidden'],
                ['id' => (string) $other->id, 'status' => 'skipped', 'reason' => 'not_found'],
                ['id' => '999', 'status' => 'skipped', 'reason' => 'not_found'],
            ],
            'refresh' => 'items',
        ]);
        $this->assertSame('published', $first->refresh()->status);
        $this->assertSame('Notified', $first->body);
        $this->assertSame('archived', $archived->refresh()->status);
        $this->assertSame('draft', $other->refresh()->status);
    }

    public function test_failed_items_are_reported(): void
    {
        $post = $this->createPost(['title' => '']);
        $ok = $this->createPost(['title' => 'Ok']);

        $this->runAction('publish-posts', ['selection' => ['ids' => [(string) $post->id, (string) $ok->id]]])
            ->assertOk()
            ->assertJsonPath('summary', ['succeeded' => 1, 'failed' => 1, 'skipped' => 0])
            ->assertJsonPath('results', [['id' => (string) $post->id, 'status' => 'failed', 'message' => 'The title is required.']]);
    }

    public function test_a_selection_by_query(): void
    {
        $draft = $this->createPost(['title' => 'Summer draft', 'status' => 'draft']);
        $excluded = $this->createPost(['title' => 'Summer excluded', 'status' => 'draft']);
        $this->createPost(['title' => 'Winter draft', 'status' => 'draft']);
        $this->createPost(['title' => 'Summer published', 'status' => 'published']);
        $this->createPost(['title' => 'Summer other team', 'status' => 'draft', 'team_id' => 2]);

        $this->runAction('publish-posts', [
            'selection' => [
                'query' => ['filter' => ['status' => 'draft', 'team_id' => 2], 'q' => 'summer'],
                'except' => [(string) $excluded->id],
            ],
        ])->assertOk()->assertJsonPath('summary.succeeded', 1);

        $this->assertSame('published', $draft->refresh()->status);
        $this->assertSame('draft', $excluded->refresh()->status);
        $this->assertSame(1, Post::query()->where('team_id', 2)->where('status', 'draft')->count());
    }

    public function test_a_selection_by_query_with_a_date_range(): void
    {
        $january = $this->createPost(['status' => 'draft', 'published_at' => '2026-01-31 12:00:00']);
        $february = $this->createPost(['status' => 'draft', 'published_at' => '2026-02-01 12:00:00']);

        $this->runAction('publish-posts', [
            'selection' => ['query' => ['filter' => ['published_at' => ['from' => '2026-01-01', 'to' => '2026-01-31']]]],
        ])->assertOk()->assertJsonPath('summary.succeeded', 1);

        $this->assertSame('published', $january->refresh()->status);
        $this->assertSame('draft', $february->refresh()->status);
    }

    public function test_an_empty_query_selects_everything_in_the_scope(): void
    {
        $this->createPost();
        $this->createPost();
        $this->createPost(['team_id' => 2]);

        $this->runAction('publish-posts', ['selection' => ['query' => []]])->assertOk()->assertJsonPath('summary.succeeded', 2);
    }

    public function test_a_single_item_that_is_missing_or_forbidden_is_an_error(): void
    {
        $archived = $this->createPost(['status' => 'archived']);

        $this->runAction('publish-posts', ['selection' => ['ids' => ['999']]])->assertNotFound()->assertHeader('Content-Type', Problem::CONTENT_TYPE);
        $this->runAction('publish-posts', ['selection' => ['ids' => [(string) $archived->id]]])->assertForbidden();
    }

    public function test_invalid_values_are_a_422_problem(): void
    {
        $post = $this->createPost();

        $this->runAction('publish-posts', ['selection' => ['ids' => [(string) $post->id]], 'values' => ['note' => 'Far too long']])
            ->assertStatus(422)
            ->assertHeader('Content-Type', Problem::CONTENT_TYPE)
            ->assertJsonPath('errors.note.0', fn (string $message): bool => $message !== '');
        $this->assertSame('draft', $post->refresh()->status);
    }

    public function test_invalid_selections_are_refused(): void
    {
        $this->runAction('publish-posts', [])->assertStatus(422)->assertJsonStructure(['errors' => ['selection']]);
        $this->runAction('publish-posts', ['selection' => ['ids' => []]])->assertStatus(422);
        $this->runAction('publish-posts', ['selection' => []])->assertStatus(422);
        $this->runAction('publish-posts', ['selection' => ['ids' => [['nested']]]])->assertStatus(422);
    }

    public function test_selections_above_the_limit_are_refused(): void
    {
        $this->app['config']->set('panneau.actions.sync_limit', 2);
        foreach (range(1, 3) as $index) {
            $this->createPost();
        }

        $this->runAction('publish-posts', ['selection' => ['query' => []]])->assertStatus(422)->assertJsonStructure(['errors' => ['selection']]);
        $this->runAction('publish-posts', ['selection' => ['ids' => ['1', '2', '3']]])->assertStatus(422);
        $this->assertSame(0, Post::query()->where('status', 'published')->count());
    }

    public function test_an_action_on_one_item_refuses_a_selection(): void
    {
        Panneau::resources([ItemActionPostsResource::class]);
        PinPost::$handled = [];
        $post = $this->createPost();
        $other = $this->createPost();
        $run = fn (array $selection): TestResponse => $this->postJson(self::API.'/resources/item-action-posts/actions/pin-post', ['selection' => $selection]);

        // Refused before any item is read: a missing id is not a 404
        foreach ([['query' => []], ['query' => ['q' => 'title']], ['ids' => [(string) $post->id, (string) $other->id]], ['ids' => [(string) $post->id, '999']]] as $selection) {
            $run($selection)
                ->assertStatus(422)
                ->assertHeader('Content-Type', Problem::CONTENT_TYPE)
                ->assertJsonPath('errors.selection.0', 'This action takes one item.');
        }
        $this->assertSame([], PinPost::$handled);

        $run(['ids' => [(string) $post->id]])->assertOk();
        $this->assertSame([[(string) $post->id]], PinPost::$handled);
    }

    public function test_unknown_and_client_side_actions_are_not_found(): void
    {
        $this->runAction('unknown', ['selection' => ['ids' => ['1']]])->assertNotFound();
        $this->runAction('preview', ['selection' => ['ids' => ['1']]])->assertNotFound();
        $this->runAction('copy-link', ['selection' => ['ids' => ['1']]])->assertNotFound();
        // The built-in links don't run
        $this->runAction('edit', ['selection' => ['ids' => ['1']]])->assertNotFound();
        $this->runAction('show', ['selection' => ['ids' => ['1']]])->assertNotFound();
    }

    public function test_view_any_is_required(): void
    {
        PostPolicy::$denied = ['viewAny'];

        $this->runAction('publish-posts', ['selection' => ['query' => []]])->assertForbidden();
    }

    public function test_the_delete_action(): void
    {
        $first = $this->createPost();
        $locked = $this->createPost(['title' => 'Locked']);
        $second = $this->createPost();

        $this->runAction('delete', ['selection' => ['ids' => [(string) $first->id, (string) $locked->id, (string) $second->id]]])
            ->assertOk()
            ->assertExactJson([
                'summary' => ['succeeded' => 2, 'failed' => 0, 'skipped' => 1],
                'results' => [['id' => (string) $locked->id, 'status' => 'skipped', 'reason' => 'forbidden']],
                'refresh' => 'list',
            ]);

        $this->assertSame([$locked->id], Post::query()->pluck('id')->all());
    }

    public function test_a_dry_run_counts_a_query_selection_without_running(): void
    {
        $draft = $this->createPost(['title' => 'Summer draft']);
        $locked = $this->createPost(['title' => 'Locked']);
        $excluded = $this->createPost(['title' => 'Summer excluded']);
        $this->createPost(['title' => 'Summer published', 'status' => 'published']);
        $this->createPost(['title' => 'Summer other team', 'team_id' => 2]);

        $this->runAction('delete', [
            'selection' => ['query' => ['filter' => ['status' => 'draft']], 'except' => [(string) $excluded->id]],
            'dryRun' => true,
        ])->assertOk()->assertExactJson([
            'summary' => ['succeeded' => 1, 'failed' => 0, 'skipped' => 1],
            'results' => [['id' => (string) $locked->id, 'status' => 'skipped', 'reason' => 'forbidden']],
        ]);

        $this->assertSame(5, Post::query()->count());
        $this->assertNotNull($draft->fresh());
    }

    public function test_a_dry_run_counts_a_selection_of_ids(): void
    {
        $post = $this->createPost();
        $locked = $this->createPost(['title' => 'Locked']);

        $this->runAction('delete', [
            'selection' => ['ids' => [(string) $post->id, (string) $locked->id, '999']],
            'dryRun' => true,
        ])->assertOk()->assertExactJson([
            'summary' => ['succeeded' => 1, 'failed' => 0, 'skipped' => 2],
            'results' => [
                ['id' => (string) $locked->id, 'status' => 'skipped', 'reason' => 'forbidden'],
                ['id' => '999', 'status' => 'skipped', 'reason' => 'not_found'],
            ],
        ]);

        $this->assertSame(2, Post::query()->count());
    }

    public function test_a_dry_run_does_not_validate_values(): void
    {
        $post = $this->createPost();

        $this->runAction('archive-posts', ['selection' => ['query' => []], 'dryRun' => true])
            ->assertOk()
            ->assertJsonPath('summary', ['succeeded' => 1, 'failed' => 0, 'skipped' => 0]);
        $this->assertSame('draft', $post->refresh()->status);

        $this->runAction('archive-posts', ['selection' => ['query' => []]])->assertStatus(422)->assertJsonStructure(['errors' => ['reason']]);
        $this->runAction('archive-posts', ['selection' => ['query' => []], 'values' => ['reason' => 'Old']])->assertOk();
        $this->assertSame('archived', $post->refresh()->status);
    }

    public function test_the_parameters_of_a_hidden_layout_node_are_neither_validated_nor_given(): void
    {
        Panneau::resources([PostsWithHiddenTabResource::class]);
        $post = $this->createPost(['body' => 'Body']);
        $run = fn (array $values): TestResponse => $this->postJson(
            self::API.'/resources/posts-with-hidden-tab/actions/notify-posts',
            ['selection' => ['ids' => [(string) $post->id]], 'values' => $values],
        );

        $run(['notify' => false, 'message' => 'Hidden'])->assertOk();
        $this->assertSame('none', $post->refresh()->body);
        $run(['notify' => true])->assertStatus(422)->assertJsonStructure(['errors' => ['message']]);
        $run(['notify' => true, 'message' => 'Shown'])->assertOk();
        $this->assertSame('Shown', $post->refresh()->body);
    }

    public function test_a_dry_run_keeps_the_limits_and_errors_of_a_run(): void
    {
        $archived = $this->createPost(['title' => 'Locked']);

        $this->runAction('delete', ['selection' => ['ids' => [(string) $archived->id]], 'dryRun' => true])->assertForbidden();
        $this->runAction('delete', ['selection' => ['ids' => ['999']], 'dryRun' => true])->assertNotFound();
        $this->runAction('delete', ['dryRun' => true])->assertStatus(422)->assertJsonStructure(['errors' => ['selection']]);
        $this->runAction('delete', ['selection' => ['query' => []], 'dryRun' => 'yes'])->assertStatus(422)->assertJsonStructure(['errors' => ['dryRun']]);

        $this->app['config']->set('panneau.actions.sync_limit', 1);
        $this->createPost();
        $this->runAction('delete', ['selection' => ['query' => []], 'dryRun' => true])->assertStatus(422)->assertJsonStructure(['errors' => ['selection']]);
        $this->assertSame(2, Post::query()->count());
    }

    public function test_a_dry_run_of_an_action_without_dry_runs_is_refused(): void
    {
        $post = $this->createPost();

        foreach ([true, 1, '1'] as $dryRun) {
            $this->runAction('publish-posts', ['selection' => ['ids' => [(string) $post->id]], 'dryRun' => $dryRun])
                ->assertStatus(400)
                ->assertHeader('Content-Type', Problem::CONTENT_TYPE)
                ->assertJsonPath('detail', 'This action does not answer dry runs.');
        }
        $this->assertSame('draft', $post->refresh()->status);

        $this->runAction('publish-posts', ['selection' => ['ids' => [(string) $post->id]], 'dryRun' => false])->assertOk();
        $this->assertSame('published', $post->refresh()->status);
    }

    public function test_the_built_in_delete_asks_the_delete_ability(): void
    {
        $post = $this->createPost();
        PostPolicy::$denied = ['delete'];

        // Not update, as other actions without a method of their own
        $this->runAction('delete', ['selection' => ['ids' => [(string) $post->id]]])->assertForbidden();
        $this->assertSame(1, Post::query()->count());
    }

    public function test_the_built_in_delete_needs_no_declaration(): void
    {
        $actions = array_column($this->getJson(self::API.'/definition')->json('resources.0.actions'), null, 'id');

        // The app shows it by the delete ability of each item; test_the_delete_action runs it
        $this->assertArrayNotHasKey('delete', $actions);
        $this->assertTrue($actions['archive-posts']['dryRun']);
        $this->assertArrayNotHasKey('dryRun', $actions['publish-posts']);
    }
}

/**
 * The posts, with an action on one post.
 */
class ItemActionPostsResource extends PostsResource
{
    public function id(): string
    {
        return 'item-action-posts';
    }

    public function actions(): array
    {
        return [...parent::actions(), PinPost::class];
    }
}

/**
 * An action on one post only: records the ids it runs on.
 */
class PinPost extends Action
{
    /**
     * @var list<list<string>>
     */
    public static array $handled = [];

    public function scope(): array
    {
        return [ActionScope::Item];
    }

    public function handle(Collection $items, ActionValues $values, ActionResult $result): ActionResult
    {
        self::$handled[] = $items->map(fn (Post $post): string => (string) $post->id)->values()->all();

        return $result;
    }
}
