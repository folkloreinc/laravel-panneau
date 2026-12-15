<?php

namespace TestApp\Conformance;

use Illuminate\Auth\GenericUser;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;
use Panneau\Context\ContextParam;
use Panneau\Contracts\Panneau as PanneauContract;
use Panneau\Dashboard\Row;
use Panneau\Dashboard\Source;
use Panneau\Dashboard\Widget;
use Panneau\Dashboard\WidgetRequest;
use Panneau\Navigation\MenuItem;
use Panneau\Navigation\Page;
use Panneau\Support\Facade as Panneau;
use TestApp\Conformance\Panneau\Resources\UsersResource;
use TestApp\Conformance\Policies\UserPolicy;
use TestApp\Dashboard\OverdueWidget;
use TestApp\Models\Asset;
use TestApp\Models\Author;
use TestApp\Models\Comment;
use TestApp\Models\Edition;
use TestApp\Models\Film;
use TestApp\Models\Post;
use TestApp\Models\Run;
use TestApp\Models\Selection;
use TestApp\Models\User;
use TestApp\Panneau\Flows\NewEditionFlow;
use TestApp\Panneau\Flows\SetUpFestivalFlow;
use TestApp\Panneau\Resources\AuthorsResource;
use TestApp\Panneau\Resources\CommentsResource;
use TestApp\Panneau\Resources\EditionsResource;
use TestApp\Panneau\Resources\FilmsResource;
use TestApp\Panneau\Resources\ImagesResource;
use TestApp\Panneau\Resources\RunsResource;
use TestApp\Panneau\Resources\SelectionsResource;
use TestApp\Panneau\Resources\TagsResource;
use TestApp\Policies\AssetPolicy;
use TestApp\Policies\AuthorPolicy;
use TestApp\Policies\CommentPolicy;
use TestApp\Policies\FestivalPolicy;
use TestApp\Policies\PostPolicy;
use TestApp\Policies\RunPolicy;

/**
 * The app served to the protocol's conformance kit in CI: the fixture resources, a media library,
 * direct uploads, types that share their blocks, pages and a main menu, a dashboard and a dashboard page, the page of an item, a context with an optional param, the password reset
 * and the email verification of the `panneau` auth mode, the resource of users of `panneau:install --users` with its actions, the MCP server of the agents, behind a bearer token (`Authorization:
 * Bearer conformance`).
 */
class ConformanceServiceProvider extends ServiceProvider
{
    public const TOKEN = 'conformance';

    public function register(): void
    {
        $config = $this->app['config'];
        $config->set('auth.providers.conformance', ['driver' => 'eloquent', 'model' => User::class]);
        $config->set('auth.guards.conformance', ['driver' => 'conformance-token', 'provider' => 'conformance']);
        $config->set('auth.passwords.conformance', ['provider' => 'conformance', 'table' => 'password_reset_tokens', 'expire' => 60, 'throttle' => 60]);
        $config->set('panneau.auth.guard', 'conformance');
        // The checks of the password reset and of the email verification (panneau-js decision
        // 0048), with the skeleton's users: the kit doesn't log in, so the API keeps its token
        $config->set('panneau.auth.mode', 'panneau');
        $config->set('panneau.auth.password_reset', true);
        $config->set('panneau.auth.email_verification', true);
        // Invitations (decision 0038): the kit accepts a link that doesn't exist
        $config->set('panneau.auth.invitations', true);
        // Two-factor authentication: the kit reads the status, and sends a challenge without a login
        $config->set('panneau.auth.two_factor', true);
        // Passkeys: the kit asks for the options of a login, sends a credential that doesn't
        // exist, and lists the passkeys of the account
        $config->set('panneau.auth.passkeys', true);
        $config->set('passkeys.relying_party_id', 'localhost');
        $config->set('passkeys.allowed_origins', ['http://localhost']);
        // An OAuth provider: the kit checks that its login starts with a redirection
        $config->set('panneau.auth.providers', ['google' => ['label' => 'Google']]);
        $config->set('services.google', ['client_id' => 'conformance', 'client_secret' => 'conformance', 'redirect' => null]);
        $config->set('panneau.auth.passwords', 'conformance');
        // A token, not a session: no "web" middleware, so no CSRF token to send
        $config->set('panneau.middleware', ['panneau.auth']);
        $config->set('panneau.locales', ['fr', 'en']);
        // Signing needs no request to the storage, so a bucket that doesn't exist will do
        $config->set('filesystems.disks.uploads', [
            'driver' => 's3',
            'key' => 'conformance',
            'secret' => 'conformance',
            'region' => 'us-east-1',
            'bucket' => 'panneau-conformance',
            'endpoint' => 'https://storage.test',
            'use_path_style_endpoint' => true,
        ]);
        $config->set('panneau.uploads.enabled', true);
        $config->set('panneau.uploads.disk', 'uploads');
        // The MCP server of the agents (panneau-js decision 0113): the definition has
        // `agents.mcp`, and the kit lists the connections of the account. The user of the bearer
        // token has no tokens of its own, so the list is empty
        $config->set('panneau.agents.mcp.enabled', true);
        // A second panel (decision 0033), with the settings of the default one: the kit runs
        // against it too, without the uploads and the agents, which are the default panel's
        $config->set('panneau.panels.second', ['path' => 'second', 'name' => 'Second']);
        // Guided flows (panneau-js decision 0132): the kit lists the open runs, starts a run,
        // submits its first step without its required fields, and cancels it
        $config->set('panneau.flows.enabled', true);
    }

