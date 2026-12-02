<?php

namespace Panneau\Tests\Feature\Http;

use Illuminate\Contracts\Auth\Authenticatable;
use Panneau\Dashboard\Widget;
use Panneau\Dashboard\WidgetRequest;
use Panneau\Http\Problem;
use Panneau\Navigation\Page;
use Panneau\Navigation\PageParams;
use Panneau\Support\Facade as Panneau;

/**
 * Dashboard pages with params (panneau-js decision 0118): `GET /dashboard/pages/{page}` and the
 * params of the data of their widgets.
 */
class DashboardPageParamsTest extends HttpTestCase
{
    private int $calls = 0;

    /**
     * The contents a page is about, by id.
     */
    private const CONTENTS = ['1' => ['title' => 'Spring'], '2' => ['title' => 'Secret'], '3' => ['title' => 'Autumn']];

    protected function setUp(): void
    {
        parent::setUp();

        Panneau::pages([
            Page::dashboard('content-stats')
                ->label('Content')
                ->params(['content'])
                ->period(['7d', '30d'])
                ->resolve(fn (PageParams $params): ?array => self::CONTENTS[$params->get('content')] ?? null)
                ->can(fn (?Authenticatable $user, ?PageParams $params = null): bool => ($params?->resolved()['title'] ?? null) !== 'Secret')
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
            Page::dashboard('activity')->label('Activity')->widgets([
                Widget::stat('where')->using(fn (WidgetRequest $request): array => ['value' => count($request->params?->all() ?? [])]),
            ]),
            Page::dashboard('untitled')->params(['id'])->widgets([]),
        ]);
    }

    public function test_the_page_resolves_its_params_and_gives_its_title(): void
    {
        $this->getJson(self::API.'/dashboard/pages/content-stats?params[content]=1')
            ->assertOk()
            ->assertExactJson(['title' => 'Stats: Spring']);
        // Without a resolver or a title: any value, and the label
        $this->getJson(self::API.'/dashboard/pages/untitled?params[id]=abc')
            ->assertOk()
            ->assertExactJson(['title' => null]);
    }

    public function test_params_that_name_nothing_or_that_are_not_those_of_the_page_are_a_404(): void
    {
        foreach ([
            'content-stats?params[content]=9', // nothing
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

    public function test_what_the_user_can_not_view_is_a_403(): void
    {
        $this->getJson(self::API.'/dashboard/pages/content-stats?params[content]=2')->assertForbidden();
        $this->getJson(self::API.'/dashboard/widgets/views?page=content-stats&params[content]=2')->assertForbidden();
    }

    public function test_malformed_params_are_a_422(): void
    {
        $this->getJson(self::API.'/dashboard/pages/content-stats?params=1')
            ->assertUnprocessable()
            ->assertJsonPath('errors.params.0', 'Each param of the page once, with a value: params[name]=value.');
        $this->getJson(self::API.'/dashboard/pages/content-stats?params[content]=')->assertUnprocessable();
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
    }

    public function test_a_cached_widget_is_kept_per_params(): void
    {
        $this->getJson(self::API.'/dashboard/widgets/views?page=content-stats&params[content]=1')->assertJsonPath('help', '1');
        $this->getJson(self::API.'/dashboard/widgets/views?page=content-stats&params[content]=1')->assertJsonPath('help', '1');
        $this->assertSame(1, $this->calls);
        $this->getJson(self::API.'/dashboard/widgets/views?page=content-stats&params[content]=3')->assertJsonPath('help', '3');
        $this->assertSame(2, $this->calls);
    }

    public function test_the_definition_declares_the_page_and_its_params(): void
    {
        $this->getJson(self::API.'/definition')
            ->assertOk()
            ->assertJsonPath('pages.content-stats.params', ['content'])
            ->assertJsonPath('pages.content-stats.widgets.0.id', 'views');
    }
}
