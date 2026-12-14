<?php

namespace Panneau;

use Closure;
use Illuminate\Container\Container as LaravelContainer;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Routing\Middleware\ValidateSignature;
use Illuminate\Routing\Route;
use Illuminate\Routing\RouteCollection;
use Illuminate\Routing\Router;
use InvalidArgumentException;
use Laravel\Mcp\Facades\Mcp;
use Laravel\Mcp\Server as McpServer;
use Laravel\Passkeys\Passkeys as LaravelPasskeys;
use Laravel\Passport\Passport;
use LogicException;
use Panneau\Agents\FileUpload;
use Panneau\Agents\Mcp\OAuth;
use Panneau\Agents\Mcp\PanneauServer;
use Panneau\Auth\Authorizer;
use Panneau\Context\ContextParam;
use Panneau\Context\ContextRegistry;
use Panneau\Context\ContextResolver;
use Panneau\Contracts\Panneau as PanneauContract;
use Panneau\Dashboard\Dashboard;
use Panneau\Definition\DefinitionBuilder;
use Panneau\Definition\InterfaceLocales;
use Panneau\Exceptions\ContextRefusedException;
use Panneau\Flows\FlowRegistry;
use Panneau\Http\Controllers\AccountController;
use Panneau\Http\Controllers\ActionController;
use Panneau\Http\Controllers\AgentUploadController;
use Panneau\Http\Controllers\AggregateController;
use Panneau\Http\Controllers\AppController;
use Panneau\Http\Controllers\AuthController;
use Panneau\Http\Controllers\ConnectionController;
use Panneau\Http\Controllers\ContextOptionsController;
use Panneau\Http\Controllers\DashboardPageController;
use Panneau\Http\Controllers\DashboardWidgetController;
use Panneau\Http\Controllers\DefinitionController;
use Panneau\Http\Controllers\EmailVerificationController;
use Panneau\Http\Controllers\EmbedController;
use Panneau\Http\Controllers\FieldCheckController;
use Panneau\Http\Controllers\FlowRunController;
use Panneau\Http\Controllers\InvitationController;
use Panneau\Http\Controllers\ItemWidgetController;
use Panneau\Http\Controllers\LocaleController;
use Panneau\Http\Controllers\PasskeyController;
use Panneau\Http\Controllers\PasswordConfirmationController;
use Panneau\Http\Controllers\PasswordResetController;
use Panneau\Http\Controllers\ProviderController;
use Panneau\Http\Controllers\ResourceController;
use Panneau\Http\Controllers\SearchController;
use Panneau\Http\Controllers\TwoFactorController;
use Panneau\Http\Controllers\UploadController;
use Panneau\Http\Middleware\ApplyInterfaceLocale;
use Panneau\Http\Middleware\Authenticate;
use Panneau\Http\Middleware\AuthorizeAgents;
use Panneau\Http\Middleware\AuthorizeAgentUpload;
use Panneau\Http\Middleware\RenderProblems;
use Panneau\Http\Middleware\RequirePassword;
use Panneau\Http\Middleware\ResolveContext;
use Panneau\Navigation\Navigation;
use Panneau\Panels\Panel;
use Panneau\Panels\Panels;
use Panneau\Repositories\RepositoryAdapters;
use Panneau\Resources\Resource;
use Panneau\Resources\ResourceRegistry;
use Panneau\Uploads\Uploads;

class Panneau implements PanneauContract
{
    /**
     * The resource routes that `resourceRoutes()` can register.
     */
    private const RESOURCE_ROUTES = ['index', 'store', 'show', 'update', 'destroy', 'duplicate', 'actions', 'check', 'aggregate'];

    /**
     * @param  string  $panel  The panel this instance declares (decision 0033). The facade,
     *                         and every instance the container gives, is the default panel's.
     */
    public function __construct(private readonly string $panel = Panel::DEFAULT) {}

