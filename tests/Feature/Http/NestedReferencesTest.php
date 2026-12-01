<?php

namespace Panneau\Tests\Feature\Http;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Panneau\Media\MediaReferences;
use Panneau\Resources\ItemSerializer;
use Panneau\Resources\ResourceRegistry;
use Panneau\Support\Facade as Panneau;
use Panneau\Tests\Concerns\ValidatesProtocol;
use TestApp\Models\Article;
use TestApp\Models\Asset;
use TestApp\Models\Author;
use TestApp\Panneau\Resources\ImagesResource;
use TestApp\Panneau\Resources\NestedArticlesResource;

/**
 * Relations and media in groups and repeaters are references, at every level (#117).
 */
class NestedReferencesTest extends HttpTestCase
{
    use ValidatesProtocol;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        Panneau::resources([ImagesResource::class, NestedArticlesResource::class]);
        Panneau::allowWithoutPolicies();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function image(array $attributes = []): Asset
    {
        $path = 'assets/'.uniqid();
        Storage::disk('public')->put($path, 'contents');

        return Asset::query()->create($attributes + [
            'team_id' => 1,
            'type' => 'image',
            'name' => 'Portrait',
            'file' => ['disk' => 'public', 'path' => $path, 'name' => basename($path), 'mime' => 'image/png', 'size' => 1000],
        ]);
    }

    /**
     * Values as a repository stores them in JSON: ids.
     *
     * @return array{credits: array<string, mixed>, sections: list<array<string, mixed>>}
     */
    private function stored(Author $ada, Author $grace, Asset $image): array
    {
        return [
            'credits' => ['author' => (string) $ada->id, 'portrait' => ['id' => (string) $image->id]],
            'sections' => [
                ['type' => 'people', 'people' => [(string) $ada->id, (string) $grace->id], 'lead' => ['fr' => ['author' => (string) $grace->id], 'en' => null]],
                ['type' => 'image', 'image' => ['id' => (string) $image->id, 'transform' => ['rotate' => 90]], 'credits' => [['author' => (string) $ada->id]]],
            ],
        ];
    }

    public function test_nested_relations_and_media_are_references(): void
    {
        $ada = Author::query()->create(['name' => 'Ada']);
        $grace = Author::query()->create(['name' => 'Grace']);
        $image = $this->image();
        $article = Article::query()->create(['title' => 'An article', ...$this->stored($ada, $grace, $image)]);

        $item = $this->getJson(self::API.'/resources/nested-articles/'.$article->id)->assertOk()->json('data');

        $this->assertSame(['id' => (string) $ada->id, 'label' => 'Ada'], $item['credits']['author']);
        $this->assertMatchesComponent($item['credits']['portrait'], 'MediaReference');
        $this->assertSame(['id' => (string) $image->id, 'resource' => 'images', 'label' => 'Portrait'], array_intersect_key($item['credits']['portrait'], array_flip(['id', 'resource', 'label'])));
        $this->assertSame([['id' => (string) $ada->id, 'label' => 'Ada'], ['id' => (string) $grace->id, 'label' => 'Grace']], $item['sections'][0]['people']);
        $this->assertSame(['fr' => ['author' => ['id' => (string) $grace->id, 'label' => 'Grace']], 'en' => null], $item['sections'][0]['lead']);
        $this->assertMatchesComponent($item['sections'][1]['image'], 'MediaReference');
        $this->assertSame(['rotate' => 90], $item['sections'][1]['image']['transform']);
        $this->assertSame([['author' => ['id' => (string) $ada->id, 'label' => 'Ada']]], $item['sections'][1]['credits']);
    }

    public function test_an_item_saved_back_unchanged_keeps_its_relations_and_media(): void
    {
        $ada = Author::query()->create(['name' => 'Ada']);
        $grace = Author::query()->create(['name' => 'Grace']);
        $image = $this->image();
        $stored = $this->stored($ada, $grace, $image);
        $article = Article::query()->create(['title' => 'An article', ...$stored]);

        $item = $this->getJson(self::API.'/resources/nested-articles/'.$article->id)->assertOk()->json('data');
        $this->patchJson(self::API.'/resources/nested-articles/'.$article->id, ['title' => $item['title'], 'credits' => $item['credits'], 'sections' => $item['sections']])->assertOk();

        $article->refresh();
        $this->assertSame($stored['credits'], $article->credits);
        $this->assertSame($stored['sections'], $article->sections);
    }

    public function test_an_id_outside_the_scope_of_its_resource_is_not_found(): void
    {
        $other = $this->image(['team_id' => 2]);
        $article = Article::query()->create(['title' => 'An article', 'credits' => ['author' => '999', 'portrait' => ['id' => (string) $other->id]]]);

        $item = $this->getJson(self::API.'/resources/nested-articles/'.$article->id)->assertOk()->json('data');

        $this->assertSame(['author' => ['id' => '999'], 'portrait' => ['id' => (string) $other->id]], $item['credits']);
    }

