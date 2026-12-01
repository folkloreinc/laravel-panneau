<?php

namespace Panneau\Tests\Feature\Http;

use Illuminate\Auth\GenericUser;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Panneau\Agents\ToolCall;
use Panneau\Agents\Tools\FindItems;
use Panneau\Fields\Link;
use Panneau\Fields\Relation;
use Panneau\Fields\Text;
use Panneau\Lists\ResourceList;
use Panneau\Resources\Resource;
use Panneau\Support\Facade as Panneau;
use TestApp\Models\Article;
use TestApp\Models\Asset;
use TestApp\Models\Author;
use TestApp\Models\Page;
use TestApp\Models\Post;
use TestApp\Models\Tag;
use TestApp\Panneau\Resources\AuthorsResource;
use TestApp\Panneau\Resources\ImagesResource;
use TestApp\Panneau\Resources\NestedArticlesResource;
use TestApp\Panneau\Resources\PagesResource;
use TestApp\Panneau\Resources\TagsResource;

/**
 * The global search loads the values of its items as a list does: in a number of queries that
 * doesn't grow with the number of items, for the relations at the top, the links to pages, and
 * the relations and media in groups and repeaters (#343).
 */
class SearchQueriesTest extends HttpTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        Panneau::resources([PagesResource::class, ImagesResource::class, SearchedPostsResource::class, SearchedArticlesResource::class]);
        Panneau::allowWithoutPolicies();
    }

    /**
     * Posts with an author, two tags and a link to a page, and articles with relations to
     * authors and a media in groups and blocks, all found by "zebra".
     */
    private function createItems(int $count): void
    {
        $offset = Article::query()->count();
        $image = Asset::query()->create([
            'team_id' => 1,
            'type' => 'image',
            'name' => 'Portrait',
            'file' => ['disk' => 'public', 'path' => 'portraits/'.$offset.'.png', 'name' => $offset.'.png', 'mime' => 'image/png', 'size' => 1000],
        ]);
        foreach (range($offset + 1, $offset + $count) as $index) {
            $ada = Author::query()->create(['name' => 'Ada '.$index]);
            $grace = Author::query()->create(['name' => 'Grace '.$index]);
            $page = Page::query()->create(['team_id' => 1, 'title' => ['en' => 'Page '.$index, 'fr' => 'Page '.$index]]);
            $post = $this->createPost([
                'title' => 'Zebra post '.$index,
                'author_id' => $ada->id,
                'link' => ['type' => 'page', 'page' => ['id' => (string) $page->id]],
            ]);
            $post->tags()->attach([
                Tag::query()->create(['slug' => 'tag-'.$index.'-a', 'name' => 'Tag A'])->id,
                Tag::query()->create(['slug' => 'tag-'.$index.'-b', 'name' => 'Tag B'])->id,
            ]);
            Article::query()->create([
                'title' => 'Zebra article '.$index,
                'credits' => ['author' => (string) $ada->id, 'portrait' => ['id' => (string) $image->id]],
                'sections' => [
                    ['type' => 'people', 'people' => [(string) $ada->id, (string) $grace->id], 'lead' => ['fr' => ['author' => (string) $grace->id]]],
                    ['type' => 'image', 'image' => ['id' => (string) $image->id], 'credits' => [['author' => (string) $ada->id]]],
                ],
            ]);
        }
    }

    /**
     * The queries of a call.
     *
     * @param  callable(): mixed  $call
     * @return list<string>
     */
    private static function queries(callable $call): array
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $call();
        $queries = array_column(DB::getQueryLog(), 'query');
        DB::disableQueryLog();

        return $queries;
    }

    /**
     * @return list<string>
     */
    private function searchQueries(): array
    {
        return self::queries(fn () => $this->getJson(self::API.'/search?'.http_build_query([
            'q' => 'zebra',
            'resources' => 'searched-posts,searched-articles',
            'limit' => 10,
        ]))->assertOk());
    }

    /**
     * @return list<string>
     */
    private function findItemsQueries(): array
    {
        // Every resource in the global search, posts included: 5 items each, under the 20 in all
        $user = new GenericUser(['id' => 1, 'name' => 'Ada', 'email' => 'ada@example.com']);
        $request = Request::create('/');
        $request->setUserResolver(fn (): GenericUser => $user);

        return self::queries(function () use ($user, $request): void {
            $result = $this->app->make(FindItems::class)->handle(new ToolCall($user, ['q' => 'zebra', 'limit' => 5], $request));
            $this->assertFalse($result->isError(), (string) json_encode($result->problem));
        });
    }

    /**
     * @param  list<string>  $queries
     */
    private static function on(string $table, array $queries): int
    {
        return count(array_filter($queries, fn (string $query): bool => str_starts_with($query, 'select * from "'.$table.'"')));
    }

    public function test_the_global_search_has_the_references_of_its_items(): void
    {
        $this->createItems(1);

        $data = array_column($this->getJson(self::API.'/search?q=zebra&resources=searched-posts,searched-articles')->assertOk()->json('data'), 'items', 'resource');

        $post = $data['searched-posts'][0];
        $this->assertSame('Ada 1', $post['author']['label']);
        $this->assertSame([['id' => 'tag-1-a', 'label' => 'Tag A'], ['id' => 'tag-1-b', 'label' => 'Tag B']], $post['tags']);
        $this->assertSame('Page 1', $post['link']['page']['label']);
        $article = $data['searched-articles'][0];
        $this->assertSame('Ada 1', $article['credits']['author']['label']);
        $this->assertSame('Grace 1', $article['sections'][0]['lead']['fr']['author']['label']);
        $this->assertSame('Portrait', $article['sections'][1]['image']['label']);
    }

    public function test_the_queries_of_the_global_search_dont_grow_with_its_items(): void
    {
        $this->createItems(2);
        $few = $this->searchQueries();

        $this->createItems(8);
        $many = $this->searchQueries();

        $this->assertCount(count($few), $many, "The search of 10 items made more queries than the search of 2:\n".implode("\n", $many));
        // One query per related resource and relation, for each resource searched
        $this->assertSame(2, self::on('authors', $many), implode("\n", $many));
        $this->assertSame(1, self::on('pages', $many), implode("\n", $many));
        $this->assertSame(1, self::on('assets', $many), implode("\n", $many));
    }

    public function test_the_queries_of_find_items_without_a_resource_dont_grow_with_its_items(): void
    {
        $this->createItems(2);
        $few = $this->findItemsQueries();

        $this->createItems(8);
        $many = $this->findItemsQueries();

        $this->assertCount(count($few), $many, "The search of 5 items per resource made more queries than the search of 2:\n".implode("\n", $many));
    }
}

/**
 * Posts with relations and a link to pages, in the global search.
 */
class SearchedPostsResource extends Resource
{
    public function id(): string
    {
        return 'searched-posts';
    }

    public function model(): string
    {
        return Post::class;
    }

    public function fields(): array
    {
        return [
            Text::make('title'),
            Relation::make('author')->resource(AuthorsResource::class),
            Relation::make('tags')->resource(TagsResource::class)->multiple(),
            Link::make('link')->pages(PagesResource::class)
                ->resolvePageUrlUsing(fn (object $page, string $resource): string => 'https://example.com/'.$resource.'/'.$page->getKey()),
        ];
    }

    public function list(ResourceList $list): ResourceList
    {
        return $list->columns(['title', 'author', 'tags', 'link'])->search(['title']);
    }
}

/**
 * Articles with relations and media in groups and blocks, in the global search.
 */
class SearchedArticlesResource extends NestedArticlesResource
{
    public function id(): string
    {
        return 'searched-articles';
    }

    public function list(ResourceList $list): ResourceList
    {
        return $list->columns(['title', 'credits', 'sections'])->search(['title']);
    }
}
