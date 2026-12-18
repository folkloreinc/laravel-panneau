<?php

namespace Panneau\Tests\Feature\Http;

use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Panneau\Contracts\MediaValueReader;
use Panneau\Fields\BlockType;
use Panneau\Fields\Group;
use Panneau\Fields\Image;
use Panneau\Fields\Media;
use Panneau\Fields\Repeater;
use Panneau\Fields\Text;
use Panneau\Media\DefaultMediaValueReader;
use Panneau\Resources\Resource;
use Panneau\Support\Facade as Panneau;
use Panneau\Tests\Concerns\ValidatesProtocol;
use TestApp\Media\PlacedImage;
use TestApp\Media\PlacedImageReader;
use TestApp\Models\Article;
use TestApp\Models\Asset;
use TestApp\Panneau\Resources\ImagesResource;
use TestApp\Policies\AssetPolicy;

/**
 * The media that an item gives with their transform for this use, as a media item rather than
 * an id: `{ "id": <item>, "transform" }`, or an object of the app read by a bound
 * `MediaValueReader`. Panneau turns them into `MediaReference`s itself.
 */
class MediaValuesTest extends HttpTestCase
{
    use ValidatesProtocol;

    private const TRANSFORM = ['crop' => ['x' => 10, 'y' => 0, 'width' => 1600, 'height' => 900], 'focalPoint' => ['x' => 0.42, 'y' => 0.35]];

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        Panneau::allowWithoutPolicies();
        config(['panneau.locales' => ['fr', 'en']]);
    }

    /**
     * A resource whose `toItem()` and `resolveUsing()` give the media of the stored values as
     * the app reads them: each stored `{ "id", "transform" }` through `$read`.
     *
     * @param  Closure(array<string, mixed>): mixed  $read
     */
    private function resource(Closure $read): Resource
    {
        return new class($read) extends Resource
        {
            public function __construct(private readonly Closure $read) {}

            public function id(): string
            {
                return 'features';
            }

            public function model(): string
            {
                return Article::class;
            }

            public function fields(): array
            {
                return [
                    Text::make('title'),
                    Image::make('cover')->resource(ImagesResource::class)->resolveUsing(
                        fn (object $article): mixed => is_array(data_get($article, 'cover')) ? ($this->read)(data_get($article, 'cover')) : null,
                    ),
                    Image::make('attachment')->resource(ImagesResource::class)->transforms(false)->resolveUsing(
                        fn (object $article): mixed => is_string(data_get($article, 'attachment'))
                            ? ($this->read)(['id' => data_get($article, 'attachment'), 'transform' => ['rotate' => 90]])
                            : null,
                    ),
                    Media::make('gallery')->resource(ImagesResource::class)->multiple(),
                    Repeater::make('blocks')->types([
                        BlockType::make('image', 'Image', [Image::make('image')->resource(ImagesResource::class)]),
                    ]),
                    Group::make('video')->localized()->fields([
                        Image::make('media')->resource(ImagesResource::class),
                        Text::make('embed'),
                    ]),
                ];
            }

            public function toItem(object $item, ?array $names = null): array
            {
                $values = parent::toItem($item, $names);
                $read = fn (mixed $entry): mixed => is_array($entry) ? ($this->read)($entry) : $entry;
                if (array_key_exists('gallery', $values)) {
                    $values['gallery'] = array_map($read, data_get($item, 'gallery') ?? []);
                }
                if (array_key_exists('blocks', $values)) {
                    $values['blocks'] = array_map(fn (array $block): array => ['image' => $read($block['image'] ?? null)] + $block, data_get($item, 'blocks') ?? []);
                }
                if (array_key_exists('video', $values)) {
                    $values['video'] = array_map(
                        fn (?array $locale): ?array => $locale !== null ? ['media' => $read($locale['media'] ?? null)] + $locale : null,
                        data_get($item, 'video') ?? [],
                    );
                }

                return $values;
            }
        };
    }

    private function asset(string $name): Asset
    {
        $path = 'assets/'.uniqid();
        Storage::disk('public')->put($path, 'contents');

        return Asset::query()->create([
            'team_id' => 1,
            'type' => 'image',
            'name' => $name,
            'file' => ['disk' => 'public', 'path' => $path, 'name' => $name.'.png', 'mime' => 'image/png', 'size' => 1000],
        ]);
    }

    /**
     * An article whose media all have a transform.
     */
    private function article(Asset $first, Asset $second): Article
    {
        return Article::query()->create([
            'title' => 'A feature',
            'cover' => ['id' => (string) $first->id, 'transform' => self::TRANSFORM],
            'attachment' => (string) $second->id,
            'gallery' => [['id' => (string) $first->id], ['id' => (string) $second->id, 'transform' => ['rotate' => 180]]],
            'blocks' => [['type' => 'image', 'image' => ['id' => (string) $second->id, 'transform' => ['flipY' => true]]]],
            'video' => ['fr' => ['media' => ['id' => (string) $first->id, 'transform' => ['flipX' => true]], 'embed' => null], 'en' => null],
        ]);
    }

    /**
     * `{ "id": <media item>, "transform" }`, as a cast that resolves the media of a stored
     * reference gives it.
     *
     * @return Closure(array<string, mixed>): mixed
     */
    private static function items(): Closure
    {
        return fn (array $entry): array => ['id' => Asset::query()->findOrFail($entry['id'])] + $entry;
    }

    public function test_a_media_item_with_a_transform_becomes_a_reference_with_its_transform(): void
    {
        $first = $this->asset('First');
        $second = $this->asset('Second');
        Panneau::resources([ImagesResource::class, $this->resource(self::items())]);
        $article = $this->article($first, $second);

        $response = $this->getJson(self::API.'/resources/features/'.$article->id)->assertOk();

        // From resolveUsing(): a reference with its transform (a rotation of 0 normalized away)
        $response->assertJsonPath('data.cover.id', (string) $first->id)
            ->assertJsonPath('data.cover.resource', 'images')
            ->assertJsonPath('data.cover.label', 'First')
            ->assertJsonPath('data.cover.transform', self::TRANSFORM);
        // transforms(false): the reference without its transform
        $response->assertJsonPath('data.attachment.id', (string) $second->id)->assertJsonPath('data.attachment.label', 'Second');
        $this->assertArrayNotHasKey('transform', $response->json('data.attachment'));
        // From toItem(), in a multiple field, a repeater and a localized group
        $response->assertJsonPath('data.gallery.0.label', 'First')
            ->assertJsonPath('data.gallery.1.label', 'Second')
            ->assertJsonPath('data.gallery.1.transform', ['rotate' => 180])
            ->assertJsonPath('data.blocks.0.image.label', 'Second')
            ->assertJsonPath('data.blocks.0.image.transform', ['flipY' => true])
            ->assertJsonPath('data.video.fr.media.label', 'First')
            ->assertJsonPath('data.video.fr.media.transform', ['flipX' => true])
            ->assertJsonPath('data.video.en', null);
        $this->assertArrayNotHasKey('transform', $response->json('data.gallery.0'));
        foreach (['data.cover', 'data.attachment', 'data.gallery.0', 'data.gallery.1', 'data.blocks.0.image', 'data.video.fr.media'] as $path) {
            $this->assertMatchesComponent($response->json($path), 'MediaReference');
        }
    }

    public function test_a_media_item_alone_is_referenced_as_before(): void
    {
        $first = $this->asset('First');
        $second = $this->asset('Second');
        Panneau::resources([ImagesResource::class, $this->resource(fn (array $entry): Asset => Asset::query()->findOrFail($entry['id']))]);
        $article = $this->article($first, $second);

        $response = $this->getJson(self::API.'/resources/features/'.$article->id)->assertOk();

        $response->assertJsonPath('data.cover', [
            'id' => (string) $first->id,
            'resource' => 'images',
            'label' => 'First',
            'media' => $response->json('data.cover.media'),
        ]);
        $response->assertJsonPath('data.gallery.1.label', 'Second')->assertJsonPath('data.video.fr.media.label', 'First');
        $this->assertArrayNotHasKey('transform', $response->json('data.gallery.1'));
        $this->assertArrayNotHasKey('transform', $response->json('data.blocks.0.image'));
    }

    public function test_transforms_are_dropped_without_transforms_by_default(): void
    {
        config(['panneau.media.transforms' => false]);
        $first = $this->asset('First');
        $second = $this->asset('Second');
        Panneau::resources([ImagesResource::class, $this->resource(self::items())]);
        $article = $this->article($first, $second);

        $response = $this->getJson(self::API.'/resources/features/'.$article->id)->assertOk();

        foreach (['data.cover', 'data.attachment', 'data.gallery.1', 'data.blocks.0.image', 'data.video.fr.media'] as $path) {
            $this->assertNotNull($response->json($path.'.media'), $path);
            $this->assertArrayNotHasKey('transform', $response->json($path), $path);
        }
        $response->assertJsonPath('data.cover.label', 'First');
    }

    public function test_a_media_that_is_gone_is_null(): void
    {
        $first = $this->asset('First');
        $second = $this->asset('Second');
        Panneau::resources([ImagesResource::class, $this->resource(fn (array $entry): array => ['id' => null] + $entry)]);
        $article = $this->article($first, $second);

        $this->getJson(self::API.'/resources/features/'.$article->id)->assertOk()
            ->assertJsonPath('data.cover', null)
            ->assertJsonPath('data.gallery', [])
            ->assertJsonPath('data.blocks.0.image', null);
    }

    public function test_a_bound_reader_reads_the_objects_of_the_app(): void
    {
        $this->app->extend(MediaValueReader::class, fn (MediaValueReader $reader): MediaValueReader => new PlacedImageReader($reader));
        $first = $this->asset('First');
        $second = $this->asset('Second');
        Panneau::resources([ImagesResource::class, $this->resource(
            fn (array $entry): PlacedImage => new PlacedImage(Asset::query()->findOrFail($entry['id']), $entry['transform'] ?? null),
        )]);
        $article = $this->article($first, $second);

        $response = $this->getJson(self::API.'/resources/features/'.$article->id)->assertOk();

        $response->assertJsonPath('data.cover.label', 'First')
            ->assertJsonPath('data.cover.transform', self::TRANSFORM)
            ->assertJsonPath('data.gallery.0.label', 'First')
            ->assertJsonPath('data.gallery.1.transform', ['rotate' => 180])
            ->assertJsonPath('data.blocks.0.image.transform', ['flipY' => true])
            ->assertJsonPath('data.video.fr.media.transform', ['flipX' => true]);
        $this->assertArrayNotHasKey('transform', $response->json('data.attachment'));
        $this->assertMatchesComponent($response->json('data.cover'), 'MediaReference');
    }

    public function test_without_a_bound_reader_the_objects_of_the_app_are_not_media(): void
    {
        $this->assertInstanceOf(DefaultMediaValueReader::class, $this->app->make(MediaValueReader::class));
        $first = $this->asset('First');
        Panneau::resources([ImagesResource::class, $this->resource(
            fn (array $entry): PlacedImage => new PlacedImage(Asset::query()->findOrFail($entry['id']), $entry['transform'] ?? null),
        )]);
        $article = Article::query()->create(['title' => 'A feature', 'cover' => ['id' => (string) $first->id]]);

        // An object that isn't a media of the field's libraries, without an id: never the object
        $this->getJson(self::API.'/resources/features/'.$article->id)->assertOk()->assertJsonPath('data.cover', null);
    }

    public function test_an_item_read_this_way_is_saved_back_unchanged(): void
    {
        $first = $this->asset('First');
        $second = $this->asset('Second');
        Panneau::resources([ImagesResource::class, $this->resource(self::items())]);
        $article = $this->article($first, $second);
        $stored = $article->only(['cover', 'attachment', 'gallery', 'blocks', 'video']);

        $item = $this->getJson(self::API.'/resources/features/'.$article->id)->assertOk()->json('data');
        $this->patchJson(self::API.'/resources/features/'.$article->id, array_intersect_key($item, $stored))->assertOk();

        $this->assertSame($stored, Article::query()->findOrFail($article->id)->only(array_keys($stored)));
    }

    /**
     * Assets named "Hidden" are not for the user to view.
     */
    private function hideAssets(): void
    {
        Gate::policy(Asset::class, AssetPolicy::class);
        Gate::before(fn (?Authenticatable $user, string $ability, array $arguments): ?bool => $ability === 'view'
            && ($arguments[0] ?? null) instanceof Asset && $arguments[0]->name === 'Hidden' ? false : null);
    }

    public function test_a_stored_media_held_by_an_object_of_the_app_does_not_stop_a_save(): void
    {
        $this->app->extend(MediaValueReader::class, fn (MediaValueReader $reader): MediaValueReader => new PlacedImageReader($reader));
        $this->hideAssets();
        $hidden = $this->asset('Hidden');
        Panneau::resources([ImagesResource::class, $this->resource(
            fn (array $entry): PlacedImage => new PlacedImage(Asset::query()->findOrFail($entry['id']), $entry['transform'] ?? null),
        )]);
        $article = Article::query()->create(['title' => 'A feature', 'cover' => ['id' => (string) $hidden->id, 'transform' => self::TRANSFORM]]);
        $url = self::API.'/resources/features/'.$article->id;

        // The form sends the stored media back with the change
        $this->patchJson($url, ['title' => 'Changed', 'cover' => ['id' => (string) $hidden->id, 'transform' => self::TRANSFORM]])->assertOk();
        $this->assertSame('Changed', $article->refresh()->title);
        // Another media the user can't view is still refused
        $other = $this->asset('Hidden');
        $this->patchJson($url, ['cover' => ['id' => (string) $other->id]])
            ->assertUnprocessable()->assertJsonValidationErrors(['cover'], 'errors');
    }

    public function test_the_own_id_of_an_object_of_the_app_is_not_a_stored_media(): void
    {
        $this->app->extend(MediaValueReader::class, fn (MediaValueReader $reader): MediaValueReader => new PlacedImageReader($reader));
        $this->hideAssets();
        $visible = $this->asset('Visible');
        $hidden = $this->asset('Hidden');
        // A placement of the visible media, whose own id is the hidden media's
        Panneau::resources([ImagesResource::class, $this->resource(
            fn (array $entry): PlacedImage => new PlacedImage(Asset::query()->findOrFail($entry['id']), null, $hidden->id),
        )]);
        $article = Article::query()->create(['title' => 'A feature', 'cover' => ['id' => (string) $visible->id]]);

        $this->patchJson(self::API.'/resources/features/'.$article->id, ['cover' => ['id' => (string) $hidden->id]])
            ->assertUnprocessable()->assertJsonValidationErrors(['cover'], 'errors');
        $this->assertSame(['id' => (string) $visible->id], $article->refresh()->cover);
    }

    public function test_a_library_named_for_an_object_of_another_class_is_ignored(): void
    {
        $first = $this->asset('First');
        // Read by the default reader: an object that isn't an item of the library it names
        Panneau::resources([ImagesResource::class, $this->resource(
            fn (array $entry): array => ['id' => new PlacedImage(Asset::query()->findOrFail($entry['id'])), 'resource' => 'images'],
        )]);
        $article = Article::query()->create(['title' => 'A feature', 'cover' => ['id' => (string) $first->id]]);

        $this->getJson(self::API.'/resources/features/'.$article->id)->assertOk()->assertJsonPath('data.cover', null);
    }
}
