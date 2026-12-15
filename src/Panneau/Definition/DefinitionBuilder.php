<?php

namespace Panneau\Definition;

use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Routing\Router;
use LogicException;
use Panneau\Actions\Action;
use Panneau\Actions\ClientAction;
use Panneau\Actions\DeleteAction;
use Panneau\Actions\FlowAction;
use Panneau\Agents\Connections;
use Panneau\Aggregates\ResourceAggregates;
use Panneau\Auth\AdminUsers;
use Panneau\Auth\Authorizer;
use Panneau\Context\ContextResolver;
use Panneau\Contracts\ActionDeclaration;
use Panneau\Dashboard\Dashboard;
use Panneau\Fields\Field;
use Panneau\Fields\Group;
use Panneau\Fields\Relation;
use Panneau\Fields\Repeater;
use Panneau\Flows\Flow;
use Panneau\Flows\FlowAbilities;
use Panneau\Flows\FlowRegistry;
use Panneau\Flows\FlowStep;
use Panneau\Flows\Step;
use Panneau\Layout\Node;
use Panneau\Navigation\Navigation;
use Panneau\Panels\Panels;
use Panneau\Resources\Open;
use Panneau\Resources\Resource;
use Panneau\Resources\ResourceRegistry;
use Panneau\Resources\ResourceType;

/**
 * Builds the protocol's definition from the registered resources and the config.
 */
final class DefinitionBuilder
{
    /**
     * The version of the protocol this package implements.
     */
    public const PROTOCOL_VERSION = 1;

    /**
     * The id of the resource of users, where clients look for the user's profile.
     */
    private const USERS_RESOURCE = 'users';

    /**
     * Field types shown as columns when a list declares none.
     */
    private const DEFAULT_COLUMN_TYPES = ['text', 'email', 'url', 'slug', 'number', 'boolean', 'date', 'datetime', 'time', 'select', 'color', 'tel', 'range', 'duration', 'tags', 'country', 'region', 'daterange', 'money', 'address'];

    public function __construct(
        private readonly ResourceRegistry $resources,
        private readonly Authorizer $authorizer,
        private readonly Config $config,
        private readonly Panels $panels,
        private readonly Application $app,
        private readonly Navigation $navigation,
        private readonly ContextResolver $context,
        private readonly Dashboard $dashboard,
        private readonly InterfaceLocales $interfaceLocales,
        private readonly ResourceAggregates $aggregates,
        private readonly FlowRegistry $flows,
        private readonly FlowAbilities $flowAbilities,
    ) {}

    /**
     * The definition for a user, in the current locale, with their abilities, and for the values
     * of the current context.
     *
     * @return array<string, mixed>
     */
    public function build(?Authenticatable $user = null): array
    {
        $logo = $this->logo();
        $definition = [
            'protocol' => self::PROTOCOL_VERSION,
            'name' => $this->name(),
            // Left out without a logo, so that definitions stay as they were
            ...($logo !== null ? ['logo' => $logo] : []),
            'locale' => $this->app->getLocale(),
            'locales' => $this->locales(),
            'api' => ['baseUrl' => $this->apiBaseUrl()],
            'resources' => array_map(fn (Resource $resource): array => $this->resource($resource, $user), $this->resources->all()),
        ];
        // Left out without a switcher, so that definitions stay as they were
        $interfaceLocales = $this->interfaceLocales();
        if ($interfaceLocales !== []) {
            $definition['interfaceLocales'] = $interfaceLocales;
        }
        // Left out when there are none, so that definitions stay as they were
        $declared = $this->navigation->declaredPages($user);
        $pages = $this->navigation->pages($user, $declared);
        // The widgets of the dashboard pages (panneau-js decision 0084)
        $dashboards = $this->navigation->dashboardPages($user, $declared);
        // How each dashboard page with params resolves them: ambiguous or missing throws
        $this->dashboard->checkPageResolutions($dashboards);
        foreach ($this->dashboard->pagesDefinition($user, $dashboards) as $id => $pageWidgets) {
            $pages[$id]['widgets'] = $pageWidgets;
        }
        $widgets = $this->dashboard->homeDefinition($user, $dashboards);
        // With widgets, the home page is the dashboard, unless the project declares its own
        if ($widgets !== [] && ! isset($pages['home'])) {
            $pages['home'] = ['component' => 'dashboard'];
        }
        $pages = $this->checkedParents($definition['resources'], $pages);
        if ($pages !== []) {
            $definition['pages'] = $pages;
        }
        $menus = $this->menus($user, $pages);
        if ($menus !== []) {
            $definition['menus'] = $menus;
        }
        if ($widgets !== []) {
            $definition['dashboard'] = ['widgets' => $widgets];
        }
        // Left out without flows, so that definitions stay as they were
        $flows = $this->flows($user);
        if ($flows !== []) {
            $definition['flows'] = $flows;
        }
        $definition['auth'] = $this->auth();
        // Without it, the app doesn't call GET /search, which doesn't exist. Nor when no resource
        // is in the global search, or the user can list none of those: it would find nothing
        // (#319). Without a user, the abilities aren't the user's: the resources decide alone
        $searchable = array_filter(
            $definition['resources'],
            fn (array $resource): bool => ($resource['features']['search'] ?? false) === true
                && ($user === null || ($resource['abilities']['viewAny'] ?? false) === true),
        );
        $definition['search'] = ['enabled' => (bool) $this->panels->config('search.enabled', true) && $searchable !== []];
        // Direct uploads and the agents are the default panel's (decision 0033)
        if ($this->config->get('panneau.uploads.enabled') && $this->panels->current()->isDefault()) {
            // Direct uploads to the disk, as well as files sent through the API.
            $definition['uploads'] = ['mode' => 'presigned'];
        }
        // Left out without a context, so that definitions stay as they were
        $context = $this->context->definition($user);
        if ($context !== null) {
            $definition['context'] = $context;
        }
        $definition['resources'] = $this->checkedOpenPages($definition['resources'], $pages);
        $theme = $this->theme();
        if ($theme !== null) {
            $definition['theme'] = $theme;
        }
        // Left out when the MCP server is off, so that definitions stay as they were
        $agents = $user !== null ? $this->agents($user) : null;
        if ($agents !== null) {
            $definition['agents'] = $agents;
        }
        $definition['user'] = $user !== null ? $this->user($user) : null;

        // The lists of block types that repeat, sent once (panneau-js decision 0094)
        return BlockTypeSets::share($definition);
    }

