<?php

namespace Panneau\Tests\Feature\Http;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Panneau\Actions\ActionValues;
use Panneau\Support\Facade as Panneau;
use Panneau\Uploads\Upload;
use TestApp\Models\Post;
use TestApp\Panneau\Resources\PostsWithImportResource;

/**
 * The review of an action before it runs (panneau-js decision 0145), and the file of an action
 * parameter sent in `multipart/form-data`, without direct uploads.
 */
class ActionReviewTest extends HttpTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Panneau::resources([PostsWithImportResource::class]);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function import(string $contents, array $payload = []): TestResponse
    {
        return $this->post(self::API.'/resources/posts-with-import/actions/import-posts', [
            'values' => ['file' => UploadedFile::fake()->createWithContent('posts.txt', $contents)],
            ...$payload,
        ], ['Accept' => 'application/json']);
    }

    public function test_the_definition_says_the_action_answers_reviews(): void
    {
        $resources = array_column($this->getJson(self::API.'/definition')->assertOk()->json('resources'), null, 'id');
        $actions = array_column($resources['posts-with-import']['actions'], null, 'id');

        $this->assertTrue($actions['import-posts']['review']);
        $this->assertArrayNotHasKey('review', $actions['publish-posts']);
    }

    public function test_a_review_answers_the_rows_of_a_file_in_multipart_and_runs_nothing(): void
    {
        $this->assertFalse(config('panneau.uploads.enabled', false));
        $this->createPost(['title' => 'Harbour']);

        $this->import("The long shore\nHarbour\nNorthern lights\n", ['review' => '1'])
            ->assertOk()
            ->assertExactJson([
                'message' => '3 lines read.',
                'summary' => ['succeeded' => 2, 'failed' => 0, 'skipped' => 1],
                'review' => [
                    'columns' => [['id' => 'line', 'label' => 'Line'], ['id' => 'title', 'label' => 'Title']],
                    'rows' => [
                        ['values' => ['line' => 1, 'title' => 'The long shore']],
                        ['values' => ['line' => 2, 'title' => 'Harbour'], 'status' => 'skipped', 'message' => 'Already there.'],
                        ['values' => ['line' => 3, 'title' => 'Northern lights']],
                    ],
                ],
            ]);

        $this->assertSame(1, Post::query()->count());
    }

    public function test_a_blocked_review_says_why(): void
    {
        $this->import("The long shore\n\nHarbour", ['review' => '1'])
            ->assertOk()
            ->assertJsonPath('message', 'A line without a title stops the import.')
            ->assertJsonPath('summary', ['succeeded' => 2, 'failed' => 1, 'skipped' => 0])
            ->assertJsonPath('review.blocked', true)
            ->assertJsonPath('review.rows.1', ['values' => ['line' => 2, 'title' => ''], 'status' => 'failed', 'message' => 'The title is required.']);
    }

    public function test_the_run_reads_the_file_in_multipart(): void
    {
        $this->createPost(['title' => 'Harbour']);

        $this->import("The long shore\nHarbour\n")
            ->assertOk()
            ->assertJsonPath('message', '1 posts imported.')
            ->assertJsonPath('refresh', 'list');

        $this->assertSame(['Harbour', 'The long shore'], Post::query()->orderBy('title')->pluck('title')->all());
    }

    public function test_a_review_on_a_selection_reviews_the_items_the_user_may_run_it_on(): void
    {
        $first = $this->createPost(['title' => 'First']);
        $untitled = $this->createPost(['title' => '']);
        $other = $this->createPost(['title' => 'Other team', 'team_id' => 2]);

        $this->postJson(self::API.'/resources/posts-with-import/actions/reviewed-publish-posts', [
            'selection' => ['ids' => [(string) $first->id, (string) $untitled->id, (string) $other->id]],
            'values' => ['notify' => true],
            'review' => true,
        ])->assertOk()->assertExactJson([
            'summary' => ['succeeded' => 1, 'failed' => 1, 'skipped' => 0],
            'review' => [
                'columns' => [['id' => 'title', 'label' => 'Title'], ['id' => 'resource', 'label' => 'Resource']],
                'rows' => [
                    ['values' => ['title' => 'First', 'resource' => 'posts-with-import']],
                    ['values' => ['title' => '', 'resource' => 'posts-with-import'], 'status' => 'failed', 'message' => 'The title is required.'],
                ],
            ],
        ]);

        // handle() didn't run
        $this->assertSame('draft', $first->refresh()->status);
        $this->assertNull($first->body);
    }

    public function test_a_review_validates_the_values(): void
    {
        $this->postJson(self::API.'/resources/posts-with-import/actions/import-posts', ['values' => [], 'review' => true])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['file']);

        $this->import('Not a text file', ['review' => '1', 'values' => ['file' => UploadedFile::fake()->createWithContent('posts.pdf', "%PDF-1.4\n%%EOF\n")]])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['file']);
    }

    public function test_a_review_of_an_action_that_does_not_answer_reviews_is_refused(): void
    {
        $post = $this->createPost();

        $this->postJson(self::API.'/resources/posts-with-import/actions/publish-posts', [
            'selection' => ['ids' => [(string) $post->id]],
            'review' => true,
        ])->assertStatus(400);

        $this->assertSame('draft', $post->refresh()->status);
    }

    public function test_a_review_is_not_a_dry_run(): void
    {
        $this->import('The long shore', ['review' => '1', 'dryRun' => '1'])->assertStatus(400);
        $this->assertSame(0, Post::query()->count());
    }

    public function test_the_file_of_a_direct_upload(): void
    {
        Storage::fake('uploads');
        Storage::disk('uploads')->put('panneau-uploads/upl_1', "Harbour\n");
        $upload = new Upload(['disk' => 'uploads', 'path' => 'panneau-uploads/upl_1', 'name' => 'posts.txt', 'mime' => 'text/plain', 'size' => 8]);
        $values = new ActionValues(['file' => ['upload' => 'upl_1']], fn (mixed $value): ?Upload => $value === ['upload' => 'upl_1'] ? $upload : null);

        $file = $values->file('file');
        $this->assertNotNull($file);
        $this->assertSame(['posts.txt', 'text/plain', 8], [$file->name, $file->mime, $file->size]);
        $this->assertSame("Harbour\n", $file->contents());
    }
}
