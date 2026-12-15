<?php

namespace Panneau\Tests\Feature\Http;

use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Panneau\Actions\Action;
use Panneau\Actions\ActionResult;
use Panneau\Actions\ActionValues;
use Panneau\Actions\DeletesWith;
use Panneau\Support\Facade as Panneau;
use TestApp\Models\Comment;
use TestApp\Models\Document;
use TestApp\Models\Post;
use TestApp\Models\Tag;
use TestApp\Panneau\Resources\CommentsResource;
use TestApp\Panneau\Resources\DocumentsInUseResource;
use TestApp\Panneau\Resources\DocumentsTrashResource;
use TestApp\Panneau\Resources\DocumentsWithCommentsResource;
use TestApp\Panneau\Resources\TagsResource;
use TestApp\Policies\CommentPolicy;

/**
 * The delete of an item offers the items that go with it, deletes the chosen ones with it, and
 * its undo puts them back (panneau-js decision 0137).
 */
class RelatedItemsTest extends HttpTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Gate::policy(Comment::class, CommentPolicy::class);
        Panneau::resources([DocumentsWithCommentsResource::class, CommentsResource::class, new class extends DocumentsTrashResource
        {
            public function id(): string
            {
                return 'archives';
            }

            public function deletesWith(): array
            {
                // Posts have no trash: their delete can't be undone
                return [DeletesWith::using('posts', fn (Collection $documents) => Post::query()->whereIn('title', $documents->pluck('name'))->get())];
            }
        }, new class extends DocumentsTrashResource
        {
            public function id(): string
            {
                return 'files';
            }

            public function deletesWith(): array
            {
                // By a filter of the relation: found before the delete, since after it the
                // document is in the trash, and the relation no longer finds it
                return [DeletesWith::filter('comments', 'document')->checked()];
            }
        }, new class extends DocumentsTrashResource
        {
            public function id(): string
            {
                return 'binders';
            }

            public function actions(): array
            {
                // A delete of its own, which doesn't answer dry runs itself
                return [new class extends Action
                {
                    public function id(): string
                    {
                        return 'delete';
                    }

                    public function handle(Collection $items, ActionValues $values, ActionResult $result): ActionResult
                    {
                        foreach ($items as $item) {
                            $item->delete();
                            $result->succeeded($item);
                        }

                        return $result;
                    }
                }];
            }

            public function deletesWith(): array
            {
                return [DeletesWith::filter('comments', 'document_uid')];
            }
        }, new class extends DocumentsTrashResource
        {
            public function id(): string
            {
                return 'ledgers';
            }

            public function deletesWith(): array
            {
                // A page of the comments, with the total of all
                return [DeletesWith::using('comments', fn () => new LengthAwarePaginator(
                    Comment::query()->orderBy('id')->limit(Action::UNDO_LIMIT + 1)->get(),
                    Comment::query()->count(),
                    Action::UNDO_LIMIT + 1,
                ))];
            }
        }, new class extends DocumentsInUseResource
        {
            public function id(): string
            {
                return 'shelf';
            }

            public function deletesWith(): array
            {
                // The comments that name the documents
                return [DeletesWith::using('comments', fn (Collection $documents) => Comment::query()
                    ->where(fn ($query) => $documents->each(fn (Document $document) => $query->orWhere('body', 'like', '%'.$document->name.'%')))
                    ->orderBy('id')
                    ->get())];
            }
        }, new class extends TagsResource
        {
            public function id(): string
            {
                return 'labels';
            }

            public function deletesWith(): array
            {
                // The posts of the tags, without those that have another tag too
                return [DeletesWith::using('posts', fn (Collection $tags) => Post::query()->whereHas('tags', fn ($query) => $query->whereIn('tags.id', $tags->pluck('id')))->orderBy('id')->get())->exclusive('tags')];
            }
        }]);
        // Documents have no policy: every item allows everything
        Panneau::allowWithoutPolicies();
        Panneau::routes();
        $this->app['router']->getRoutes()->refreshNameLookups();
    }

    /**
     * @return array<string, mixed>
     */
    private function deleteAction(string $resource): array
    {
        $resources = array_column($this->getJson(self::API.'/definition')->json('resources'), null, 'id');

        return array_column($resources[$resource]['actions'] ?? [], null, 'id')['delete'] ?? [];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function runAction(string $resource, string $action, array $payload): array
    {
        return $this->postJson(self::API."/resources/{$resource}/actions/{$action}", $payload)->assertOk()->json();
    }

    public function test_the_delete_of_a_resource_with_related_groups_declares_them(): void
    {
        $this->assertSame(
            ['id' => 'delete', 'kind' => 'server', 'scope' => ['item', 'selection'], 'undoable' => true, 'dryRun' => true, 'related' => true],
            $this->deleteAction('documents'),
        );
        // A resource without groups is as before
        $this->assertSame([], $this->deleteAction('comments')['related'] ?? []);
    }

    public function test_the_dry_run_lists_the_items_the_user_may_delete_by_group(): void
    {
        $document = Document::query()->create(['name' => 'Report']);
        $copy = Document::query()->create(['name' => 'Report (copy)']);
        $first = Comment::query()->create(['body' => 'First', 'document_uid' => $document->uid]);
        $second = Comment::query()->create(['body' => 'Second', 'document_uid' => $document->uid]);
        // The policy refuses it: not offered
        Comment::query()->create(['body' => 'Locked', 'document_uid' => $document->uid]);
        // Another document's
        Comment::query()->create(['body' => 'Elsewhere', 'document_uid' => $copy->uid]);

        $result = $this->runAction('documents', 'delete', ['selection' => ['ids' => [$document->uid]], 'dryRun' => true]);

        $this->assertSame([
            [
                'id' => 'comments',
                'resource' => 'comments',
                'label' => 'comments',
                'items' => [['id' => (string) $first->id, 'title' => 'First'], ['id' => (string) $second->id, 'title' => 'Second']],
                'total' => 2,
                'checked' => true,
                'undoable' => true,
            ],
            [
                'id' => 'copies',
                'resource' => 'documents',
                'label' => 'Copies',
                'items' => [['id' => $copy->uid, 'title' => 'Report (copy)']],
                'total' => 1,
                'undoable' => true,
            ],
        ], $result['related']);
        // Nothing changed
        $this->assertSame(4, Comment::query()->count());
        $this->assertSame(2, Document::query()->count());
    }

    public function test_an_item_already_in_the_selection_is_not_offered_again(): void
    {
        $document = Document::query()->create(['name' => 'Report']);
        $copy = Document::query()->create(['name' => 'Report (copy)']);

        $result = $this->runAction('documents', 'delete', ['selection' => ['ids' => [$document->uid, $copy->uid]], 'dryRun' => true]);

        $this->assertArrayNotHasKey('related', $result);
    }

    public function test_a_filter_that_takes_one_value_is_asked_once_per_item(): void
    {
        $first = Document::query()->create(['name' => 'First']);
        $second = Document::query()->create(['name' => 'Second']);
        Comment::query()->create(['body' => 'On the first', 'document_uid' => $first->uid]);
        Comment::query()->create(['body' => 'On the second', 'document_uid' => $second->uid]);
        Comment::query()->create(['body' => 'Unrelated']);

        $result = $this->runAction('documents', 'delete', ['selection' => ['ids' => [$first->uid, $second->uid]], 'dryRun' => true]);

        $this->assertSame(['On the first', 'On the second'], array_column($result['related'][0]['items'], 'title'));
    }

    public function test_the_delete_deletes_the_chosen_items_that_still_go_with_it_and_the_undo_puts_them_back(): void
    {
        $document = Document::query()->create(['name' => 'Report']);
        $other = Document::query()->create(['name' => 'Other']);
        $chosen = Comment::query()->create(['body' => 'Chosen', 'document_uid' => $document->uid]);
        $kept = Comment::query()->create(['body' => 'Kept', 'document_uid' => $document->uid]);
        $elsewhere = Comment::query()->create(['body' => 'Elsewhere', 'document_uid' => $other->uid]);

        $result = $this->runAction('documents', 'delete', [
            'selection' => ['ids' => [$document->uid]],
            // A comment of another document is left alone, and so is an unknown group
            'related' => ['comments' => [(string) $chosen->id, (string) $elsewhere->id], 'unknown' => ['1']],
        ]);

        $this->assertSame([[
            'id' => 'comments',
            'resource' => 'comments',
            'label' => 'comments',
            'items' => [['id' => (string) $chosen->id, 'title' => 'Chosen']],
            'total' => 1,
            'results' => [['id' => (string) $elsewhere->id, 'status' => 'skipped', 'reason' => 'not_found']],
        ]], $result['related']);
        $this->assertSame(['action' => 'restore', 'items' => [$document->uid], 'related' => ['comments' => [(string) $chosen->id]]], $result['undo']);
        $this->assertSame(['Elsewhere', 'Kept'], Comment::query()->orderBy('body')->pluck('body')->all());
        // Into the trash of comments
        $this->assertTrue(Comment::withTrashed()->find($chosen->id)?->trashed());

        $restored = $this->runAction('documents', 'restore', ['selection' => ['ids' => $result['undo']['items']], 'related' => $result['undo']['related']]);

        $this->assertSame(1, $restored['related'][0]['total'] ?? null);
        $this->assertSame(['Chosen', 'Elsewhere', 'Kept'], Comment::query()->orderBy('body')->pluck('body')->all());
        $this->assertSame(2, Document::query()->count());
        $this->assertFalse($kept->fresh()?->trashed());
    }

    public function test_without_related_items_the_delete_deletes_the_item_alone(): void
    {
        $document = Document::query()->create(['name' => 'Report']);
        Comment::query()->create(['body' => 'Stays', 'document_uid' => $document->uid]);

        $result = $this->runAction('documents', 'delete', ['selection' => ['ids' => [$document->uid]]]);

        $this->assertArrayNotHasKey('related', $result);
        $this->assertSame(['action' => 'restore', 'items' => [$document->uid]], $result['undo']);
        $this->assertSame(1, Comment::query()->count());
    }

    public function test_an_item_the_user_cant_delete_is_left_alone(): void
    {
        $document = Document::query()->create(['name' => 'Report']);
        $locked = Comment::query()->create(['body' => 'Locked', 'document_uid' => $document->uid]);

        $result = $this->runAction('documents', 'delete', ['selection' => ['ids' => [$document->uid]], 'related' => ['comments' => [(string) $locked->id]]]);

        // Said in the results of its group, with nothing to undo
        $this->assertSame([], $result['related'][0]['items']);
        $this->assertSame('forbidden', $result['related'][0]['results'][0]['reason']);
        $this->assertArrayNotHasKey('related', $result['undo']);
        $this->assertSame(1, Comment::query()->count());
    }

    public function test_a_filter_by_a_relation_finds_the_items_before_the_delete(): void
    {
        $document = Document::query()->create(['name' => 'Report']);
        $comment = Comment::query()->create(['body' => 'First', 'document_id' => $document->getKey()]);

        $preview = $this->runAction('files', 'delete', ['selection' => ['ids' => [$document->uid]], 'dryRun' => true]);
        $this->assertSame([(string) $comment->id], array_column($preview['related'][0]['items'], 'id'));

        $result = $this->runAction('files', 'delete', ['selection' => ['ids' => [$document->uid]], 'related' => ['comments' => [(string) $comment->id]]]);

        $this->assertSame([(string) $comment->id], array_column($result['related'][0]['items'], 'id'));
        $this->assertArrayNotHasKey('results', $result['related'][0]);
        $this->assertTrue(Comment::withTrashed()->find($comment->id)?->trashed());
    }

    public function test_the_items_that_go_with_an_item_that_isnt_deleted_stay_with_it(): void
    {
        $report = Document::query()->create(['name' => 'Report']);
        // Its repository refuses to delete it
        $kept = Document::query()->create(['name' => 'In use']);
        $own = Comment::query()->create(['body' => 'Report']);
        $shared = Comment::query()->create(['body' => 'Report, In use']);
        $other = Comment::query()->create(['body' => 'In use']);

        $result = $this->runAction('shelf', 'delete', [
            'selection' => ['ids' => [$report->uid, $kept->uid]],
            'related' => ['comments' => [(string) $own->id, (string) $shared->id, (string) $other->id]],
        ]);

        $this->assertSame(['succeeded' => 1, 'failed' => 0, 'skipped' => 1], $result['summary']);
        $this->assertSame([(string) $own->id], array_column($result['related'][0]['items'], 'id'));
        $this->assertSame(['not_found', 'not_found'], array_column($result['related'][0]['results'], 'reason'));
        $this->assertSame(['In use', 'Report, In use'], Comment::query()->orderBy('body')->pluck('body')->all());
    }

    public function test_a_delete_of_the_project_answers_the_dry_run_its_definition_declares(): void
    {
        $document = Document::query()->create(['name' => 'Report']);
        $comment = Comment::query()->create(['body' => 'First', 'document_uid' => $document->uid]);

        $preview = $this->runAction('binders', 'delete', ['selection' => ['ids' => [$document->uid]], 'dryRun' => true]);
        $this->assertSame([(string) $comment->id], array_column($preview['related'][0]['items'], 'id'));

        $result = $this->runAction('binders', 'delete', ['selection' => ['ids' => [$document->uid]], 'related' => ['comments' => [(string) $comment->id]]]);
        $this->assertSame([(string) $comment->id], array_column($result['related'][0]['items'], 'id'));
        $this->assertNull(Comment::query()->find($comment->id));
    }

    public function test_a_closure_gives_the_total_of_a_large_group_with_a_page_of_its_items(): void
    {
        $document = Document::query()->create(['name' => 'Report']);
        Comment::query()->insert(array_fill(0, 250, ['body' => 'Comment']));

        $preview = $this->runAction('ledgers', 'delete', ['selection' => ['ids' => [$document->uid]], 'dryRun' => true]);

        $this->assertSame(250, $preview['related'][0]['total']);
        $this->assertSame([], $preview['related'][0]['items']);
    }

    public function test_the_items_that_go_with_the_item_by_a_cascade_count_as_deleted(): void
    {
        // As a foreign key that cascades: the comments are erased with their document
        Document::deleting(fn (Document $document) => Comment::query()->where('document_uid', $document->uid)->forceDelete());
        $document = Document::query()->create(['name' => 'Report']);
        $comment = Comment::query()->create(['body' => 'First', 'document_uid' => $document->uid]);

        $result = $this->runAction('documents', 'delete', ['selection' => ['ids' => [$document->uid]], 'related' => ['comments' => [(string) $comment->id]]]);

        $this->assertSame([(string) $comment->id], array_column($result['related'][0]['items'], 'id'));
        $this->assertArrayNotHasKey('results', $result['related'][0]);
        // Erased: the undo can't put it back
        $this->assertArrayNotHasKey('related', $result['undo']);
    }

    public function test_the_items_that_go_to_the_trash_with_the_item_are_put_back_by_its_undo(): void
    {
        // A hook of the model sends the comments to the trash with their document
        Document::deleting(fn (Document $document) => Comment::query()->where('document_uid', $document->uid)->delete());
        $document = Document::query()->create(['name' => 'Report']);
        $comment = Comment::query()->create(['body' => 'First', 'document_uid' => $document->uid]);

        $result = $this->runAction('documents', 'delete', ['selection' => ['ids' => [$document->uid]], 'related' => ['comments' => [(string) $comment->id]]]);

        $this->assertSame([(string) $comment->id], array_column($result['related'][0]['items'], 'id'));
        $this->assertSame(['comments' => [(string) $comment->id]], $result['undo']['related']);
    }

    public function test_the_related_items_of_an_item_that_isnt_deleted_are_left_alone(): void
    {
        $document = Document::query()->create(['name' => 'Report']);
        $comment = Comment::query()->create(['body' => 'First', 'document_uid' => $document->uid]);
        Document::query()->whereKey($document->getKey())->delete();

        // Already in the trash: the delete finds nothing, and deletes nothing that went with it
        $this->postJson(self::API.'/resources/documents/actions/delete', [
            'selection' => ['ids' => [$document->uid, 'doc_missing']],
            'related' => ['comments' => [(string) $comment->id]],
        ])->assertOk()->assertJsonMissingPath('related');
        $this->assertNotNull($comment->fresh());
    }

    public function test_the_items_of_a_resource_without_a_trash_are_not_undoable(): void
    {
        $archive = Document::query()->create(['name' => 'Annual']);
        $post = $this->createPost(['title' => 'Annual']);

        $preview = $this->runAction('archives', 'delete', ['selection' => ['ids' => [$archive->uid]], 'dryRun' => true]);
        $this->assertSame('posts', $preview['related'][0]['id']);
        $this->assertFalse($preview['related'][0]['undoable']);
        $this->assertArrayNotHasKey('checked', $preview['related'][0]);

        $result = $this->runAction('archives', 'delete', ['selection' => ['ids' => [$archive->uid]], 'related' => ['posts' => [(string) $post->id]]]);

        $this->assertSame(1, $result['related'][0]['total']);
        // The undo puts back the archive, not the post
        $this->assertSame(['action' => 'restore', 'items' => [$archive->uid]], $result['undo']);
        $this->assertNull(Post::query()->find($post->id));
    }

    public function test_an_exclusive_group_leaves_out_the_items_that_go_with_another_item_too(): void
    {
        $news = Tag::query()->create(['name' => 'News', 'slug' => 'news']);
        $art = Tag::query()->create(['name' => 'Art', 'slug' => 'art']);
        $only = $this->createPost(['title' => 'Only news']);
        $only->tags()->attach($news);
        $both = $this->createPost(['title' => 'News and art']);
        $both->tags()->attach([$news->id, $art->id]);

        $alone = $this->runAction('labels', 'delete', ['selection' => ['ids' => ['news']], 'dryRun' => true]);
        $together = $this->runAction('labels', 'delete', ['selection' => ['ids' => ['news', 'art']], 'dryRun' => true]);

        $this->assertSame([(string) $only->id], array_column($alone['related'][0]['items'], 'id'));
        $this->assertSame([(string) $only->id, (string) $both->id], array_column($together['related'][0]['items'], 'id'));
    }

    public function test_an_exclusive_group_with_a_closure_needs_its_field(): void
    {
        $this->assertSame('orders', DeletesWith::filter('events', 'orders')->exclusive()->exclusiveField());
        $this->assertSame('tags', DeletesWith::using('posts', fn () => [])->exclusive('tags')->exclusiveField());
        $this->assertNull(DeletesWith::filter('events', 'orders')->exclusiveField());

        $this->expectException(\LogicException::class);
        DeletesWith::using('posts', fn () => [])->exclusive()->exclusiveField();
    }

    public function test_the_chosen_items_left_out_are_in_the_results_of_their_group(): void
    {
        $document = Document::query()->create(['name' => 'Report']);
        $other = Document::query()->create(['name' => 'Other']);
        $chosen = Comment::query()->create(['body' => 'Chosen', 'document_uid' => $document->uid]);
        $locked = Comment::query()->create(['body' => 'Locked', 'document_uid' => $document->uid]);
        $elsewhere = Comment::query()->create(['body' => 'Elsewhere', 'document_uid' => $other->uid]);

        $result = $this->runAction('documents', 'delete', [
            'selection' => ['ids' => [$document->uid]],
            'related' => ['comments' => [(string) $chosen->id, (string) $locked->id, (string) $elsewhere->id, '999']],
        ]);

        $this->assertSame([['id' => (string) $chosen->id, 'title' => 'Chosen']], $result['related'][0]['items']);
        $this->assertSame([
            ['id' => (string) $locked->id, 'status' => 'skipped', 'reason' => 'forbidden'],
            ['id' => (string) $elsewhere->id, 'status' => 'skipped', 'reason' => 'not_found'],
            ['id' => '999', 'status' => 'skipped', 'reason' => 'not_found'],
        ], $result['related'][0]['results']);
        $this->assertSame(['comments' => [(string) $chosen->id]], $result['undo']['related']);
    }

    public function test_a_group_above_the_limit_of_the_undo_has_its_total_and_no_items(): void
    {
        $document = Document::query()->create(['name' => 'Report']);
        Comment::query()->insert(array_map(fn (int $index): array => ['body' => "Comment {$index}", 'document_uid' => $document->uid], range(1, 101)));

        $preview = $this->runAction('documents', 'delete', ['selection' => ['ids' => [$document->uid]], 'dryRun' => true]);

        $this->assertSame([], $preview['related'][0]['items']);
        $this->assertSame(101, $preview['related'][0]['total']);

        $this->runAction('documents', 'delete', ['selection' => ['ids' => [$document->uid]], 'related' => ['comments' => ['1', '2']]]);
        $this->assertSame(101, Comment::query()->count());
    }

    public function test_related_items_must_be_lists_of_ids_by_group(): void
    {
        $document = Document::query()->create(['name' => 'Report']);

        $this->postJson(self::API.'/resources/documents/actions/delete', [
            'selection' => ['ids' => [$document->uid]],
            'related' => ['12'],
        ])->assertUnprocessable();
        $this->assertSame(1, Document::query()->count());
    }
}
