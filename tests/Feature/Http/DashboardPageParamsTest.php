<?php

namespace Panneau\Tests\Feature\Http;

use Illuminate\Auth\GenericUser;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Gate;
use LogicException;
use Panneau\Dashboard\Widget;
use Panneau\Dashboard\WidgetRequest;
use Panneau\Http\Problem;
use Panneau\Navigation\Page;
use Panneau\Navigation\PageParams;
use Panneau\Resources\Open;
use Panneau\Resources\ResourceRegistry;
use Panneau\Support\Facade as Panneau;
use PHPUnit\Framework\Attributes\DataProvider;
use TestApp\Panneau\Resources\PostsResource;
use TestApp\Policies\PostPolicy;

/**
 * Dashboard pages with params (panneau-js decision 0120): `GET /dashboard/pages/{page}` and the
 * params of the data of their widgets.
 */
class DashboardPageParamsTest extends HttpTestCase
{
    private int $calls = 0;

    private int $resolved = 0;

    /**
     * The contents a page is about, by id.
     */
    private const CONTENTS = ['1' => ['title' => 'Spring'], '2' => ['title' => 'Secret'], '3' => ['title' => 'Autumn']];

    protected function setUp(): void
    {
        parent::setUp();

        $this->app->make(ResourceRegistry::class)->register([OpensItsStats::class, OpensCustomStats::class]);
        Panneau::pages([
            // A page about anything, with its own resolver and the documented can()
            Page::dashboard('content-stats')
                ->label('Content')
                ->params(['content' => 'integer'])
                ->period(['7d', '30d'])
                ->resolve(function (PageParams $params): ?array {
                    $this->resolved++;

                    return self::CONTENTS[$params->get('content')] ?? null;
                })
                ->can(fn (?Authenticatable $user, ?PageParams $params): bool => $params === null
                    ? $user?->getAuthIdentifier() !== 2
                    : ($params->resolved()['title'] ?? null) !== 'Secret')
                ->title(fn (PageParams $params): string => 'Stats: '.$params->resolved()['title'])
                ->widgets([
                    Widget::stat('views')->cache(60)->using(function (WidgetRequest $request): array {
                        $this->calls++;

                        return [
                            'value' => strlen((string) $request->resolved()['title']),
                            'help' => $request->param('content').($request->period !== null ? ' for '.$request->period->option : ''),
                        ];
                    }),
                ]),
            // A page about an item of a resource
            Page::dashboard('post-stats')
                ->params(['post' => 'integer'])
                ->resolveItem(PostsResource::class)
                ->title(fn (PageParams $params): string => 'Stats: '.$params->resolved()->title)
                ->widgets([Widget::stat('words')->using(fn (WidgetRequest $request): array => ['value' => str_word_count($request->resolved()->title)])]),
            // The page that the items of a resource open, without a resolver: their items
            Page::dashboard('opened-stats')->params(['post'])->widgets([]),
            Page::dashboard('activity')->label('Activity')->widgets([
                Widget::stat('where')->using(fn (WidgetRequest $request): array => ['value' => count($request->params?->all() ?? [])]),
            ]),
            Page::dashboard('untitled')->params(['id' => 'slug'])->unresolved()->widgets([
                // A widget refused for one value, with the signature of a page's ability
                Widget::stat('per-id')->can(fn (?Authenticatable $user, ?PageParams $params): bool => $params?->get('id') !== 'hidden')
                    ->using(fn (WidgetRequest $request): array => ['value' => strlen((string) $request->param('id'))]),
            ]),
            // A Gate ability with the params, and the automatic resolver with a custom can()
            Page::dashboard('gated')->params(['id' => 'integer'])->unresolved()->can('stats.view')->widgets([]),
            Page::dashboard('opened-custom')->params(['post'])->can(fn (?Authenticatable $user, ?PageParams $params): bool => $params === null || $params->resolved()->title !== 'Draft')->widgets([]),
            // An ability that doesn't take the params
            Page::dashboard('plain')->params(['id'])->unresolved()->can(fn (?Authenticatable $user): bool => $user !== null)->widgets([]),
        ]);
        Gate::define('stats.view', fn (Authenticatable $user, ?PageParams $params = null): bool => $params === null || $params->get('id') !== '7');
    }