    /**
     * The current container: Octane serves each request from a clone of the app (decision
     * 0033).
     */
    private function container(): Container
    {
        return LaravelContainer::getInstance();
    }

    public function panel(string $id): PanneauContract
    {
        $this->container()->make(Panels::class)->declare($id);

        return $id === $this->panel ? $this : new self($id);
    }

    public function current(): PanneauContract
    {
        return $this->panel($this->container()->make(Panels::class)->current()->id);
    }

    public function resources(array $resources): static
    {
        $this->inPanel(fn () => $this->container()->make(ResourceRegistry::class)->register($resources));

        return $this;
    }

    public function resource(string $id): ?Resource
    {
        return $this->inPanel(fn (): ?Resource => $this->container()->make(ResourceRegistry::class)->find($id));
    }

    public function pages(array|Closure $pages): static
    {
        $this->inPanel(fn () => $this->container()->make(Navigation::class)->addPages($pages));

        return $this;
    }

    public function menu(string $name, array|Closure $items): static
    {
        $this->inPanel(fn () => $this->container()->make(Navigation::class)->setMenu($name, $items));

        return $this;
    }

    public function dashboard(array|Closure $widgets): static
    {
        $this->inPanel(fn () => $this->container()->make(Dashboard::class)->setWidgets($widgets));

        return $this;
    }

    public function flows(array $flows): static
    {
        $this->inPanel(fn () => $this->container()->make(FlowRegistry::class)->register($flows));

        return $this;
    }

    /**
     * @param  list<ContextParam>|Closure  $params
     */
    public function context(array|Closure $params): static
    {
        $this->inPanel(fn () => $this->container()->make(ContextRegistry::class)->declare($params));

        return $this;
    }

    public function repositoryAdapter(string $contract, string|Closure $adapter): static
    {
        $this->container()->make(RepositoryAdapters::class)->register($contract, $adapter);

        return $this;
    }

    public function allowWithoutPolicies(bool $allow = true): static
    {
        $this->inPanel(fn () => $this->container()->make(Authorizer::class)->allowWithoutPolicies($allow));

        return $this;
    }

    public function routes(bool $app = true): void
    {
        $this->inPanel(fn () => $this->registerRoutes($app));
    }

