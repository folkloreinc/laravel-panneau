<?php

namespace Panneau\Tests\Feature\Http;

use Closure;
use Illuminate\Auth\GenericUser;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Routing\RouteCollection;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;
use LogicException;
use Panneau\Actions\LinkAction;
use Panneau\Context\ContextParam;
use Panneau\Dashboard\Widget;
use Panneau\Dashboard\WidgetRequest;
use Panneau\Exceptions\SourceUnavailableException;
use Panneau\Http\Problem;
use Panneau\Navigation\Page;
use Panneau\Resources\Open;
use Panneau\Resources\ResourceRegistry;
use Panneau\Resources\ResourceShow;
use Panneau\Support\Facade as Panneau;
use PHPUnit\Framework\Attributes\DataProvider;
use TestApp\Models\Entry;
use TestApp\Models\Post;
use TestApp\Panneau\Resources\EntriesResource;
use TestApp\Panneau\Resources\PostsResource;
use TestApp\Policies\PostPolicy;
use TestApp\Repositories\HeaderPostsRepository;
use TypeError;

/**
 * The page of an item (panneau-js decision 0123): `"open": "show"` and `show` in the definition,
 * `GET /resources/{resource}/{id}/widgets/{widget}` and `GET /resources/{resource}/{id}/header`.
 */
class ResourceShowTest extends HttpTestCase
{
    /**
     * The calls of the data of the `views` widget.
     */
    public static int $calls = 0;

    protected function setUp(): void
    {
        parent::setUp();

        self::$calls = 0;
        HeaderPostsRepository::reset();
        $this->app->make(ResourceRegistry::class)->register([ShownPosts::class, PlainShownPosts::class, LightPosts::class, StatsPagePosts::class, PanelPosts::class]);
        // Given the item on its page, nothing while the definition is built
        Gate::define('stats.item', fn (Authenticatable $user, ?Post $post = null): bool => $post?->title !== 'Gated');
    }

    protected function tearDown(): void
    {
        HeaderPostsRepository::reset();

        parent::tearDown();
    }

    private const PERIOD_7D = 'period[option]=7d&period[from]=2026-11-28&period[to]=2026-12-04';

    private const PERIOD_30D = 'period[option]=30d&period[from]=2026-11-05&period[to]=2026-12-04';

    /**
     * @return array<string, mixed>
     */
    private function definitionOf(string $resource): array
    {
        $resources = $this->getJson(self::API.'/definition')->assertOk()->json('resources');
        foreach ($resources as $definition) {
            if ($definition['id'] === $resource) {
                return $definition;
            }
        }
        $this->fail(sprintf('No resource "%s" in the definition.', $resource));
    }

    public function test_the_definition_writes_open_show_and_the_page_of_the_items(): void
    {
        $definition = $this->definitionOf('shown-posts');

        $this->assertSame('show', $definition['open']);
        $this->assertSame(['views', 'refused', 'gated', 'down', 'undated', 'on-posts', 'mine'], array_column($definition['show']['widgets'], 'id'));
        $this->assertSame(['options' => ['7d', '30d'], 'default' => '30d'], $definition['show']['period']);
        $this->assertFalse($definition['show']['fields']);
        $this->assertSame(['period' => false], $definition['show']['widgets'][4]['settings']);
    }

    public function test_the_widgets_of_the_page_are_those_of_the_user(): void
    {
        $this->actingAs(new GenericUser(['id' => 2, 'name' => 'Grace']));

        $this->assertNotContains('mine', array_column($this->definitionOf('shown-posts')['show']['widgets'], 'id'));
        $post = $this->createPost();
        $this->getJson(self::API.'/resources/shown-posts/'.$post->id.'/widgets/mine')->assertNotFound();
    }

    public function test_the_page_without_show_is_the_read_only_page_of_the_fields(): void
    {
        $definition = $this->definitionOf('plain-shown-posts');

        $this->assertSame('show', $definition['open']);
        $this->assertArrayNotHasKey('show', $definition);
    }

    public function test_the_other_ways_of_opening_items_are_as_they_were(): void
    {
        $posts = $this->definitionOf('posts');
        $this->assertSame('edit', $posts['open']);
        $this->assertArrayNotHasKey('show', $posts);

        $this->assertSame('panel', $this->definitionOf('panel-posts')['open']);
        $this->assertArrayNotHasKey('show', $this->definitionOf('panel-posts'));
    }

    public function test_a_page_with_params_still_opens_the_items(): void
    {
        Panneau::pages([Page::dashboard('post-stats')->params(['post'])->widgets([])]);

        $definition = $this->definitionOf('stats-page-posts');
        $this->assertSame('page:post-stats', $definition['open']);
        $this->assertArrayNotHasKey('show', $definition);
    }

