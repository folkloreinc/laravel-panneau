<?php

namespace Panneau\Tests\Feature\Http;

use Illuminate\Http\UploadedFile;
use Illuminate\Testing\TestResponse;
use Panneau\Fields\BlockType;
use Panneau\Fields\Country;
use Panneau\Fields\Field;
use Panneau\Fields\Group;
use Panneau\Fields\Repeater;
use Panneau\Fields\Textarea;
use Panneau\Resources\ResourceRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;
use TestApp\Models\Post;
use TestApp\Models\Tag;
use TestApp\Panneau\Resources\PostsResource;

/**
 * A list or an object emptied in a form with a file: `@panneau/data` 5.0.0-alpha.57 sends the
 * update as `multipart/form-data` (`POST` with `_method`), where an empty array or object is
 * `''`, which Laravel turns into `null`. A field that holds a list stores `[]`, as when a JSON
 * body sends `[]`; a field that doesn't keeps `null`.
 */
class MultipartEmptiedValuesTest extends HttpTestCase
{
    /**
     * Each case: the attributes of the post before, the JSON body that empties a value, the
     * multipart fields that do the same, and the field of the item to compare.
     *
     * @return iterable<string, array{array<string, mixed>, array<string, mixed>, array<string, mixed>, string}>
     */
    public static function emptiedValues(): iterable
    {
        yield 'a repeater' => [
            ['blocks' => [['type' => 'quote', 'text' => 'To be or not to be']]],
            ['blocks' => []],
            ['blocks' => ''],
            'blocks',
        ];
        yield 'a multiple field in a group' => [
            ['details' => ['countries' => ['CA', 'US'], 'keywords' => ['culture']]],
            ['details' => ['countries' => [], 'keywords' => []]],
            ['details' => ['countries' => '', 'keywords' => '']],
            'details',
        ];
    }

    /**
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $json
     * @param  array<string, mixed>  $multipart
     */
    #[DataProvider('emptiedValues')]
    public function test_an_emptied_value_in_multipart_ends_as_in_json(array $before, array $json, array $multipart, string $field): void
    {
        $byJson = $this->createPost($before);
        $this->patchJson(self::API.'/resources/posts/'.$byJson->id, $json)->assertOk();

        $byMultipart = $this->createPost($before);
        $this->patchMultipart($byMultipart, $multipart)->assertOk();

        $this->assertSame(
            $this->getJson(self::API.'/resources/posts/'.$byJson->id)->json('data.'.$field),
            $this->getJson(self::API.'/resources/posts/'.$byMultipart->id)->json('data.'.$field),
        );
        // The same stored value, not only the same answer
        $this->assertSame($byJson->fresh()?->getAttribute($field), $byMultipart->fresh()?->getAttribute($field));
    }

    public function test_an_emptied_repeater_and_multiple_fields_are_stored_as_empty_lists(): void
    {
        $post = $this->createPost([
            'blocks' => [['type' => 'quote', 'text' => 'To be or not to be']],
            'details' => ['countries' => ['CA'], 'keywords' => ['culture']],
        ]);
        $this->patchMultipart($post, ['blocks' => '', 'details' => ['countries' => '', 'keywords' => '']])->assertOk();

        $post = $post->fresh();
        $this->assertSame([], $post?->getAttribute('blocks'));
        $this->assertSame([], $post?->getAttribute('details')['countries'] ?? null);
        $this->assertSame([], $post?->getAttribute('details')['keywords'] ?? null);
    }

    public function test_a_field_that_is_not_a_list_keeps_null(): void
    {
        $before = ['details' => ['country' => 'CA', 'contact' => '+15145550199']];
        $byMultipart = $this->createPost($before);
        $this->patchMultipart($byMultipart, ['details' => ['country' => '', 'contact' => '']])->assertOk();
        $byJson = $this->createPost($before);
        $this->patchJson(self::API.'/resources/posts/'.$byJson->id, ['details' => ['country' => null, 'contact' => null]])->assertOk();

        $this->assertSame(['contact' => null, 'country' => null], $byMultipart->fresh()?->getAttribute('details'));
        $this->assertSame($byJson->fresh()?->getAttribute('details'), $byMultipart->fresh()?->getAttribute('details'));
    }