    /**
     * The menus of the app shell for a user, by name: `panneau.menus`, then those of
     * `Panneau::menu()`. Resource classes become ids, and references to resources and pages
     * are checked: a typo would leave the entry out of the menu.
     *
     * @param  array<string, array<string, mixed>>  $pages
     * @return array<string, list<array<string, mixed>>>
     */
    private function menus(?Authenticatable $user, array $pages): array
    {
        $menus = [];
        foreach ($this->navigation->menus($user) as $name => $items) {
            $menus[$name] = $this->menuItems($name, $items, $pages);
        }

        return $menus;
    }

    /**
     * Items of a menu, checked, with resource ids. Items of the types of plugins are left as
     * they are.
     *
     * @param  list<array<string, mixed>>  $items
     * @param  array<string, array<string, mixed>>  $pages
     * @return list<array<string, mixed>>
     */
    private function menuItems(string $menu, array $items, array $pages): array
    {
        return array_map(function (array $item) use ($menu, $pages): array {
            switch ($item['type']) {
                case 'resource':
                    $reference = $item['resource'] ?? null;
                    $resource = is_string($reference) ? $this->resources->resolve($reference) : null;
                    if ($resource === null) {
                        throw new LogicException(sprintf('The menu "%s" links to the resource %s, which is not registered.', $menu, json_encode($reference)));
                    }
                    $item['resource'] = $resource->id();
                    break;
                case 'page':
                    $page = $item['page'] ?? null;
                    if (! is_string($page) || ! isset($pages[$page])) {
                        throw new LogicException(sprintf('The menu "%s" links to the page %s, which is not declared in panneau.pages or with Panneau::pages().', $menu, json_encode($page)));
                    }
                    if (($pages[$page]['params'] ?? []) !== []) {
                        throw new LogicException(sprintf('The menu "%s" links to the page "%s", which has params: a page about one thing can\'t be in a menu.', $menu, $page));
                    }
                    break;
                case 'flow':
                    $item['flow'] = $this->checkedFlow($item['flow'] ?? null, sprintf('The menu "%s"', $menu));
                    break;
                case 'link':
                    if (! is_string($item['url'] ?? null)) {
                        throw new LogicException(sprintf('The menu "%s" has a link without a URL: %s.', $menu, json_encode($item)));
                    }
                    break;
                case 'group':
                    if (isset($item['children']) && is_array($item['children'])) {
                        $item['children'] = $this->menuItems($menu, $item['children'], $pages);
                    }
                    break;
            }

            return $item;
        }, $items);
    }

    /**
     * The guided flows of the panel for a user (panneau-js decision 0132): their steps, with the
     * fields of each, and whether the user can start them. Empty when there are none.
     *
     * @return list<array<string, mixed>>
     */
    public function flows(?Authenticatable $user): array
    {
        if ($this->flows->isEmpty()) {
            return [];
        }
        if ($this->config->get('panneau.flows.enabled') !== true) {
            throw new LogicException('Flows are registered with Panneau::flows(), but panneau.flows.enabled is off: turn it on, for their routes and the table of their runs.');
        }

        return array_values(array_map(function (Flow $flow) use ($user): array {
            $definition = ['id' => $flow->id(), 'label' => $flow->label()];
            foreach (['icon' => $flow->icon(), 'description' => $flow->description()] as $key => $value) {
                if ($value !== null) {
                    $definition[$key] = $value;
                }
            }
            if (! $flow->resumable()) {
                $definition['resumable'] = false;
            }
            $definition['steps'] = array_map(fn (Step $step): array => $this->flowStep($step, $user), $this->flows->steps($flow));
            $definition['abilities'] = ['start' => $this->flowAbilities->canStart($user, $flow)];

            return $definition;
        }, $this->flows->all()));
    }