    public function test_a_widget_gets_the_item_and_the_period_of_the_page(): void
    {
        $post = $this->createPost(['title' => 'Spring']);

        $this->getJson(self::API.'/resources/shown-posts/'.$post->id.'/widgets/views?'.self::PERIOD_7D)
            ->assertOk()
            ->assertExactJson(['value' => 6, 'help' => $post->id.' for 7d']);
        // Without the period, or for a widget that doesn't follow it: none
        $this->getJson(self::API.'/resources/shown-posts/'.$post->id.'/widgets/views')
            ->assertOk()
            ->assertExactJson(['value' => 6, 'help' => (string) $post->id]);
        $this->getJson(self::API.'/resources/shown-posts/'.$post->id.'/widgets/undated?'.self::PERIOD_7D)
            ->assertOk()
            ->assertExactJson(['value' => 0]);
    }

    public function test_the_data_of_a_widget_is_cached_by_item_and_period(): void
    {
        $spring = $this->createPost(['title' => 'Spring']);
        $autumn = $this->createPost(['title' => 'Autumn']);

        $this->getJson(self::API.'/resources/shown-posts/'.$spring->id.'/widgets/views?'.self::PERIOD_7D)->assertJsonPath('help', $spring->id.' for 7d');
        $this->getJson(self::API.'/resources/shown-posts/'.$spring->id.'/widgets/views?'.self::PERIOD_7D)->assertJsonPath('help', $spring->id.' for 7d');
        $this->assertSame(1, self::$calls);
        $this->getJson(self::API.'/resources/shown-posts/'.$spring->id.'/widgets/views?'.self::PERIOD_30D)->assertJsonPath('help', $spring->id.' for 30d');
        $this->assertSame(2, self::$calls);
        $this->getJson(self::API.'/resources/shown-posts/'.$autumn->id.'/widgets/views?'.self::PERIOD_7D)->assertJsonPath('help', $autumn->id.' for 7d');
        $this->assertSame(3, self::$calls);
    }

    public function test_an_item_that_does_not_exist_or_is_out_of_the_scope_is_a_404(): void
    {
        $other = $this->createPost(['team_id' => 2]);

        foreach (['999', (string) $other->id] as $id) {
            $this->getJson(self::API.'/resources/shown-posts/'.$id.'/widgets/views')
                ->assertNotFound()
                ->assertHeader('Content-Type', Problem::CONTENT_TYPE);
            $this->getJson(self::API.'/resources/shown-posts/'.$id.'/header')->assertNotFound();
        }
        $this->assertSame(0, self::$calls);
    }

    public function test_a_widget_that_is_not_on_the_page_or_reads_resources_is_a_404(): void
    {
        $post = $this->createPost();

        $this->getJson(self::API.'/resources/shown-posts/'.$post->id.'/widgets/nope')->assertNotFound();
        $this->getJson(self::API.'/resources/shown-posts/'.$post->id.'/widgets/on-posts')->assertNotFound();
        // Nor on a resource whose items don't open their page, nor on an unknown resource
        $this->getJson(self::API.'/resources/posts/'.$post->id.'/widgets/views')->assertNotFound();
        $this->getJson(self::API.'/resources/nope/'.$post->id.'/widgets/views')->assertNotFound();
    }

    public function test_a_widget_can_be_refused_for_one_item(): void
    {
        $post = $this->createPost(['title' => 'Spring']);
        $hidden = $this->createPost(['title' => 'Hidden']);
        $gated = $this->createPost(['title' => 'Gated']);

        $this->getJson(self::API.'/resources/shown-posts/'.$post->id.'/widgets/refused')->assertOk()->assertExactJson(['value' => 1]);
        $this->getJson(self::API.'/resources/shown-posts/'.$hidden->id.'/widgets/refused')->assertNotFound();
        // A Gate ability gets the item
        $this->getJson(self::API.'/resources/shown-posts/'.$post->id.'/widgets/gated')->assertOk();
        $this->getJson(self::API.'/resources/shown-posts/'.$gated->id.'/widgets/gated')->assertNotFound();
    }

    public function test_an_item_the_user_can_not_view_is_a_403(): void
    {
        $post = $this->createPost();
        PostPolicy::$denied = ['view'];

        $this->getJson(self::API.'/resources/shown-posts/'.$post->id.'/widgets/views')
            ->assertForbidden()
            ->assertHeader('Content-Type', Problem::CONTENT_TYPE);
        $this->getJson(self::API.'/resources/shown-posts/'.$post->id.'/header')->assertForbidden();
        $this->assertSame(0, self::$calls);
    }

