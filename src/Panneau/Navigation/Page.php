<?php

namespace Panneau\Navigation;

use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use InvalidArgumentException;
use Panneau\Dashboard\Period;
use Panneau\Dashboard\Widget;
use Panneau\Resources\Resource;

/**
 * A page of the app shell, in the definition's `pages`: a component that a JS plugin registers
 * (or a built-in page), at `{basePath}/pages/{id}`, or at its own path. The page `home` is the
 * home page of the app.
 *
 * `Page::dashboard()` is a page of widgets, drawn by the app's built-in `dashboard` (panneau-js
 * decision 0084): related numbers, lines and breakdowns, on one page of the menu.
 */
final class Page
{
    /**
     * The component of the app's built-in dashboard.
     */
    public const DASHBOARD = 'dashboard';

    /**
     * What the names of `params()` look like, as the protocol's schema says.
     */
    public const PARAM_PATTERN = '/^[A-Za-z_][A-Za-z0-9_]*$/';

    /**
     * The formats a param can declare (`params(['content' => 'integer'])`), checked before the
     * page looks the value up: a value of another format is a `404` (panneau-js decision 0120).
     */
    public const PARAM_FORMATS = [
        'integer' => '/^[0-9]{1,18}$/',
        'uuid' => '/^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$/',
        'slug' => '/^[a-z0-9]+(?:-[a-z0-9]+)*$/',
    ];

    private ?string $label = null;

    private ?string $path = null;

    /**
     * @var string|array{resource: string}|null
     */
    private string|array|null $parent = null;

    /**
     * @var array<string, mixed>
     */
    private array $props = [];

    /**
     * @var list<string>
     */
    private array $params = [];

    /**
     * @var array<string, string>
     */
    private array $paramFormats = [];

    /**
     * @var class-string<\Panneau\Resources\Resource>|string|null
     */
    private ?string $itemResource = null;

    private ?string $itemParam = null;

    private bool $unresolved = false;

    /**
     * @var string|(Closure(?Authenticatable, ?PageParams): bool)|null
     */
    private string|Closure|null $ability = null;

    /**
     * @var list<Widget>|Closure|null
     */
    private array|Closure|null $widgets = null;

    private ?Period $period = null;

    private ?Closure $resolve = null;

    private ?Closure $title = null;

    private function __construct(private readonly string $id, private readonly string $component)
    {
        if ($id === '') {
            throw new InvalidArgumentException('A page needs an id.');
        }
        if ($component === '') {
            throw new InvalidArgumentException(sprintf('The page "%s" needs a component.', $id));
        }
    }

    /**
     * A page, by id, rendered by a component that a JS plugin registers.
     */
    public static function make(string $id, string $component): self
    {
        return new self($id, $component);
    }

    /**
     * A dashboard page: its `widgets()`, drawn by the app's built-in `dashboard`, at
     * `{basePath}/pages/{id}`, with its label above them (panneau-js decision 0084). Its widgets
     * get their data from `GET {api}/dashboard/widgets/{widget}?page={id}`.
     *
     * `Page::dashboard('home')` is the home page: its widgets replace those of
     * `Panneau::dashboard()`, which can't be set with them.
     */
    public static function dashboard(string $id): self
    {
        return new self($id, self::DASHBOARD);
    }

    public function id(): string
    {
        return $this->id;
    }

    /**
     * Whether the page is a dashboard, drawn by the app's built-in `dashboard`.
     */
    public function isDashboard(): bool
    {
        return $this->component === self::DASHBOARD;
    }

    /**
     * The label of the page, in menus and as its title.
     */
    public function label(string $label): self
    {
        $this->label = $label;

        return $this;
    }

    /**
     * The path of a custom page, instead of `{basePath}/pages/{id}`.
     */
    public function path(string $path): self
    {
        $this->path = $path;

        return $this;
    }

    /**
     * What the page belongs to, in the definition's `parent` (panneau-js decision 0093): another
     * page, by id (`parent('activity')`), or the list of a resource, by class or id
     * (`parent(resource: JobsResource::class)`), such as the page of a job with params. The app
     * shows it above the title of the page, and keeps it current in the menus when the page
     * isn't in them. Not `home`, nor a page with `params`. The definition checks that it exists.
     */
    public function parent(?string $page = null, ?string $resource = null): self
    {
        if (($page === null) === ($resource === null) || $page === '' || $resource === '') {
            throw new InvalidArgumentException(sprintf('The page "%s" needs one parent: a page, parent(\'activity\'), or a resource, parent(resource: JobsResource::class).', $this->id));
        }
        if ($page === $this->id) {
            throw new InvalidArgumentException(sprintf('The page "%s" is not its own parent.', $this->id));
        }
        $this->parent = $page ?? ['resource' => (string) $resource];

        return $this;
    }

    /**
     * The props of the component.
     *
     * @param  array<string, mixed>  $props
     */
    public function props(array $props): self
    {
        $this->props = $props;

        return $this;
    }