    /**
     * A step of a flow in the definition.
     *
     * @return array<string, mixed>
     */
    private function flowStep(Step $step, ?Authenticatable $user): array
    {
        $definition = ['id' => $step->id(), 'label' => $step->getLabel()];
        if ($step->getDescription() !== null) {
            $definition['description'] = $step->getDescription();
        }
        $fields = $this->flowAbilities->fields($step);
        $component = $step instanceof FlowStep ? $step->component() : null;
        if ($component !== null) {
            $definition['component'] = $component;
        }
        if ($fields !== [] || $component === null) {
            $definition['fields'] = array_map(fn (Field $field): array => $this->field($field, $user), $fields);
        }
        $layout = $this->flowAbilities->layout($step);
        if ($layout !== []) {
            $definition['layout'] = array_map(fn (Node $node): array => $node->toDefinition(), $layout);
        }
        if ($step->isOptional()) {
            $definition['optional'] = true;
        }
        if ($step->getSubmitLabel() !== null) {
            $definition['submitLabel'] = $step->getSubmitLabel();
        }

        return $definition;
    }

    /**
     * A flow named by a menu entry, a widget, an action or `createFlows()`, by class or by id,
     * checked: its id.
     */
    private function checkedFlow(mixed $flow, string $where): string
    {
        $id = is_string($flow) ? Flow::idOf($flow) : null;
        if ($id === null || $this->flows->find($id) === null) {
            throw new LogicException(sprintf('%s names the flow %s, which is not registered with Panneau::flows().', $where, json_encode($flow)));
        }

        return $id;
    }

    /**
     * The `parent` of resources and pages (panneau-js decision 0093), checked as the protocol's
     * `lintDefinition()` checks it: a page of `pages` that a link leads to (neither `home` nor a
     * page with `params`), or for a page, a registered resource, whose class becomes its id, and
     * no chain that comes back to where it started. The app would stop the chain without a word.
     * A page that a closure leaves out for a user is missing for them too: hide it with
     * `Page::can()`, which keeps it in the definition.
     *
     * @param  list<array<string, mixed>>  $resources
     * @param  array<string, array<string, mixed>>  $pages
     * @return array<string, array<string, mixed>>
     */
    private function checkedParents(array $resources, array $pages): array
    {
        $checkPage = function (string $parent, string $child) use ($pages): void {
            if (! isset($pages[$parent])) {
                throw new LogicException(sprintf('%s has the parent "%s", which is not a page declared in panneau.pages or with Panneau::pages().', $child, $parent));
            }
            if ($parent === 'home') {
                throw new LogicException(sprintf('%s has the parent "home": the home page is never a parent.', $child));
            }
            if (($pages[$parent]['params'] ?? []) !== []) {
                throw new LogicException(sprintf('%s has the parent "%s", which has params: no link leads to a page about one thing.', $child, $parent));
            }
        };
        // Each resource and page by a key, and the key of its parent
        $parentOf = [];
        foreach ($resources as $resource) {
            if (isset($resource['parent'])) {
                $checkPage($resource['parent'], sprintf('The resource "%s"', $resource['id']));
                $parentOf['resource:'.$resource['id']] = 'page:'.$resource['parent'];
            }
        }
        foreach ($pages as $id => $page) {
            $parent = $page['parent'] ?? null;
            if (is_string($parent)) {
                if ($parent === $id) {
                    throw new LogicException(sprintf('The page "%s" is not its own parent.', $id));
                }
                $checkPage($parent, sprintf('The page "%s"', $id));
                $parentOf['page:'.$id] = 'page:'.$parent;
            } elseif (is_array($parent)) {
                $resource = is_string($parent['resource'] ?? null) ? $this->resources->resolve($parent['resource']) : null;
                if ($resource === null) {
                    throw new LogicException(sprintf('The page "%s" has the parent resource %s, which is not registered.', $id, json_encode($parent['resource'] ?? null)));
                }
                $pages[$id]['parent'] = ['resource' => $resource->id()];
                $parentOf['page:'.$id] = 'resource:'.$resource->id();
            }
        }
        foreach (array_keys($parentOf) as $start) {
            $chain = [$start];
            $current = $parentOf[$start];
            while (isset($parentOf[$current]) && $current !== $start && ! in_array($current, $chain, true)) {
                $chain[] = $current;
                $current = $parentOf[$current];
            }
            if ($current === $start) {
                $names = array_map(fn (string $key): string => '"'.explode(':', $key, 2)[1].'"', [...$chain, $start]);
                throw new LogicException(sprintf('The parents of the %s come back to it: %s.', str_replace(':', ' "', $start).'"', implode(' → ', $names)));
            }
        }

        return $pages;
    }

    /**
     * The theme of the admin, from `panneau.theme`, in the shape of the protocol's
     * `DefinitionTheme`: null when nothing is set. Null values and empty arrays are left out,
     * so that an empty map isn't sent as a JSON list.
     *
     * @return array<string, mixed>|null
     */
    public function theme(): ?array
    {
        $theme = $this->panels->config('theme');
        if (! is_array($theme)) {
            return null;
        }
        $theme = self::withoutEmptyValues($theme);

        return count($theme) > 0 ? $theme : null;
    }