    public function test_a_user_who_can_not_view_the_resource_learns_nothing_of_its_items(): void
    {
        $post = $this->createPost();
        PostPolicy::$denied = ['viewAny', 'view'];

        foreach (['shown-posts', 'light-posts'] as $resource) {
            $existing = $this->getJson(self::API.'/resources/'.$resource.'/'.$post->id.'/widgets/views')->assertNotFound();
            $missing = $this->getJson(self::API.'/resources/'.$resource.'/999/widgets/views')->assertNotFound();
            $this->assertSame($missing->json(), $existing->json());
            $existing = $this->getJson(self::API.'/resources/'.$resource.'/'.$post->id.'/header')->assertNotFound();
            $missing = $this->getJson(self::API.'/resources/'.$resource.'/999/header')->assertNotFound();
            $this->assertSame($missing->json(), $existing->json());
        }
        $this->assertSame(0, self::$calls);
    }

    public function test_the_page_does_not_need_the_list(): void
    {
        $post = $this->createPost(['title' => 'Spring']);
        PostPolicy::$denied = ['viewAny'];

        $this->getJson(self::API.'/resources/shown-posts/'.$post->id.'/widgets/views')->assertOk();
        $this->getJson(self::API.'/resources/shown-posts/'.$post->id.'/header')->assertOk();
    }

    public function test_a_wrong_period_is_a_422(): void
    {
        $post = $this->createPost();

        $this->getJson(self::API.'/resources/shown-posts/'.$post->id.'/widgets/views?period[option]=week&period[from]=2026-11-28&period[to]=2026-12-04')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('period');
        $this->getJson(self::API.'/resources/shown-posts/'.$post->id.'/widgets/views?period[option]=7d&period[from]=2026-12-04&period[to]=2026-11-28')
            ->assertUnprocessable();
    }

    public function test_a_source_that_fails_is_a_503(): void
    {
        $post = $this->createPost();

        $response = $this->getJson(self::API.'/resources/shown-posts/'.$post->id.'/widgets/down')
            ->assertStatus(503)
            ->assertHeader('Content-Type', Problem::CONTENT_TYPE)
            ->assertJsonPath('title', 'A source of data is unavailable for now.');
        // Its message stays on the server, outside debug mode
        $this->assertStringNotContainsString('analytics', (string) $response->getContent());
    }

    public function test_a_source_that_fails_while_the_item_is_read_is_a_503(): void
    {
        $post = $this->createPost();
        HeaderPostsRepository::$unavailable = true;

        $this->getJson(self::API.'/resources/light-posts/'.$post->id.'/widgets/views')
            ->assertStatus(503)
            ->assertHeader('Content-Type', Problem::CONTENT_TYPE);
    }

    public function test_the_header_has_only_what_the_page_needs(): void
    {
        $post = $this->createPost(['title' => 'Spring', 'slug' => ['fr' => 'printemps', 'en' => 'spring'], 'body' => 'Long text']);

        $data = $this->getJson(self::API.'/resources/light-posts/'.$post->id.'/header')->assertOk()->json('data');

        $this->assertSame(['id', 'version', 'abilities', 'title', 'slug'], array_keys($data));
        $this->assertSame((string) $post->id, $data['id']);
        $this->assertSame('Spring', $data['title']);
        $this->assertSame(['fr' => 'printemps', 'en' => 'spring'], $data['slug']);
        $this->assertTrue($data['abilities']['view']);
        $this->assertTrue($data['abilities']['update']);
        // Without a light read in the repository: from its find()
        $this->assertSame(['id', 'version', 'abilities', 'title'], array_keys($this->getJson(self::API.'/resources/shown-posts/'.$post->id.'/header')->assertOk()->json('data')));
    }

    public function test_the_header_leaves_out_the_fields_the_user_can_not_see(): void
    {
        $post = $this->createPost(['title' => 'Spring', 'slug' => ['fr' => 'printemps']]);
        LightPosts::$hideSlug = true;

        try {
            $data = $this->getJson(self::API.'/resources/light-posts/'.$post->id.'/header')->assertOk()->json('data');
        } finally {
            LightPosts::$hideSlug = false;
        }
        $this->assertArrayNotHasKey('slug', $data);
    }