    /**
     * The routes of the panel of this instance, which is current: its path and domain, its
     * names (`panneau.*` for the default panel, `panneau.<id>.*` for another one), and, for
     * another panel, the middleware that makes it current, first.
     */
    private function registerRoutes(bool $app): void
    {
        $panels = $this->container()->make(Panels::class);
        $panel = $panels->get($this->panel);
        $router = $this->container()->make(Router::class);
        $middleware = $panel->config('middleware', ['web', 'panneau.auth']);
        $middleware = is_array($middleware) ? $middleware : [];
        $domain = $panel->config('domain');
        $group = array_filter([
            'prefix' => trim((string) $panel->config('path', 'panneau'), '/'),
            'domain' => is_string($domain) ? $domain : null,
            'as' => $panel->routeName(''),
        ]);
        $panels->claimAddress($panel, $group['domain'] ?? null, trim(trim($router->getLastGroupPrefix(), '/').'/'.($group['prefix'] ?? ''), '/'));

        $before = $router->getRoutes()->getRoutes();
        // The prefix of the caller's group, such as `tenants/{tenant}`
        $outerPrefix = trim($router->getLastGroupPrefix(), '/');

        $search = (bool) $panel->config('search.enabled', true);
        $embeds = (bool) $panel->config('embeds.enabled', true);
        $auth = $this->container()->make(DefinitionBuilder::class)->auth();
        $locales = $this->container()->make(InterfaceLocales::class)->all() !== [];
        // The language of the interface the user chose, after the session and the authentication
        $middleware[] = ApplyInterfaceLocale::class;

        // Another panel is made current before anything reads its config
        $first = $panel->isDefault() ? [] : [$panel->middleware()];
        $router->group([...$group, 'middleware' => [...$first, RenderProblems::class, ...$middleware]], function (Router $router) use ($search, $embeds, $auth, $locales): void {
            // The context after the authentication: values are checked for the user
            $router->prefix('api')->as('api.')->middleware(ResolveContext::class)->group(function (Router $router) use ($search, $embeds, $auth, $locales): void {
                if ($auth['mode'] === 'panneau') {
                    $this->registerAuthRoutes($router, $auth);
                }
                $router->get('definition', DefinitionController::class)->name('definition');
                if ($locales) {
                    // A full navigation from the app, which sends no context
                    $router->get('locale/{locale}', LocaleController::class)->withoutMiddleware(ResolveContext::class)->name('locale');
                }
                $router->get('context/{param}/options', ContextOptionsController::class)->name('context.options');
                $router->get('dashboard/pages/{page}', DashboardPageController::class)->name('dashboard.pages.show');
                $router->get('dashboard/widgets/{widget}', DashboardWidgetController::class)->name('dashboard.widgets.show');
                if ($search) {
                    $router->get('search', SearchController::class)
                        ->middleware(ThrottleRequests::using(SearchController::RATE_LIMITER))
                        ->name('search');
                }
                if ($embeds) {
                    $router->get('embeds', EmbedController::class)
                        ->middleware(ThrottleRequests::using(EmbedController::RATE_LIMITER))
                        ->name('embeds');
                }
                if ($this->container()->make(Config::class)->get('panneau.flows.enabled') === true) {
                    $this->registerFlowRoutes($router);
                }
                $this->registerResourceRoutes($router, null, self::RESOURCE_ROUTES);
                // Direct uploads are the default panel's (decision 0033)
                if ($this->panel === Panel::DEFAULT) {
                    $this->registerUploadRoutes($router);
                }
            });
        });

        if ($app) {
            // The page of the app, for every path the app routes on the client. Registered last,
            // without RenderProblems: guests are redirected (or get the login page of the app, in
            // the `panneau` auth mode) and errors are the app's error pages.
            $router->group([...$group, 'middleware' => [...$first, ...$middleware]], function (Router $router): void {
                $router->get('{path?}', AppController::class)->where('path', '(?!api(?:/|$)).*')->name('app');
            });
        }

        $this->putPanelFirst($router, $before, $panel);
        $this->moveSiteRoutesAfter($router, $before, trim($outerPrefix.'/'.($group['prefix'] ?? ''), '/'));
    }