    public function test_the_page_resolves_its_params_and_gives_its_title(): void
    {
        $this->getJson(self::API.'/dashboard/pages/content-stats?params[content]=1')
            ->assertOk()
            ->assertExactJson(['title' => 'Stats: Spring']);
        // Without a resolver or a title: any value of its format, and the label
        $this->getJson(self::API.'/dashboard/pages/untitled?params[id]=spring-2026')
            ->assertOk()
            ->assertExactJson(['title' => null]);
    }

    public function test_the_definition_builds_with_the_documented_ability(): void
    {
        $this->getJson(self::API.'/definition')
            ->assertOk()
            ->assertJsonPath('pages.content-stats.params', ['content'])
            ->assertJsonPath('pages.content-stats.widgets.0.id', 'views');
    }

    public function test_params_that_name_nothing_or_that_are_not_those_of_the_page_are_a_404(): void
    {
        foreach ([
            'content-stats?params[content]=9', // nothing
            'content-stats?params[content]=abc', // not an integer
            'untitled?params[id]=Not%20a%20slug', // not a slug
            'content-stats', // missing
            'content-stats?params[content]=1&params[other]=2', // one too many
            'activity?params[content]=1', // a page without params
            'nope?params[content]=1', // no page
        ] as $path) {
            $this->getJson(self::API.'/dashboard/pages/'.$path)
                ->assertNotFound()
                ->assertHeader('Content-Type', Problem::CONTENT_TYPE);
        }
    }

    public function test_a_value_of_another_format_is_never_looked_up(): void
    {
        $this->getJson(self::API.'/dashboard/pages/content-stats?params[content]=1%20OR%201=1')->assertNotFound();
        $this->assertSame(0, $this->resolved);
    }

    public function test_one_item_the_user_can_not_view_is_a_403(): void
    {
        $this->getJson(self::API.'/dashboard/pages/content-stats?params[content]=2')->assertForbidden();
        $this->getJson(self::API.'/dashboard/widgets/views?page=content-stats&params[content]=2')->assertForbidden();
    }

    public function test_a_user_who_can_not_view_the_page_learns_nothing_of_its_items(): void
    {
        $this->actingAs(new GenericUser(['id' => 2, 'name' => 'Grace']));
        foreach (['1', '2', '9'] as $id) {
            $this->getJson(self::API.'/dashboard/pages/content-stats?params[content]='.$id)->assertNotFound();
            $this->getJson(self::API.'/dashboard/widgets/views?page=content-stats&params[content]='.$id)->assertNotFound();
        }
        $this->assertSame(0, $this->resolved);
    }

    public function test_malformed_params_are_a_422(): void
    {
        foreach ([
            'params=1',
            'params[content]=',
            'params[content]='.str_repeat('1', 256),
            'params[content]=1&params[content]=3',
        ] as $query) {
            $this->getJson(self::API.'/dashboard/pages/content-stats?'.$query)
                ->assertUnprocessable()
                ->assertJsonPath('errors.params.0', 'Each param of the page once, with a value: params[name]=value.');
        }
        $this->getJson(self::API.'/dashboard/widgets/views?resource=posts&params[content]=1')
            ->assertUnprocessable()
            ->assertJsonPath('errors.params.0', 'A widget of a summary has no params.');
    }

