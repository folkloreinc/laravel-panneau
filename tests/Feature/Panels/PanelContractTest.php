<?php

namespace Panneau\Tests\Feature\Panels;

use Illuminate\Support\Facades\Gate;
use Panneau\Context\ContextParam;
use Panneau\Dashboard\Widget;
use Panneau\Support\Facade as Panneau;
use Panneau\Tests\Feature\Http\HttpTestCase;
use TestApp\Models\Author;
use TestApp\Panneau\Resources\AuthorsResource;
use TestApp\Panneau\Resources\PostsResource;
use TestApp\Panneau\Resources\RunsResource;
use TestApp\Panneau\Resources\TagsResource;

/**
 * The protocol on a second panel of the app (decision 0033, #316, step 6). Every response under
 * `/stats/api` is checked against openapi.json, as those of `/panneau/api` are: the operations
 * of the protocol answer the same on another panel, with its own resources, dashboard and
 * context.
 */
class PanelContractTest extends HttpTestCase
{
    private const STATS = '/stats/api';

    protected function setUp(): void
    {
        parent::setUp();

        $this->app['config']->set('panneau.panels', ['stats' => ['name' => 'Stats']]);
        Gate::define('viewPanneau:stats', fn (): bool => true);
        Panneau::panel('stats')
            ->resources([PostsResource::class, AuthorsResource::class, TagsResource::class, RunsResource::class])
            ->dashboard([
                Widget::stat('posts')->label('Posts')->resource(PostsResource::class),
                Widget::stat('visits')->label('Visits')->using(fn (): array => ['value' => 12]),
            ])
            ->context([ContextParam::make('season')->label('Season')->options(['2026' => 'Season 2026'])])
            ->routes();
        $this->app['router']->getRoutes()->refreshNameLookups();
    }

    public function test_the_definition(): void
    {
        $response = $this->getJson(self::STATS.'/definition')->assertOk();

        $response->assertJsonPath('name', 'Stats');
        $response->assertJsonPath('api.baseUrl', self::STATS);
        $this->assertSame(['posts', 'authors', 'tags', 'runs'], array_column($response->json('resources'), 'id'));
        $this->assertNull($response->json('uploads'));
        $this->assertNull($response->json('agents'));
        $this->getJson(self::STATS.'/definition', ['Panneau-Context' => 'season=2026'])->assertOk();
        $this->getJson(self::STATS.'/definition', ['Panneau-Context' => 'season=1999'])->assertForbidden();
    }

    public function test_items_are_listed_shown_created_updated_duplicated_and_deleted(): void
    {
        $post = $this->createPost(['title' => 'Summer']);
        $author = Author::query()->create(['name' => 'Ada']);

        $this->getJson(self::STATS.'/resources/posts')->assertOk()->assertJsonPath('data.0.title', 'Summer');
        $this->getJson(self::STATS.'/resources/posts?filter[status]=draft&sort=-title')->assertOk();
        $this->getJson(self::STATS.'/resources/posts/'.$post->id)->assertOk();
        $created = $this->postJson(self::STATS.'/resources/posts', [
            'title' => 'New',
            'subtitle' => ['fr' => 'Nouveau', 'en' => 'New'],
            'status' => 'draft',
            'author' => (string) $author->id,
            'preview_password' => 'preview-123',
        ])->assertCreated();
        $this->postJson(self::STATS.'/resources/posts', ['status' => 'draft'])->assertUnprocessable();
        $this->patchJson(self::STATS.'/resources/posts/'.$created->json('data.id'), ['title' => 'Newer'])->assertOk();
        $this->patchJson(self::STATS.'/resources/posts/'.$post->id, ['title' => 'Stale'], ['If-Match' => '"stale"'])->assertStatus(412);
        $this->postJson(self::STATS.'/resources/posts/'.$post->id.'/duplicate')->assertCreated();
        $this->deleteJson(self::STATS.'/resources/posts/'.$created->json('data.id'))->assertNoContent();
        $this->getJson(self::STATS.'/resources/posts/999')->assertNotFound();
        $this->getJson(self::STATS.'/resources/images')->assertNotFound();
        // Runs are the stats panel's only
        $this->getJson(self::STATS.'/resources/runs')->assertOk();
        $this->getJson(self::API.'/resources/runs')->assertNotFound();
    }

    public function test_actions_checks_search_and_options(): void
    {
        $post = $this->createPost(['title' => 'Summer']);

        $this->postJson(self::STATS.'/resources/posts/actions/publish-posts', [
            'selection' => ['ids' => [(string) $post->id]],
            'values' => ['notify' => true],
        ])->assertOk();
        $this->postJson(self::STATS.'/resources/posts/fields/slug/check', ['value' => 'summer'])->assertOk();
        $this->getJson(self::STATS.'/search?q=summer')->assertOk();
        $this->getJson(self::STATS.'/context/season/options')->assertOk();
        $this->getJson(self::STATS.'/dashboard/widgets/visits')->assertOk();
        // A widget on a resource is read through the aggregates of the resource
        $this->getJson(self::STATS.'/dashboard/widgets/posts')->assertNotFound();
        $this->getJson(self::STATS.'/resources/runs/aggregate')->assertOk();
    }

    public function test_a_user_the_panel_refuses_gets_the_problem_of_the_protocol(): void
    {
        Gate::define('viewPanneau:stats', fn (): bool => false);

        $this->getJson(self::STATS.'/definition')->assertForbidden();
        $this->getJson(self::STATS.'/resources/posts')->assertForbidden();
    }
}