    public function test_a_required_list_emptied_is_refused_in_both_encodings(): void
    {
        $this->app->make(ResourceRegistry::class)->register([RequiredListsResource::class]);
        $post = $this->createPost([
            'blocks' => [['type' => 'quote', 'text' => 'To be or not to be']],
            'details' => ['countries' => ['CA']],
        ]);

        $this->patchJson(self::API.'/resources/required-lists/'.$post->id, ['blocks' => [], 'details' => ['countries' => []]])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['blocks', 'details.countries'], 'errors');
        $this->patchMultipart($post, ['blocks' => '', 'details' => ['countries' => '']], 'required-lists')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['blocks', 'details.countries'], 'errors');
        $this->assertSame([['type' => 'quote', 'text' => 'To be or not to be']], $post->fresh()?->getAttribute('blocks'));
    }

    /**
     * A localized object emptied (`{}`) differs by encoding, and this documents it as it is: a
     * JSON body keeps the locales the item has, while multipart can't tell `{}` from `null` and
     * erases them. Which one is right is a question of the protocol, open in panneau-js, not of
     * this package: this test says what each encoding does today, so a change is deliberate.
     */
    public function test_a_localized_object_emptied_differs_by_encoding(): void
    {
        $before = ['subtitle' => ['fr' => 'Bonjour', 'en' => 'Hello']];

        $byJson = $this->createPost($before);
        $this->patchJson(self::API.'/resources/posts/'.$byJson->id, ['subtitle' => []])->assertOk();
        $this->assertSame(['fr' => 'Bonjour', 'en' => 'Hello'], $byJson->fresh()?->getAttribute('subtitle'));

        $byMultipart = $this->createPost($before);
        $this->patchMultipart($byMultipart, ['subtitle' => ''])->assertOk();
        $this->assertNull($byMultipart->fresh()?->getAttribute('subtitle'));
    }

    public function test_an_emptied_multiple_relation_in_multipart_detaches_its_items(): void
    {
        $tags = [Tag::query()->create(['name' => 'Culture', 'slug' => 'culture']), Tag::query()->create(['name' => 'Food', 'slug' => 'food'])];

        $byJson = $this->createPost();
        $byJson->tags()->sync(array_map(fn (Tag $tag): int => $tag->id, $tags));
        $this->patchJson(self::API.'/resources/posts/'.$byJson->id, ['tags' => []])->assertOk();

        $byMultipart = $this->createPost();
        $byMultipart->tags()->sync(array_map(fn (Tag $tag): int => $tag->id, $tags));
        $this->patchMultipart($byMultipart, ['tags' => ''])->assertOk();

        $this->assertCount(0, $byJson->tags()->get());
        $this->assertCount(0, $byMultipart->tags()->get());
        $this->assertSame(
            $this->getJson(self::API.'/resources/posts/'.$byJson->id)->json('data.tags'),
            $this->getJson(self::API.'/resources/posts/'.$byMultipart->id)->json('data.tags'),
        );
    }

    /**
     * An update as `@panneau/data` sends it with a file: `POST` with `_method`, in
     * `multipart/form-data`. The file is of no field of posts, which only makes it multipart.
     *
     * @param  array<string, mixed>  $fields
     * @return TestResponse<Response>
     */
    private function patchMultipart(Post $post, array $fields, string $resource = 'posts'): TestResponse
    {
        return $this->call(
            'POST',
            self::API.'/resources/'.$resource.'/'.$post->id,
            [...$fields, '_method' => 'PATCH'],
            [],
            ['attachment' => UploadedFile::fake()->createWithContent('notes.txt', 'Some notes')],
            ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'multipart/form-data; boundary=x'],
        );
    }
}

/**
 * Posts whose blocks and countries are required.
 */
final class RequiredListsResource extends PostsResource
{
    public function id(): string
    {
        return 'required-lists';
    }

    public function fields(): array
    {
        return [
            Repeater::make('blocks')->types([BlockType::make('quote', 'Quote', [Textarea::make('text')->required()])])->required(),
            Group::make('details')->fields([Country::make('countries')->multiple()->required()]),
        ];
    }
}
