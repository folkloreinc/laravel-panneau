<?php

namespace Panneau\Tests\Feature\Http;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Panneau\Fields\BlockType;
use Panneau\Fields\Relation;
use Panneau\Fields\Repeater;
use Panneau\Fields\Text;
use Panneau\Resources\Resource;
use Panneau\Support\Facade as Panneau;
use TestApp\Models\Article;
use TestApp\Models\Author;
use TestApp\Panneau\Resources\AuthorsResource;

/**
 * Blocks and locales from the request to the response (decision 0034, #341): a localized list
 * of blocks (`blocks.fr.0.caption`), a localized field in a block (`blocks.0.caption.fr`), and
 * both (`blocks.fr.0.caption.en`). The path of a value is the same in the errors of a save, in
 * what is stored and in what is read.
 */
class LocalizedBlocksEndToEndTest extends HttpTestCase
{
    private const LOCALIZED = self::API.'/resources/localized-blocks';

    protected function setUp(): void
    {
        parent::setUp();

        Panneau::resources([LocalizedBlocksResource::class, LocalizedCaptionsResource::class, LocalizedBlocksAndCaptionsResource::class]);
        Panneau::allowWithoutPolicies();
        Gate::policy(Author::class, VisibleAuthorPolicy::class);
    }

    /**
     * @param  array<string, mixed>  $block
     * @return array<string, mixed>
     */
    private static function quote(array $block): array
    {
        return ['type' => 'quote', ...$block];
    }

    public function test_the_required_locale_of_a_list_of_blocks_is_required(): void
    {
        $response = $this->postJson(self::LOCALIZED, ['title' => 'An article', 'blocks' => ['en' => []]])->assertStatus(422);
        $this->assertSame(['blocks.fr'], array_keys($response->json('errors')));

        $this->postJson(self::LOCALIZED, ['title' => 'An article', 'blocks' => ['fr' => [self::quote(['caption' => 'Bonjour'])], 'en' => []]])
            ->assertCreated();
    }

    public function test_a_missing_value_in_a_block_fails_at_its_path_and_nowhere_else(): void
    {
        $response = $this->postJson(self::LOCALIZED, ['title' => 'An article', 'blocks' => ['fr' => [self::quote([])], 'en' => []]])
            ->assertStatus(422);

        $this->assertSame(['blocks.fr.0.caption'], array_keys($response->json('errors')));
    }

    public function test_a_related_item_the_user_cannot_view_fails_at_its_path(): void
    {
        $hidden = Author::query()->create(['name' => 'Hidden']);

        $response = $this->postJson(self::LOCALIZED, ['title' => 'An article', 'blocks' => [
            'fr' => [self::quote(['caption' => 'Bonjour', 'author' => (string) $hidden->id])],
            'en' => [],
        ]])->assertStatus(422);

        $this->assertSame(['blocks.fr.0.author'], array_keys($response->json('errors')));
    }

    public function test_blocks_are_saved_and_read_with_references_and_only_declared_values(): void
    {
        $ada = Author::query()->create(['name' => 'Ada']);

        $id = $this->postJson(self::LOCALIZED, ['title' => 'An article', 'blocks' => [
            'fr' => [self::quote(['caption' => 'Bonjour', 'author' => (string) $ada->id, 'undeclared' => 1])],
            'en' => [],
        ]])->assertCreated()->json('data.id');

        $this->assertSame(
            ['fr' => [['type' => 'quote', 'author' => (string) $ada->id, 'caption' => 'Bonjour']], 'en' => []],
            Article::query()->findOrFail($id)->blocks,
        );
        $this->getJson(self::LOCALIZED.'/'.$id)->assertOk()->assertJsonPath('data.blocks', [
            'fr' => [['type' => 'quote', 'author' => ['id' => (string) $ada->id, 'label' => 'Ada'], 'caption' => 'Bonjour']],
            'en' => [],
        ]);
    }

    public function test_the_authors_of_a_page_of_items_are_found_at_once(): void
    {
        foreach (range(1, 3) as $index) {
            $author = Author::query()->create(['name' => 'Author '.$index]);
            Article::query()->create(['title' => 'Article '.$index, 'blocks' => [
                'fr' => [self::quote(['caption' => 'Bonjour', 'author' => (string) $author->id])],
                'en' => [self::quote(['caption' => 'Hello', 'author' => (string) $author->id])],
            ]]);
        }

        DB::enableQueryLog();
        $items = $this->getJson(self::LOCALIZED)->assertOk()->json('data');
        $queries = array_column(DB::getQueryLog(), 'query');
        DB::disableQueryLog();

        $this->assertCount(3, $items);
        $this->assertSame('Author 3', $items[2]['blocks']['en'][0]['author']['label']);
        $this->assertCount(1, array_filter($queries, fn (string $query): bool => str_starts_with($query, 'select * from "authors"')));
    }