    public function boot(): void
    {
        Auth::viaRequest('conformance-token', fn (Request $request): ?GenericUser => $request->bearerToken() === self::TOKEN
            ? new GenericUser(['id' => 1, 'name' => 'Conformance'])
            : null);
        Gate::define('viewPanneau', fn ($user): bool => true);
        Gate::define('viewPanneau:second', fn ($user): bool => true);
        Gate::define('uploadPanneauFiles', fn ($user): bool => true);
        Gate::policy(Post::class, PostPolicy::class);
        Gate::policy(Comment::class, CommentPolicy::class);
        Gate::policy(Author::class, AuthorPolicy::class);
        Gate::policy(Asset::class, AssetPolicy::class);
        Gate::policy(Run::class, RunPolicy::class);
        foreach ([Edition::class, Selection::class, Film::class] as $model) {
            Gate::policy($model, FestivalPolicy::class);
        }
        // The resource of users of `panneau:install --users`, as the command writes it
        Gate::policy(User::class, UserPolicy::class);
        Gate::define('invitePanneauUsers', fn ($user): bool => true);

        // The same panel twice: the default one at /panneau, and another one at /second
        // (decision 0033), so that the kit can check both
        foreach ([Panneau::getFacadeRoot(), Panneau::panel('second')] as $panneau) {
            $this->declare($panneau);
            $panneau->routes();
        }
        Panneau::mcpRoutes();
    }

