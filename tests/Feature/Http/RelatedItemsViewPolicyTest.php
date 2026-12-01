<?php

namespace Panneau\Tests\Feature\Http;

use Illuminate\Auth\GenericUser;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Panneau\Agents\ToolCall;
use Panneau\Agents\ToolResult;
use Panneau\Agents\Tools\GetItem;
use Panneau\Agents\Tools\SaveItem;
use Panneau\Support\Facade as Panneau;
use TestApp\Models\Article;
use TestApp\Models\Asset;
use TestApp\Models\Author;
use TestApp\Models\Post;
use TestApp\Panneau\Resources\ArticlesResource;
use TestApp\Panneau\Resources\ImagesResource;
use TestApp\Panneau\Resources\NestedArticlesResource;
use TestApp\Policies\AssetPolicy;

/**
 * Saving a `relation`, a `media` or the page of a `link` requires that the user may view the
 * related item, as the show operation does: its resource's policy (`view`). A value the item
 * already stores at the same place is only checked within the scope of its resource.
 */
class RelatedItemsViewPolicyTest extends HttpTestCase
{
    private Author $visible;

    private Author $hidden;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        Gate::policy(Asset::class, AssetPolicy::class);
        // Authors and assets named "Hidden" are not for the user
        Gate::before(fn (?Authenticatable $user, string $ability, array $arguments): ?bool => $ability === 'view'
            && (($arguments[0] ?? null) instanceof Author || ($arguments[0] ?? null) instanceof Asset)
            && $arguments[0]->name === 'Hidden' ? false : null);
        Panneau::resources([ImagesResource::class, ArticlesResource::class, NestedArticlesResource::class]);
        // For articles, which have no policy: the related resources have one
        Panneau::allowWithoutPolicies();