    public function test_the_light_read_replaces_find_with_the_same_scope_and_policy(): void
    {
        $post = $this->createPost(['title' => 'Spring']);

        $this->getJson(self::API.'/resources/light-posts/'.$post->id.'/header')->assertOk();
        $this->getJson(self::API.'/resources/light-posts/'.$post->id.'/widgets/views')->assertOk();
        $this->assertSame(0, HeaderPostsRepository::$finds);
        $this->assertSame(2, HeaderPostsRepository::$headers);
        $this->assertSame(['title', 'slug'], HeaderPostsRepository::$fields);
        $this->assertSame(['team_id' => 1], HeaderPostsRepository::$scope);

        // Out of the scope: another tenant's item, whose widgets never run
        $other = $this->createPost(['team_id' => 2]);
        $calls = self::$calls;
        $this->getJson(self::API.'/resources/light-posts/'.$other->id.'/header')->assertNotFound();
        $this->getJson(self::API.'/resources/light-posts/'.$other->id.'/widgets/views')->assertNotFound();
        $this->assertSame($calls, self::$calls);
        // Refused by the policy
        PostPolicy::$denied = ['view'];
        $this->getJson(self::API.'/resources/light-posts/'.$post->id.'/header')->assertForbidden();
        $this->getJson(self::API.'/resources/light-posts/'.$post->id.'/widgets/views')->assertForbidden();
        $this->assertSame(0, HeaderPostsRepository::$finds);
    }

    public function test_the_light_read_loads_what_a_policy_reads_even_loosely(): void
    {
        // Refused by a view() that reads `featured ?? false`, which Eloquent never reports missing
        $post = $this->createPost(['title' => 'Spring', 'featured' => true]);
        PostPolicy::$hidesFeaturedLoosely = true;

        // findWithout() leaves out the long texts only: the policy reads the real value
        $this->getJson(self::API.'/resources/light-posts/'.$post->id.'/header')->assertForbidden();
        $this->getJson(self::API.'/resources/light-posts/'.$post->id.'/widgets/views')->assertForbidden();
        $this->assertSame(0, self::$calls);
        $this->assertSame(0, HeaderPostsRepository::$finds);
    }

    public function test_a_policy_that_reads_a_column_the_light_read_left_out_does_not_let_it_through(): void
    {
        $post = $this->createPost(['title' => 'Spring', 'featured' => true]);
        PostPolicy::$hidesFeatured = true;
        HeaderPostsRepository::$without = ['body', 'featured'];

        // Read as null, the column would let the item through: the request fails instead
        $this->getJson(self::API.'/resources/light-posts/'.$post->id.'/widgets/views')->assertStatus(500);
        $this->assertSame(0, self::$calls);
        // From the whole item, the policy refuses it
        $this->getJson(self::API.'/resources/shown-posts/'.$post->id.'/widgets/views')->assertForbidden();

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('The light read of an item of "light-posts" (findHeader()) didn\'t load what a check reads');
        $this->withoutExceptionHandling()->getJson(self::API.'/resources/light-posts/'.$post->id.'/header');
    }

    public function test_the_strict_check_does_not_use_the_handler_of_the_app_and_puts_everything_back(): void
    {
        $post = $this->createPost(['title' => 'Spring', 'featured' => true]);
        PostPolicy::$hidesFeatured = true;
        HeaderPostsRepository::$without = ['body', 'featured'];
        // An app that only logs the attributes that weren't loaded, and reads them as null
        $logged = [];
        $handler = function (Model $model, string $key) use (&$logged): void {
            $logged[] = $key;
        };
        Model::handleMissingAttributeViolationUsing($handler);
        try {
            $this->getJson(self::API.'/resources/light-posts/'.$post->id.'/widgets/views')->assertStatus(500);
            try {
                $this->withoutExceptionHandling()->getJson(self::API.'/resources/light-posts/'.$post->id.'/header');
                $this->fail('The header should fail.');
            } catch (LogicException $exception) {
                $this->assertStringStartsWith('The light read of an item of "light-posts"', $exception->getMessage());
            }
            $this->assertSame(0, self::$calls);
            $this->assertSame([], $logged);

            // Both settings are put back after a check that throws, and after one that passes
            $this->assertFalse(Model::preventsAccessingMissingAttributes());
            $this->assertSame($handler, self::missingAttributeHandler());
            PostPolicy::$hidesFeatured = false;
            Model::preventAccessingMissingAttributes();
            $this->getJson(self::API.'/resources/light-posts/'.$post->id.'/header')->assertOk();
            $this->assertTrue(Model::preventsAccessingMissingAttributes());
            $this->assertSame($handler, self::missingAttributeHandler());
        } finally {
            Model::preventAccessingMissingAttributes(false);
            Model::handleMissingAttributeViolationUsing(null);
        }
    }

    public function test_the_ability_of_a_widget_is_checked_strictly_on_a_light_read(): void
    {
        // view() reads nothing left out: only the ability of the widget reads `body`
        $post = $this->createPost(['title' => 'Spring', 'body' => 'Long text']);
        $this->app->make(ResourceRegistry::class)->register([LightBodyStatsPosts::class]);

        $this->getJson(self::API.'/resources/light-body-stats/'.$post->id.'/header')->assertOk();
        // Read as null, `body` would show the widget: the request fails instead
        $this->getJson(self::API.'/resources/light-body-stats/'.$post->id.'/widgets/by-body')->assertStatus(500);
    }