    public function mcpRoutes(): void
    {
        $this->declaresOnTheDefaultPanel(__FUNCTION__);
        $config = $this->container()->make(Config::class);
        // The MCP server is the default panel's (decision 0033)
        $panel = $this->container()->make(Panels::class)->default();
        if ($config->get('panneau.agents.mcp.enabled') !== true) {
            return;
        }
        if (! class_exists(McpServer::class)) {
            throw new LogicException('The MCP server of the agents needs laravel/mcp: composer require laravel/mcp');
        }
        $tools = $config->get('panneau.agents.tools');
        if (! is_array($tools) || $tools === []) {
            throw new LogicException('panneau.agents.tools is empty: the MCP server would serve no tools. Remove the key from config/panneau.php to get the tools of Panneau, or list the tools.');
        }
        $guard = $config->get('panneau.agents.mcp.guard');
        $domain = $panel->config('domain');
        $prefix = trim((string) $panel->config('path', 'panneau'), '/').'/'.trim((string) $config->get('panneau.agents.mcp.path', 'mcp'), '/');

        $this->container()->make(Router::class)->group(array_filter([
            'prefix' => trim($prefix, '/'),
            'domain' => is_string($domain) ? $domain : null,
            'middleware' => [
                RenderProblems::class,
                'auth:'.(is_string($guard) && $guard !== '' ? $guard : 'sanctum'),
                AuthorizeAgents::class,
                ResolveContext::class.':'.ResolveContext::PATH,
                ApplyInterfaceLocale::class,
                ThrottleRequests::using(AuthorizeAgents::RATE_LIMITER),
            ],
            // Followed by the prefix of the context, as in the app: `{name}/{value}/…`
            'where' => [ResolveContext::PATH_PARAMETER => '.*'],
        ]), function (): void {
            Mcp::web('{'.ResolveContext::PATH_PARAMETER.'?}', PanneauServer::class)->name('panneau.mcp');
        });

        // Where an agent sends a file (decision 0032): no token, the signed URL of `upload_file`
        // says who uploads, in which library and in which context
        $this->container()->make(Router::class)->group(array_filter([
            'prefix' => trim($prefix, '/'),
            'domain' => is_string($domain) ? $domain : null,
            'middleware' => [
                RenderProblems::class,
                ValidateSignature::relative(),
                AuthorizeAgentUpload::class,
                ApplyInterfaceLocale::class,
                ThrottleRequests::using(AuthorizeAgents::RATE_LIMITER),
            ],
        ]), function (Router $router): void {
            $router->put('upload', AgentUploadController::class)->name(FileUpload::ROUTE);
        });

        if ($config->get('panneau.agents.mcp.oauth.enabled') === true) {
            if (! class_exists(Passport::class)) {
                throw new LogicException('OAuth for the MCP server of the agents needs laravel/passport: composer require laravel/passport');
            }
            OAuth::check($config);
            OAuth::routes($this->container()->make(Router::class), $this->container()->make(Application::class));
        }
    }

    /**
     * The routes of the runs of the flows (panneau-js decision 0132). `flows/runs` comes first:
     * it isn't a flow.
     */
    private function registerFlowRoutes(Router $router): void
    {
        $router->prefix('flows')->as('flows.')->group(function (Router $router): void {
            $router->get('runs', [FlowRunController::class, 'index'])->name('runs.index');
            $router->post('{flow}/runs', [FlowRunController::class, 'store'])->name('runs.store');
            $router->get('{flow}/runs/{run}', [FlowRunController::class, 'show'])->name('runs.show');
            $router->delete('{flow}/runs/{run}', [FlowRunController::class, 'destroy'])->name('runs.destroy');
            $router->post('{flow}/runs/{run}/steps/{step}', [FlowRunController::class, 'submit'])->name('runs.steps.submit');
        });
    }