    /**
     * The `auth` of the definition and of the boot config. The login and logout URLs are those
     * of the site, in `external` mode.
     *
     * In `panneau` mode, `account` is set (the account page, panneau-js decision 0050), and
     * `passwordReset`, `emailVerification`, `twoFactor` and `passkeys` when they are on (decisions
     * 0048, 0049 and 0051), and `invitations` (decision 0038 of this package).
     *
     * @return array{mode: 'external'|'panneau', loginUrl: string|null, logoutUrl: string|null, account?: true, passwordReset?: true, emailVerification?: true, invitations?: true, twoFactor?: true, passkeys?: true, providers?: list<array{id: string, label: string, url: string, icon?: string}>}
     */
    public function auth(): array
    {
        $mode = $this->panels->config('auth.mode') === 'panneau' ? 'panneau' : 'external';
        $loginUrl = $this->panels->config('auth.login_url');
        $logoutUrl = $this->panels->config('auth.logout_url');
        $auth = [
            'mode' => $mode,
            'loginUrl' => $mode === 'external' && is_string($loginUrl) ? $loginUrl : null,
            'logoutUrl' => $mode === 'external' && is_string($logoutUrl) && $logoutUrl !== '' ? $logoutUrl : null,
        ];
        if ($mode === 'panneau') {
            $auth['account'] = true;
        }
        if ($mode === 'panneau' && $this->panels->config('auth.password_reset') === true) {
            $auth['passwordReset'] = true;
        }
        if ($mode === 'panneau' && $this->panels->config('auth.email_verification') === true) {
            $auth['emailVerification'] = true;
        }
        if ($mode === 'panneau' && $this->panels->config('auth.invitations') === true) {
            $auth['invitations'] = true;
        }

        if ($mode === 'panneau' && $this->panels->config('auth.two_factor') === true) {
            $auth['twoFactor'] = true;
        }
        if ($mode === 'panneau' && $this->panels->config('auth.passkeys') === true) {
            $auth['passkeys'] = true;
        }
        $providers = $mode === 'panneau' ? $this->providers() : [];
        if ($providers !== []) {
            $auth['providers'] = $providers;
        }

        return $auth;
    }

    /**
     * The OAuth providers of `panneau.auth.providers` (panneau-js decision 0052), with the URL that
     * starts their login, under the API.
     *
     * @return list<array{id: string, label: string, url: string, icon?: string}>
     */
    private function providers(): array
    {
        $configured = $this->panels->config('auth.providers', []);
        $providers = [];
        foreach (is_array($configured) ? $configured : [] as $id => $settings) {
            $settings = is_array($settings) ? $settings : [];
            $provider = [
                'id' => (string) $id,
                'label' => is_string($settings['label'] ?? null) ? $settings['label'] : ucfirst((string) $id),
                'url' => rtrim($this->apiBaseUrl(), '/').'/auth/providers/'.rawurlencode((string) $id).'/redirect',
            ];
            if (is_string($settings['icon'] ?? null)) {
                $provider['icon'] = $settings['icon'];
            }
            $providers[] = $provider;
        }

        return $providers;
    }

    /**
     * @return array<string, mixed>
     */
    public function user(Authenticatable $user): array
    {
        $name = $this->userProperty($user, 'name');
        $email = $this->userProperty($user, 'email');

        $definition = array_filter([
            'id' => (string) $user->getAuthIdentifier(),
            'name' => is_string($name) ? $name : (is_string($email) ? $email : ''),
            'email' => is_string($email) ? $email : null,
            'abilities' => ['panneau.view' => true],
        ], fn (mixed $value): bool => $value !== null);

        // Without `auth.account`, the app links the user's name to their item in the resource
        // `users`. A user it can't open there has no link: `null` (#202).
        $resource = $this->resources->find(self::USERS_RESOURCE);
        if ($resource !== null) {
            $definition['resource'] = $this->reachesItem($user, $resource) ? $resource->id() : null;
        }

        return $definition;
    }

    /**
     * Whether the user is an item of the resource they can open and edit: inside its scope, and
     * allowed to `view` and `update` it, as `GET` and `PATCH` of the item check.
     */
    private function reachesItem(Authenticatable $user, Resource $resource): bool
    {
        $request = $this->app->make('request');
        $item = $this->resources->repository($resource)->find((string) $user->getAuthIdentifier(), $resource->repositoryScope($request));

        return $item !== null
            && $this->authorizer->allowsItem($user, $resource, 'view', $item)
            && $this->authorizer->allowsItem($user, $resource, 'update', $item);
    }

    /**
     * How the user is named to them outside the app, as on the consent page of OAuth: their
     * email, else their name, else their id, read as `user()` reads them (#305).
     */
    public function userLabel(Authenticatable $user): string
    {
        return $this->userProperty($user, 'email') ?? $this->userProperty($user, 'name') ?? (string) $user->getAuthIdentifier();
    }