    public function test_the_strict_check_is_only_for_the_time_of_the_light_read(): void
    {
        $post = $this->createPost(['title' => 'Spring']);

        $this->getJson(self::API.'/resources/light-posts/'.$post->id.'/header')->assertOk();
        $this->assertFalse(Model::preventsAccessingMissingAttributes());
        $this->assertNull(self::missingAttributeHandler());
    }

    public function test_the_light_read_leaves_out_only_columns_and_never_the_key(): void
    {
        $post = $this->createPost(['title' => 'Spring']);

        HeaderPostsRepository::$without = ['id'];
        $this->assertLightReadFails($post, 'findWithout() can\'t leave out "id" of TestApp\Models\Post: the key and the route key are always read.');
        HeaderPostsRepository::$without = ['bodie'];
        $this->assertLightReadFails($post, 'findWithout() leaves out "bodie", which isn\'t a column of the table "posts" of TestApp\Models\Post.');
    }

    private function assertLightReadFails(Post $post, string $message): void
    {
        try {
            $this->withoutExceptionHandling()->getJson(self::API.'/resources/light-posts/'.$post->id.'/header');
            $this->fail('The light read should fail.');
        } catch (LogicException $exception) {
            $this->assertSame($message, $exception->getMessage());
        }
    }

    /**
     * The handler of missing attributes that Eloquent has: it has no getter.
     */
    private static function missingAttributeHandler(): mixed
    {
        return Closure::bind(static fn (): mixed => Model::$missingAttributeViolationCallback, null, Model::class)();
    }

    public function test_the_header_of_a_light_read_has_no_version(): void
    {
        $post = $this->createPost(['title' => 'Spring']);

        $this->assertNull($this->getJson(self::API.'/resources/light-posts/'.$post->id.'/header')->assertOk()->json('data.version'));
        // That of the whole item, from find()
        $this->assertSame(
            $this->getJson(self::API.'/resources/shown-posts/'.$post->id)->json('data.version'),
            $this->getJson(self::API.'/resources/shown-posts/'.$post->id.'/header')->json('data.version'),
        );
    }

    public function test_a_source_that_fails_while_the_header_is_read_is_a_source_problem(): void
    {
        $post = $this->createPost();
        HeaderPostsRepository::$unavailable = true;

        // The protocol lists no 503 for the header: the exception, which RenderProblems renders as a 503
        $this->expectException(SourceUnavailableException::class);
        $this->withoutExceptionHandling()->getJson(self::API.'/resources/light-posts/'.$post->id.'/header');
    }

    public function test_the_header_of_an_item_with_a_type_says_its_type(): void
    {
        Panneau::allowWithoutPolicies();
        $this->app->make(ResourceRegistry::class)->register([EntriesResource::class]);
        $entry = Entry::query()->create(['type' => 'event', 'title' => 'Launch', 'location' => 'Montréal', 'starts_on' => '2026-01-01']);

        $data = $this->getJson(self::API.'/resources/entries/'.$entry->id.'/header')->assertOk()->json('data');

        $this->assertSame(['id', 'version', 'abilities', 'title', 'type'], array_keys($data));
        $this->assertSame('event', $data['type']);
    }

    public function test_the_data_of_a_widget_of_an_item_is_cached_per_user_and_context(): void
    {
        Panneau::context(fn (): array => [ContextParam::make('season')->options(['2025' => 'Season 2025', '2026' => 'Season 2026'])]);
        $post = $this->createPost(['title' => 'Spring']);
        $path = self::API.'/resources/shown-posts/'.$post->id.'/widgets/views';

        $this->getJson($path, ['Panneau-Context' => 'season=2025'])->assertOk();
        $this->getJson($path, ['Panneau-Context' => 'season=2025'])->assertOk();
        $this->assertSame(1, self::$calls);
        $this->getJson($path, ['Panneau-Context' => 'season=2026'])->assertOk();
        $this->assertSame(2, self::$calls);
        $this->actingAs(new GenericUser(['id' => 3, 'name' => 'Grace']));
        $this->getJson($path, ['Panneau-Context' => 'season=2025'])->assertOk();
        $this->assertSame(3, self::$calls);
    }