    /**
     * The auth routes of the `panneau` mode. Guests log in, users the gate refuses can still log
     * out, and those whose address isn't verified can verify it: none of them go through the
     * authentication of Panneau or the context.
     *
     * With two-factor authentication, its challenge is outside too, and the routes of the account's
     * two-factor authentication are without the context; its changes need a recent password.
     *
     * @param  array{passwordReset?: bool, emailVerification?: bool, invitations?: bool, twoFactor?: bool, passkeys?: bool, providers?: list<array{id: string, label: string, url: string}>}  $auth
     */
    private function registerAuthRoutes(Router $router, array $auth): void
    {
        $outside = [Authenticate::class, ResolveContext::class];
        $throttle = ThrottleRequests::using(PasswordResetController::RATE_LIMITER);
        $router->post('auth/login', [AuthController::class, 'login'])->withoutMiddleware($outside)->name('auth.login');
        $router->post('auth/logout', [AuthController::class, 'logout'])->withoutMiddleware($outside)->name('auth.logout');
        $router->post('auth/password/confirm', PasswordConfirmationController::class)
            ->withoutMiddleware($outside)->middleware($throttle)->name('auth.password.confirm');
        // The account of the user, without the context (panneau-js decision 0050)
        $router->get('account', [AccountController::class, 'show'])->withoutMiddleware(ResolveContext::class)->name('account');
        $router->patch('account', [AccountController::class, 'update'])->withoutMiddleware(ResolveContext::class)->name('account.update');
        $router->put('account/password', [AccountController::class, 'password'])
            ->withoutMiddleware(ResolveContext::class)->middleware($throttle)->name('account.password');
        // The connections of the account to the MCP server (decision 0029)
        if ($this->panel === Panel::DEFAULT && $this->container()->make(Config::class)->get('panneau.agents.mcp.enabled') === true) {
            $router->prefix('account/connections')->as('account.connections')->withoutMiddleware(ResolveContext::class)->group(function (Router $router): void {
                $router->get('', [ConnectionController::class, 'index']);
                $router->post('tokens', [ConnectionController::class, 'store'])->middleware(RequirePassword::class)->name('.tokens.store');
                $router->delete('{connection}', [ConnectionController::class, 'destroy'])->middleware(RequirePassword::class)->name('.destroy');
            });
        }
        $providers = array_column($auth['providers'] ?? [], 'id');
        if ($providers !== []) {
            // Another provider than those of the config is a 404 problem of the controller
            $router->get('auth/providers/{provider}/redirect', [ProviderController::class, 'redirect'])
                ->withoutMiddleware($outside)->name('auth.providers.redirect');
            $router->get('auth/providers/{provider}/callback', [ProviderController::class, 'callback'])
                ->withoutMiddleware($outside)->name('auth.providers.callback');
        }
        if (($auth['passkeys'] ?? false) === true) {
            $this->checkPasskeysOfThePanel();
            $router->post('auth/passkeys/options', [PasskeyController::class, 'loginOptions'])
                ->withoutMiddleware($outside)->middleware($throttle)->name('auth.passkeys.options');
            $router->post('auth/passkeys/login', [PasskeyController::class, 'login'])
                ->withoutMiddleware($outside)->middleware($throttle)->name('auth.passkeys.login');
            $router->prefix('account/passkeys')->as('account.passkeys')->withoutMiddleware(ResolveContext::class)->group(function (Router $router): void {
                $router->get('', [PasskeyController::class, 'index']);
                $router->post('options', [PasskeyController::class, 'registrationOptions'])->middleware(RequirePassword::class)->name('.options');
                $router->post('', [PasskeyController::class, 'store'])->middleware(RequirePassword::class)->name('.store');
                $router->delete('{passkey}', [PasskeyController::class, 'destroy'])->middleware(RequirePassword::class)->name('.destroy');
            });
        }
        if (($auth['twoFactor'] ?? false) === true) {
            $router->post('auth/two-factor/challenge', [TwoFactorController::class, 'challenge'])
                ->withoutMiddleware($outside)->middleware($throttle)->name('auth.two-factor.challenge');
            $router->prefix('account/two-factor')->as('account.two-factor')->withoutMiddleware(ResolveContext::class)->group(function (Router $router): void {
                $router->get('', [TwoFactorController::class, 'show']);
                $router->post('', [TwoFactorController::class, 'enable'])->middleware(RequirePassword::class)->name('.enable');
                $router->delete('', [TwoFactorController::class, 'disable'])->middleware(RequirePassword::class)->name('.disable');
                $router->post('confirm', [TwoFactorController::class, 'confirm'])->middleware(RequirePassword::class)->name('.confirm');
                $router->post('recovery-codes', [TwoFactorController::class, 'recoveryCodes'])->middleware(RequirePassword::class)->name('.recovery-codes');
            });
        }
        if (($auth['passwordReset'] ?? false) === true) {
            $router->post('auth/password/forgot', [PasswordResetController::class, 'forgot'])
                ->withoutMiddleware($outside)->middleware($throttle)->name('auth.password.forgot');
            $router->post('auth/password/reset', [PasswordResetController::class, 'reset'])
                ->withoutMiddleware($outside)->middleware($throttle)->name('auth.password.reset');
        }
        if (($auth['invitations'] ?? false) === true) {
            $router->post('auth/invitation', InvitationController::class)
                ->withoutMiddleware($outside)->middleware($throttle)->name('auth.invitation');
        }
        if (($auth['emailVerification'] ?? false) === true) {
            $router->post('auth/email/verification', [EmailVerificationController::class, 'send'])
                ->withoutMiddleware($outside)->middleware($throttle)->name('auth.email.verification');
            $router->post('auth/email/verify', [EmailVerificationController::class, 'verify'])
                ->withoutMiddleware($outside)->middleware($throttle)->name('auth.email.verify');
        }
    }