    public function test_the_widgets_get_the_params_and_what_the_page_found(): void
    {
        $this->getJson(self::API.'/dashboard/widgets/views?page=content-stats&params[content]=1&period[option]=7d&period[from]=2026-11-26&period[to]=2026-12-02')
            ->assertOk()
            ->assertExactJson(['value' => 6, 'help' => '1 for 7d']);
        $this->getJson(self::API.'/dashboard/widgets/views?page=content-stats&params[content]=9')->assertNotFound();
        $this->getJson(self::API.'/dashboard/widgets/views?page=content-stats')->assertNotFound();
        $this->getJson(self::API.'/dashboard/widgets/where?page=activity&params[content]=1')->assertNotFound();
        $this->getJson(self::API.'/dashboard/widgets/where?page=activity')->assertOk()->assertExactJson(['value' => 0]);
        // Resolved once for the request of a widget
        $this->resolved = 0;
        $this->getJson(self::API.'/dashboard/widgets/views?page=content-stats&params[content]=3')->assertOk();
        $this->assertSame(1, $this->resolved);
    }

    public function test_a_cached_widget_is_kept_per_params(): void
    {
        $this->getJson(self::API.'/dashboard/widgets/views?page=content-stats&params[content]=1')->assertJsonPath('help', '1');
        $this->getJson(self::API.'/dashboard/widgets/views?page=content-stats&params[content]=1')->assertJsonPath('help', '1');
        $this->assertSame(1, $this->calls);
        $this->getJson(self::API.'/dashboard/widgets/views?page=content-stats&params[content]=3')->assertJsonPath('help', '3');
        $this->assertSame(2, $this->calls);
    }

    public function test_an_item_of_a_resource_is_found_within_its_scope_and_policies(): void
    {
        $post = $this->createPost(['title' => 'Spring is here']);
        $this->getJson(self::API.'/dashboard/pages/post-stats?params[post]='.$post->id)
            ->assertOk()
            ->assertExactJson(['title' => 'Stats: Spring is here']);
        $this->getJson(self::API.'/dashboard/widgets/words?page=post-stats&params[post]='.$post->id)
            ->assertOk()
            ->assertExactJson(['value' => 3]);
        // Out of the scope of the resource
        $other = $this->createPost(['team_id' => 2]);
        $this->getJson(self::API.'/dashboard/pages/post-stats?params[post]='.$other->id)->assertNotFound();
        // An item the user can't view, and a resource they can't list
        PostPolicy::$denied = ['view'];
        $this->getJson(self::API.'/dashboard/pages/post-stats?params[post]='.$post->id)->assertForbidden();
        PostPolicy::$denied = ['viewAny'];
        $this->getJson(self::API.'/dashboard/pages/post-stats?params[post]='.$post->id)->assertNotFound();
    }

    public function test_a_gate_ability_gets_the_params_and_a_closure_may_ignore_them(): void
    {
        $this->getJson(self::API.'/dashboard/pages/gated?params[id]=1')->assertOk();
        $this->getJson(self::API.'/dashboard/pages/gated?params[id]=7')->assertForbidden();
        $this->getJson(self::API.'/dashboard/pages/plain?params[id]=x')->assertOk();
    }

    public function test_a_widget_can_be_refused_for_one_item(): void
    {
        $this->getJson(self::API.'/dashboard/widgets/per-id?page=untitled&params[id]=spring')->assertOk()->assertExactJson(['value' => 6]);
        $this->getJson(self::API.'/dashboard/widgets/per-id?page=untitled&params[id]=hidden')->assertNotFound();
    }

    public function test_the_automatic_resolver_goes_with_a_custom_ability(): void
    {
        $post = $this->createPost(['title' => 'Spring']);
        $draft = $this->createPost(['title' => 'Draft']);
        $this->getJson(self::API.'/dashboard/pages/opened-custom?params[post]='.$post->id)->assertOk();
        $this->getJson(self::API.'/dashboard/pages/opened-custom?params[post]='.$draft->id)->assertForbidden();
    }