        $this->visible = Author::query()->create(['name' => 'Ada']);
        $this->hidden = Author::query()->create(['name' => 'Hidden']);
    }

    private function image(string $name): Asset
    {
        $path = 'assets/'.uniqid();
        Storage::disk('public')->put($path, 'contents');

        return Asset::query()->create([
            'team_id' => 1,
            'type' => 'image',
            'name' => $name,
            'file' => ['disk' => 'public', 'path' => $path, 'name' => 'file.png', 'mime' => 'image/png', 'size' => 1000],
        ]);
    }

    public function test_a_relation_to_an_item_the_user_cannot_view_is_refused(): void
    {
        $post = $this->createPost();
        $url = self::API.'/resources/posts/'.$post->id;

        $this->patchJson($url, ['author' => (string) $this->hidden->id])
            ->assertUnprocessable()->assertJsonValidationErrors(['author'], 'errors');
        $this->postJson(self::API.'/resources/posts', ['title' => 'New', 'status' => 'draft', 'author' => (string) $this->hidden->id])
            ->assertUnprocessable()->assertJsonValidationErrors(['author'], 'errors');
        $this->assertNull($post->refresh()->author_id);

        $this->patchJson($url, ['author' => (string) $this->visible->id])->assertOk();
        $this->assertSame($this->visible->id, $post->refresh()->author_id);
    }

    public function test_the_page_of_a_link_the_user_cannot_view_is_refused(): void
    {
        $post = $this->createPost();
        $url = self::API.'/resources/posts/'.$post->id;

        $this->patchJson($url, ['link' => ['type' => 'page', 'page' => (string) $this->hidden->id]])
            ->assertUnprocessable()->assertJsonValidationErrors(['link.page'], 'errors');
        $this->patchJson($url, ['link' => ['type' => 'page', 'page' => (string) $this->visible->id]])->assertOk();
    }

    public function test_a_media_the_user_cannot_view_is_refused(): void
    {
        $url = self::API.'/resources/articles';
        $hidden = $this->image('Hidden');
        $visible = $this->image('Visible');

        $this->postJson($url, ['title' => 'A', 'cover' => ['id' => (string) $hidden->id]])
            ->assertUnprocessable()->assertJsonValidationErrors(['cover'], 'errors');
        $this->postJson($url, ['title' => 'A', 'gallery' => [['id' => (string) $visible->id], ['id' => (string) $hidden->id]]])
            ->assertUnprocessable()->assertJsonValidationErrors(['gallery.1'], 'errors');
        $this->postJson($url, ['title' => 'A', 'cover' => ['id' => (string) $visible->id], 'gallery' => [['id' => (string) $visible->id]]])->assertCreated();
    }

    public function test_nested_relations_check_the_policy(): void
    {
        $article = Article::query()->create(['title' => 'An article']);
        $url = self::API.'/resources/nested-articles/'.$article->id;
        $visible = (string) $this->visible->id;
        $hidden = (string) $this->hidden->id;

        $this->patchJson($url, ['credits' => ['author' => $hidden]])
            ->assertUnprocessable()->assertJsonValidationErrors(['credits.author'], 'errors');
        $this->patchJson($url, ['sections' => [['type' => 'people', 'people' => [$visible, $hidden]]]])
            ->assertUnprocessable()->assertJsonValidationErrors(['sections.0.people.1'], 'errors');
        $this->patchJson($url, ['sections' => [['type' => 'people', 'lead' => ['fr' => ['author' => $visible], 'en' => ['author' => $hidden]]]]])
            ->assertUnprocessable()->assertJsonValidationErrors(['sections.0.lead.en.author'], 'errors');
        $this->patchJson($url, ['sections' => [['type' => 'people', 'people' => [$visible], 'lead' => ['fr' => ['author' => $visible]]]]])->assertOk();
    }

    public function test_a_stored_value_the_user_cannot_view_does_not_stop_a_save(): void
    {
        $post = $this->createPost(['author_id' => $this->hidden->id]);
        $url = self::API.'/resources/posts/'.$post->id;
        $other = Author::query()->create(['name' => 'Hidden']);

        // The form sends the stored value back with the change
        $this->patchJson($url, ['title' => 'Changed', 'author' => ['id' => (string) $this->hidden->id]])->assertOk();
        $this->assertSame('Changed', $post->refresh()->title);
        $this->assertSame($this->hidden->id, $post->author_id);
        // Another item the user can't view is still refused
        $this->patchJson($url, ['author' => (string) $other->id])
            ->assertUnprocessable()->assertJsonValidationErrors(['author'], 'errors');
        // A stored value is still checked within its scope
        $this->hidden->delete();
        $this->patchJson($url, ['title' => 'Again', 'author' => (string) $this->hidden->id])
            ->assertUnprocessable()->assertJsonValidationErrors(['author'], 'errors');
    }

    public function test_stored_nested_values_the_user_cannot_view_do_not_stop_a_save(): void
    {
        $visible = (string) $this->visible->id;
        $hidden = (string) $this->hidden->id;
        $other = (string) Author::query()->create(['name' => 'Hidden'])->id;
        $image = $this->image('Hidden');
        $article = Article::query()->create(['title' => 'An article', 'sections' => [
            ['type' => 'people', 'people' => [$hidden], 'lead' => ['en' => ['author' => $hidden]]],
            ['type' => 'image', 'image' => ['id' => (string) $image->id], 'credits' => [['author' => $hidden]]],
        ]]);
        $url = self::API.'/resources/nested-articles/'.$article->id;

        // Blocks moved, and a block added before them: the stored values stay where they were
        $this->patchJson($url, ['sections' => [
            ['type' => 'people', 'people' => [$visible]],
            ['type' => 'image', 'image' => ['id' => (string) $image->id], 'credits' => [['author' => $visible], ['author' => $hidden]]],
            ['type' => 'people', 'people' => [$visible, $hidden], 'lead' => ['en' => ['author' => $hidden]]],
        ]])->assertOk();
        // In another field, or another locale, the same item isn't stored
        $this->patchJson($url, ['sections' => [['type' => 'people', 'lead' => ['fr' => ['author' => $hidden]]]]])
            ->assertUnprocessable()->assertJsonValidationErrors(['sections.0.lead.fr.author'], 'errors');
        $this->patchJson($url, ['credits' => ['author' => $hidden]])
            ->assertUnprocessable()->assertJsonValidationErrors(['credits.author'], 'errors');
        $this->patchJson($url, ['sections' => [['type' => 'people', 'people' => [$other]]]])
            ->assertUnprocessable()->assertJsonValidationErrors(['sections.0.people.0'], 'errors');
    }

    public function test_an_agent_saves_with_the_same_check(): void
    {
        $post = $this->createPost();
        $call = function (string $author) use ($post): ToolResult {
            $user = new GenericUser(['id' => 1, 'name' => 'Ada', 'email' => 'ada@example.com']);
            $request = Request::create('/');
            $request->setUserResolver(fn (): GenericUser => $user);
            $version = $this->app->make(GetItem::class)->handle(new ToolCall($user, ['resource' => 'posts', 'id' => (string) $post->id], $request))->data['version'] ?? null;

            return $this->app->make(SaveItem::class)->handle(new ToolCall($user, [
                'resource' => 'posts',
                'id' => (string) $post->id,
                'version' => $version,
                'values' => ['author' => $author],
            ], $request));
        };

        $refused = $call((string) $this->hidden->id);
        $this->assertSame(422, $refused->status());
        $this->assertSame(['author'], array_keys($refused->problem['errors'] ?? []));
        $this->assertFalse($call((string) $this->visible->id)->isError());
        $this->assertSame($this->visible->id, Post::query()->findOrFail($post->id)->author_id);
    }
}