    /**
     * @return iterable<string, array{class-string<PostsResource>, string}>
     */
    public static function abilitiesThatNeedTheItem(): iterable
    {
        yield 'a Gate ability' => [GateNeedsItem::class, 'post'];
        yield 'a Gate ability with a class' => [GateMethodNeedsItem::class, 'post'];
        yield 'a Gate ability with an invokable class' => [GateInvokableNeedsItem::class, 'post'];
        yield 'a closure' => [ClosureNeedsItem::class, 'item'];
        yield 'a closure that names the item otherwise' => [ClosureNamesItemOtherwise::class, 'post'];
    }

    /**
     * @param  class-string<PostsResource>  $resource
     */
    #[DataProvider('abilitiesThatNeedTheItem')]
    public function test_an_ability_that_needs_the_item_fails_clearly_when_the_definition_is_built(string $resource, string $parameter): void
    {
        Gate::define('stats.strict', fn (Authenticatable $user, Post $post): bool => $post->title !== 'Gated');
        Gate::define('stats.method', StatsAbilities::class.'@check');
        Gate::define('stats.invokable', StatsAbility::class);
        // Even for a user whom Gate::before() lets through everything, as a superadmin tests it
        Gate::before(fn (): bool => true);
        $this->app->make(ResourceRegistry::class)->register([$resource]);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage(sprintf(
            'The ability of the widget "strict" of the page of an item of "%s" requires the item ($%s), which it doesn\'t get while the definition is built: make it optional',
            (new $resource)->id(),
            $parameter,
        ));
        $this->withoutExceptionHandling()->getJson(self::API.'/definition');
    }

    public function test_an_ability_that_fails_for_another_reason_is_not_taken_for_one_that_needs_the_item(): void
    {
        $this->app->make(ResourceRegistry::class)->register([BuggyAbility::class]);

        $this->expectException(TypeError::class);
        $this->withoutExceptionHandling()->getJson(self::API.'/definition');
    }

    public function test_a_method_of_the_policy_decides_for_each_item(): void
    {
        $this->app->make(ResourceRegistry::class)->register([PolicyStatsPosts::class]);
        $draft = $this->createPost(['title' => 'Draft', 'status' => 'draft']);
        $published = $this->createPost(['title' => 'Out', 'status' => 'published']);

        // Listed for the user: the item decides
        $this->assertSame(['stats'], array_column($this->definitionOf('policy-stats-posts')['show']['widgets'], 'id'));
        $this->getJson(self::API.'/resources/policy-stats-posts/'.$published->id.'/widgets/stats')->assertOk()->assertJsonPath('value', 1);
        $this->getJson(self::API.'/resources/policy-stats-posts/'.$draft->id.'/widgets/stats')->assertNotFound();
    }

    public function test_the_whole_item_is_still_read_with_find(): void
    {
        $post = $this->createPost(['title' => 'Spring', 'body' => 'Long text']);

        $this->getJson(self::API.'/resources/light-posts/'.$post->id)->assertOk()->assertJsonPath('data.body', 'Long text');
        $this->assertSame(1, HeaderPostsRepository::$finds);
        $this->assertSame(0, HeaderPostsRepository::$headers);
    }

    public function test_items_that_otherwise_open_a_page_can_not_open_theirs(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Open::page('post-stats')->otherwise('show');
    }

    /**
     * @return iterable<string, array{class-string<PostsResource>, string}>
     */
    public static function misconfiguredResources(): iterable
    {
        yield 'show() on items that open their form' => [ShowWithoutOpen::class, 'The resource "show-without-open" describes the page of its items (show()), but its items open with "edit"'];
        yield 'a widget without data' => [WidgetWithoutData::class, 'The widget "empty" has no data'];
        yield 'a widget that follows a period the page has not' => [WidgetWithoutPeriod::class, 'The widget "dated" follows a period (period()), but its page of an item has none'];
        yield 'a widget that follows a list' => [WidgetFollowingList::class, 'only the widgets of the summary of a resource do'];
        yield 'two widgets of the same id' => [TwiceTheSameWidget::class, 'The page of an item of "twice-posts" has two widgets "views"'];
    }

    /**
     * @param  class-string<PostsResource>  $resource
     */
    #[DataProvider('misconfiguredResources')]
    public function test_a_mistake_of_configuration_fails_when_the_definition_is_built(string $resource, string $message): void
    {
        $this->app->make(ResourceRegistry::class)->register([$resource]);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage($message);
        $this->withoutExceptionHandling()->getJson(self::API.'/definition');
    }