    /**
     * A passkey keeps the id of a user of the user model of laravel/passkeys, and the login finds
     * it among the users of the panel's guard. Another panel with passkeys must have a guard of
     * that model, or a passkey would log in the user of the same id in another table (decision
     * 0033). The default panel is left as it was.
     */
    private function checkPasskeysOfThePanel(): void
    {
        if ($this->panel === Panel::DEFAULT) {
            return;
        }
        $config = $this->container()->make(Config::class);
        $panel = $this->container()->make(Panels::class)->get($this->panel);
        $guard = $panel->config('auth.guard') ?? $config->get('auth.defaults.guard');
        $provider = $config->get('auth.guards.'.(is_string($guard) ? $guard : '').'.provider');
        $settings = $config->get('auth.providers.'.(is_string($provider) ? $provider : ''));
        $model = is_array($settings) && ($settings['driver'] ?? null) === 'eloquent' ? ($settings['model'] ?? null) : null;
        $passkeysModel = class_exists(LaravelPasskeys::class) ? LaravelPasskeys::userModel() : null;
        if (! is_string($model) || $passkeysModel === null || ! is_a($model, $passkeysModel, true)) {
            throw new LogicException(sprintf(
                'The panel "%s" has passkeys, but the users of its guard "%s" are %s, not the user model of laravel/passkeys (%s): a passkey would log in the user of the same id in another table. Give the panel a guard on %4$s, or turn its passkeys off.',
                $this->panel,
                is_string($guard) ? $guard : '',
                is_string($model) ? $model : 'not an Eloquent model',
                $passkeysModel ?? 'none',
            ));
        }
    }

    /**
     * Moves the routes of the site registered before Panneau's, outside Panneau's path, after
     * them: a page route of the site such as `/{page}` would catch `/panneau`, when the site
     * registers its routes first (a `RouteServiceProvider` listed before the provider that
     * loads Panneau's). Routes of the site under Panneau's path, with the prefix of the
     * caller's group, keep their precedence. A collection of another class (cached routes, a
     * router's own) is left as it is.
     *
     * @param  list<Route>  $before
     */
    private function moveSiteRoutesAfter(Router $router, array $before, string $prefix): void
    {
        $routes = $router->getRoutes();
        if ($prefix === '' || $before === [] || get_class($routes) !== RouteCollection::class) {
            return;
        }
        $outside = array_filter($before, function (Route $route) use ($prefix): bool {
            $uri = trim($route->uri(), '/');

            return $uri !== $prefix && ! str_starts_with($uri, $prefix.'/');
        });
        if ($outside === []) {
            return;
        }
        $moved = array_flip(array_map(spl_object_id(...), $outside));
        $collection = new RouteCollection;
        foreach ($routes->getRoutes() as $route) {
            if (! isset($moved[spl_object_id($route)])) {
                $collection->add($route);
            }
        }
        foreach ($outside as $route) {
            $collection->add($route);
        }
        $router->setRoutes($collection);
    }

    public function uploadRoutes(): void
    {
        $this->declaresOnTheDefaultPanel(__FUNCTION__);
        $this->apiGroup(fn (Router $router) => $this->registerUploadRoutes($router));
    }