    /**
     * The names of the path segments after the page: `['id']` makes
     * `{basePath}/pages/{page}/{id}`, and the component gets them as `params`. A page with
     * params is about one thing: menus can't link to it. On a dashboard page, a param can
     * declare its format, `['content' => 'integer']` (`integer`, `uuid` or `slug`): another
     * value is a `404` before anything looks it up (panneau-js decision 0120).
     *
     * @param  list<string>|array<string, string>  $params
     */
    public function params(array $params): self
    {
        if ($this->id === 'home' && $params !== []) {
            throw new InvalidArgumentException('The home page has no params: it is about the whole panel.');
        }
        $names = [];
        $formats = [];
        foreach ($params as $key => $value) {
            $param = is_int($key) ? $value : $key;
            if (preg_match(self::PARAM_PATTERN, $param) !== 1) {
                throw new InvalidArgumentException(sprintf('The page "%s" has the param %s: params are names such as "id".', $this->id, json_encode($param)));
            }
            if (is_string($key)) {
                if (! array_key_exists($value, self::PARAM_FORMATS)) {
                    throw new InvalidArgumentException(sprintf('The param "%s" of the page "%s" has the format %s: give "%s".', $param, $this->id, json_encode($value), implode('", "', array_keys(self::PARAM_FORMATS))));
                }
                $formats[$param] = $value;
            }
            if (in_array($param, $names, true)) {
                throw new InvalidArgumentException(sprintf('The page "%s" has the param "%s" twice.', $this->id, $param));
            }
            $names[] = $param;
        }
        $this->params = $names;
        $this->paramFormats = $formats;

        return $this;
    }

    /**
     * Shown only to the users who have an ability: a Gate ability (`'stats.view'`), or a closure
     * called through the container with the user as `$user`. For the others, the page has
     * `"abilities": { "view": false }`: the app leaves it out of menus, and its route shows a
     * forbidden page (panneau-js decision 0046). The page only hides: the endpoints its
     * component calls still check the user.
     *
     * On a dashboard page with params (panneau-js decision 0120), the ability is asked twice.
     * First with `$params` null (a Gate ability without argument): whether the user can view
     * such pages at all, for the definition and before anything is looked up; refused, the page
     * and its widgets are a `404` for any params, so that nothing tells whether an item exists.
     * Then with the `PageParams`, once resolved (`$params->resolved()`): refused, a `403` for
     * that item. A closure takes `?PageParams $params`; return what applies to each case:
     *
     *     ->can(fn (?Authenticatable $user, ?PageParams $params): bool => $params === null
     *         ? $user?->can('viewAny', Content::class) === true
     *         : $user?->can('stats', $params->resolved()) === true)
     *
     * @param  string|(Closure(?Authenticatable, ?PageParams): bool)  $ability  A Gate ability, or
     *                                                                          a closure that takes
     *                                                                          `$user` and, on a page
     *                                                                          with params,
     *                                                                          `?PageParams $params`.
     */
    public function can(string|Closure $ability): self
    {
        $this->ability = $ability;

        return $this;
    }

    /**
     * The widgets of a dashboard page (`Page::dashboard()`), in order: `Widget` builders, or a
     * closure called through the container with the user as `$user`, which returns them, as for
     * `Panneau::dashboard()`. Each user gets those whose ability they have (`Widget::can()`); a
     * user who can't view the page (`can()`) gets none.
     *
     * @param  list<Widget>|Closure  $widgets
     */
    public function widgets(array|Closure $widgets): self
    {
        if (! $this->isDashboard()) {
            throw new InvalidArgumentException(sprintf('The page "%s" is a "%s": only a dashboard page (Page::dashboard()) has widgets.', $this->id, $this->component));
        }
        $this->widgets = $widgets;

        return $this;
    }

    /**
     * One period for the widgets of a dashboard page (panneau-js decision 0084), chosen in its
     * header among `$options` (`7d`, `30d`, `90d`, `month`, `year`), `$default` or the first one
     * when it opens. The widgets with data of their own get its days in their `WidgetRequest`,
     * unless they have `Widget::period(false)`; those on a resource with `Widget::period()` get
     * them as the list's `date-range` filter it names. On `Page::dashboard('home')`, it is the
     * period of the home page, also with the widgets of `Panneau::dashboard()`.
     *
     * @param  list<string>  $options
     */
    public function period(array $options, ?string $default = null): self
    {
        if (! $this->isDashboard()) {
            throw new InvalidArgumentException(sprintf('The page "%s" is a "%s": only a dashboard page (Page::dashboard()) has a period.', $this->id, $this->component));
        }
        $this->period = new Period($options, $default);

        return $this;
    }