    /**
     * The name or the email of a user, read by the `UserStore` of `panneau.auth.user_store`: an
     * attribute, or a public method without parameters, by default (#305, decision 0041).
     */
    private function userProperty(Authenticatable $user, string $property): ?string
    {
        $store = $this->app->make(AdminUsers::class)->store();

        return $property === 'email' ? $store->email($user) : $store->name($user);
    }

    public function name(): string
    {
        $name = $this->panels->config('name') ?? $this->config->get('app.name');

        return is_string($name) ? $name : 'Panneau';
    }

    /**
     * The URL of the image of the site's logo, which the shell draws instead of the first letter
     * of the name: `panneau.logo`, a path or an absolute URL.
     */
    public function logo(): ?string
    {
        $logo = $this->panels->config('logo');

        return is_string($logo) && $logo !== '' ? $logo : null;
    }

    /**
     * The locales of localized fields: `panneau.locales`, or the app's locale.
     *
     * @return list<string>
     */
    public function locales(): array
    {
        $locales = $this->panels->config('locales');
        if (is_array($locales) && count($locales) > 0) {
            return array_values(array_map(strval(...), $locales));
        }

        return [$this->app->getLocale()];
    }

    /**
     * The languages of the interface of `panneau.interface_locales` (panneau-js decision 0083),
     * with the URL that switches to each, under the API. None with fewer than two.
     *
     * @return list<array{locale: string, label: string, url: string}>
     */
    public function interfaceLocales(): array
    {
        $locales = [];
        foreach ($this->interfaceLocales->all() as $locale => $label) {
            $locales[] = [
                'locale' => $locale,
                'label' => $label,
                'url' => rtrim($this->apiBaseUrl(), '/').'/locale/'.rawurlencode($locale),
            ];
        }

        return $locales;
    }

    /**
     * The agents of the user (decision 0029): the absolute URL of the MCP server, without the
     * prefix of a context, when `panneau.agents.mcp.enabled` is on, `Panneau::mcpRoutes()`
     * registered it, and the user passes `usePanneauAgents` when the project defines it, with
     * `tokens`: whether the account can make a personal token for it, `oauth` when the server
     * accepts OAuth, and `helpUrl`, the site's own instructions to connect an agent, when
     * `panneau.agents.mcp.help_url` is set (panneau-js decision 0135). Null otherwise.
     *
     * @return array{mcp: array{url: string, tokens: bool, oauth?: true, helpUrl?: string}}|null
     */
    public function agents(Authenticatable $user): ?array
    {
        if ($this->config->get('panneau.agents.mcp.enabled') !== true || ! $this->panels->current()->isDefault()) {
            return null;
        }
        $router = $this->app->make(Router::class);
        if (! $router->has('panneau.mcp')) {
            return null;
        }
        $gate = $this->app->make(Gate::class)->forUser($user);
        if ($gate->has('usePanneauAgents') && $gate->denies('usePanneauAgents')) {
            return null;
        }

        $mcp = [
            'url' => $this->app->make(UrlGenerator::class)->route('panneau.mcp', [], true),
            'tokens' => $this->app->make(Connections::class)->canCreateTokens($user),
        ];
        // Absent means false: only sent when the server accepts OAuth
        if ($this->acceptsOAuth($router)) {
            $mcp['oauth'] = true;
        }
        $help = $this->config->get('panneau.agents.mcp.help_url');
        if (is_string($help) && trim($help) !== '') {
            $mcp['helpUrl'] = trim($help);
        }

        return ['mcp' => $mcp];
    }

    /**
     * Whether the MCP server accepts OAuth: `panneau.agents.mcp.oauth.enabled` made
     * `Panneau::mcpRoutes()` register the routes a client needs to connect with the address
     * alone: the metadata, the registration of the client, and Passport's authorization and
     * token. Both, since the routes of laravel/mcp can be another server's.
     */
    private function acceptsOAuth(Router $router): bool
    {
        return $this->config->get('panneau.agents.mcp.oauth.enabled') === true
            && $router->has(['mcp.oauth.protected-resource.nested', 'mcp.oauth.register', 'passport.authorizations.authorize', 'passport.token']);
    }

    public function apiBaseUrl(): string
    {
        $url = $this->panels->config('api.base_url');

        $path = trim((string) $this->panels->config('path', 'panneau'), '/');

        return is_string($url) ? $url : ($path !== '' ? '/'.$path : '').'/api';
    }