    public function resourceRoutes(?array $resources = null, ?array $only = null): void
    {
        if ($resources === []) {
            throw new InvalidArgumentException('No resources to register routes for: pass null for all of them.');
        }
        $only ??= self::RESOURCE_ROUTES;
        $unknown = array_diff($only, self::RESOURCE_ROUTES);
        if (count($unknown) > 0) {
            throw new InvalidArgumentException(sprintf(
                'No resource route "%s": use %s.',
                implode('", "', $unknown),
                implode(', ', self::RESOURCE_ROUTES),
            ));
        }

        $this->apiGroup(fn (Router $router) => $this->registerResourceRoutes($router, $resources, $only));
    }

    /**
     * A group of API routes in the caller's group, named `panneau.api.*` (`panneau.<id>.api.*`
     * for another panel), with their errors rendered as problems, and the current context, after
     * the middleware of the caller's group (which authenticates). Another panel is made current
     * first.
     *
     * @param  Closure(Router): void  $routes
     */
    private function apiGroup(Closure $routes): void
    {
        $panel = $this->container()->make(Panels::class)->get($this->panel);
        $router = $this->container()->make(Router::class);
        $before = $router->getRoutes()->getRoutes();
        $router->group(
            [
                'as' => $panel->routeName('api.'),
                'middleware' => [...($panel->isDefault() ? [] : [$panel->middleware()]), RenderProblems::class, ResolveContext::class],
            ],
            $routes,
        );
        $this->putPanelFirst($router, $before, $panel);
    }

    /**
     * Makes the middleware that makes another panel current the first one of the routes
     * registered since `$before`, before the middleware of the caller's groups: a
     * `panneau.auth` of the caller must ask the door of this panel, with its guard (decision
     * 0033).
     *
     * @param  list<Route>  $before
     */
    private function putPanelFirst(Router $router, array $before, Panel $panel): void
    {
        if ($panel->isDefault()) {
            return;
        }
        $known = array_flip(array_map(spl_object_id(...), $before));
        foreach ($router->getRoutes()->getRoutes() as $route) {
            if (isset($known[spl_object_id($route)])) {
                continue;
            }
            $action = $route->getAction();
            $middleware = is_array($action['middleware'] ?? null) ? $action['middleware'] : (isset($action['middleware']) ? [$action['middleware']] : []);
            $action['middleware'] = [$panel->middleware(), ...array_values(array_filter($middleware, fn (mixed $name): bool => $name !== $panel->middleware()))];
            $route->setAction($action);
        }
    }

    /**
     * @param  list<string>|null  $resources
     * @param  list<string>  $only
     */
    private function registerResourceRoutes(Router $router, ?array $resources, array $only): void
    {
        $routes = [
            'index' => fn () => $router->get('resources/{resource}', [ResourceController::class, 'index'])->name('resources.index'),
            'store' => fn () => $router->post('resources/{resource}', [ResourceController::class, 'store'])->name('resources.store'),
            'actions' => fn () => $router->post('resources/{resource}/actions/{action}', ActionController::class)->name('resources.actions'),
            'check' => fn () => $router->post('resources/{resource}/fields/{field}/check', FieldCheckController::class)->name('resources.fields.check'),
            // Before the item's route, which would read `aggregate` as an id
            'aggregate' => fn () => $router->get('resources/{resource}/aggregate', AggregateController::class)
                ->middleware(ThrottleRequests::using(AggregateController::RATE_LIMITER))
                ->name('resources.aggregate'),
            // The item, and what its page reads (panneau-js decision 0123): its header and the
            // data of its widgets
            'show' => fn () => [
                $router->get('resources/{resource}/{id}', [ResourceController::class, 'show'])->name('resources.show'),
                $router->get('resources/{resource}/{id}/header', [ResourceController::class, 'header'])->name('resources.header'),
                $router->get('resources/{resource}/{id}/widgets/{widget}', ItemWidgetController::class)->name('resources.widgets.show'),
            ],
            'update' => fn () => $router->patch('resources/{resource}/{id}', [ResourceController::class, 'update'])->name('resources.update'),
            'destroy' => fn () => $router->delete('resources/{resource}/{id}', [ResourceController::class, 'destroy'])->name('resources.destroy'),
            'duplicate' => fn () => $router->post('resources/{resource}/{id}/duplicate', [ResourceController::class, 'duplicate'])->name('resources.duplicate'),
        ];
        foreach ($routes as $name => $register) {
            if (! in_array($name, $only, true)) {
                continue;
            }
            $registered = $register();
            if ($resources === null) {
                continue;
            }
            foreach (is_array($registered) ? $registered : [$registered] as $route) {
                $route->where('resource', implode('|', array_map(fn (string $id): string => preg_quote($id, '#'), $resources)));
            }
        }
    }