    /**
     * The page is about an item of a resource, whose id is its param, or the param `$param` of a
     * page with several (panneau-js decision 0120): the recommended way to resolve it. The item is found as `GET /resources/{id}/{item}`
     * finds it: through the repository of the resource, within its `scope()` (with the current
     * context), and the user must be allowed `viewAny` on the resource (else a `404`) and `view`
     * on the item (else a `403`). It is `$params->resolved()` for the title, `can()` and the
     * widgets. A page that a resource opens (`Open::page()`) without `resolve()` or
     * `resolveItem()` resolves the item of that resource this way.
     *
     * Building the definition throws a `LogicException` when the page has several params and
     * `$param` doesn't name one of them, or when it also has `resolve()`.
     *
     * @param  class-string<\Panneau\Resources\Resource>|string  $resource  A class or an id.
     * @param  string|null  $param  The param that is the id of the item: the only one by default.
     */
    public function resolveItem(string $resource, ?string $param = null): self
    {
        $this->itemResource = $resource;
        $this->itemParam = $param;

        return $this;
    }

    /**
     * The params of the page name nothing to look up (panneau-js decision 0120): their values, of
     * their formats, reach `title()`, `can()` and the widgets as they are, and
     * `$params->resolved()` is null. A dashboard page with params needs `resolveItem()`,
     * `resolve()`, a resource that opens it (`Open::page()`), or this: building the definition
     * throws a `LogicException` otherwise, so that no page takes raw values by mistake.
     */
    public function unresolved(): self
    {
        $this->unresolved = true;

        return $this;
    }

    /**
     * Finds what the params of a dashboard page name, for anything that isn't an item of a
     * resource (panneau-js decision 0120): a closure called through the container with the
     * `PageParams` as `$params` and the user as `$user`, which returns it, or null when the
     * params name nothing (a `404`). Throw an `AuthorizationException` to refuse it (a `403`).
     *
     * Nothing else is applied: not the `scope()` of a resource, its policy, nor the current
     * context. For an item of a resource, use `resolveItem()`. What it returns is
     * `$params->resolved()` for the title, `can()` and the data of the widgets.
     *
     * @param  Closure(PageParams, ?Authenticatable): mixed  $resolve
     */
    public function resolve(Closure $resolve): self
    {
        $this->resolve = $resolve;

        return $this;
    }

    /**
     * The title of a dashboard page for its params (panneau-js decision 0120): a closure called
     * through the container with the `PageParams` as `$params` and the user as `$user`, which
     * returns it, translated (`__('Stats: :title', ['title' => $params->resolved()->title])`),
     * or null for the page's `label()`.
     *
     * @param  Closure(PageParams, ?Authenticatable): ?string  $title
     */
    public function title(Closure $title): self
    {
        $this->title = $title;

        return $this;
    }

    /**
     * @internal Read by `Dashboard`.
     *
     * @return list<string>
     */
    public function getParams(): array
    {
        return $this->params;
    }

    /**
     * @internal Read by `Dashboard`.
     *
     * @return array<string, string>
     */
    public function getParamFormats(): array
    {
        return $this->paramFormats;
    }

    /**
     * @internal Read by `Dashboard`.
     *
     * @return class-string<\Panneau\Resources\Resource>|string|null
     */
    public function getItemResource(): ?string
    {
        return $this->itemResource;
    }

    /**
     * @internal Read by `Dashboard`.
     */
    public function getItemParam(): ?string
    {
        return $this->itemParam;
    }

    /**
     * @internal Read by `Dashboard`.
     */
    public function isUnresolved(): bool
    {
        return $this->unresolved;
    }

    /**
     * @internal Read by `Dashboard`.
     */
    public function getResolver(): ?Closure
    {
        return $this->resolve;
    }

    /**
     * @internal Read by `Dashboard`.
     */
    public function getTitle(): ?Closure
    {
        return $this->title;
    }

    /**
     * @internal Read by `Dashboard`.
     */
    public function getPeriod(): ?Period
    {
        return $this->period;
    }

    /**
     * @internal Read by `Navigation`.
     *
     * @return string|(Closure(?Authenticatable, ?PageParams): bool)|null
     */
    public function ability(): string|Closure|null
    {
        return $this->ability;
    }

    /**
     * @internal Read by `Dashboard`: the widgets of `widgets()`, or null without them.
     *
     * @return list<Widget>|Closure|null
     */
    public function getWidgets(): array|Closure|null
    {
        return $this->widgets;
    }

    /**
     * The page in the definition, without its id, which is its key in `pages`. The widgets of a
     * dashboard page are added for each user, checked, by the definition.
     *
     * @return array<string, mixed>
     */
    public function toDefinition(): array
    {
        return array_filter([
            'component' => $this->component,
            'path' => $this->path,
            'label' => $this->label,
            'parent' => $this->parent,
            // Left out when empty, so that it isn't sent as a JSON list
            'props' => $this->props !== [] ? $this->props : null,
            'params' => $this->params !== [] ? $this->params : null,
            'period' => $this->period?->toDefinition(),
        ], fn (mixed $value): bool => $value !== null);
    }
}
