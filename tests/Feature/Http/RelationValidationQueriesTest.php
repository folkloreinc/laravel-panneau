<?php

namespace Panneau\Tests\Feature\Http;

use Illuminate\Support\Facades\DB;
use Panneau\Fields\BlockType;
use Panneau\Fields\Relation;
use Panneau\Fields\Repeater;
use Panneau\Fields\Text;
use Panneau\Resources\Resource;
use Panneau\Support\Facade as Panneau;
use TestApp\Models\Article;
use TestApp\Models\Author;
use TestApp\Models\Page;
use TestApp\Panneau\Resources\AuthorsResource;
use TestApp\Panneau\Resources\PagesResource;

/**
 * Validating relations finds their ids at once: one query per related resource, whatever the
 * number of relations and blocks (#346).
 */
class RelationValidationQueriesTest extends HttpTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Panneau::resources([PagesResource::class, BlocksArticlesResource::class]);
        Panneau::allowWithoutPolicies();
    }

    /**
     * Blocks, each with relations to authors: one, a list, and one in each locale.
     *
     * @return list<array<string, mixed>>
     */
    private function blocks(int $count): array
    {
        $blocks = [];
        foreach (range(1, $count) as $index) {
            $ada = (string) Author::query()->create(['name' => 'Ada '.$index])->id;
            $grace = (string) Author::query()->create(['name' => 'Grace '.$index])->id;
            $blocks[] = [
                'type' => 'credit',
                'author' => $ada,
                'authors' => [$ada, $grace],
                'byline' => ['fr' => $ada, 'en' => $grace],
            ];
        }

        return $blocks;
    }

    /**
     * The queries on authors of a `PATCH` of the blocks of an article.
     *
     * @param  list<array<string, mixed>>  $blocks
     * @return list<string>
     */
    private function authorQueries(Article $article, array $blocks): array
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->patchJson(self::API.'/resources/blocks-articles/'.$article->id, ['sections' => $blocks])->assertOk();
        $queries = array_column(DB::getQueryLog(), 'query');
        DB::disableQueryLog();

        return array_values(array_filter($queries, fn (string $query): bool => str_starts_with($query, 'select * from "authors"')));
    }

    public function test_validating_many_relations_to_a_resource_makes_one_query_on_it(): void
    {
        $article = Article::query()->create(['title' => 'An article']);

        $queries = $this->authorQueries($article, $this->blocks(25));

        $this->assertCount(1, $queries, implode("\n", $queries));
        $this->assertCount(25, $article->refresh()->sections);
    }

    public function test_an_id_that_isnt_in_its_resource_is_refused(): void
    {
        $article = Article::query()->create(['title' => 'An article']);
        $blocks = $this->blocks(2);
        $blocks[1]['authors'][] = '999';
        $blocks[1]['byline']['en'] = '998';

        $this->patchJson(self::API.'/resources/blocks-articles/'.$article->id, ['sections' => $blocks])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['sections.1.authors.2', 'sections.1.byline.en'], 'errors');
        $this->assertNull($article->refresh()->sections);
    }

    public function test_an_id_outside_the_scope_of_its_resource_is_refused(): void
    {
        $article = Article::query()->create(['title' => 'An article']);
        $mine = Page::query()->create(['team_id' => 1, 'title' => ['en' => 'Mine', 'fr' => 'Mine']]);
        $other = Page::query()->create(['team_id' => 2, 'title' => ['en' => 'Other', 'fr' => 'Other']]);

        $this->patchJson(self::API.'/resources/blocks-articles/'.$article->id, ['sections' => [
            ['type' => 'page', 'page' => (string) $mine->id],
            ['type' => 'page', 'page' => (string) $other->id],
        ]])->assertUnprocessable()->assertJsonValidationErrors(['sections.1.page'], 'errors');

        $this->patchJson(self::API.'/resources/blocks-articles/'.$article->id, ['sections' => [
            ['type' => 'page', 'page' => (string) $mine->id],
        ]])->assertOk();
    }
}

/**
 * Articles with blocks of relations.
 */
class BlocksArticlesResource extends Resource
{
    public function id(): string
    {
        return 'blocks-articles';
    }

    public function model(): string
    {
        return Article::class;
    }

    public function fields(): array
    {
        return [
            Text::make('title'),
            Repeater::make('sections')->types([
                BlockType::make('credit', 'Credit', [
                    Relation::make('author')->resource(AuthorsResource::class),
                    Relation::make('authors')->resource(AuthorsResource::class)->multiple(),
                    Relation::make('byline')->resource(AuthorsResource::class)->localized(),
                ]),
                BlockType::make('page', 'Page', [
                    Relation::make('page')->resource(PagesResource::class),
                ]),
            ]),
        ];
    }
}