    private function registerUploadRoutes(Router $router): void
    {
        if (! $this->container()->make(Uploads::class)->enabled()) {
            return;
        }
        $router->post('uploads/sign', [UploadController::class, 'sign'])->name('uploads.sign');
        $router->post('uploads/{upload}/complete', [UploadController::class, 'complete'])->name('uploads.complete');
    }

    public function bootConfig(?Authenticatable $user = null, bool $withDefinition = true, ?string $path = null): array
    {
        return $this->inPanel(fn (): array => $this->buildBootConfig($user, $withDefinition, $path));
    }

    /**
     * @return array<string, mixed>
     */
    private function buildBootConfig(?Authenticatable $user, bool $withDefinition, ?string $path): array
    {
        $definition = $this->container()->make(DefinitionBuilder::class);
        $basePath = trim((string) $this->container()->make(Panels::class)->config('path', 'panneau'), '/');
        // Before the definition, for the login page of the app
        $auth = $definition->auth();
        if ($withDefinition) {
            $withDefinition = $this->resolvePathContext($user, $path);
        }

        return array_filter([
            'protocol' => DefinitionBuilder::PROTOCOL_VERSION,
            'apiBaseUrl' => $definition->apiBaseUrl(),
            'basePath' => '/'.$basePath,
            'locale' => $this->container()->make(Application::class)->getLocale(),
            'definition' => $withDefinition ? $definition->build($user) : null,
            'auth' => $auth,
            'loginUrl' => $auth['loginUrl'],
        ], fn (mixed $value): bool => $value !== null);
    }

    public function definition(?Authenticatable $user = null): array
    {
        return $this->inPanel(fn (): array => $this->container()->make(DefinitionBuilder::class)->build($user));
    }

    /**
     * Runs a closure in the panel of this instance: an instance answers for its own panel,
     * whichever panel is current (decision 0033).
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    private function inPanel(Closure $callback): mixed
    {
        return $this->container()->make(Panels::class)->using($this->panel, fn () => $callback());
    }

    /**
     * The MCP server and the uploads stay on the default panel in the first version (decision
     * 0033).
     */
    private function declaresOnTheDefaultPanel(string $method): void
    {
        if ($this->panel !== Panel::DEFAULT) {
            throw new LogicException(sprintf('Panneau::panel(\'%s\')->%s() isn\'t supported: the MCP server and direct uploads are the default panel\'s.', $this->panel, $method));
        }
    }

    /**
     * Fills the current context with the values of the prefix of a path of the app, checked for
     * the user, with the defaults of the params without a value: the definition of the boot
     * config is built for them. False when the user can't use a value: the app fetches the
     * definition, and gets the `403` context problem.
     */
    private function resolvePathContext(?Authenticatable $user, ?string $path): bool
    {
        $registry = $this->container()->make(ContextRegistry::class);
        if (! $registry->declared()) {
            return true;
        }
        try {
            $this->container()->make(ContextResolver::class)->resolve(
                ContextResolver::parsePath($path ?? '', $registry->params($user)),
                $user,
                $this->container()->make(Request::class),
            );
        } catch (ContextRefusedException) {
            return false;
        }

        return true;
    }
}