    private function declare(PanneauContract $panneau): void
    {
        // The runs: a log with aggregates (panneau-js decision 0084), which the kit counts, sums
        // and groups. The landing pages: types that share their blocks (panneau-js decision 0094),
        // sent once in `blockTypeSets`
        // The post statistics: the page of an item, with widgets and no fields (panneau-js
        // decision 0123), whose data and header the kit asks for
        $panneau->resources([ConformancePostsResource::class, AuthorsResource::class, TagsResource::class, ImagesResource::class, RunsResource::class, ConformanceLandingsResource::class, ConformancePostStatsResource::class, UsersResource::class, EditionsResource::class, SelectionsResource::class, FilmsResource::class, CommentsResource::class]);
        // Guided flows (panneau-js decision 0132): an edition, its selection and its films, and
        // an edition over two steps, which the editions offer next to their create page
        $panneau->flows([SetUpFestivalFlow::class, NewEditionFlow::class]);
        $panneau->pages([
            // Parents (panneau-js decision 0093): a page in a dashboard page, and a page with
            // params in the list of a resource
            Page::make('reports', 'reports')->label('Reports')->parent('activity'),
            Page::make('run-report', 'run-report')->label('Run')->params(['id'])->parent(resource: RunsResource::class),
            // A dashboard page with a period (panneau-js decision 0084): the kit asks for its
            // widgets with `?page=`, and for those with data of their own with the default period
            Page::dashboard('activity')->label('Activity')->period(['7d', '30d', '90d', 'month', 'year'], default: '30d')->widgets([
                Widget::stat('published')->label('Published')->resource(ConformancePostsResource::class, ['filter[status]' => 'published']),
                Widget::stat('overdue')->label('Overdue')->using(OverdueWidget::class),
                Widget::series('runs-in-period')->label('Runs')->resource(RunsResource::class)->per('day', 'ran_at')->period('ran_at'),
                // Combined widgets (panneau-js decision 0089): the kit reads each aggregate of
                // those on resources, and checks the data of those of their own
                Widget::metric('runs-cost')->label('Cost')->resource(RunsResource::class)->sum('amount')
                    ->points('day', 'ran_at')->by('status')->target(100000)->goodWhen('down')->period('ran_at'),
                Widget::series('runs-per-status')->label('Runs per status')->resource(RunsResource::class)
                    ->per('day', 'ran_at')->split('status')->stacked()->period('ran_at'),
                Widget::series('runs-and-tokens')->label('Runs and tokens')->per('day', 'ran_at')->period('ran_at')->sources([
                    Source::make(RunsResource::class, 'Runs')->help('Every tool'),
                    Source::make(RunsResource::class, 'Tokens')->sum('tokens')->alert(['filter[status][]' => 'failed'], 'failed'),
                ]),
                Widget::table('runs-table')->label('Runs')->width(12)->points('day', 'ran_at')->period('ran_at')->goodWhen('down')->rows([
                    Row::make(RunsResource::class, 'Runs')->alert(['filter[status][]' => 'failed'], 'failed'),
                    Row::make(RunsResource::class, 'Cost')->sum('amount'),
                    Row::make(RunsResource::class, 'Tokens')->sum('tokens')->query(['filter[status][]' => 'succeeded'])->period(false),
                ]),
                Widget::metric('spend')->label('Spend')->currency('USD')->goodWhen('down')->using(fn (WidgetRequest $request): array => [
                    'value' => 9.08,
                    'previous' => $request->period !== null ? 7.5 : null,
                    'points' => [['date' => '2026-10-05', 'value' => 4.08], ['date' => '2026-10-06', 'value' => 5]],
                    'period' => 'day',
                    'parts' => [['label' => 'Summaries', 'value' => 6.08], ['label' => 'Translations', 'value' => 3]],
                ]),
                Widget::table('logs')->label('Logs')->using(fn (): array => [
                    'columns' => [['key' => 'count', 'label' => 'Count'], ['key' => 'cost', 'label' => 'Cost', 'format' => ['style' => 'currency', 'currency' => 'USD']]],
                    'rows' => [
                        ['label' => 'Emails', 'cells' => ['count' => 32, 'cost' => null], 'points' => [['date' => '2026-10-05', 'value' => 32]]],
                        ['label' => 'Text messages', 'cells' => ['count' => ['value' => 4, 'tone' => 'danger', 'help' => 'failed']]],
                        ['label' => 'Jobs', 'cells' => []],
                    ],
                    'period' => 'day',
                ]),
                // More than 8 rows (panneau-js decision 0128)
                Widget::table('accounts')->label('Accounts')->maxRows(10)->using(fn (): array => [
                    'columns' => [['key' => 'readers', 'label' => 'Readers']],
                    'rows' => array_map(fn (int $index): array => ['label' => "Account {$index}", 'cells' => ['readers' => $index * 10]], range(1, 10)),
                ]),
                Widget::series('messages')->label('Messages')->stacked()->using(fn (): array => [
                    'period' => 'day',
                    'points' => [['date' => '2026-10-05', 'value' => 36]],
                    'series' => [
                        ['key' => 'emails', 'label' => 'Emails', 'points' => [['date' => '2026-10-05', 'value' => 32]], 'total' => 32],
                        ['key' => 'texts', 'label' => 'Text messages', 'points' => [['date' => '2026-10-05', 'value' => 4]], 'total' => 4, 'alert' => ['value' => 1, 'label' => 'failed']],
                    ],
                ]),
            ]),
        ]);
        $panneau->menu('main', [
            MenuItem::resources(),
            MenuItem::separator(),
            MenuItem::flow(SetUpFestivalFlow::class),
            MenuItem::group('More', [MenuItem::page('activity'), MenuItem::page('reports'), MenuItem::link('Site', '/')->external()]),
        ]);
        // The dashboard (panneau-js decision 0064): the kit checks the data of the widgets with
        // data of their own, the lists of those on a resource, and a widget that isn't on it
        $panneau->dashboard([
            // A flow widget (panneau-js decision 0132), whose data is the open run of the flow
            Widget::flow('festival', SetUpFestivalFlow::class),
            Widget::stat('drafts')->label('Drafts')->resource(ConformancePostsResource::class, ['filter[status]' => 'draft']),
            Widget::list('latest')->label('Latest posts')->resource(ConformancePostsResource::class, ['sort' => '-published_at']),
            Widget::stat('overdue')->label('Overdue')->using(OverdueWidget::class),
            // On the aggregates of a resource: the kit reads them with the query of each widget
            Widget::series('runs-per-day')->label('Runs per day')->resource(RunsResource::class)->per('day', 'ran_at'),
            Widget::breakdown('runs-by-status')->label('Runs by status')->resource(RunsResource::class)->by('status'),
            Widget::stat('runs-cost')->label('Cost')->resource(RunsResource::class)->sum('amount')->target(100000),
            Widget::breakdown('contests-by-state')->label('Contests by state')->using(fn (): array => [
                'items' => [['label' => 'Open', 'value' => 3, 'tone' => 'success'], ['label' => 'Closed', 'value' => 1]],
                'total' => 4,
            ]),
            Widget::series('per-day')->label('Posts per day')->cache(60)->using(fn (): array => [
                'period' => 'day',
                'points' => [['date' => '2026-10-05', 'value' => 4], ['date' => '2026-10-06', 'value' => 8]],
                'total' => 12,
            ]),
            Widget::list('contests')->label('Open contests')->using(fn (): array => [
                'items' => [['title' => 'Spring contest', 'meta' => '12 entries', 'badge' => ['label' => 'Open', 'tone' => 'success']]],
            ]),
            Widget::make('weather', 'weather')->settings(['city' => 'Montréal'])->using(fn (): array => ['sky' => 'clear']),
        ]);
        // The resources don't read it: the kit checks its choices, a definition built for a
        // value, and a value that doesn't exist refused
        $panneau->context([
            ContextParam::make('season')->label('Season')->allLabel('All seasons')
                ->options(['2026' => 'Season 2026', '2025' => 'Season 2025']),
        ]);
    }
}
