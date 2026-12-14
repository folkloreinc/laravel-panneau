<?php

namespace Panneau\Tests\Feature\Definition;

use Illuminate\Auth\Authenticatable as AuthenticatableTrait;
use Illuminate\Auth\GenericUser;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\Gate;
use LogicException;
use Panneau\Definition\DefinitionBuilder;
use Panneau\Fields\Address;
use Panneau\Fields\Country;
use Panneau\Fields\DateRange;
use Panneau\Fields\Json;
use Panneau\Fields\Link;
use Panneau\Fields\Money;
use Panneau\Fields\Sessions;
use Panneau\Fields\Text;
use Panneau\Navigation\Page;
use Panneau\Resources\Duplication;
use Panneau\Resources\Open;
use Panneau\Resources\Resource;
use Panneau\Resources\ResourceRegistry;
use Panneau\Support\Facade;
use Panneau\Tests\Concerns\ValidatesProtocol;
use Panneau\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use TestApp\Models\Post;
use TestApp\Panneau\Resources\AuthorsResource;
use TestApp\Panneau\Resources\PostsResource;
use TestApp\Panneau\Resources\TagsResource;
use TestApp\Policies\PostPolicy;

class DefinitionBuilderTest extends TestCase
{
    use ValidatesProtocol;

    protected function setUp(): void
    {
        parent::setUp();

        $this->app['config']->set('panneau.locales', ['fr', 'en']);
        $this->app['config']->set('panneau.name', 'Test admin');
        $this->app->make(ResourceRegistry::class)->register([
            PostsResource::class,
            AuthorsResource::class,
            TagsResource::class,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function definition(): array
    {
        return $this->app->make(DefinitionBuilder::class)->build();
    }

    /**
     * @return array<string, mixed>
     */
    private function resource(string $id): array
    {
        foreach ($this->definition()['resources'] as $resource) {
            if ($resource['id'] === $id) {
                return $resource;
            }
        }
        $this->fail('No resource '.$id);
    }

    public function test_the_definition_matches_the_protocol(): void
    {
        $this->assertValidDefinition($this->definition());
    }

    public function test_an_empty_definition_matches_the_protocol(): void
    {
        $this->app->forgetInstance(ResourceRegistry::class);

        $definition = $this->definition();

        $this->assertSame([], $definition['resources']);
        $this->assertValidDefinition($definition);
    }

    public function test_the_top_level_properties(): void
    {
        $definition = $this->definition();

        $this->assertSame(1, $definition['protocol']);
        $this->assertSame('Test admin', $definition['name']);
        $this->assertSame('en', $definition['locale']);
        $this->assertSame(['fr', 'en'], $definition['locales']);
        $this->assertSame(['baseUrl' => '/panneau/api'], $definition['api']);
        $this->assertArrayNotHasKey('logo', $definition);
    }

    public function test_the_logo(): void
    {
        $this->app['config']->set('panneau.logo', '/images/logo.svg');

        $definition = $this->definition();

        $this->assertSame('/images/logo.svg', $definition['logo']);
        $this->assertValidDefinition($definition);
    }

    public function test_the_global_search(): void
    {
        $this->assertSame(['enabled' => true], $this->definition()['search']);
        $this->assertSame(
            ['posts' => true, 'authors' => false, 'tags' => false],
            array_column(array_map(fn (array $resource): array => ['id' => $resource['id'], 'search' => $resource['features']['search']], $this->definition()['resources']), 'search', 'id'),
        );

        $this->app['config']->set('panneau.search.enabled', false);
        $definition = $this->definition();
        $this->assertSame(['enabled' => false], $definition['search']);
        $this->assertValidDefinition($definition);
    }

    public function test_no_global_search_without_a_resource_in_it(): void
    {
        $this->app->forgetInstance(ResourceRegistry::class);
        $this->app->make(ResourceRegistry::class)->register([AuthorsResource::class, TagsResource::class]);

        $definition = $this->definition();

        $this->assertSame(['enabled' => false], $definition['search']);
        $this->assertValidDefinition($definition);
    }

    public function test_no_global_search_for_a_user_who_can_list_none_of_its_resources(): void
    {
        Gate::policy(Post::class, PostPolicy::class);
        PostPolicy::$denied = ['viewAny'];
        try {
            $definition = $this->app->make(DefinitionBuilder::class)->build(new GenericUser(['id' => 1]));
        } finally {
            PostPolicy::$denied = [];
        }

        $this->assertSame(['enabled' => false], $definition['search']);
        // A user who can list them gets it
        $this->assertSame(['enabled' => true], $this->app->make(DefinitionBuilder::class)->build(new GenericUser(['id' => 1]))['search']);
    }

    public function test_locales_default_to_the_app_locale(): void
    {
        $this->app['config']->set('panneau.locales', null);
        $this->app->setLocale('fr');

        $this->assertSame(['fr'], $this->definition()['locales']);
    }

    public function test_a_resource(): void
    {
        $posts = $this->resource('posts');

        $this->assertSame(['singular' => 'post', 'plural' => 'posts'], $posts['label']);
        $this->assertSame('title', $posts['itemTitle']);
        $this->assertSame(
            ['title', 'slug', 'subtitle', 'body', 'status', 'featured', 'published_at', 'dates', 'price', 'author', 'tags', 'seo', 'details', 'address', 'link', 'blocks', 'preview_password', 'url'],
            array_column($posts['fields'], 'name'),
        );
        $this->assertTrue(array_column($posts['fields'], null, 'name')['url']['notInForm']);
        $this->assertSame(['search' => true], $posts['features']);
    }

    public function test_fields(): void
    {
        $fields = array_column($this->resource('posts')['fields'], null, 'name');

        $this->assertSame([
            'name' => 'title',
            'type' => 'text',
            'label' => 'Title',
            'rules' => [['rule' => 'required'], ['rule' => 'max', 'value' => 120]],
        ], $fields['title']);
        $this->assertSame(['name' => 'featured', 'type' => 'boolean', 'settings' => ['widget' => 'switch']], $fields['featured']);
        $this->assertTrue($fields['subtitle']['localized']);
        $this->assertSame([
            ['value' => 'draft', 'label' => 'Draft'],
            ['value' => 'published', 'label' => 'Published', 'tone' => 'success'],
            ['value' => 'archived', 'label' => 'Archived', 'tone' => 'muted'],
        ], $fields['status']['options']);
        $this->assertSame('draft', $fields['status']['default']);
        $this->assertSame(['name' => 'author', 'type' => 'relation', 'resource' => 'authors'], $fields['author']);
        $this->assertSame(['name' => 'tags', 'type' => 'relation', 'resource' => 'tags', 'multiple' => true], $fields['tags']);
        $this->assertSame(['title', 'description'], array_column($fields['seo']['fields'], 'name'));
        $this->assertSame(['quote', 'image'], array_column($fields['blocks']['types'], 'id'));
        $this->assertSame(
            ['name' => 'image', 'type' => 'media', 'rules' => [['rule' => 'accept', 'value' => ['image/*']], ['rule' => 'required']], 'accept' => ['image/*']],
            $fields['blocks']['types'][1]['fields'][0],
        );
    }

    public function test_the_form_layout(): void
    {
        $layout = $this->resource('posts')['form']['layout'];

        $this->assertSame('tabs', $layout[0]['type']);
        $this->assertSame(
            ['type' => 'row', 'children' => [
                ['type' => 'field', 'name' => 'title', 'width' => 8],
                ['type' => 'field', 'name' => 'status', 'width' => 4],
            ]],
            $layout[0]['children'][0]['children'][0],
        );
        $this->assertSame(
            ['type' => 'section', 'label' => 'SEO', 'collapsible' => true, 'children' => [['type' => 'field', 'name' => 'seo']]],
            $layout[0]['children'][1]['children'][0],
        );
        $this->assertSame(
            ['type' => 'sidebar', 'panel' => 'publication', 'label' => 'Publication', 'props' => ['draftStatus' => 'draft'], 'children' => [['type' => 'field', 'name' => 'published_at']]],
            $layout[1],
        );
        $this->assertSame('sidebar', $layout[2]['type']);
        $this->assertSame(['type' => 'sidebar', 'panel' => 'save', 'children' => []], $layout[3]);
    }

    public function test_a_resource_without_layout_has_no_form(): void
    {
        $this->assertArrayNotHasKey('form', $this->resource('authors'));
    }

    public function test_the_list(): void
    {
        $list = $this->resource('posts')['list'];

        $this->assertSame([
            ['field' => 'title', 'sortable' => true],
            ['field' => 'status'],
            ['field' => 'published_at', 'sortable' => true],
        ], $list['columns']);
        $this->assertSame(['status', 'featured', 'author_id', 'published_at', 'dates'], array_column($list['filters'], 'id'));
        $this->assertSame('authors', $list['filters'][2]['resource']);
        $this->assertSame(['id' => 'published_at', 'type' => 'date-range'], $list['filters'][3]);
        $this->assertSame(['title', 'published_at', 'dates', 'price'], $list['sorts']);
        $this->assertSame('-published_at', $list['defaultSort']);
        $this->assertTrue($list['search']);
    }

    public function test_default_columns(): void
    {
        // Without sorts, the list sorts by the fields its repository keeps in a column
        $this->assertSame([['field' => 'name', 'sortable' => true]], $this->resource('authors')['list']['columns']);
        $this->assertSame(['name'], $this->resource('authors')['list']['sorts']);
        $this->assertSame([['field' => 'name', 'sortable' => true], ['field' => 'slug', 'sortable' => true]], $this->resource('tags')['list']['columns']);
        $this->assertFalse($this->resource('authors')['list']['search']);

        $addresses = new class extends TagsResource
        {
            public function fields(): array
            {
                return [Text::make('name'), Json::make('metadata'), Link::make('website'), Country::make('country'), Address::make('address')];
            }
        };
        $this->assertSame(
            // An address is shown on one line, a link is content of the item
            [['field' => 'name', 'sortable' => true], ['field' => 'country', 'sortable' => true], ['field' => 'address']],
            $this->app->make(DefinitionBuilder::class)->resource($addresses)['list']['columns'],
        );

        $events = new class extends TagsResource
        {
            public function fields(): array
            {
                return [Text::make('name'), Sessions::make('sessions'), DateRange::make('dates'), Money::make('price')];
            }
        };
        $this->assertSame(
            // Without their casts on the model, the range and the amount have no column to sort by
            [['field' => 'name', 'sortable' => true], ['field' => 'dates'], ['field' => 'price']],
            $this->app->make(DefinitionBuilder::class)->resource($events)['list']['columns'],
        );
    }

    public function test_actions(): void
    {
        $actions = array_column($this->resource('posts')['actions'], null, 'id');

        // The built-in item actions aren't declared
        $this->assertSame(['publish-posts', 'archive-posts', 'feature-posts', 'unfeature-posts', 'preview', 'copy-link'], array_keys($actions));

        $this->assertSame([
            'id' => 'publish-posts',
            'label' => 'Publish posts',
            'icon' => 'send',
            'kind' => 'server',
            'scope' => ['item', 'selection'],
            'placement' => ['row', 'toolbar'],
            'confirm' => ['message' => 'Publish {count, plural, one {# post} other {# posts}}?', 'confirmLabel' => 'Publish'],
            'fields' => [
                ['name' => 'notify', 'type' => 'boolean', 'label' => 'Notify subscribers'],
                ['name' => 'note', 'type' => 'text', 'rules' => [['rule' => 'max', 'value' => 10]]],
            ],
            'abilities' => ['run' => false],
        ], $actions['publish-posts']);
        $this->assertSame([
            'id' => 'preview',
            'label' => 'Preview',
            'kind' => 'link',
            'scope' => ['item'],
            'placement' => ['form'],
            'url' => '/posts/{id}/preview',
            'newTab' => true,
        ], $actions['preview']);
        $this->assertSame([
            'id' => 'copy-link',
            'label' => 'Copy link',
            'kind' => 'client',
            'scope' => ['item'],
            'component' => 'copy-link',
            // As a server action, without a user who can view the resource
            'abilities' => ['run' => false],
        ], $actions['copy-link']);
    }

    public function test_resources_declare_no_action_by_default(): void
    {
        // The app shows the built-in actions of each item by its abilities
        $this->assertArrayNotHasKey('actions', $this->resource('tags'));
    }

    public function test_what_opens_an_item_and_its_built_in_actions(): void
    {
        $this->assertSame('panel', $this->resource('authors')['open']);
        $this->assertSame(['edit', 'delete'], $this->resource('authors')['itemActions']);
        // `edit` by default, always written; the four built-in actions by default, left out
        $this->assertSame('edit', $this->resource('tags')['open']);
        $this->assertArrayNotHasKey('itemActions', $this->resource('tags'));
    }

    public function test_items_that_open_a_page(): void
    {
        Facade::pages([Page::dashboard('tag-stats')->params(['tag'])->widgets([])]);
        $this->app->make(ResourceRegistry::class)->register([OpensATagPage::class]);

        // A string, which an older client reads as `edit`
        $this->assertSame('page:tag-stats', $this->resource('tag-pages')['open']);
    }

    public function test_items_open_otherwise_for_a_user_without_the_page(): void
    {
        $this->app->make(ResourceRegistry::class)->register([OpensATagPage::class]);
        // Not declared for this user, then declared but not for them to view
        Facade::pages(fn (): array => []);
        $this->assertSame('panel', $this->resource('tag-pages')['open']);
        Facade::pages([Page::dashboard('tag-stats')->params(['tag'])->can(fn (): bool => false)->widgets([])]);
        $this->assertSame('panel', $this->resource('tag-pages')['open']);
    }

    /**
     * @return iterable<string, array{\Closure(): void, string}>
     */
    public static function invalidOpenPages(): iterable
    {
        yield 'a page without its param' => [fn () => Facade::pages([Page::make('tag-stats', 'tag-stats')]), 'needs one param for the id of the item, not 0'];
    }

    /**
     * @param  \Closure(): void  $declare
     */
    #[DataProvider('invalidOpenPages')]
    public function test_a_page_that_opens_items_is_checked(\Closure $declare, string $message): void
    {
        $declare();
        $this->app->make(ResourceRegistry::class)->register([OpensATagPage::class]);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage($message);
        $this->definition();
    }

    public function test_the_image_of_items(): void
    {
        $this->assertArrayNotHasKey('itemImage', $this->resource('tags'));
        $resource = new class extends TagsResource
        {
            public function itemImage(): string
            {
                return 'cover';
            }
        };

        $this->assertSame('cover', $this->app->make(DefinitionBuilder::class)->resource($resource)['itemImage'] ?? null);
    }

    public function test_the_subtitle_of_items(): void
    {
        $this->assertArrayNotHasKey('itemSubtitle', $this->resource('tags'));
        $resource = new class extends TagsResource
        {
            public function itemSubtitle(): string
            {
                return 'slug';
            }
        };

        $this->assertSame('slug', $this->app->make(DefinitionBuilder::class)->resource($resource)['itemSubtitle'] ?? null);
    }

    /**
     * @return iterable<string, array{resource, string}>
     */
    public static function invalidResources(): iterable
    {
        yield 'open' => [new class extends TagsResource
        {
            public function open(): string
            {
                return 'form';
            }
        }, 'opens its items with "form"'];
        yield 'itemActions' => [new class extends TagsResource
        {
            public function itemActions(): array
            {
                return ['edit', 'remove'];
            }
        }, '["remove"] in itemActions()'];
        yield 'a missing relation' => [new class extends TagsResource
        {
            public function duplication(): Duplication
            {
                return Duplication::make()->relations(['posts']);
            }
        }, '"posts", which TestApp\\Models\\Tag doesn\'t have as a relation'];
        yield 'the relations of a BelongsToMany' => [new class extends PostsResource
        {
            public function duplication(): Duplication
            {
                return Duplication::make()->relations(['tags.posts']);
            }
        }, '"tags.posts": only the children of a HasOne or a HasMany'];
    }

    /**
     * The definition refuses what the app would ignore or fail on, when the admin loads.
     */
    #[DataProvider('invalidResources')]
    public function test_invalid_resources_throw(Resource $resource, string $message): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage($message);

        $this->app->make(DefinitionBuilder::class)->resource($resource);
    }

    public function test_without_policies_everything_is_denied(): void
    {
        $this->assertSame(['viewAny' => false, 'create' => false], $this->resource('tags')['abilities']);
    }

    public function test_allow_without_policies(): void
    {
        Facade::allowWithoutPolicies();

        $this->assertSame(['viewAny' => true, 'create' => true], $this->resource('tags')['abilities']);
    }

    public function test_policies_decide_for_the_user(): void
    {
        $user = new GenericUser(['id' => 1]);
        PostPolicy::$denied = ['create'];

        try {
            $posts = $this->app->make(DefinitionBuilder::class)->resource($this->app->make(ResourceRegistry::class)->find('posts'), $user);
        } finally {
            PostPolicy::$denied = [];
        }

        $this->assertSame(['viewAny' => true, 'create' => false], $posts['abilities']);
        $this->assertSame(['run' => true], array_column($posts['actions'], null, 'id')['publish-posts']['abilities']);
    }

    public function test_auth_and_user(): void
    {
        $definition = $this->app->make(DefinitionBuilder::class)->build(new GenericUser(['id' => 7, 'name' => 'Ada', 'email' => 'ada@example.com']));

        $this->assertSame(['mode' => 'external', 'loginUrl' => '/login', 'logoutUrl' => null], $definition['auth']);
        $this->assertSame(['id' => '7', 'name' => 'Ada', 'email' => 'ada@example.com', 'abilities' => ['panneau.view' => true]], $definition['user']);
        $this->assertValidDefinition($definition);
    }

    public function test_a_user_that_exposes_its_name_and_email_as_methods(): void
    {
        $user = new class implements Authenticatable
        {
            use AuthenticatableTrait;

            public function name(): string
            {
                return 'Grace';
            }

            public function email(): string
            {
                return 'grace@example.com';
            }

            public function getAuthIdentifier(): mixed
            {
                return 9;
            }
        };

        $definition = $this->app->make(DefinitionBuilder::class)->build($user);

        $this->assertSame(['id' => '9', 'name' => 'Grace', 'email' => 'grace@example.com', 'abilities' => ['panneau.view' => true]], $definition['user']);
        $this->assertValidDefinition($definition);
    }

    public function test_an_eloquent_accessor_named_like_the_name_is_read_as_an_attribute(): void
    {
        $user = new class extends User
        {
            protected $table = 'users';

            protected function name(): Attribute
            {
                return Attribute::get(fn (?string $value): string => strtoupper((string) $value));
            }
        };
        $user->forceFill(['id' => 4, 'name' => 'Ada', 'email' => 'ada@example.com']);

        $this->assertSame(['id' => '4', 'name' => 'ADA', 'email' => 'ada@example.com', 'abilities' => ['panneau.view' => true]], $this->app->make(DefinitionBuilder::class)->user($user));
    }

    public function test_the_logout_url_of_the_external_mode(): void
    {
        $this->app['config']->set('panneau.auth.logout_url', '/logout');

        $definition = $this->definition();

        $this->assertSame(['mode' => 'external', 'loginUrl' => '/login', 'logoutUrl' => '/logout'], $definition['auth']);
        $this->assertValidDefinition($definition);
    }

    public function test_the_panneau_mode_has_no_login_or_logout_url(): void
    {
        $this->app['config']->set('panneau.auth.mode', 'panneau');
        $this->app['config']->set('panneau.auth.logout_url', '/logout');

        $definition = $this->definition();

        $this->assertSame(['mode' => 'panneau', 'loginUrl' => null, 'logoutUrl' => null, 'account' => true], $definition['auth']);
        $this->assertValidDefinition($definition);
    }

    public function test_no_theme_by_default(): void
    {
        $this->assertArrayNotHasKey('theme', $this->definition());
    }

    public function test_the_theme(): void
    {
        $theme = [
            'extends' => ['brand', 'brand-print'],
            'colorScheme' => 'auto',
            'density' => 'compact',
            'label' => 'Brand',
            'tokens' => [
                'panneau-color-accent' => 'var(--panneau-palette-blue)',
                'panneau-font-family-body' => '"Geist", system-ui, sans-serif',
            ],
            'dark' => ['panneau-color-surface' => '#101014'],
            'palette' => ['blue' => '#0055ff', 'sand' => 'oklch(0.9 0.04 85)'],
            'tones' => [
                'brand' => '#0055ff',
                'archived' => [
                    'text' => '#555', 'subtle' => '#eee', 'border' => '#ccc', 'outline' => '#999',
                    'solid' => '#666', 'solidHover' => '#555', 'solidText' => '#fff',
                    'dark' => ['text' => '#bbb'],
                ],
            ],
            'components' => ['button' => ['variants' => ['pill' => ['panneau-button-radius' => '999px']]]],
            'densities' => ['compact' => ['panneau-control-height' => '1.75rem']],
            'fonts' => [
                ['family' => 'Geist', 'src' => "url(/fonts/geist.woff2) format('woff2')", 'weight' => '100 900', 'display' => 'swap'],
                ['stylesheet' => 'https://fonts.example.com/css?family=Geist+Mono'],
            ],
        ];
        $this->app['config']->set('panneau.theme', $theme);

        $definition = $this->definition();

        $this->assertSame($theme, $definition['theme']);
        $this->assertValidDefinition($definition);
    }

    public function test_a_theme_that_only_extends_a_plugin_theme(): void
    {
        $this->app['config']->set('panneau.theme', ['extends' => 'brand']);

        $definition = $this->definition();

        $this->assertSame(['extends' => 'brand'], $definition['theme']);
        $this->assertValidDefinition($definition);
    }

    public function test_null_values_and_empty_maps_are_left_out_of_the_theme(): void
    {
        $this->app['config']->set('panneau.theme', [
            'colorScheme' => 'dark',
            'density' => null,
            'tokens' => [],
            'components' => ['button' => ['variants' => []]],
            'fonts' => [],
        ]);

        $definition = $this->definition();

        $this->assertSame(['colorScheme' => 'dark'], $definition['theme']);
        $this->assertValidDefinition($definition);
    }

    public function test_an_empty_theme_is_left_out(): void
    {
        $this->app['config']->set('panneau.theme', ['tokens' => [], 'extends' => null]);

        $this->assertArrayNotHasKey('theme', $this->definition());
    }
}

final class OpensATagPage extends TagsResource
{
    public function id(): string
    {
        return 'tag-pages';
    }

    public function open(): string|Open
    {
        return Open::page('tag-stats')->otherwise('panel');
    }
}