    public function test_names_are_read_as_php_reads_them_to_find_a_param_given_twice(): void
    {
        foreach ([
            'params[content]=1&params%5Bcontent%5D=3',
            'params[content]=1&+params[content]=3',
            'params[content]=1&params[content]junk=3',
            'params[content][]=1&params[content]=3',
        ] as $query) {
            $this->getJson(self::API.'/dashboard/pages/content-stats?'.$query)->assertUnprocessable();
        }
        // Not a param
        $this->getJson(self::API.'/dashboard/pages/content-stats?params[content]=1&paramsFoo=2')->assertOk();
    }

    /**
     * @return iterable<string, array{\Closure(): void, string}>
     */
    public static function ambiguousPages(): iterable
    {
        yield 'two resources that open the page' => [fn () => app(ResourceRegistry::class)->register([OpensItsStatsToo::class]), 'The resources "opened-posts", "twice-opened-posts" open their items on the page "opened-stats"'];
        yield 'resolveItem() on a page with two params' => [fn () => Panneau::pages([Page::dashboard('pair')->params(['a', 'b'])->resolveItem(PostsResource::class)->widgets([])]), 'The page "pair" resolves the items of "TestApp\\Panneau\\Resources\\PostsResource" with its param null'];
        yield 'resolve() and resolveItem()' => [fn () => Panneau::pages([Page::dashboard('both')->params(['id'])->resolve(fn (): bool => true)->resolveItem(PostsResource::class)->widgets([])]), 'The page "both" has resolve() and resolveItem()'];
        yield 'nothing that resolves the params' => [fn () => Panneau::pages([Page::dashboard('raw')->params(['id'])->widgets([])]), 'The page "raw" has params and nothing resolves them'];
    }

    /**
     * @param  \Closure(): void  $declare
     */
    #[DataProvider('ambiguousPages')]
    public function test_an_ambiguous_page_fails_when_the_definition_is_built(\Closure $declare, string $message): void
    {
        $declare();

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage($message);
        $this->withoutExceptionHandling()->getJson(self::API.'/definition');
    }

    public function test_resolve_item_names_its_param_on_a_page_with_several(): void
    {
        Panneau::pages([Page::dashboard('pair')->params(['team' => 'integer', 'post' => 'integer'])->resolveItem(PostsResource::class, 'post')->widgets([])]);
        $post = $this->createPost();
        $this->getJson(self::API.'/dashboard/pages/pair?params[team]=1&params[post]='.$post->id)->assertOk();
        $this->getJson(self::API.'/dashboard/pages/pair?params[team]=1&params[post]=999')->assertNotFound();
    }

    public function test_the_page_that_a_resource_opens_resolves_its_items(): void
    {
        $post = $this->createPost();
        $this->getJson(self::API.'/dashboard/pages/opened-stats?params[post]='.$post->id)->assertOk();
        $this->getJson(self::API.'/dashboard/pages/opened-stats?params[post]=999')->assertNotFound();
        $other = $this->createPost(['team_id' => 2]);
        $this->getJson(self::API.'/dashboard/pages/opened-stats?params[post]='.$other->id)->assertNotFound();
    }
}

/**
 * Posts whose items open their page of stats, which resolves them.
 */
final class OpensItsStats extends PostsResource
{
    public function id(): string
    {
        return 'opened-posts';
    }

    public function open(): string|Open
    {
        return Open::page('opened-stats');
    }
}

/**
 * Posts that open another page of stats, with an ability of its own.
 */
final class OpensCustomStats extends PostsResource
{
    public function id(): string
    {
        return 'custom-posts';
    }

    public function open(): string|Open
    {
        return Open::page('opened-custom');
    }
}

/**
 * Posts that open the same page as `OpensItsStats`: ambiguous without a resolver.
 */
final class OpensItsStatsToo extends PostsResource
{
    public function id(): string
    {
        return 'twice-opened-posts';
    }

    public function open(): string|Open
    {
        return Open::page('opened-stats');
    }
}