    /**
     * A resource in the definition, with the abilities of a user.
     *
     * @return array<string, mixed>
     */
    public function resource(Resource $resource, ?Authenticatable $user = null): array
    {
        $fields = $resource->allFields();
        $definition = ['id' => $resource->id()];
        if ($resource->kind() !== null) {
            $definition['kind'] = $resource->kind();
        }
        $definition['label'] = ['singular' => $resource->singularLabel(), 'plural' => $resource->pluralLabel()];
        foreach (['description' => $resource->description(), 'help' => $resource->help(), 'icon' => $resource->icon(), 'parent' => $resource->parent(), 'itemTitle' => $resource->itemTitle(), 'itemSubtitle' => $resource->itemSubtitle(), 'itemImage' => $resource->itemImage(), 'itemStatus' => $resource->itemStatus()] as $key => $value) {
            if ($value !== null) {
                $definition[$key] = $value;
            }
        }
        // Always written: its default changed in panneau-js decision 0082, and `@panneau/*` before it
        // opens items in the panel without it
        $definition['open'] = self::checkedOpen($resource, $resource->open());
        // The page of an item (panneau-js decision 0123): left out when it has nothing to say
        $show = $this->checkedShow($resource, $definition['open'], $user);
        if ($show !== null) {
            $definition['show'] = $show;
        }
        // Left out when it is the default, so that definitions stay as they were
        $itemActions = self::checkedItemActions($resource, $resource->itemActions());
        if ($itemActions !== null) {
            $definition['itemActions'] = $itemActions;
        }
        // A duplication that lists a relation the repository can't copy throws here, when the
        // admin loads, rather than on a click
        $this->resources->duplication($resource);
        $definition['fields'] = array_map(fn (Field $field): array => $this->field($field, $user), $fields);
        $types = $resource->resourceTypes();
        if (count($types) > 0) {
            $definition['types'] = array_map(fn (ResourceType $type): array => $this->resourceType($resource, $type, $user), $types);
        }

        $form = [];
        $layout = $resource->formLayout();
        if (count($layout) > 0) {
            $form['layout'] = array_map(fn (Node $node): array => $node->toDefinition(), $layout);
        }
        if ($resource->languageSwitch()) {
            $form['languageSwitch'] = true;
        }
        if (count($form) > 0) {
            $definition['form'] = $form;
        }

        $list = $this->resources->list($resource)->toDefinition(
            $this->resources->searchable($resource),
            $this->resources->cursorPaginated($resource),
        );
        $list['columns'] ??= $this->defaultColumns($resource);
        if (isset($list['filters']) && is_array($list['filters'])) {
            $list['filters'] = array_map(fn (array $filter): array => $this->resolveResource($filter), $list['filters']);
        }
        // What the user can aggregate (panneau-js decision 0084): without the fields they can't see
        $aggregates = $this->aggregates->definition($resource, $user);
        if ($aggregates !== null) {
            $list['aggregates'] = $aggregates;
        }
        $definition['list'] = $list;

        $abilities = $this->authorizer->resourceAbilities($user, $resource);
        $actions = array_map(
            fn (ActionDeclaration $action): array => $this->action($action, $user, $abilities['viewAny'], $resource),
            $this->resources->actions($resource),
        );
        // A user who can't delete any item (the policy's `deleteAny()`): the built-in `delete`,
        // declared or not, can't run, so lists have no "Delete" (panneau-js decision 0046).
        if (in_array('delete', $itemActions ?? Resource::ITEM_ACTIONS, true)
            && ! $this->authorizer->allowsDeleteAny($user, $resource)) {
            $declared = array_search('delete', array_column($actions, 'id'), true);
            if ($declared === false) {
                $actions[] = ['id' => 'delete', 'kind' => 'server', 'scope' => ['item', 'selection'], 'abilities' => ['run' => false]];
            } else {
                $actions[$declared]['abilities'] = ['run' => false];
            }
        }
        // A resource with a trash: its delete is undone by `restore`, so the app runs it without
        // a confirmation, unless it declares one (panneau-js decision 0063).
        if (in_array('delete', $itemActions ?? Resource::ITEM_ACTIONS, true) && $this->resources->hasTrash($resource)) {
            $declared = array_search('delete', array_column($actions, 'id'), true);
            if ($declared === false) {
                $actions[] = ['id' => 'delete', 'kind' => 'server', 'scope' => ['item', 'selection'], 'undoable' => true];
            } else {
                $actions[$declared]['undoable'] = true;
                // The confirmation of the built-in delete class, not one the resource chose
                if (($actions[$declared]['confirm'] ?? null) === true && $this->resources->action($resource, 'delete')::class === DeleteAction::class) {
                    unset($actions[$declared]['confirm']);
                }
            }
        }
        // A resource whose items have others that go with them: its delete offers them, from its
        // dry run (panneau-js decision 0137).
        if (in_array('delete', $itemActions ?? Resource::ITEM_ACTIONS, true) && count($resource->deletesWith()) > 0) {
            $declared = array_search('delete', array_column($actions, 'id'), true);
            if ($declared === false) {
                $actions[] = ['id' => 'delete', 'kind' => 'server', 'scope' => ['item', 'selection'], 'dryRun' => true, 'related' => true];
            } else {
                $actions[$declared]['dryRun'] = true;
                $actions[$declared]['related'] = true;
            }
        }
        if (count($actions) > 0) {
            $definition['actions'] = $actions;
        }
        // Left out without flows, so that definitions stay as they were
        $createFlows = array_map(
            fn (mixed $flow): string => $this->checkedFlow($flow, sprintf('The createFlows() of the resource "%s"', $resource->id())),
            $resource->createFlows(),
        );
        if ($createFlows !== []) {
            $definition['createFlows'] = $createFlows;
        }
        $definition['abilities'] = $abilities;
        // Widgets above the list (panneau-js decision 0084), for a user who can list it
        $summary = $abilities['viewAny'] ? $this->dashboard->summaryDefinition($user, $resource) : null;
        if ($summary !== null) {
            $definition['summary'] = $summary;
        }

        $features = $resource->features();
        $features['search'] = $this->resources->inGlobalSearch($resource);
        $definition['features'] = $features;

        $settings = $resource->settings();
        if (count($settings) > 0) {
            $definition['settings'] = $settings;
        }

        return $definition;
    }

