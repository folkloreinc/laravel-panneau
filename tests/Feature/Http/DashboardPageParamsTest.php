<?php

namespace Panneau\Tests\Feature\Http;

use Illuminate\Auth\GenericUser;
use Illuminate\Contracts\Auth\Authenticatable;
use Panneau\Dashboard\Widget;
use Panneau\Dashboard\WidgetRequest;
use Panneau\Http\Problem;
use Panneau\Navigation\Page;
use Panneau\Navigation\PageParams;
use Panneau\Resources\Open;
use Panneau\Resources\ResourceRegistry;
use Panneau\Support\Facade as Panneau;
use TestApp\Panneau\Resources\PostsResource;
use TestApp\Policies\PostPolicy;

/**
 * Dashboard pages with params (panneau-js decision 0118): `GET /dashboard/pages/{page}` and the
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

        $this->app->make(ResourceRegistry::class)->register([OpensItsStats::class]);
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
            Page::dashboard('untitled')->params(['id' => 'slug'])->widgets([]),
        ]);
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