    public function test_items_that_open_their_page_need_a_route_that_reads_them(): void
    {
        $user = new GenericUser(['id' => 1, 'name' => 'Ada']);
        $this->app['router']->setRoutes(new RouteCollection);
        $this->app['router']->group([], fn () => Panneau::resourceRoutes(['posts', 'shown-posts', 'plain-shown-posts', 'light-posts'], ['index', 'show']));
        Panneau::definition($user);

        $this->app['router']->setRoutes(new RouteCollection);
        $this->app['router']->group([], fn () => Panneau::resourceRoutes(['posts', 'shown-posts'], ['index', 'show']));
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('The items of the resource "plain-shown-posts" open their page (open() returns "show"), but no route reads them');
        Panneau::definition($user);
    }

    public function test_show_registers_the_header_and_the_widgets_of_the_page_with_the_item(): void
    {
        $this->app['router']->setRoutes(new RouteCollection);
        $this->app['router']->group([], fn () => Panneau::resourceRoutes(['shown-posts'], ['show']));
        $routes = $this->app['router']->getRoutes();
        $routes->refreshNameLookups();

        $this->assertSame('resources/{resource}/{id}/header', $routes->getByName('panneau.api.resources.header')?->uri());
        $this->assertSame('resources/{resource}/{id}/widgets/{widget}', $routes->getByName('panneau.api.resources.widgets.show')?->uri());
        $this->assertSame('shown\-posts', $routes->getByName('panneau.api.resources.widgets.show')->wheres['resource']);
    }
}

/**
 * Posts with a page of their own: widgets, a period, and no fields.
 */
class ShownPosts extends PostsResource
{
    public function id(): string
    {
        return 'shown-posts';
    }

    public function open(): string|Open
    {
        return 'show';
    }

    public function show(ResourceShow $show): ResourceShow
    {
        return $show
            ->widgets(fn (): array => [
                Widget::stat('views')->cache(60)->using(function (WidgetRequest $request): array {
                    ResourceShowTest::$calls++;
                    $item = $request->item;

                    return [
                        'value' => $item instanceof Post ? strlen((string) $item->title) : 0,
                        'help' => $request->itemId.($request->period !== null ? ' for '.$request->period->option : ''),
                    ];
                }),
                Widget::stat('refused')
                    ->can(fn (?Authenticatable $user, ?object $item): bool => ! $item instanceof Post || $item->title !== 'Hidden')
                    ->using(fn (): array => ['value' => 1]),
                Widget::stat('gated')->can('stats.item')->using(fn (): array => ['value' => 2]),
                Widget::stat('down')->using(fn (): array => throw new SourceUnavailableException('The analytics store is down.')),
                Widget::stat('undated')->period(false)->using(fn (WidgetRequest $request): array => ['value' => $request->period !== null ? 1 : 0]),
                Widget::stat('on-posts')->resource(PostsResource::class),
                Widget::stat('mine')->can(fn (?Authenticatable $user): bool => $user?->getAuthIdentifier() === 1)->using(fn (): array => ['value' => 3]),
            ])
            ->period(['7d', '30d'], '30d')
            ->fields(false);
    }
}

/**
 * Posts with a page of their own, untouched: the read-only page of their fields.
 */
class PlainShownPosts extends PostsResource
{
    public function id(): string
    {
        return 'plain-shown-posts';
    }

    public function open(): string|Open
    {
        return 'show';
    }
}

/**
 * Posts with a page without fields, whose repository finds them lightly, and a link action whose
 * URL names a field.
 */
class LightPosts extends ShownPosts
{
    public static bool $hideSlug = false;

    public function id(): string
    {
        return 'light-posts';
    }

    public function repository(): string
    {
        return HeaderPostsRepository::class;
    }

    public function fields(): array
    {
        $fields = parent::fields();
        if (self::$hideSlug) {
            foreach ($fields as $field) {
                if ($field->name() === 'slug') {
                    $field->canSee(fn (): bool => false);
                }
            }
        }

        return $fields;
    }

    public function actions(): array
    {
        return [...parent::actions(), LinkAction::make('site')->url('https://example.com/{slug}')];
    }
}

/**
 * Posts that open in the panel, as before.
 */
class PanelPosts extends PostsResource
{
    public function id(): string
    {
        return 'panel-posts';
    }

    public function open(): string|Open
    {
        return 'panel';
    }
}

/**
 * Posts that open a page with one param, as before.
 */
class StatsPagePosts extends PostsResource
{
    public function id(): string
    {
        return 'stats-page-posts';
    }

    public function open(): string|Open
    {
        return Open::page('post-stats');
    }
}

class ShowWithoutOpen extends PostsResource
{
    public function id(): string
    {
        return 'show-without-open';
    }

    public function show(ResourceShow $show): ResourceShow
    {
        return $show->fields(false);
    }
}

class WidgetWithoutData extends PlainShownPosts
{
    public function id(): string
    {
        return 'empty-posts';
    }