    /**
     * A type of a resource in the definition (panneau-js decision 0077): its fields are those of
     * the resource for that type only, then its own. With what the user can't do: `create:
     * false` when they can't create items of the type.
     *
     * @return array<string, mixed>
     */
    private function resourceType(Resource $resource, ResourceType $type, ?Authenticatable $user): array
    {
        $definition = ['id' => $type->id(), 'label' => $type->label()];
        foreach (['description' => $type->description(), 'icon' => $type->icon()] as $key => $value) {
            if ($value !== null) {
                $definition[$key] = $value;
            }
        }
        $definition['fields'] = array_map(fn (Field $field): array => $this->field($field, $user), $resource->fieldsOfType($type));
        if (! $type->canCreate($user)) {
            $definition['abilities'] = ['create' => false];
        }

        return $definition;
    }

    /**
     * The pages that `open()` returns (panneau-js decision 0120), checked as the protocol's
     * `lintDefinition()` checks them: a page of `pages` with one param, for the item's id. For a
     * user who doesn't have the page (pages can be declared per user) or can't view it, the
     * resource opens its items with the `otherwise()` of its `Open`.
     *
     * @param  list<array<string, mixed>>  $resources
     * @param  array<string, array<string, mixed>>  $pages
     * @return list<array<string, mixed>>
     */
    private function checkedOpenPages(array $resources, array $pages): array
    {
        foreach ($resources as $index => $definition) {
            $open = $definition['open'] ?? null;
            if (! is_string($open) || ! str_starts_with($open, Open::PREFIX)) {
                continue;
            }
            $resource = $this->resources->find((string) $definition['id']);
            $target = $resource?->open();
            $otherwise = $target instanceof Open ? $target->getOtherwise() : 'edit';
            $page = $pages[substr($open, strlen(Open::PREFIX))] ?? null;
            if ($page === null || ($page['abilities']['view'] ?? true) === false) {
                $resources[$index]['open'] = $otherwise;

                continue;
            }
            $count = count($page['params'] ?? []);
            if ($count !== 1) {
                throw new LogicException(sprintf('The resource "%s" opens its items on the page "%s", which needs one param for the id of the item, not %d.', $definition['id'], substr($open, strlen(Open::PREFIX)), $count));
            }
        }

        return $resources;
    }

    /**
     * The `show` of a resource for a user (panneau-js decision 0123), checked: its widgets as
     * those of a dashboard; a `show()` configured on a resource whose items don't open their page,
     * which nobody would see; and a resource whose items open their page while no route of the
     * panel reads them (`Panneau::resourceRoutes()` without `show` for it), which the page
     * couldn't load.
     *
     * @return array<string, mixed>|null
     */
    private function checkedShow(Resource $resource, string $open, ?Authenticatable $user): ?array
    {
        if ($open !== 'show') {
            if ($this->dashboard->showOf($resource)->isConfigured()) {
                throw new LogicException(sprintf('The resource "%s" describes the page of its items (show()), but its items open with "%s": return "show" from open().', $resource->id(), $open));
            }

            return null;
        }
        $routes = $this->authorizer->resourceRoutes();
        if ($routes->any() && ! $routes->has($resource, 'show')) {
            throw new LogicException(sprintf('The items of the resource "%s" open their page (open() returns "show"), but no route reads them: register the "show" resource route for it.', $resource->id()));
        }

        return $this->dashboard->showDefinition($user, $resource);
    }

    /**
     * What `open()` returns, checked: a typo would leave the app on its default.
     */
    private static function checkedOpen(Resource $resource, mixed $open): string
    {
        if ($open instanceof Open) {
            return $open->toDefinition();
        }
        if (! is_string($open) || ! in_array($open, Resource::OPENS, true)) {
            throw new LogicException(sprintf('The resource "%s" opens its items with %s: open() returns "%s".', $resource->id(), json_encode($open), implode('" or "', Resource::OPENS)));
        }

        return $open;
    }

    /**
     * What `itemActions()` returns, checked: the app would ignore an id it doesn't know.
     *
     * @return list<string>|null
     */
    private static function checkedItemActions(Resource $resource, mixed $actions): ?array
    {
        if ($actions === null) {
            return null;
        }
        $unknown = is_array($actions) ? array_diff($actions, Resource::ITEM_ACTIONS) : [$actions];
        if (! is_array($actions) || $unknown !== []) {
            throw new LogicException(sprintf('The resource "%s" lists %s in itemActions(), which takes "%s".', $resource->id(), json_encode(array_values($unknown)), implode('", "', Resource::ITEM_ACTIONS)));
        }

        return array_values(array_map(strval(...), $actions));
    }