    public function test_blocks_are_saved_in_the_order_they_are_sent_with_their_references(): void
    {
        $ada = Author::query()->create(['name' => 'Ada']);
        $grace = Author::query()->create(['name' => 'Grace']);
        $article = Article::query()->create(['title' => 'An article', 'blocks' => [
            'fr' => [
                self::quote(['author' => (string) $ada->id, 'caption' => 'Un']),
                self::quote(['author' => (string) $grace->id, 'caption' => 'Deux']),
            ],
            'en' => [],
        ]]);
        $read = $this->getJson(self::LOCALIZED.'/'.$article->id)->assertOk()->json('data.blocks');

        // As a form sends them back: references, in the new order
        $this->patchJson(self::LOCALIZED.'/'.$article->id, ['blocks' => ['fr' => array_reverse($read['fr']), 'en' => $read['en']]])
            ->assertOk()
            ->assertJsonPath('data.blocks.fr.0.author', ['id' => (string) $grace->id, 'label' => 'Grace'])
            ->assertJsonPath('data.blocks.fr.1.author', ['id' => (string) $ada->id, 'label' => 'Ada']);

        $this->assertSame([
            ['type' => 'quote', 'author' => (string) $grace->id, 'caption' => 'Deux'],
            ['type' => 'quote', 'author' => (string) $ada->id, 'caption' => 'Un'],
        ], $article->refresh()->blocks['fr']);
    }

    public function test_a_localized_field_in_a_block_has_its_locale_below_the_index(): void
    {
        $api = self::API.'/resources/localized-captions';

        $response = $this->postJson($api, ['title' => 'An article', 'blocks' => [self::quote(['caption' => ['en' => 'Hello']])]])
            ->assertStatus(422);
        $this->assertSame(['blocks.0.caption.fr'], array_keys($response->json('errors')));

        $id = $this->postJson($api, ['title' => 'An article', 'blocks' => [self::quote(['caption' => ['fr' => 'Bonjour', 'en' => null]])]])
            ->assertCreated()->json('data.id');
        $this->getJson($api.'/'.$id)->assertOk()->assertJsonPath('data.blocks.0.caption.fr', 'Bonjour');
    }

    public function test_a_localized_field_in_a_localized_list_of_blocks_has_both_locales(): void
    {
        $api = self::API.'/resources/localized-blocks-and-captions';

        $response = $this->postJson($api, ['title' => 'An article', 'blocks' => [
            'fr' => [self::quote(['caption' => ['fr' => 'Bonjour']])],
            'en' => [],
        ]])->assertStatus(422);
        $this->assertSame(['blocks.fr.0.caption.en'], array_keys($response->json('errors')));

        $id = $this->postJson($api, ['title' => 'An article', 'blocks' => [
            'fr' => [self::quote(['caption' => ['fr' => 'Bonjour', 'en' => 'Hello']])],
            'en' => [],
        ]])->assertCreated()->json('data.id');

        $this->assertSame('Hello', data_get(Article::query()->findOrFail($id)->blocks, 'fr.0.caption.en'));
        $this->getJson($api.'/'.$id)->assertOk()->assertJsonPath('data.blocks.fr.0.caption.en', 'Hello');
    }
}

/**
 * A localized list of blocks: a list per locale, required in French.
 */
class LocalizedBlocksResource extends Resource
{
    public function model(): string
    {
        return Article::class;
    }

    public function fields(): array
    {
        return [
            Text::make('title')->required(),
            Repeater::make('blocks')->localized()->requiredLocales(['fr'])->types([
                BlockType::make('quote', 'Quote', [
                    Relation::make('author')->resource(AuthorsResource::class),
                    Text::make('caption')->required(),
                ]),
            ]),
        ];
    }
}

/**
 * A list of blocks that isn't localized, with a localized field in its block.
 */
class LocalizedCaptionsResource extends Resource
{
    public function model(): string
    {
        return Article::class;
    }

    public function fields(): array
    {
        return [
            Text::make('title')->required(),
            Repeater::make('blocks')->types([
                BlockType::make('quote', 'Quote', [Text::make('caption')->localized()->requiredLocales(['fr'])]),
            ]),
        ];
    }
}

/**
 * Both: a localized list of blocks, with a localized field in its block.
 */
class LocalizedBlocksAndCaptionsResource extends Resource
{
    public function model(): string
    {
        return Article::class;
    }

    public function fields(): array
    {
        return [
            Text::make('title')->required(),
            Repeater::make('blocks')->localized()->types([
                BlockType::make('quote', 'Quote', [Text::make('caption')->localized()->requiredLocales(['fr', 'en'])]),
            ]),
        ];
    }
}

/**
 * Authors that the user may view, but the one named "Hidden".
 */
class VisibleAuthorPolicy
{
    public function viewAny(Authenticatable $user): bool
    {
        return true;
    }

    public function view(Authenticatable $user, Author $author): bool
    {
        return $author->name !== 'Hidden';
    }
}