    public function show(ResourceShow $show): ResourceShow
    {
        return $show->widgets([Widget::stat('empty')]);
    }
}

class WidgetWithoutPeriod extends PlainShownPosts
{
    public function id(): string
    {
        return 'undated-posts';
    }

    public function show(ResourceShow $show): ResourceShow
    {
        return $show->widgets([Widget::stat('dated')->period('published_at')->resource(PostsResource::class)]);
    }
}

class WidgetFollowingList extends PlainShownPosts
{
    public function id(): string
    {
        return 'following-posts';
    }

    public function show(ResourceShow $show): ResourceShow
    {
        return $show->widgets([Widget::stat('following')->resource(PostsResource::class)->followsList()]);
    }
}

class TwiceTheSameWidget extends PlainShownPosts
{
    public function id(): string
    {
        return 'twice-posts';
    }

    public function show(ResourceShow $show): ResourceShow
    {
        return $show->widgets([Widget::stat('views')->using(fn (): array => ['value' => 1]), Widget::stat('views')->using(fn (): array => ['value' => 2])]);
    }
}

class GateNeedsItem extends PlainShownPosts
{
    public function id(): string
    {
        return 'gate-needs-item';
    }

    public function show(ResourceShow $show): ResourceShow
    {
        return $show->widgets([Widget::stat('strict')->can('stats.strict')->using(fn (): array => ['value' => 1])]);
    }
}

class ClosureNeedsItem extends PlainShownPosts
{
    public function id(): string
    {
        return 'closure-needs-item';
    }

    public function show(ResourceShow $show): ResourceShow
    {
        return $show->widgets([Widget::stat('strict')->can(fn (?Authenticatable $user, Post $item): bool => $item->title !== 'Gated')->using(fn (): array => ['value' => 1])]);
    }
}

class GateMethodNeedsItem extends GateNeedsItem
{
    public function id(): string
    {
        return 'gate-method-needs-item';
    }

    public function show(ResourceShow $show): ResourceShow
    {
        return $show->widgets([Widget::stat('strict')->can('stats.method')->using(fn (): array => ['value' => 1])]);
    }
}

/**
 * A Gate ability written as a class and a method.
 */
class StatsAbilities
{
    public function check(Authenticatable $user, Post $post): bool
    {
        return $post->title !== 'Gated';
    }
}

class ClosureNamesItemOtherwise extends PlainShownPosts
{
    public function id(): string
    {
        return 'closure-names-item';
    }

    public function show(ResourceShow $show): ResourceShow
    {
        // The container would build an empty post for $post
        return $show->widgets([Widget::stat('strict')->can(fn (?Authenticatable $user, Post $post): bool => $post->title !== 'Gated')->using(fn (): array => ['value' => 1])]);
    }
}

class BuggyAbility extends PlainShownPosts
{
    public function id(): string
    {
        return 'buggy-ability';
    }

    public function show(ResourceShow $show): ResourceShow
    {
        $title = fn (string $title): bool => $title !== '';

        // Optional item, but a bug in its body: a TypeError of its own
        return $show->widgets([Widget::stat('buggy')->can(fn (?Post $item): bool => $title($item?->title))->using(fn (): array => ['value' => 1])]);
    }
}

class PolicyStatsPosts extends PlainShownPosts
{
    public function id(): string
    {
        return 'policy-stats-posts';
    }

    public function show(ResourceShow $show): ResourceShow
    {
        // PostPolicy::viewStats(Authenticatable $user, Post $post): not for drafts
        return $show->widgets([Widget::stat('stats')->can('viewStats')->using(fn (): array => ['value' => 1])]);
    }
}

class GateInvokableNeedsItem extends GateNeedsItem
{
    public function id(): string
    {
        return 'gate-invokable-needs-item';
    }

    public function show(ResourceShow $show): ResourceShow
    {
        return $show->widgets([Widget::stat('strict')->can('stats.invokable')->using(fn (): array => ['value' => 1])]);
    }
}

/**
 * A Gate ability written as an invokable class.
 */
class StatsAbility
{
    public function __invoke(Authenticatable $user, Post $post): bool
    {
        return $post->title !== 'Gated';
    }
}

/**
 * Light posts with a widget whose ability reads `body`, which the light read leaves out: read as
 * null, it would show the widget.
 */
class LightBodyStatsPosts extends LightPosts
{
    public function id(): string
    {
        return 'light-body-stats';
    }

    public function show(ResourceShow $show): ResourceShow
    {
        return $show
            ->widgets([
                Widget::stat('by-body')
                    ->can(fn (?Post $item): bool => $item === null || $item->body === null)
                    ->using(fn (): array => ['value' => 1]),
            ])
            ->fields(false);
    }
}