    public function test_related_items_given_as_objects_are_references(): void
    {
        $ada = Author::query()->create(['name' => 'Ada']);
        $image = $this->image();
        // Values that a site resolves to models, as an entity or a cast would
        $article = new class extends Article
        {
            /**
             * @var array<string, mixed>
             */
            public array $resolved = [];

            public function getAttribute($key): mixed
            {
                return $this->resolved[$key] ?? parent::getAttribute($key);
            }
        };
        $article->forceFill(['id' => 1, 'title' => 'An article']);
        $article->resolved = ['credits' => ['author' => $ada, 'portrait' => $image], 'sections' => [['type' => 'people', 'people' => collect([$ada]), 'lead' => ['fr' => ['author' => $ada]]]]];
        $resources = $this->app->make(ResourceRegistry::class);
        $resource = $resources->resolve(NestedArticlesResource::class);
        $this->assertNotNull($resource);
        $item = $this->app->make(ItemSerializer::class)->serialize($resource, $article, references: new MediaReferences($resources, Request::create('/')));

        $this->assertSame(['id' => (string) $ada->id, 'label' => 'Ada'], $item['credits']['author']);
        $this->assertSame((string) $image->id, $item['credits']['portrait']['id']);
        $this->assertSame('images', $item['credits']['portrait']['resource']);
        $this->assertSame([['id' => (string) $ada->id, 'label' => 'Ada']], $item['sections'][0]['people']);
        $this->assertSame(['fr' => ['author' => ['id' => (string) $ada->id, 'label' => 'Ada']]], $item['sections'][0]['lead']);
    }

    public function test_the_ids_of_a_page_of_items_are_found_at_once(): void
    {
        $image = $this->image();
        foreach (range(1, 4) as $index) {
            $ada = Author::query()->create(['name' => 'Ada '.$index]);
            $grace = Author::query()->create(['name' => 'Grace '.$index]);
            Article::query()->create(['title' => 'Article '.$index, ...$this->stored($ada, $grace, $image)]);
        }

        DB::enableQueryLog();
        $items = $this->getJson(self::API.'/resources/nested-articles')->assertOk()->json('data');
        $queries = array_column(DB::getQueryLog(), 'query');

        $this->assertCount(4, $items);
        $this->assertSame('Grace 4', $items[3]['sections'][0]['lead']['fr']['author']['label']);
        // One query per resource, for every item (and the count of its page)
        $this->assertCount(1, array_filter($queries, fn (string $query): bool => str_starts_with($query, 'select * from "authors"')));
        $this->assertCount(1, array_filter($queries, fn (string $query): bool => str_starts_with($query, 'select * from "assets"')));
    }

    /**
     * Relations at the top, kept as ids: one, localized, and localized with `multiple()` (#342).
     *
     * @return array{editor: string, byline: array<string, string>, contributors: array<string, list<string>>}
     */
    private function storedAtTheTop(Author $ada, Author $grace): array
    {
        return [
            'editor' => (string) $ada->id,
            'byline' => ['fr' => (string) $ada->id, 'en' => (string) $grace->id],
            'contributors' => ['fr' => [(string) $ada->id, (string) $grace->id], 'en' => [(string) $grace->id]],
        ];
    }

    public function test_relations_at_the_top_are_references_keyed_by_locale(): void
    {
        $ada = Author::query()->create(['name' => 'Ada']);
        $grace = Author::query()->create(['name' => 'Grace']);
        $article = Article::query()->create(['title' => 'An article', ...$this->storedAtTheTop($ada, $grace)]);

        $item = $this->getJson(self::API.'/resources/nested-articles/'.$article->id)->assertOk()->json('data');

        $adaReference = ['id' => (string) $ada->id, 'label' => 'Ada'];
        $graceReference = ['id' => (string) $grace->id, 'label' => 'Grace'];
        $this->assertSame($adaReference, $item['editor']);
        $this->assertSame(['fr' => $adaReference, 'en' => $graceReference], $item['byline']);
        $this->assertSame(['fr' => [$adaReference, $graceReference], 'en' => [$graceReference]], $item['contributors']);
    }

    public function test_an_id_at_the_top_outside_the_scope_of_its_resource_is_not_found(): void
    {
        $article = Article::query()->create(['title' => 'An article', 'editor' => '999']);

        $item = $this->getJson(self::API.'/resources/nested-articles/'.$article->id)->assertOk()->json('data');

        $this->assertSame(['id' => '999'], $item['editor']);
    }

    public function test_an_item_saved_back_unchanged_keeps_its_relations_at_the_top(): void
    {
        $ada = Author::query()->create(['name' => 'Ada']);
        $grace = Author::query()->create(['name' => 'Grace']);
        $stored = $this->storedAtTheTop($ada, $grace);
        $article = Article::query()->create(['title' => 'An article', ...$stored]);

        $item = $this->getJson(self::API.'/resources/nested-articles/'.$article->id)->assertOk()->json('data');
        $this->patchJson(self::API.'/resources/nested-articles/'.$article->id, array_intersect_key($item, array_flip(['title', 'editor', 'byline', 'contributors'])))->assertOk();

        $article->refresh();
        $this->assertSame($stored['editor'], $article->editor);
        $this->assertSame($stored['byline'], $article->byline);
        $this->assertSame($stored['contributors'], $article->contributors);
    }

    public function test_the_ids_at_the_top_of_a_page_of_items_are_found_at_once(): void
    {
        foreach (range(1, 4) as $index) {
            $ada = Author::query()->create(['name' => 'Ada '.$index]);
            $grace = Author::query()->create(['name' => 'Grace '.$index]);
            Article::query()->create(['title' => 'Article '.$index, ...$this->storedAtTheTop($ada, $grace)]);
        }

        DB::enableQueryLog();
        $items = $this->getJson(self::API.'/resources/nested-articles')->assertOk()->json('data');
        $queries = array_column(DB::getQueryLog(), 'query');

        $this->assertSame('Grace 4', $items[3]['byline']['en']['label']);
        $this->assertCount(1, array_filter($queries, fn (string $query): bool => str_starts_with($query, 'select * from "authors"')));
    }
}