    /**
     * @return array<string, mixed>
     */
    public function action(ActionDeclaration $action, ?Authenticatable $user = null, bool $canViewResource = true, ?Resource $resource = null): array
    {
        $definition = $action->toDefinition();
        if ($action instanceof FlowAction) {
            $flow = $this->flows->find($this->checkedFlow($definition['flow'] ?? null, sprintf('The action "%s"', $action->id())));
            $definition['abilities'] = ['run' => $canViewResource && $flow !== null && $this->flowAbilities->canStart($user, $flow)];
        }
        if ($action instanceof Action || $action instanceof ClientAction) {
            $definition['abilities'] = ['run' => $canViewResource && $this->authorizer->allowsActionOnResource($user, $action, $resource)];
        }
        if (isset($definition['fields']) && is_array($definition['fields'])) {
            $definition['fields'] = array_map(fn (array $field): array => $this->nestedField($field), $definition['fields']);
        }

        return $definition;
    }

    /**
     * @return array<string, mixed>
     */
    private function field(Field $field, ?Authenticatable $user): array
    {
        $definition = $this->resolveFieldReferences($field->toDefinition());
        // What the user can't do with the field (panneau-js decision 0046)
        $abilities = $this->authorizer->fieldAbilities($user, $field);
        if ($abilities !== []) {
            $definition['abilities'] = $abilities;
        }

        return $definition;
    }

    /**
     * Turns the resource classes of relation, media, image and link fields into resource ids (one,
     * or a list for a media field that allows several libraries, or a link to several resources),
     * and the libraries of link fields, in nested fields too.
     *
     * @param  array<array-key, mixed>  $field
     * @return array<array-key, mixed>
     */
    private function resolveFieldReferences(array $field): array
    {
        if (in_array($field['type'] ?? null, ['relation', 'media', 'image', 'link'], true)) {
            $field = $this->resolveResource($field);
        }
        if (($field['type'] ?? null) === 'link' && isset($field['settings']['libraries']) && is_array($field['settings']['libraries'])) {
            $field['settings']['libraries'] = array_values(array_unique(array_map(
                fn (mixed $library): mixed => is_string($library) ? $this->resources->idOf($library) : $library,
                $field['settings']['libraries'],
            )));
        }
        if (isset($field['fields']) && is_array($field['fields'])) {
            $field['fields'] = array_map(fn (array $child): array => $this->nestedField($child), $field['fields']);
        }
        if (isset($field['types']) && is_array($field['types'])) {
            $field['types'] = array_map(function (array $type): array {
                $type['fields'] = array_map(fn (array $child): array => $this->nestedField($child), $type['fields'] ?? []);

                return $type;
            }, $field['types']);
        }

        return $field;
    }

    /**
     * A field inside a group, a block or an action: only fields at the top of a resource
     * check their value (`check`), since the check names a field of the resource.
     *
     * @param  array<array-key, mixed>  $field
     * @return array<array-key, mixed>
     */
    private function nestedField(array $field): array
    {
        unset($field['check']);

        return $this->resolveFieldReferences($field);
    }

    /**
     * @param  array<array-key, mixed>  $definition
     * @return array<array-key, mixed>
     */
    private function resolveResource(array $definition): array
    {
        if (isset($definition['resource']) && is_string($definition['resource'])) {
            $definition['resource'] = $this->resources->idOf($definition['resource']);
        } elseif (isset($definition['resource']) && is_array($definition['resource'])) {
            $definition['resource'] = array_values(array_unique(array_map(
                fn (mixed $resource): mixed => is_string($resource) ? $this->resources->idOf($resource) : $resource,
                $definition['resource'],
            )));
        }

        return $definition;
    }

    /**
     * @param  array<array-key, mixed>  $values
     * @return array<array-key, mixed>
     */
    private static function withoutEmptyValues(array $values): array
    {
        $result = [];
        foreach ($values as $key => $value) {
            if (is_array($value)) {
                $value = self::withoutEmptyValues($value);
            }
            if ($value !== null && $value !== []) {
                $result[$key] = $value;
            }
        }

        return array_is_list($values) ? array_values($result) : $result;
    }

    /**
     * Columns for a list that declares none: the item title, then the first simple fields.
     *
     * @return list<array<string, mixed>>
     */
    private function defaultColumns(Resource $resource): array
    {
        $sorts = $this->resources->list($resource)->getSorts();
        $names = [];
        $title = $resource->itemTitle();
        if ($title !== null) {
            $names[] = $title;
        }
        foreach ($resource->allFields() as $field) {
            if (count($names) >= 4) {
                break;
            }
            if (! $field instanceof Group && ! $field instanceof Repeater && ! $field instanceof Relation
                && in_array($field->type(), self::DEFAULT_COLUMN_TYPES, true) && ! in_array($field->name(), $names, true)) {
                $names[] = $field->name();
            }
        }

        return array_map(
            fn (string $name): array => in_array($name, $sorts, true) ? ['field' => $name, 'sortable' => true] : ['field' => $name],
            $names,
        );
    }
}
