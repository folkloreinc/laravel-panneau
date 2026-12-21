# Architecture (Laravel)

Status: accepted direction for 5.0, released as alphas (see the [CHANGELOG](../CHANGELOG.md)). The examples show the intended API. What isn't built yet is marked **Not built yet**, with its issue or its slice of the [roadmap](roadmap.md).

`laravel-panneau` 5 is the reference implementation of the [Panneau protocol](https://github.com/folkloreinc/panneau-js/blob/v5.x/docs/protocol.md). It turns PHP resource classes into a definition, and the items of a repository (Entities, Eloquent models or any object) into protocol responses.

## Installation

```bash
composer require folklore/laravel-panneau
php artisan panneau:install
```

`panneau:install` asks a few questions (or takes them as options: `--guard`, `--login-url`, `--resource`, `--users`; `--no-js` skips the JS part; `--passkeys` alone turns the passkeys on):

- **guard** of the admin users;
- **login URL** where unauthenticated users are sent;
- **a first resource:** an Eloquent model, whose columns give the first fields;
- **a resource of the users** of the admin (`--users`, see [decisions/0039](decisions/0039-users-resource.md));
- **passkeys**, in the `panneau` mode of a config already there, when they are off (see [decisions/0040](decisions/0040-install-passkeys.md));
- later: the **auth mode** (Panneau's own login, or the site's existing auth) and **features** (roles, media, search), as they are built.

It then writes, keeping existing files unless `--force`:

- `config/panneau.php`;
- `app/Providers/PanneauServiceProvider.php`, which registers the resources, defines the `viewPanneau` gate (closed until the project opens it) and loads the routes file; it is added to `bootstrap/providers.php`;
- `routes/panneau.php`, which mounts the routes with their middleware;
- a first resource and its policy, if asked (the model's hidden attributes never become fields);
- `app/Panneau/Resources/UsersResource.php` and the policy of the users, if asked;
- `resources/js/panneau.tsx`, the JS entry that mounts `@panneau/app` (`createPanneauApp()`), where the project adds its plugins.

It also edits two project files, keeping their formatting and what they already have:

- **`vite.config.js`** (or `.ts`, `.mjs`, `.mts`): the entry is added to the `input` of `laravel()`, and the `react()` plugin of `@vitejs/plugin-react` to `plugins`. When the file doesn't have that shape, it says what to add instead.
- **`package.json`:** `@panneau/app`, `react`, `react-dom` and `@tanstack/react-query` in `dependencies`, and `@vitejs/plugin-react` in `devDependencies`. Packages already there keep their version, except an older major of `@panneau/app`. Until 5.0.0, the range is explicit (`^5.0.0-alpha.10`, the first that applies rules limited to a mode): v5 is published on the `alpha` tag, and `latest` is v4.

With `--upgrade`, it migrates a 1.3 or 1.4 project: it converts its config, writes the provider, routes and JS entry (Vite next to the site's bundler), moves a 1.x override of the page aside, keeps what it changes as `{file}.1x.bak`, and lists what to move by hand and the files the package now provides. `--upgrade --check` only reports, without writing. See the [migration guide](migration.md) and [decisions/0013](decisions/0013-upgrade-from-1x.md).

## Resources

A resource describes how a set of items appears in the admin: its fields, layout, list and actions. It is **backed by a repository, not by a model** (see [decisions/0003](decisions/0003-resources.md)). Configuration is done through instance methods, not static properties.

### With Folklore entities and repositories

Folklore projects keep their Entities and Repositories. The resource points to the repository contract, and the adapter registered by the `panneau` module of `laravel-folklore` (`site.modules.panneau`) does the rest. The resource gives `toItem()`, since entities have no public properties for `data_get()`.

```php
final class PagesResource extends Resource
{
    public function repository(): string
    {
        return \Folklore\Contracts\Repositories\Pages::class; // resolved from the container
    }

    public function itemClass(): string
    {
        return \Folklore\Contracts\Entities\Page::class; // for policies and types
    }

    public function fields(): array
    {
        return [
            Text::make('title')->localized()->required()->max(120),
            Slug::make('slug')->from('title')->localized()->unique()->url($this->pageUrl(...)),
            RichText::make('body')->localized(),
            Media::make('image')->resource(ImagesResource::class), // a media library
            Select::make('status')->options(PageStatus::class)->required(),
            DateTime::make('published_at'),
            Relation::make('author')->resource(AuthorsResource::class),
        ];
    }

    public function layout(): array
    {
        return [
            Tabs::make([
                Tab::make('Content', [
                    Row::make([Field::make('title')->width(8), Field::make('status')->width(4)]),
                    Field::make('body'),
                ]),
                Tab::make('Sharing', [Field::make('image')]),
            ]),
            Sidebar::make([Field::make('slug'), Field::make('published_at'), Field::make('author')]),
        ];
    }

    public function list(ResourceList $list): ResourceList
    {
        return $list
            ->columns(['title', 'status', 'published_at'])
            ->filters([
                SelectFilter::make('status')->options(PageStatus::class),
                DateRangeFilter::make('published_at'),
            ])
            ->sorts(['title', 'published_at'])
            ->defaultSort('-published_at')
            ->search(['title', 'body']);
    }

    public function actions(): array
    {
        return [PublishPages::class]; // show, edit, duplicate and delete are built in
    }

    public function scope(Request $request): array
    {
        return ['organisation_id' => $request->user()->organisationId()]; // passed to setGlobalQuery()
    }

    public function toItem(object $page, ?array $names = null): array
    {
        return PageResource::make($page)->resolve(); // the project's existing JsonResource
    }
}
```

### With an Eloquent model

A project without entities can start from a model. `model()` replaces `repository()`, and the package's `EloquentRepository` is used.

```php
final class TagsResource extends Resource
{
    public function model(): string
    {
        return Tag::class;
    }

    public function fields(): array
    {
        return [Text::make('name')->required(), Slug::make('slug')->from('name')];
    }

    public function scope(Request $request): array
    {
        return ['workspace_id' => $request->user()->workspace_id];
    }
}
```

The resource can move to a repository later without changing its fields, layout, list or actions.

### Repositories

`ResourceRepository` is the only data contract Panneau knows:

```php
interface ResourceRepository
{
    public function query(ResourceQuery $query): Paginator; // filters, sort, search, page, scope
    public function find(string $id, array $scope): ?object;
    public function create(array $values, array $scope): object;
    public function update(object $item, array $values): object;
    public function delete(object $item): void;
    public function id(object $item): string;
    public function version(object $item): ?string; // null disables If-Match
}
```

- **Optional capabilities:** `Restorable`, `Duplicable`, `Searchable`, `ChecksSlugs` (for unique slugs on repositories that aren't Eloquent, see [Slug](#slug)), `ChunkedQuery` (for queued actions), `CursorPaginated` (for lists paged with cursors), `Aggregates` (for the lists that declare aggregates, see [Overviews](#aggregates-of-a-resource)), `ReportsInMemoryAggregates` (to refuse the aggregates it computes in memory, same section), `PreloadsFields` (see below), and `FindsItemHeaders` (a light read for the page of an item, see [The page of an item](#dashboard)). Actions and features that need one are only offered when the repository has it.
- **Lists load their values at once** ([0023](decisions/0023-preloading-list-values.md)). A list item asked for some `fields` has those, with the item's title (`itemTitle()`) and image (`itemImage()`), and only their values are read, through `toItem($item, $names)`: `$names` are the fields the serializer reads (those asked for, with the title and the image, but those the user can't see), and `null` when an item is read alone or a list asks for every field. The default `toItem()` reads only those; a `toItem()` of the resource's own decides what it reads, and spares the list the others if it reads only those ([#424](https://github.com/folkloreinc/laravel-panneau/issues/424)). A type with its own `toItem()` gets every value of the resource, which gets `null`, unless the resource has its own `toItem()` too. Before the page is serialized, a repository that implements `PreloadsFields` loads what those fields read (`EloquentRepository` eager loads the relations named after them with `loadMissing()`), and the media of `media` fields, the files of `link` fields and the pages of `link` fields are found in one query for each library or resource. A list without `fields` has every field, loaded the same way.
- **Cursor pagination** ([panneau-js decision 0039](https://github.com/folkloreinc/panneau-js/blob/v5.x/docs/decisions/0039-cursor-pagination.md)). A list too large to count, or too live for page numbers, asks for cursors: `$list->cursorPagination()`, sent as `"pagination": "cursor"` when the repository is `CursorPaginated` (numbered pages otherwise). The index then reads `cursor` instead of `page`, calls `cursorQuery()`, which returns a `CursorPage`, and answers `meta: { perPage, nextCursor, previousCursor }`, without a total unless the repository counts. `previousCursor` is null when the previous page is the first, which has no cursor. A cursor the repository can't read is a `422` problem with `errors.cursor`.
  - `EloquentRepository` uses `cursorPaginate()` on the columns of the sorts, then the key: the sorted columns must never be null. Its cursors also hold the number of their page, for `previousCursor`, and a cursor from another sort is refused.
  - A Scout search has no cursors: it pages by number (`simplePaginate()`) behind its cursors, still without a total.
- **Search.** A `Searchable` repository applies `$query->search` to `$query->searchFields`, within the scope. The fields can be empty for a resource in the global search through its `features()` alone: the repository searches its own fields then (a search index), or finds nothing, but never ignores the search. `EloquentRepository` finds the items with every word of the search, in any of the fields, whatever its case and its accents. See [Search and dashboard](#search-and-dashboard).
- **Adapters:**
  - `EloquentRepository` (package) implements the contract for a model.
  - The `laravel-folklore` adapter (`Folklore\Panneau\EntitiesRepository`) wraps any `Folklore\Contracts\Repositories\Entities&QueriesEntities`, the repositories with the typed query. It is registered by the `panneau` module of `laravel-folklore` (`site.modules.panneau`), with `SearchableEntitiesRepository` (`Searchable`) for the repositories that implement `SearchesEntities`. A repository that only implements the 1.x `Entities` contract has no adapter; a project can register a subclass for one of its contracts.
    - **Lists** go through `queryEntities(EntitiesQuery)`, not `get()`. The filters are the repository's params, so its `buildQueryFromParams()` applies them (a `DateRangeFilter` reaches it as `['from' => …, 'to' => …]`). The sorts are the `order` param, which the repository's orderable columns allow, then the entity key for stable pages. `q` is the `search` param, applied by the repository to its own fields (`searchFields` isn't passed), only for the repositories that opt in. The filters that name a param of the scope, of the resolver's context or a reserved param are dropped. `ids` and `except` are entity keys.
    - **Scope** is the repository's query context (`withGlobalQuery()`), for lists, finds, creates and slug checks. Scope params are the repository's, not columns, so they aren't written on create (unlike `EloquentRepository`): the resource sets the values in `creating()`. A create and its re-find run in a transaction, and an entity created outside its scope is rolled back with a `LogicException`.
    - **Public ids** are the entities' `id()`: the model's entity key (`HasEntityKey`), or its key.
    - **Version** is a hash of the raw attributes of the entity's model, as read or last saved (`getRawOriginal()`), for an entity that implements `HasModel`; null otherwise, which disables the `If-Match` check. It isn't `updated_at`, whose resolution is one second, and Folklore entities have no `version()`. Creates and updates find the entity again, so the version they return is the one the next `If-Match` compares.
    - **Unique slugs.** The adapter implements `ChecksSlugs` and asks the repository's `slugExists()` (`Folklore\Contracts\Repositories\ChecksSlugs`). A repository opts in with the `Folklore\Repositories\Concerns\ChecksSlugs` trait, which looks the slug up in `{field}` or `{field}_{locale}` (`slug_fr`), within the query context, and overrides it to narrow the lookup with the form's values. A repository without it throws a `LogicException` when a slug is checked.
  - Other packages or projects register their own adapters by contract: `Panneau::repositoryAdapter(Contract::class, Adapter::class)`. Niche, for example, would register one for its workspace-scoped repositories.
- **Items** are any object. Panneau never asks them to implement one of its interfaces.
- **Filter values** reach `query()` normalized by the list's filters, keyed by filter id: a scalar, a list, or for a `DateRangeFilter` the bounds of the range, `['from' => '2026-01-01', 'to' => '2026-01-31']`, both inclusive, either one left out for an open end. `EloquentRepository` applies the bounds with `whereDate()`, so `to` includes the whole day.
- **Filters by a relation.** `EloquentRepository` applies a filter named after a `BelongsTo`, `BelongsToMany` or `MorphToMany` relation of the model, declared with a return type as for `fill()`, by that relation: it keeps the items related to any of the public ids of the value (the route keys of the related model). A `BelongsTo` whose related items are found by their owner key is a `whereIn` on the foreign key; the others are a `whereHas()`, which MySQL turns into a semi-join on the pivot table, from its index on the related key. Other filters are `where` clauses on the column of their name, as before, and a repository that applies a filter itself (in its `newQuery()` or `query()`) doesn't reach this. The relation's method may also return something else, called without arguments, such as `medias(): MorphToMany|Collection` of laravel-mediatheque's `HasMedias` (see `MediaFilter`); `fill()` never syncs such a relation. So `RelationFilter::make('tags')->resource(TagsResource::class)->multiple()` needs no code in the repository, and neither does a filter that lists the uses of an item, such as the projects of a person, which the [`usages` panel](#compound-fields) of the person's form reads.

### Resource behaviour

- **Registration.** Resources are registered in the service provider (`Panneau::resources([...])`). Discovery in `app/Panneau/Resources` is **not built yet**.
- **Scoping.** `scope()` gives the repository its scope for every operation: list, find, create, update, delete and actions. This is where tenant or organisation isolation goes.
- **Public ids.** The repository's `id()` decides the public id: a numeric id, a UUID, or a `uid` column with prefixed ULIDs.
- **Serialization:**
  - `toItem()` serializes an item; Panneau adds `id`, `version`, `abilities` and `siteUrl` (from `siteUrl()`). `jsonResource()` is **not built yet**: a 1.x `$jsonResource` becomes a `toItem()` that resolves it (see the [migration guide](migration.md)).
  - `toItem(object $item, ?array $names = null)` gets the fields a list reads, or `null` for every field. A `toItem()` of its own reads every field in lists, unless it reads only those of `$names`:

    ```php
    public function toItem(object $item, ?array $names = null): array
    {
        $values = ['title' => $item->title(), 'slug' => $item->slug()];
        if ($names === null || in_array('blocks', $names, true)) {
            $values['blocks'] = $item->blocks()->toArray(); // only when it is shown
        }

        return $values;
    }
    ```

    `parent::toItem($item, $names)` reads only those fields. The `toItem()` of a type gets what the resource's returns.
  - With `EloquentRepository` and no `toItem()`, items are serialized from their declared fields only.
- **Policies.** Policies receive the item. For Entities, they are registered on the Entity contract (`Gate::policy(PageContract::class, PagePolicy::class)`); Laravel resolves policies through interfaces. `itemClass()` is the class used for resource-level abilities (`viewAny`, `create`).
  - **`deleteAny($user)`**, when the policy has it, says whether the user can delete items of the resource at all. When it refuses, the definition declares the built-in `delete` with `"abilities": { "run": false }`, so the app offers no "Delete" and no checkboxes for it, and `POST /resources/{resource}/actions/delete` answers `403` ([panneau-js decision 0046](https://github.com/folkloreinc/panneau-js/blob/v5.x/docs/decisions/0046-abilities-in-the-ui.md)).
  - **`runAction($user, ?object $item, string $action)`**, when the policy has it, answers every action of its resource: on an item (the item's ability), and on the resource (`null`, the action's `abilities.run`). Without it, an action is checked by the policy method named after it (`publishPages`), or `update`.
- **Fields once per request** ([#234](https://github.com/folkloreinc/laravel-panneau/issues/234)). Panneau reads the fields of a resource many times per request (the definition, each item, the checks), and builds them once: `fields()`, `types()` and the `fields()` of each type run once per request and locale. Work done while building a field, such as options from the database, then runs once; prefer it lazy all the same, since a request that shows a resource builds all its fields. Panneau builds them again after a request, a login or logout, and the resolution of the [context](#current-context). Code that changes what `fields()` depends on in the middle of a request calls `$resource->flushFields()`.
- **Abilities once per resource** ([#244](https://github.com/folkloreinc/laravel-panneau/issues/244)). What only depends on the user and the resource is checked once per request, with the fields: the resource's actions are resolved once, and `viewAny`, `create`, `deleteAny`, the `authorizeResource()` and `runAction()` of each action, `canCreate()` of each type and the fields the user can't see, once per user. On each item, each ability is checked once through the Gate (an action that falls back to `update` reuses its answer), and Laravel resolves the policy for each check. A policy should not change its answers in the middle of a request.
- **One lifetime: the request** ([#245](https://github.com/folkloreinc/laravel-panneau/issues/245)). Everything Panneau derives from resources that can depend on the locale, the user or the context (fields, types, lists, actions, abilities, the roles of users, block types) is kept in one cache per request, `RequestCache`, by locale, and flushed with the fields. A long-lived process, such as Octane or a queue worker, builds them again for each request, in its locale and for its user. Only what depends on the config alone lives as long as the process: the resources themselves, their repositories, their checked `duplication()`, and whether a route duplicates their items. Serializing an item never reads the request the container holds: the media and the pages of links are found with the `MediaReferences` of the request whose scope applies, which an operation outside HTTP, such as a tool of an agent ([decisions/0022](decisions/0022-agents-on-laravel-mcp-and-laravel-ai.md)), builds from its own request.
- **How items show elsewhere** ([#295](https://github.com/folkloreinc/laravel-panneau/issues/295)). `itemTitle()`, `itemSubtitle()` and `itemImage()` name the fields that show an item where it isn't in its list. `itemStatus()` names the field that holds its state (Draft, Archived), usually a `select` whose options have tones: relation pickers and cards show the label of its option as a badge in its tone ([panneau-js decision 0103](https://github.com/folkloreinc/panneau-js/blob/v5.x/docs/decisions/0103-the-status-of-an-item.md)). It can name a field of the resource's types.
- **The help of a resource** ([panneau-js decision 0134](https://github.com/folkloreinc/panneau-js/blob/v5.x/docs/decisions/0134-the-help-of-a-resource.md)). `help(): ?string` says how the resource works, for the people who use it, in their language: what its items are for, where they come from (created by another resource, by an import), how its types differ. What `description()` doesn't say in a sentence. Plain text: paragraphs separated by a blank line, and a paragraph whose lines all start with `- ` is a list. The app shows it behind a help button in the header of the list and of the form. Null, the default, sends nothing.
- **The page of an item on the site** ([panneau-js decision 0131](https://github.com/folkloreinc/panneau-js/blob/v5.x/docs/decisions/0131-the-page-of-an-item-on-the-site.md)). `siteUrl(object $item): ?string` returns the absolute URL of the item's page on the site, as the public sees it, or null for an item without one (a draft, an unpublished item, a type of item with no page). Items carry it as `siteUrl` in lists, when read alone and in their header, whatever fields are asked for, and the app shows a "View on site" action (`visit`) on the items that have one, which opens it in a new tab. Null by default: no item has it, and no action shows. Nothing else to declare: no route, no action. It is read for every item of a list, so it reads what it needs from the item, without a query per item. `siteUrl` is a reserved key: a request that sends it is ignored, and a field named `siteUrl` throws when the fields are built.

    ```php
    public function siteUrl(object $item): ?string
    {
        return $item->status === 'published' ? route('films.show', $item->slug) : null;
    }
    ```

- **The language of the form.** `languageSwitch()` returning true gives the form one language switch above its fields, which sets the language of every localized field at once (`form.languageSwitch`, [panneau-js decision 0108](https://github.com/folkloreinc/panneau-js/blob/v5.x/docs/decisions/0108-the-content-language-of-a-form.md)). Off by default: each localized field has its own switch.
- **Primary filters.** A filter with `primary()` shows first in the toolbar of the list, while the others are behind "More filters"; `primary(false)` always puts one behind it. Without any filter that sets it, the first 3 show first.
- **The column of a filter.** While a filter has a value, the header of the column it filters says so, with a way to clear it: the column with the id of the filter, or the one named with `column()`, such as `RelationFilter::make('site_id')->column('sites')`.
- **Filters without a control.** `withoutControl()` leaves a filter out of the toolbar of the list (`"control": false`): a link to the list sets it (`filter[id]=…`), such as the uses of an item (the links of the [`usages` panel](#compound-fields)), and it shows only as a chip while it has a value. It is applied and validated as the others.
- **Hooks.** `creating`, `created`, `updating`, `updated`, `deleting`, `deleted` and `saved` receive the values and the item. They replace most of the custom controllers of v1.
- **Types** ([decisions/0021](decisions/0021-resource-types.md), [panneau-js decision 0077](https://github.com/folkloreinc/panneau-js/blob/v5.x/docs/decisions/0077-resource-types.md)). Items of one table told apart by their `type`, each type with fields of its own, such as page types. See [Resource types](#resource-types).

### Resource types

`types()` lists subclasses of `ResourceType` (resolved from the container) or instances. A type has `fields()`, after those of the resource, and `id()`, `label()`, `description()`, `icon()` and `canCreate()` to override:

```php
class PagesResource extends Resource
{
    public function fields(): array
    {
        return [
            Text::make('title')->localized()->required(),
            Slug::make('slug')->from('title'),
            // Only for events, and the types that extend EventType
            Text::make('location')->onlyForTypes(EventType::class),
            // For every type but the home page
            Media::make('image')->exceptForTypes(HomeType::class),
        ];
    }

    public function types(): array
    {
        return [PageType::class, EventType::class, ConferenceType::class, HomeType::class];
    }
}

class EventType extends ResourceType // id "event", label "Event"
{
    public function icon(): ?string
    {
        return 'calendar';
    }

    public function fields(): array
    {
        return [Date::make('starts_on')->required(), Text::make('location')];
    }

    // The values of its items: those of the resource's toItem(), with what the type adds
    public function toItem(object $item, array $values): array
    {
        return [...$values, 'when' => $item->starts_on?->isoFormat('LL')];
    }
}

// A type that extends another has its fields, and the resource's fields for it
class ConferenceType extends EventType
{
    public function fields(): array
    {
        return [...parent::fields(), Text::make('venue')];
    }
}

class HomeType extends ResourceType
{
    public function label(): string
    {
        return __('Home page');
    }

    public function fields(): array
    {
        return [Text::make('tagline')->localized()];
    }

    // A singleton: never created from the admin, still edited
    public function canCreate(?Authenticatable $user): bool
    {
        return false;
    }
}
```

- **Fields for some types.** `onlyForTypes()` and `exceptForTypes()` on a field of the resource name types by id, or by class: a class includes the types that extend it. The definition gives the field to those types (in their `fields`, before their own), not to the resource, so the items of the other types don't have it. Forms show it where `fields()` declares it: without a `layout()`, the definition has one with the resource's fields in their order, which the app prunes for each type. The type's own fields come at the end. The item panel shows the fields of the resource, then those of the type. A list column can't name it, as for any field of a type.
- **Types that extend others.** A type is a class: one that extends another inherits its fields (with `parent::fields()`), label, icon and `canCreate()`, and has its own id. An abstract base type, listed by no resource, holds what several types share; `onlyForTypes(BaseType::class)` gives a field of the resource to all of them.
- **The item's type.** `typeOf($item)` reads it, the `type` attribute by default. Items say it (`"type": "event"`), and have the fields of the resource, then those of their type: `toItem()`, validation, saving, hidden fields, references and field checks all use them. An item without a type, or with one the resource doesn't have, has the resource's fields alone.
- **Serializing.** The `toItem()` of the item's type gets the values of the resource's `toItem()` (with the type's fields, by default) and returns them, changed or with more: a value computed from the type's fields, or what a 1.x `$jsonResource` of the type gave. It runs even when the resource has its own `toItem()`. The values of fields the user can't see, and those a list didn't ask for, are left out after it.
- **Creating.** `POST /resources/{resource}` needs `type`: none, or one the resource doesn't have, is a `422` with `errors.type`; a type whose `canCreate()` is false is a `403`. The type is in the values that `creating()` and the repository get, as `type`. To store it elsewhere, map it in `creating()` and override `typeOf()`.
- **Updating** never changes the type: the request's `type` is ignored. Changing the type of an item is an action of the resource.
- **Duplicating** an item of a type that can't be created is refused.
- **Showing and filtering.** A resource with types gets a `select` field `type`, left out of forms (`notInForm()`), and a `select` filter `type` first in its list, with the types as options. Declare your own to change them: a field `type` must be `notInForm()`.
- **One layout.** The resource's `layout()` can name the fields of every type: the form of a type leaves out those of the others, and adds the type's fields the layout doesn't name at the end.
- **Checks.** Type ids are unique, and type fields are named apart from those of the resource (those for some types too), unique in their type, and never `type`. A type named in `onlyForTypes()` or `exceptForTypes()` is one of the resource's. Two types can have fields of the same name. A mistake throws when the admin loads.
- Media libraries have no types: their items' `type` is their media type.

## Fields

- **One class per protocol field type:**
  - `Text`, `Textarea`, `RichText`, `Number`, `Boolean`;
  - `Date`, `DateTime`, `Time`;
  - `Select`, `Email`, `Url`, `Color`;
  - `Media`, `Image`, `File`, `Relation`, `Group`, `Repeater`, `Slug`;
  - `Tel`, `Range`, `Duration`, `Json`, `Tags`, `Embed`, `Location` (see [More field types](#more-field-types));
  - `Country`, `Region` (see [Countries, regions and phone numbers](#countries-regions-and-phone-numbers));
  - `DateRange`, `Money` (see [Date ranges and money](#date-ranges-and-money));
  - the compound fields `Credits` and `Sessions` (see [Compound fields](#compound-fields));
  - `Address`, `Link` (see [Addresses](#addresses) and [Links](#links));
  - `Password`, a `text` field with `settings.secret` (see [Passwords](#passwords)).
- **Common modifiers:**
  - `label()`, `help()`, `default()`;
  - `localized()`, `readOnly()`, `visibleWhen()`;
  - `required()`, in every mode or one (`mode:`). A localized field is required in every locale, or in some only with `requiredLocales()`: `Text::make('title')->localized()->requiredLocales(['fr'])` lets the other locales be left empty, for content that only has its main locale. The definition sends `{ "rule": "required", "locales": ["fr"] }`;
  - `canSee()` and `canUpdate()`, below;
  - `createOnly()`, `updateOnly()`;
  - `notInForm()`, below.
- **Fields out of forms** ([panneau-js decision 0071](https://github.com/folkloreinc/panneau-js/blob/v5.x/docs/decisions/0071-fields-out-of-forms.md)). `notInForm()` writes `"notInForm": true`: forms leave the field out, even when the layout names it, but items still give its value, which lists, details and references read. A page's URL, computed with `resolveUsing()` and named by `itemSubtitle()`, is one. The field is never validated nor saved from a request. For the fields at the top of a resource.
- **Abilities of a field** ([panneau-js decision 0046](https://github.com/folkloreinc/panneau-js/blob/v5.x/docs/decisions/0046-abilities-in-the-ui.md)). `canSee($ability)` shows a field only to the users who have an ability, and `canUpdate($ability)` lets only them edit it: a Gate ability (`'contests.budget.view'`), or a closure that receives the user. For the others, the definition gives the field `"abilities": { "view": false }` or `{ "update": false }`, items leave out the value of a field they can't see, and saving ignores the values of the fields they can't see or edit, as it ignores read-only ones. For the fields at the top of a resource.
- **Secrets.** `Text::secret()` writes `"settings": { "secret": true }`: clients type the value in a password input that a button reveals, keep the browser from filling it in, and show it as dots in lists and details. The backend still decides whether it sends the value back. A secret the project keeps encrypted (an access key) is usually write-only, `->secret()->writeOnly()`: items have `null` for it, and an update that leaves it out, or sends it empty, keeps the stored value, since the form starts without it. Only for fields at the top of a resource; a resource with its own `toItem()` leaves the value out there.
- **Switches.** `Boolean::switch()` writes `"settings": { "widget": "switch" }`: clients show the value as a switch instead of a checkbox. It is the control for a setting of the item that is on or off (published, available, free, featured), labeled with what is on. Without it, a `Boolean` is a checkbox, which stays the control for a statement the user makes, such as a consent, and a `Select` with `multiple` and the `checkboxes` widget is the control for a choice among several. `switch(false)` writes `"checkbox"`. See [Switches for on/off settings](admin-checklist.md#switches-for-onoff-settings).
- **Numbers without grouping.** `Number::withoutGrouping()` writes `"settings": { "grouping": false }` ([panneau-js#693](https://github.com/folkloreinc/panneau-js/issues/693)): clients write the number without a thousands separator, in the form and in lists, so a year reads `2026`, not `2,026`. For a year, a vintage or an edition. Without it, the number takes the grouping of the user's locale. The value is a number either way.
- **Options** of `Select`, `Tags` and `SelectFilter` are a backed enum class, a list of options (`['value' => …, 'label' => …, 'description' => …, 'disabled' => …, 'tone' => …]`), or labels keyed by value. `tone` colors the option where it shows as a badge, in lists and details: `neutral` (the default), `info`, `success`, `warning`, `danger`, `muted`, or a tone of the theme (`panneau.theme.tones`). An enum case gives its label with a `label()` method, and its tone with a `tone()` method (null for the default).
    - Each tone means one thing, the same in every admin ([the tones of the protocol](https://github.com/folkloreinc/panneau-js/blob/v5.x/docs/protocol.md#tones)): `neutral` not started, waiting or a category (Draft, Pending); `info` in progress or coming (Scheduled); `success` done, live (Published, Paid); `warning` needs attention soon (Expires soon); `danger` a problem to fix now (Failed, Overdue); `muted` over, no longer active (Archived, Cancelled). `accent` is never a state. Most states stay `neutral`: color is for what needs a look. Panneau 4's `dark` is `muted`.

        ```php
        enum PostStatus: string
        {
            case Draft = 'draft';
            case Scheduled = 'scheduled';
            case Published = 'published';
            case Archived = 'archived';

            public function label(): string
            {
                return __('posts.statuses.'.$this->value);
            }

            public function tone(): ?string
            {
                return match ($this) {
                    self::Draft => null, // neutral: not started
                    self::Scheduled => 'info', // coming
                    self::Published => 'success', // live
                    self::Archived => 'muted', // over
                };
            }
        }
        ```
- **Portable rules** (`required()`, `min()`, `max()`, `pattern()`, `in()`, `accept()`, `maxSize()`, `crop()`, `postalCode()`…) go into the definition and become Laravel rules. Server-only rules are added with `rules([...])`.
- **Dates in order.** `before()`, `after()`, `beforeOrEqual()` and `afterOrEqual()` compare a date with a date (ISO 8601) or with another field of the same object: `Date::make('archived')->afterOrEqual(field: 'closes')` sends `{ "rule": "afterOrEqual", "value": { "field": "closes" } }`, and becomes Laravel's `after_or_equal:closes`. They take a `message` and a `mode`, as the other rules. `beforeOrEqual` and `afterOrEqual` are rules a later version of the protocol adds: an admin that doesn't know them ignores them, as the protocol says for unknown rules, and only the server checks them.
- **Rules limited to a mode** ([panneau-js#165](https://github.com/folkloreinc/panneau-js/pull/165)). `required()`, `min()`, `max()`, `pattern()`, `in()`, `before()`, `after()`, `beforeOrEqual()` and `afterOrEqual()` take a `mode`: `Text::make('code')->required(mode: FormMode::Create)` sends `{ "rule": "required", "mode": "create" }`, and the rule applies only when the item is created, in the admin and on the server. In the other mode, the field accepts no value, `null` or `""`. A rule replaces the rule of the same name that applies in the same modes: `required()` replaces both, `required(mode: …)` only the one of its mode. `isRequired(FormMode::Create)` says whether a field is required in a mode, `isRequired()` in every mode. Admins before `@panneau/*` 5.0.0-alpha.10 ignore `mode`: they apply the rule in both modes.
- **Validation.** Rules are built for the submitted values, so they follow the form:
  - fields hidden by `visibleWhen`, read-only fields, `notInForm()` fields, and `createOnly`/`updateOnly` fields outside their mode are neither validated nor saved;
  - a partial update (`PATCH`) only validates the fields it sends. Its conditions (`visibleWhen`) and the rules that name another field (`after(field: 'start')`, `postalCode(field: 'country')`) read the item's value of a field it doesn't send: a date sent alone is compared with the other date, stored (#403);
  - localized values are validated per locale (`title.fr`), and blocks per index and type (`blocks.2.image`), so errors use the protocol's dot paths.
- **Values.** Repositories receive validated values as an array, keyed by field name, as in v1. Values that no field declares are dropped, in groups and blocks too. `Relation` values are the ids of the related items, and `Media` values `{ "id", "transform" }`, with the media's `resource` when the field allows several libraries (see [The `media` field](#the-media-field)). Folklore repositories already handle these values: `data` JSON attributes, relations and media.
- **References in items** ([#117](https://github.com/folkloreinc/laravel-panneau/issues/117)). Items give `Relation` values as references (`{ "id", "label", "description" }`) and `Media` values as `MediaReference`s at every level: at the top, in groups, in the blocks of repeaters (with the fields of each block's type), and in each locale of a localized group or repeater. A related item can be an object (an entity, a model) or an id as the repository stored it in JSON: ids are found within the scope of the related resource, those of a page of items in one query per resource. An id that isn't found gives `{ "id" }`. Saving an item back as it was read keeps every relation and media.
- **Saving references.** A `relation` value, the page of a `link` and a `media` value must reference an item of the related resource (or library) within its scope, that the user may view: the `view` ability of its policy, as the show operation checks it, with `Panneau::allowWithoutPolicies()` for a resource without a policy. Otherwise saving answers a `422` on the value's path, with the same message as an unknown id. It applies at every level (groups, blocks, each locale) and to every operation that validates values: creating, updating and running an action, over HTTP and through the agent tools. The items are found in the queries that check the scope; the policy adds none. **A value the item already stores** at the same place (the same path, where the indices of blocks and of the entries of a list don't count, and with the same resource for a link or a media) is checked within the scope only, so that saving an item back with a related item the user can't view, or changing another field, still works. There is no setting to turn the check off: a resource whose items any editor may reference grants them `view`.
- **Saving.** Once the values are valid, and before the `creating` and `updating` hooks, each field prepares its value with `prepare()` (see [decisions/0008](decisions/0008-field-preparation.md)). Most fields keep it as is. A field that keeps something outside the item, like `File`, does that work there, and registers with the `SaveContext` what to do once the repository saved the item (`afterSave()`) or if the save fails (`afterFailure()`). Groups and blocks are saved whole: their fields without a value get `prepareAbsent()`, since their previous value is gone. A field that holds a list (a repeater, a multiple field) says so with `holdsList()`: its `null` is stored as `[]`, since a multipart request sends an empty list as `''`, which Laravel turns into `null` (#387).
- **Serialization.** Values are read from the item with `data_get()`, or `resolveUsing()`. Dates become ISO 8601 strings, related items become references (`{ "id": "12", "label": "Ada" }`), and media media references.
- **Eloquent.** `EloquentRepository` sets each value as an attribute, so casts and mutators apply. `BelongsTo` and `BelongsToMany` relations declared with a return type receive the related ids (associate, sync). Persistence can be customized by extending `EloquentRepository` (`fill()`).
- **Field types from other packages** extend `Field` and declare their protocol type. A type that `@panneau/fields` doesn't render needs a JS plugin; the `laravel-folklore` plugin needs none, since its fields are built-in types ([below](#laravel-folklore)).

### Rich text

`RichText` is the `richtext` type: HTML, edited with the `@panneau/editor` plugin on TipTap ([panneau-js decision 0007](https://github.com/folkloreinc/panneau-js/blob/v5.x/docs/decisions/0007-rich-text.md)). Its methods write the protocol's `RichTextSettings`, with no JS:

```php
RichText::make('body')
    ->toolbar(['heading', 'style', '|', 'bold', 'italic', 'link', 'bulletList', 'orderedList'])
    ->headings(2, 3)                       // the levels the toolbar offers (2, 3 and 4 by default)
    ->style('big', 'Big paragraph')        // <p class="big">
    ->style('small', 'Small title', 'h2')  // <h2 class="small">
    ->linksInNewTab('external');           // choose (the default), external or never
```

- `toolbar()` also takes the buttons of a project's JS plugin (`createEditorPlugin()`), such as an inline logo.
- The settings only limit what users add: the HTML a field already holds, from CKEditor in 1.x, saves unchanged until it is edited, and keeps what the toolbar doesn't offer once it is.
- Settings the protocol refuses (a level outside 1 to 6, a style on another element) throw an `InvalidArgumentException`.
- The value is a string, saved as it is sent.

### Passwords

`Password` is the password of a users resource. It sends no protocol type of its own: in the definition, it is a `text` field with `settings.secret`, which `@panneau/fields` renders as a password input with `autocomplete="new-password"` and a button that shows it, so no JS plugin is needed. It needs `@panneau/*` 5.0.0-alpha.10 or later (see Rules below).

```php
Password::make('password')->label(__('Password')),
Password::make('password')->hashed(false), // for a repository that hashes what it receives
Password::make('password')->optional(),    // optional to create the user too
Password::make('password')->required(),    // the default: required to create, not to update
```

- **Write-only.** Items always give `null`, so the form starts empty, and lists and details never show it.
- **Required to create the item, optional to update it.** On an update, an empty value (`null` or `""`) keeps the current password: the field omits it from the values (`Field::omits()`), so the repository receives no `password`.
- **Rules.** `Password::defaults()` on the server, with `rules()` for more. The definition has its `min`, for the app's own check, and `{ "rule": "required", "mode": "create" }`, so the admin marks it required on create only. This needs `@panneau/*` 5.0.0-alpha.10 or later: an older admin ignores `mode`, and requires the password on update too, which blocks editing a user. `required(mode: FormMode::Update)` requires it on update as well; `rules(['required'])` too, since server-only rules apply in both modes.
- **Hashed once.** `prepare()` hashes the password with `Hash::make()`, unless it is already a hash that the app's hasher accepts (`Hash::isHashed()` and `Hash::verifyConfiguration()`, as Eloquent's `hashed` cast: a bcrypt hash of a lower cost is one), so the repository receives the hash. Projects migrated from 1.x hash in their repository: the Rector rules write `hashed(false)` there. `--check` lists the `Password` fields that don't say who hashes: write `hashed()` when the field hashes, `hashed(false)` when the repository does. Eloquent's `hashed` cast keeps a hash as is, and so does laravel-folklore's `Users` repository once folkloreinc/laravel-folklore#144 is released; before that, use `hashed(false)` with it, which leaves the hashing to the repository.

### More field types

The types of [panneau-js decision 0033](https://github.com/folkloreinc/panneau-js/blob/v5.x/docs/decisions/0033-more-field-types.md). See [decisions/0012](decisions/0012-embeds-and-more-field-types.md).

```php
Tel::make('contact'),
Range::make('rating')->max(10)->suffix('/10'),        // 0 to 100 without min() and max()
Duration::make('reading_time')->precision('minutes'), // seconds, typed in hours and minutes
Duration::make('running_time')->unit('minutes'),      // minutes
Duration::make('window')->unit('hours')->largestUnit('days'), // hours, typed in days and hours
Json::make('metadata'),
Tags::make('keywords')->options(['culture' => 'Culture'])->allowCustom(false)->max(5),
Embed::make('video'),
Location::make('place')->zoom(14)->center(45.5017, -73.5673),
```

- **Values:**
  - `tel` is a phone number in E.164 (see [below](#countries-regions-and-phone-numbers)); `range` a number between its ends (0 and 100 by default); `duration` a whole number of its `unit()`, 0 or more (see below);
  - `json` an object or an array, never a string: an empty object is given back as an empty array;
  - `tags` a list of strings, at most 255 characters each, only the options' values with `allowCustom(false)`. `min()` and `max()` count the tags. Saving trims them and drops empty and repeated ones;
  - `location` is `{ "lat", "lng", "address" }`, with the latitude from -90 to 90, the longitude from -180 to 180, and an optional address;
  - `embed` is the protocol's `EmbedValue`.
- **Durations** ([panneau-js decision 0056](https://github.com/folkloreinc/panneau-js/blob/v5.x/docs/decisions/0056-duration-units.md)). `unit()` is the unit of the value: `seconds` (the default), `minutes`, `hours` or `days`, a day being 24 hours; `min()` and `max()` are in it too. `precision()` is the smallest part the admin's input shows (the unit by default), and `largestUnit()` the largest (`hours` by default, or `days`). The three refuse another unit with an `InvalidArgumentException`. The server checks a whole number, 0 or more, whatever the unit: a column kept in minutes keeps its data with `unit('minutes')`.
- **Embeds.** `GET /embeds?url= answers what the `EmbedResolver` gives for a URL, or a `422` on `url`. The default resolver asks the oEmbed endpoint of the provider whose `schemes` match the URL, among `panneau.embeds.providers`, and never fetches the URL itself. The providers by default are YouTube, Vimeo, Dailymotion, TikTok, SoundCloud and Spotify; the value has the `duration` the provider gives (Vimeo's oEmbed does). Answers are cached (`panneau.embeds.cache_ttl`, one day), and the route is rate limited per user (`panneau.embeds.rate_limit`, 60 a minute). Bind `Panneau\Contracts\EmbedResolver` to use another service: [`folklore/laravel-eclair`](https://github.com/folkloreinc/laravel-eclair)'s `EclairEmbedResolver` (`ECLAIR_PANNEAU_EMBEDS=true`) resolves them through an Eclair server, with the APIs of the providers and the durations oEmbed doesn't give.
- **Saving an embed** keeps only the URL of the request and resolves it again, so the `html` sites render comes from the provider. An unchanged URL keeps the item's value; a URL that can't be resolved is saved as `{ "url" }`.
- **Lists.** Without columns, a list shows the `tel`, `range`, `duration` and `tags` fields with the other simple types.
- **Providers of an embed.** `Embed::make('trailer')->providers(['YouTube', 'Vimeo'])` adds the protocol's `providers` rule ([panneau-js decision 0058](https://github.com/folkloreinc/panneau-js/blob/v5.x/docs/decisions/0058-multiple-countries-embed-providers-color-palettes.md)): names are the `provider_name` of oEmbed, compared without case. Validation resolves the URL with the `EmbedResolver` (from its cache, usually), as saving does, and refuses a URL that it can't resolve or whose provider isn't listed, with a message that names them. The provider of the request is never trusted.
- **Model.** `json`, `tags`, `embed` and `location` need a JSON column with the `array` cast.

### Countries, regions and phone numbers

The types of [panneau-js decision 0047](https://github.com/folkloreinc/panneau-js/blob/v5.x/docs/decisions/0047-countries-regions-and-phone-numbers.md), for addresses and contacts.

```php
Country::make('country')->preferred(['CA', 'US']),     // countries(['CA', 'US']) to allow only those
Region::make('province')->from('country')->country('CA'),
Tel::make('phone')->country('CA'),                      // the country of a new number
Tel::make('office')->extension(),                       // +15145550199;ext=123
Country::make('countries')->multiple()->max(3),         // several countries, in their order
Color::make('background')->palette([                    // only these colors
    ['value' => 'purple', 'label' => 'Purple', 'color' => '#6b21a8'],
    ['value' => '#ffffff', 'label' => 'White'],
]),
```

- **Values:**
  - `country` is an ISO 3166-1 alpha-2 code in capitals (`CA`), or `XK` for Kosovo (`Country::CODES`). The server refuses other codes, and those outside `countries()` when the field has them;
  - with `multiple()`, `country` is a list of distinct codes, in the order they were chosen (panneau-js decision 0058). `min()` and `max()` count them;
  - `color` is a hexadecimal color, or, with `palette()`, the `value` of one of its colors, which the server checks. A color of a palette has a `value`, and an optional `label`; its `color` (hexadecimal) draws its swatch, and without one its `value` must be a hexadecimal color. `palette()` throws an `InvalidArgumentException` for any other shape. Storing names lets a site change its brand's colors without rewriting its content;
  - `region` is a string: the code of the region without its country (`QC` for `CA-QC`) for the countries the admin knows the regions of, the text as typed for the others. The server only checks that it is a string;
  - `tel` is an international number in E.164, `+15145550199`. The type implies the protocol's `tel` rule, as `json` implies `json`: the server refuses any other value, such as a number without its country code or the text of a number not typed in full. `pattern()` still applies on top of it;
  - with `extension()`, a `tel` value can have an extension after `;ext=`, as in a `tel:` URI: `+15145550199;ext=123`, 1 to 10 digits ([panneau-js decision 0057](https://github.com/folkloreinc/panneau-js/blob/v5.x/docs/decisions/0057-phone-extensions.md)). The admin shows an input for it after the number, and the type implies the `tel` rule with `extension`. Without it, the server refuses a value with an extension. Code that sends a number to a service without extensions, such as SMS, takes `PhoneNumber::withoutExtension($value)`.
- **The country of a region** is the value of the field of the same object that `from()` names, or `country()` when it has no `from()` or that field is empty.
- **Codes.** `countries()`, `preferred()` and `country()` take codes in capitals, and throw an `InvalidArgumentException` for any other.
- **Lists.** Without columns, a list shows `country` and `region` fields with the other simple types.
- **The country of the project.** `panneau.phones.country` (`CA`) is the country of the `Tel` fields without `country()`. Without it, the admin takes the region of the user's locale.
- **Numbers kept as typed.** `php artisan panneau:convert-phones` turns them into E.164, in the columns of `panneau.phones.columns`: `table.column`, or `table.column:path.in.json` for a key of a JSON column.

  ```php
  // config/panneau.php
  'phones' => [
      'country' => 'CA',
      'columns' => ['users.phone', 'orders.data:contact.phone'],
  ],
  ```

  - A number with its calling code (`+33 6…`, `0033 6…`, `011 33 6…`) converts for any country. A number without one converts for the countries whose national numbers `PhoneNumber::COUNTRIES` knows (Canada and the United States, France, Belgium and Switzerland), in the country of the config (`--country` to use another).
  - Extensions, for `Tel` fields with `extension()`: `'contacts.phone' => ['extension' => true]` keeps the extension typed after a number (`514 555-0199 ext. 123`, `x123`, `poste 123`) as `+15145550199;ext=123`, and `'contacts.phone' => ['extension' => 'phone_extension']` also merges the extension kept in another column of the table (`column:path.in.json` for a key of a JSON column). A row whose extension column isn't digits, or differs from the one typed after its number, stays as typed. The extension's own column doesn't change: drop it once the numbers are converted.

    ```php
    'columns' => [
        'users.phone',
        'contacts.phone' => ['extension' => 'phone_extension'],
    ],
    ```

  - Anything else (a name, an extension without `extension`, a digit too many or too few) stays as typed, and `-v` lists it by its shape (`999-9999`, an `a` for each letter), never its value. `--dry-run` counts and lists without writing.
  - It reads and writes rows by their `id`, without their models: their dates don't change, and deleted rows convert too. Running it again changes nothing, so a deployment can run it every time.
  - `PhoneNumber::format()` shows a number in the format of the project's country (`514 555-0199`), or with its calling code (`+33 6 12 34 56 78`), for emails, PDFs and pages; `PhoneNumber::nationalNumber()` gives its digits without the calling code, for exports.
  - No library of numbering plans: the admin checks numbers with the smallest metadata of `libphonenumber-js`, which mostly checks their lengths, and the table above does the same on the server for the numbers it converts.
- **Phone numbers kept as typed** before (`514 555-0199`) are refused until they are converted to E.164, or retyped.

### Date ranges and money

The types of [panneau-js decision 0053](https://github.com/folkloreinc/panneau-js/blob/v5.x/docs/decisions/0053-date-ranges-and-money.md) (folkloreinc/panneau-js#198, folkloreinc/panneau-js#200), for events, editions and campaigns, and for prices, offers and donations.

```php
DateRange::make('dates'),                                          // days, both inclusive
DateRange::make('dates')->time()->open('end'),                     // date-times; the end can be null
DateRange::make('dates')->allDay()->timeZone('America/Toronto'),   // an "All day" switch; the zone of the place
DateRange::make('dates')->time()->chooseTimeZone(),                // a zone per value
Money::make('price')->currency('CAD')->min(0),                     // one currency
Money::make('donation')->currencies(['CAD', 'USD'])->min(500),     // the currencies to pick from; min() in cents
Sessions::make('sessions')->venues(VenuesResource::class)->append([Money::make('price')->currency('CAD')]),
```

- **Values:**
  - `daterange` is `{ "start", "end" }`, or null. Its bounds are days (`2026-11-04`), both inclusive, or with `time()` date-times with their offset (`2026-11-04T23:30:00Z`), which items give in ATOM with the offset of the app. With `allDay()`, which turns `time()` on, an all-day value has days as bounds and `"allDay": true`. With `chooseTimeZone()`, the value keeps the IANA zone the user picked (`"timeZone": "America/Vancouver"`). An empty range (`null`, or both bounds empty) is null;
  - `money` is `{ "amount": 1250, "currency": "CAD" }`, or null: an integer in the minor unit of the currency, its exponent in ISO 4217 (`Currency::digits()`: 2 for `CAD`, 0 for `JPY`, 3 for `KWD`), and an ISO 4217 code in capitals (`Currency::CODES`, the list of `@panneau/protocol`).
- **Rules.** The types imply the protocol's `daterange` and `money` rules, as `tel` implies `tel`: the server enforces them from the settings of the field, and doesn't write them in the definition (the admin adds them, with `open` and `currencies`). A filled range has both bounds, except the one `open()` lets be null (`start`, `end` or `both`), bounds of the right kind, and ends on or after its start; each failure has its message (`Give the start of the dates.`, `Give the end of the dates.`, `The end of the dates can’t be before its start.`), on the path of the field. An amount must be an integer with a currency among `currency()` or `currencies()`, or any known one; `min()` and `max()` apply to the amount, in minor units (`min(100)` is one dollar), and don't convert currencies.
- **Settings.** `open()`, `timeZone()`, `currency()` and `currencies()` throw an `InvalidArgumentException` for an unknown bound, an IANA zone that doesn't exist, or a code that isn't a known ISO 4217 code in capitals.
- **Model.** `AsDateRange` keeps a range in the columns of its bounds, so that both stay sortable and filterable; `AsMoney` keeps an amount in an integer column, with a column of its currency or a fixed one:

  ```php
  protected function casts(): array
  {
      return [
          'dates' => AsDateRange::class.':starts_at,ends_at',            // + ',timezone' for chooseTimeZone(), + ',all_day' for allDay()
          'period' => AsDateRange::columns('starts_at', 'ends_at', timeZone: 'timezone', allDay: 'all_day'),
          'price' => AsMoney::class.':price_cents,currency',             // the currency in a column
          'fee' => AsMoney::class.':fee_cents,CAD',                       // always in CAD
      ];
  }
  ```

  - `AsDateRange` gives `['start' => ?CarbonImmutable, 'end' => ?CarbonImmutable]`, with `timeZone` and `allDay` when they have a column, or null. It stores a day at its midnight and a date-time converted to the zone of the app, as the `datetime` cast does. Without a column for them, the zone and `allDay` of a value are lost.
  - `AsMoney` gives a `Panneau\Money\Money`, or null. Its second argument is a currency when it is a known ISO 4217 code in capitals, a column otherwise. It takes a `Money`, `{ amount, currency }` or null, refuses an amount in another currency than a fixed one, and refuses to read an amount that isn't an integer: convert those first (below).
  - In a group, a repeater or a JSON column, both are kept as their JSON values.
- **`Money`** is a value object: `Money::of(1250, 'CAD')`, `Money::fromDecimal('12.5', 'CAD')` (rounded half away from zero to the digits of the currency, without the errors of floating point: `1.005` is 101 cents), `toDecimal()` (`'12.50'`), `format('fr_CA')` (`1 250,00 $`, with `ext-intl`; the amount and the code without it), `equals()`, and `toArray()` and JSON as the protocol's value. `Money` fields serialize it.
- **Lists.** Without columns, a list shows `daterange` and `money` fields with the other simple types. On an attribute with the `AsDateRange` cast, `EloquentRepository` reads a `date-range` filter as an overlap: the items whose range starts on or before `to` and ends on or after `from`, where a null bound never limits it and items without a range are left out; a sort on it sorts by its start column. A sort on an `AsMoney` attribute sorts by its amount column, whatever the currency. `calendar()` takes a `daterange` field: the calendar asks for each month through that same filter.
- **Sessions** of a performance or a screening are a compound field (decisions 0053 and 0065), `"type": "sessions"` with `multiple`: `Sessions::make('sessions')` has `dates`, a `DateRange` with `time()` (`dates(fn (DateRange $dates) => …)` to change it), `venues()` adds `venue`, a `Relation` to the resource of the venues, and `append()` other fields. They are kept as the value of the repeater (a JSON column with the `array` cast), or in rows of their own by the project's repository.
- **Amounts kept in major units.** `php artisan panneau:convert-money` turns the floats, decimals and numeric strings of `panneau.money.columns` into minor units, in the currency of `panneau.money.currency` (`--currency` to use another):

  ```php
  // config/panneau.php
  'money' => [
      'currency' => 'CAD',
      'columns' => ['products.price:price_cents', 'orders.data:total'],
  ],
  ```

  - `table.column:target_column`, when the table has that column: the amount of `column` goes to `target_column`, an integer column the project added by migration for the `AsMoney` cast. A row whose target is filled is never overwritten.
  - `table.column:path.in.json` otherwise: the number at that key of the JSON column becomes a money value, `{ "amount", "currency" }`, in place.
  - What doesn't read as a number stays as it is, and `-v` lists it by its shape (`99,99 $`, an `a` for each letter), never its value. `--dry-run` counts and lists without writing. Rows are read and written by their `id`, without their models; running it again changes nothing.
- **From 1.x.** `--check` lists two date fields of a file named as a start and an end (`starts_at` and `ends_at`), and `Number` fields with a currency in their strings (a `$` suffix): neither change is automatic (see the [migration guide](migration.md)).

### Shared block types

A `Repeater` with `types()` (blocks) is declared once in PHP, but each place it is used puts it in the definition: each type of a resource, each resource, and each block that holds blocks. The definition sends the lists of block types that repeat once, in `blockTypeSets`, and the repeaters name them with `typeSet` ([panneau-js decision 0094](https://github.com/folkloreinc/panneau-js/blob/v5.x/docs/decisions/0094-shared-block-types.md)); clients resolve them into `types`. Nothing to declare: lists with the same content are shared, under the name of the first field that has them (`blocks`, `blocks-2`).

A `BlockType` takes an `icon()`, a `description()`, what the block is for under its label in the menu of types, and an `itemTitle()`, the title of its blocks in their collapsed header in place of the repeater's `settings.itemTitle`: a field name (`heading`), or a template of field names in braces (`{name} ({role})`) ([panneau-js decision 0109](https://github.com/folkloreinc/panneau-js/blob/v5.x/docs/decisions/0109-duplicate-add-in-between-and-titled-blocks.md)).

Each `BlockType` is also built once per request and locale ([#246](https://github.com/folkloreinc/laravel-panneau/issues/246)), with the fields and blocks it holds: a list of block types given as the same instances to several repeaters, such as those of each type of a resource and of the blocks that hold blocks, is built once. Lists built again for each place, by a method that makes new instances, are still shared in the definition, but built each time. `fields()` and `icon()` build a block type again; a change to one of its fields after the definition is built in a request isn't seen until the next.

### Fields that hold fields

One traversal walks the values of the fields that hold fields (decision 0034, [#341](https://github.com/folkloreinc/laravel-panneau/issues/341)): rules, extraction, preparation, the JSON form, references and the examples of `describe` are visitors of it. A field type behaves in a group, in a block, or in a block of a localized list, as it does at the top of a form, and a field never walks its fields itself.

- **Paths:** the field, then its locale when it is localized, then the index when it is a list, then the child field: `blocks.fr.2.image`, or `blocks.2.caption.fr` when the caption is localized and the list isn't. Without a value, a locale or an index is `*`. Errors, `prepareValue()` and `prepareAbsent()` get these paths, and the client builds the same ones.
- **Locales, once:** the traversal expands a localized field into its locales, whatever its type. When saving, the locales are those of the panel. When reading an item, a value is keyed by locale when it is an empty array, or an object with a configured locale among its keys; anything else (a text stored before the field was localized, a list) is read as one value. A value whose own keys include a configured locale collides: an object with an `id`, in a panel with Indonesian, is read as a value in Indonesian. `localized(strict: true)` reads every array as keyed by locale, once the stored values are.
- **`NestsFields`:** `fieldSets()` gives every set of fields the field can hold, as its definition says them (`new FieldSet($fields)`, with `list: true` for a list of blocks, and a `type` per block type), and `levels($value)` those of one value. The trait `Panneau\Fields\Concerns\WalksFieldSets` gives `levels()` from `fieldSets()`. `Group` and `Repeater` implement it.
- **`ReferencesItems`:** `queueReferences($value, $references)` queues the items one value names, and `withReferences($value, $references)` puts references in their place. Those of a page of items are found at once, in one query for each resource. `Relation`, `Media`, `Image` and `Link` implement it. `Panneau\Contracts\Resources\References` is what they find items with, within the scope of their resource for the request.

A container of a plugin that is neither a group nor a repeater:

```php
class Columns extends Field implements NestsFields
{
    use WalksFieldSets;

    public function type(): string
    {
        return 'columns';
    }

    public function fieldSets(): array
    {
        return [new FieldSet($this->columns)];
    }

    protected function typeDefinition(): array
    {
        return ['fields' => array_map(fn (Field $field): array => $field->toDefinition(), $this->columns)];
    }
}
```

Its fields get their rules at `columns.{field}`, only its declared values are kept, and the relations and media it holds are references. The fixtures `tests/fixture/Fields/Columns.php` and `Reference.php` are complete examples, run at every level by `tests/Feature/Fields/TraversalMatrixTest.php`.

### Compound fields

A compound field ([panneau-js decision 0065](https://github.com/folkloreinc/panneau-js/blob/v5.x/docs/decisions/0065-compound-fields.md)) is a type of a plugin made of sub-fields. In PHP, it is a subclass of `Group` or `Repeater` whose `type()` isn't built in, and which sets its sub-fields with `fields()` in its constructor ([Public API](#field-types)): the definition gives that type, its `fields`, and `multiple` for a repeater, and the field validates, saves and serializes as the group or the repeater it is. The app lays it out with the type's plugin, or shows a group or a repeater without it.

```php
Credits::make('credits')->people(PeopleResource::class)->roles(RolesResource::class)->append([Textarea::make('note')]),
```

- **`Credits`**: `name`, the name of the person as text; with `people()`, `person`, a `Relation` to the resource of the people, and `name` for a person who isn't in it (shown when `person` is empty, `names(false)` removes it); `roles`, text, or a multiple `Relation` with `roles()`; `featured`; then the fields of `append()`. The `credits` plugin of `@panneau/fields` lays them out, and lists show `Ada Lovelace (Director), Jane Doe`.
- **`Sessions`**, above.
- **The publication** isn't a field: its fields stay at the top of the resource, where lists filter and sort them. `Layout\Publication::make([Field::make('published'), Field::make('published_at')])` frames them with the `publication` component of `@panneau/forms`, under the state of the item; `fields(published:, publishedAt:, status:)` names other fields. A `Layout\Component` takes children too, which the app shows without the component's plugin.
- **Panels of the sidebar.** A `Sidebar` node is a panel of the form's aside. `Sidebar::panel()` names the component that renders it ([panneau-js decision 0075](https://github.com/folkloreinc/panneau-js/blob/v5.x/docs/decisions/0075-panels-of-a-form-sidebar.md)): `save` (the state of the form and its Save button), `errors`, `publication` (the state of the item, its fields and a Publish / Unpublish button that saves: the field the button sets, `published` or the status, doesn't need to be listed, and the form leaves it out when it isn't), `actions` (those of the item) and `usages` (where the item is used, below), or a panel of a JS plugin. Its label is its title, its children are given to the component, and `props()` are the props of the component. Without the component, the app shows the children. `label()` titles a sidebar without a panel. The user can collapse a panel with a label, and the browser remembers it: `collapsed()` starts it collapsed (`"collapsed": true`), `collapsible(false)` keeps it expanded under its title (`"collapsible": false`). Both are sent only when they differ from these defaults, the last call wins, and a panel without a label doesn't collapse.

  ```php
  Sidebar::panel('save'),
  Sidebar::panel('publication', 'Publication', [Field::make('publishedAt')])
      ->props(['publishedAt' => 'publishedAt']), // fields other than published, published_at and status
  Sidebar::panel('actions'),
  ```

- **Where an item is used** ([panneau-js decision 0130](https://github.com/folkloreinc/panneau-js/blob/v5.x/docs/decisions/0130-where-an-item-is-used.md), `@panneau/*` 5.0.0-alpha.72 or later). `Sidebar::panel('usages', 'Used in')` lists, in the form of an item, the items of other resources that use it. Its sources are the `relation` filters, in the lists of the other resources the user can list (`viewAny`), whose `resource` is the item's resource: `RelationFilter::make('author_id')->resource(PeopleResource::class)` on articles makes the articles a source of the form of a person. Each source shows its count, its first five items and a link to its list filtered on the item, read as any list, with `filter[{id}]`, five items and their titles only; nothing is read while the panel is collapsed (`collapsed()` starts it so, until the user opens it), or in a create form. `props(['sources' => [...]])` keeps some sources, in its order: a resource id (`articles`), or a resource id and a filter id for one filter (`articles:author_id`); a name that matches none is ignored. Give such filters `withoutControl()` when only these links set them, and let `EloquentRepository` apply them by their relation ([Filters by a relation](#repositories)).

  ```php
  Sidebar::panel('usages', __('Used in'))->props(['sources' => ['articles:author_id', 'events']])->collapsed(),
  ```

### Addresses

The `address` type of [panneau-js decision 0054](https://github.com/folkloreinc/panneau-js/blob/v5.x/docs/decisions/0054-addresses.md): a postal address as one value, with its parts.

```php
Address::make('address')
    ->country('CA')                       // the country of a new address
    ->countries(['CA', 'US'])             // and preferred(), as Country
    ->requiredParts(['street', 'city', 'region', 'postalCode', 'country'])
    ->point(),                            // a map, and the point in the value
Text::make('zip')->postalCode(field: 'country'), // the rule on a text field: a code, or a field
```

- **Value:** `{ "street", "unit", "city", "region", "postalCode", "country" }`, and `{ "lat", "lng" }` in `point` with `point()`. Empty parts are left out. A street, a unit, a city, a region or a postal code fills an address (`Address::FILLING_PARTS`): without one, it is `null`, or its point alone (`{ "point" }`). A country alone, which the admin may set by itself, is no address. `region` is a value of the `region` type for the country (`QC`), `country` a value of the `country` type.
- **Checks.** Once the address is filled, as clients count it, the parts of `requiredParts()` are required (`street`, `city` and `country` without it; not the country when the field has `country()`, which saving sets), every part is a string of 255 characters at most, the country is one of `countries()` (or any code), and the postal code is one of the address's country. Errors are keyed by the path of the part: `address.postalCode`, `details.venue.street`, `address.fr.city` for a localized address. The point is checked whenever it is there. `required()` requires a filled address: a country or a point alone fails it.
- **The `postalCode` rule** (`Panneau\Rules\PostalCode`) is a portable rule: `{ "rule": "postalCode", "value": "CA" }`, or `{ "field": "country" }` for another field of the same object, as for `before`. It checks the format of Canada (`H2X 1Y4`, without the letters Canada Post doesn't use) and of the United States (`12345`, `12345-6789`) once normalized; postal codes of other countries, or without a country, pass. `PostalCode::normalize()` and `PostalCode::isValid()` do the same in a project.
- **Saving** trims the parts, puts the country in capitals (or `country()` on an address that has parts and no country), the regions of Canada and the United States as their codes (`Québec`, `Quebec` and `qc` are `QC`), and the postal code in the format of its country (`h2x1y4` is `H2X 1Y4`, `123456789` is `12345-6789`; elsewhere in capitals, spaces collapsed). `Address::normalize()` does the same.
- **Lists.** Without columns, a list shows an `address` field with the other simple types, on one line.
- **Model.** The attribute needs a JSON column with the `array` cast.
- **Addresses kept in separate columns.** `php artisan panneau:convert-addresses` writes the address of each row in a JSON column, from the columns of `panneau.addresses.columns`: the target `table.column`, and the source of each part, a column of the same table, or `column:path.in.json` for a key of a JSON column (`city:fr` for a localized column, `data:address.street` for a group of 1.x).

  ```php
  // config/panneau.php
  'addresses' => [
      'country' => 'CA', // the country of an address without one
      'columns' => [
          'venues.address' => ['street' => 'address', 'unit' => 'address2', 'city' => 'city',
              'region' => 'province', 'postalCode' => 'postal_code', 'country' => 'country'],
      ],
  ],
  ```

  - Parts are normalized as saving does. Countries become codes from their names in English or French (`Canada`, `États-Unis`) with `ext-intl`, and two-letter codes are put in capitals. Regions of Canada and the United States become their codes from their names in English or French, in any case, with or without accents (`Québec`, `Qc`, `Qué.`).
  - A country, a region of Canada or the United States, or a postal code it can't convert stays as typed, and `-v` lists it by its shape (`a9a 9a`), never its value: its form refuses it until it is fixed. `--dry-run` counts and lists without writing, `--country` replaces `panneau.addresses.country`, and arguments convert some targets only.
  - A row whose target already holds an address is left alone: running it again changes nothing, and keeps the addresses edited since. The target can be one of the sources (a text column of streets that becomes the JSON column of addresses). Rows are read and written by their `id`, without their models.

### Links

The `link` type of [panneau-js decision 0055](https://github.com/folkloreinc/panneau-js/blob/v5.x/docs/decisions/0055-links.md): the link of a button, a card or a menu item.

```php
Link::make('cta')
    ->pages(PagesResource::class, EventsResource::class) // the resources of page links
    ->resolvePageUrlUsing(fn (object $page, string $resource): ?string => route($resource.'.show', $page))
    ->types(['page', 'url', 'email', 'file', ['id' => 'anchor', 'label' => 'Anchor', 'pattern' => '^#[\w-]+$']])
    ->libraries([DocumentsResource::class])              // the libraries of file links
    ->newTab('external')                                 // choose (the default), external or never
    ->linkLabel('required'),                             // optional (the default), required or none
```

- **Value:** `{ "type", "url", "page", "file", "label", "newTab" }`, or `null`. `url` is the `href`: `https://…` for `url` links, `mailto:…` for `email` links, `tel:+…` (E.164) for `tel` links, the text typed for a site's types. `label` is a string per locale (`{ "fr": "…" }`), or a string in a `localized()` link, whose every part is per locale already. `newTab` is always there.
- **Types.** `types()` lists built-in types by their name, a string, and a site's types as arrays (an `id`, a `label`, an optional `pattern` and `placeholder`): a built-in type given as an array, or an unknown name, throws. Without it: `url`, `email` and `tel`, after `page` with `pages()`. A `page` type without `pages()` is left out, as clients do. `label()` is the label of the field: the setting of link labels is `linkLabel()`.
- **Checks**, keyed by the path of each part: `link.type` must be one of the types; `link.url` is required for the types with a URL, an `http://` or `https://` URL for `url` links, `mailto:` and an email address (and a query, if any) for `email` links, `tel:` and a number in E.164 for `tel` links, the `pattern` of a site's type; `link.page` must be an item of the resources of `pages()`, within their scope, and `link.file` a media of the libraries, checked as a `media` field checks its media; `link.label` is required (a locale at least) with `linkLabel('required')`. Labels are 255 characters at most.
- **Requests** send a page as its id, or `{ "id", "resource" }` when the field has several resources, and a file as a `media` field's value. Saving keeps the parts of the type only: the repository receives `{ "type", "page": { "id", "resource" } }` for a page, the `url` of other types, the filled labels, and `newTab`, false with `newTab('never')`, and with `newTab('external')` true for `url` and `file` links and a site's types that point to another site (`https://`, `//`), false for the others. The `url` of `page` and `file` links is ignored.
- **Items** give a page as a reference, `{ "id", "resource", "label" }`, with the URL of `resolvePageUrlUsing()` in `url` (left out without it: a site resolves the page itself), and a file as a `MediaReference`, with the URL of its file in `url`, at every level: in groups and blocks too.
- **Model.** The attribute needs a JSON column with the `array` cast.

### File

A `file` field holds files that belong to the item, outside the media library: a PDF, an attachment. Panneau stores them on a disk and keeps their stored value in the item.

```php
File::make('terms')
    ->accept(['application/pdf'])   // portable rules, in the definition
    ->maxSize(10_000_000)
    ->disk('s3')                    // default: the app's default disk
    ->directory('terms')            // default: files
    ->visibility('private'),        // default: private
File::make('attachments')->multiple()->max(5),
```

- **Definition.** `multiple`, `accept` and the `accept` and `maxSize` rules, like `media`. The disk, directory and visibility stay on the server.
- **Requests** send, for each file:
  - `{ "upload": "upl_…" }`, a completed direct upload of the user, to add or replace it;
  - a file in `multipart/form-data`, when uploads are not direct;
  - the stored file the item gave, to keep it;
  - `null` to remove it (an empty list with `multiple()`).
- **Validation.** An upload that is unknown, still open, expired or another user's is a `422` on the value's path (`terms`, `attachments.1`, `sections.2.file`). `accept` and `maxSize` are checked on the MIME type and size that the upload recorded when it completed, or that were detected for a file in the request, never on what the client sends next to them. A stored file sent back must be one of the item's own: it is found by its URL (without the query string, which changes for temporary URLs) or its name. Its path, disk or URL from the client are never used.
- **Saving.** Each new file is copied from the upload (`readStream()`) or the request to `{directory}/{ulid}/{name}` on the field's disk, with a safe version of its name. The repository receives its stored value, `{ "disk", "path", "name", "mime", "size" }`, or a list of them. Files that the save replaced or removed are deleted once the repository saved the item; new files are deleted if the save fails (a `creating` or `updating` hook, or the repository, throws). Deleting the item leaves its files, since a soft-deleted item can come back: delete them in the `deleted()` hook if needed, with `File::storedFiles()`.
- **Items** give the protocol's `StoredFile`, `{ "name", "url", "mime", "size" }`. A public file gets the disk's `url()`, a private file a `temporaryUrl()` that lives `panneau.files.url_ttl` seconds (3600 by default), and `url` is null when the disk gives neither.
- **Model.** With `EloquentRepository`, the attribute needs a JSON column (`$table->json('terms')->nullable()`) with the `array` cast. In a `Group` or a `Repeater`, the file's stored value is part of the group's or the blocks' JSON.
- **Not localized.** A file field can't be `localized()`.
- **In an action**, a `File` parameter is validated the same way, but nothing is stored: `$values->file('file')` gives its file (`ActionFile`: `name`, `mime`, `size`, `readStream()` and `contents()`), whether it came as a direct upload or in a `multipart/form-data` request, which is how the app sends it without direct uploads. Nothing keeps it after the request. `$values->upload('file')` gives the upload, for a direct upload only.

### Slug

Laravel side of [panneau-js decision 0032](https://github.com/folkloreinc/panneau-js/blob/v5.x/docs/decisions/0032-field-checks-and-slugs.md): a slug that checks its value with the backend as it is typed. See [decisions/0011](decisions/0011-slug-checks.md).

```php
Slug::make('slug')->from('title')->localized()
    ->unique(fn (Builder $query, array $values) => $query->where('parent_id', $values['parent'] ?? null))
    ->url(fn (string $slug, ?string $locale, array $values, ?string $id): ?string => $this->pageUrl($slug, $locale, $values))
    ->disabledWhen(fn (array $values, ?string $id): bool => ($values['handle'] ?? null) === 'home'),
```

- **`unique(?Closure $scope = null)`.** No other item of the resource, within its scope, has the slug: per locale for a localized slug, excluding the item being updated. Saving refuses a taken slug with a `422` on its path (`slug`, `slug.fr`). The closure narrows the lookup further, such as per parent.
- **`url(Closure $url)`** gives the URL of a slug, or null. The field shows it as a link, and the URL without the slug at its end as the prefix in front of the slug (`https://example.com/fr/vacances/` for `…/vacances/ete`). When the URL doesn't end with the slug as typed (it encodes it, or adds a suffix), there is no prefix.
- **`disabledWhen(Closure $disabled)`:** the field doesn't apply to some items, such as the home page's slug. The check answers `disabled`, and the field is read-only. It doesn't change saving.
- **`check`.** Any of the three puts `"check": true` in the field's definition. A slug without them is the plain `slug` type, with a fixed `settings.prefix` if any.
- **The form's values.** The closures receive the form's values, keyed by field name, as they would be saved: relations as ids (the related item's public id). They are the values the client sent, over those of the item being edited, since an update sends only what changed, and they are not validated yet: use them to compute a URL or a scope, nothing else.
- **The check endpoint.** `POST {path}/api/resources/{resource}/fields/{field}/check`, with `{ "value", "locale", "id", "values" }`, answers `{ "available", "suggestion", "prefix", "url", "disabled" }`:
  - `available` is false when another item has the value; an empty value is always available. `suggestion` is then the value with `-2`, `-3`…, the first that is free among `Slug::SUGGESTIONS` (50), or null.
  - It runs with the permission to create (`id` null), or to update the item `id`, which is found within the resource's scope (`404` otherwise). A field that doesn't exist at the top of the resource, or has no check, is a `404`. A request without `value`, or with a locale that isn't one of `panneau.locales`, is a `422`. A localized slug without `locale` is checked in the default locale.
  - It isn't authoritative: saving validates uniqueness again.
  - The endpoint is generic: any field type can override `hasCheck()` and `check()` of `Field`. Only fields at the top of a resource check: the definition leaves `check` out of fields in groups, blocks and actions.
- **The lookup.** `EloquentRepository` looks the value up with `slugQuery()`: the column named after the field, or the locale's key of a JSON column (`slug->fr`) for a localized slug, within the scope, deleted items included (a unique index counts them too). The closure of `unique()` receives that query. Override `slugQuery()` to look elsewhere, such as a table of translations. Other repositories implement `ChecksSlugs`:

  ```php
  interface ChecksSlugs
  {
      public function slugExists(string $field, string $value, ?string $locale, ?string $exceptId, array $scope, array $values): bool;
  }
  ```

  They scope the lookup with `$values` themselves: the closure of `unique()` is for Eloquent queries. `unique()` on a repository that has neither throws a `LogicException`.
- **Only at the top of a resource.** A slug in a group or a block isn't unique within the resource: `unique()` is ignored there.

## Actions

Laravel side of the [shared decision on actions](https://github.com/folkloreinc/panneau-js/blob/v5.x/docs/decisions/0017-actions.md). An action is a class listed in the resource's `actions()`.

```php
final class PublishPages extends Action
{
    public function scope(): array
    {
        return [ActionScope::Item, ActionScope::Selection];
    }

    public function fields(): array
    {
        return [Boolean::make('notify')->label(__('Notify subscribers'))];
    }

    public function confirm(): ?Confirm
    {
        return Confirm::make(__('Publish :count pages?'));
    }

    public function authorize(User $user, object $page): bool
    {
        return $user->can('publish', $page);
    }

    public function handle(Collection $pages, ActionValues $values, ActionResult $result): ActionResult // Entities in Folklore projects
    {
        foreach ($pages as $page) {
            if ($page->title === null) {
                $result->failed($page, __('The title is required.'));

                continue;
            }

            $page->publish(notify: $values->boolean('notify'));
            $result->succeeded($page);
        }

        return $result->refresh(ActionRefresh::Items);
    }
}
```

- **Declaration.** `label()`, `icon()`, `tone()`, `scope()`, `placement()`, `destructive()`, `confirm()`, `fields()` and `layout()` are serialized into the definition. `tone()` is the color of the action, a tone of the theme ([panneau-js decision 0091](https://github.com/folkloreinc/panneau-js/blob/v5.x/docs/decisions/0091-actions-in-their-tones.md)): its icon in rows and its outline in the header of an item. The action id is derived from the class name (`publish-pages`), or set with `id()`.
- **Kinds.** Server actions extend `Action`. `LinkAction::make('preview')->url(...)` and `ClientAction::make('copy-link')->component('copy-link')` cover the two other kinds, with no PHP logic. A client action on items or selections is authorized as a server action is, by the policy: each item's `abilities` has its id, from the policy method named after it (`copyLink`), `runAction()`, or `update`; the app hides it where it is `false`. Links have no ability of their own.
- **Built-in item actions** ([panneau-js decision 0040](https://github.com/folkloreinc/panneau-js/blob/v5.x/docs/decisions/0040-row-links-and-open-mode.md)). `show`, `edit`, `duplicate` and `delete` exist on every resource without being declared. The app shows each one on the items whose ability allows it: `view`, `update`, `duplicate`, `delete`; a missing or `false` ability hides it. It labels them and gives them their icons.
  - **Abilities.** Every item has the four: `view`, `update` and `delete` from the policy; `duplicate` from the policy's `duplicate()`, or else `create` on the resource, and `false` unless the resource opts in with `duplication()` (below), when the repository isn't `Duplicable`, or for a media library, whose copies would share the media's file (`ResourceRegistry::duplicable()`).
  - **`itemActions()`** says which ones the app shows, in which order: `['edit', 'delete']`, `[]` for none. Null, the default, shows the four, and is left out of the definition. An unknown id throws. **It only hides buttons:** the API still answers what the policy allows. To forbid an action, the policy refuses it, which hides the button too:

    ```php
    public function itemActions(): array
    {
        return ['edit', 'delete']; // the list of orders shows no show or duplicate
    }

    // OrderPolicy: no order is deleted, from the list or through the API
    public function delete(User $user, Order $order): bool
    {
        return false;
    }
    ```

  - **`delete`** is the action `delete`, which answers for every resource (`POST /resources/{resource}/actions/delete`, with selections and dry runs), authorized by the policy's `delete`. It isn't in the definition: declare a subclass of `DeleteAction` to change its label, icon or confirmation, and the declared one replaces it. What it does is final (`id()`, `handle()`, `inverse()`, `supportsDryRun()`, `destructive()`): a deletion that does more is an `Action` of its own, with another id. `EditAction`, `ShowAction` and `RestoreAction` are `final`.
    - **With a trash** (a `Restorable` repository: a model with `SoftDeletes`), it is undoable ([panneau-js decision 0063](https://github.com/folkloreinc/panneau-js/blob/v5.x/docs/decisions/0063-undo-instead-of-a-confirmation.md)): the definition declares `{ "id": "delete", "undoable": true }`, the app runs it without a confirmation, and its result carries `"undo": { "action": "restore", "items": [...] }` with the ids it deleted. "Undo" in its toast runs the built-in `restore` (`RestoreAction`), which finds the items among the deleted ones by their ids, and is authorized by the policy's `restore`, or `delete` without one. It is offered nowhere. A declared `DeleteAction` subclass keeps its own confirmation. A model without `SoftDeletes` keeps the confirmation.
    - **The items that go with an item** ([panneau-js decision 0137](https://github.com/folkloreinc/panneau-js/blob/v5.x/docs/decisions/0137-deleting-the-items-that-go-with-an-item.md)): `Resource::deletesWith()` returns groups of items to offer with the delete of an item. `DeletesWith::filter('events', 'orders')` finds them by a filter of the other resource's list on the item, as the `usages` panel does (with ids of the selection at once when the filter is `multiple()`, one item at a time otherwise); `DeletesWith::using('events', fn (Collection $items, ActionContext $context): iterable => ...)` gives them itself, for example to leave out those shared with other items; it can return a `LengthAwarePaginator` of `UNDO_LIMIT + 1` of them with the total of all, so as not to read them all, since a group above `UNDO_LIMIT` shows only its count. `label()` names the group (the resource's plural label by default), `checked()` offers it checked, `exclusive()` leaves out the items that also go with an item outside the selection, by the value of their field named after the filter (or the field given to it, which a group with a closure needs), read as the item is sent to the client: an event of two orders is offered only when both are deleted. A resource whose field doesn't hold them all (one that hides items in the trash, say) gives its items itself. The definition then declares `{ "id": "delete", "dryRun": true, "related": true }`. The dry run of `delete` lists, in `related`, the items of each group that the user may delete (`viewAny` of their resource and its `delete` for each item), not those of the selection, with titles up to `UNDO_LIMIT` and their total. A run with `"related": { "<group>": [ids] }` deletes those that still go with the selection, by the `delete` of their own resource (its policy, hooks, trash, items in use), and leaves the others alone, in the `results` of their group (`not_found` for those no longer related, `forbidden`, `in_use`, or a failure); those that the delete of the selection took with it (a foreign key that cascades, a hook of the model) count as deleted, and its undo puts back those of them in the trash; its result lists them in `related`, and its `undo` carries the ones of a resource with a trash, which `restore` puts back by the `restore` of their resource. Only one level: the items of a group are not asked for their own groups. `run_action` of agents asks for a confirmation when the dry run finds related items, and takes `related`.
    - **Items in use** (#189): a repository that can't delete an item because something else uses it throws `Panneau\Exceptions\ItemInUseException` from `delete()`, before it changes anything. `delete` reports that item as `skipped` with the reason `in_use`, which the app explains in its toast, and deletes the others of the selection: the `undo` lists only those. The resource's `deleted` hook isn't called for it. A `DELETE` of the item answers a `409` problem. `MediathequeRepository` throws it for a media that a model uses (`MediaInUse`).
  - **`duplicate`** is off until the resource opts in: only it knows what a copy needs (its blocks, its media, its children), and a copy that leaves them out is worse than none. `duplication()` returns what a copy includes; the repository has to be `Duplicable` too (`EloquentRepository` is).

    ```php
    public function duplication(): ?Duplication
    {
        return Duplication::make()->relations(['tags', 'sections', 'sections.media']);
    }

    public function duplicating(object $page, object $copy, Request $request): void
    {
        // Before the copy is saved: a draft of the current user
        $copy->title = $page->title.' (copy)';
        $copy->published = false;
        $copy->published_at = null;
        $copy->author_id = $request->user()->getAuthIdentifier();
    }
    ```

    - `POST /resources/{resource}/{id}/duplicate` answers `201` with the copy and its `ETag` (an app that mounts `resourceRoutes(only: [...])` without `duplicate` has no duplicate: the ability is false); `403` when the item's `duplicate` ability is false (it needs `view` on the item, since the copy is answered in full), `404` outside the scope, and `409` when the copy still hits a unique value of the table (nothing is saved).
    - **What is copied.** `EloquentRepository` copies the attributes with `replicate()` (so a `BelongsTo` keeps its parent), and the relations of `relations()`, which it checks when the definition is built (a relation the model doesn't have, or without a return type, throws there): `BelongsToMany` and `MorphToMany` attach the copy to the same items with the same pivot values (an order, a handle); `HasOne`, `HasMany`, `MorphOne` and `MorphMany` copy the children, and `sections.media` the relations of the copied children. Another kind of relation throws.
    - **What is never copied by default:** relations that `relations()` doesn't list, the files of media (a copy points to the same media), and what isn't a relation of the model. The `creating`/`created`/`saved` hooks of the resource and the preparation of the fields (`Form::prepare()`) don't run.
    - **Unique slugs** (`Slug::unique()`) get a free value: the item's with `-copy`, then `-copy-2`, `-copy-3`…, in each locale.
    - **Hooks.** `duplicating($item, $copy, $request)` changes the copy before it is saved (the invariants of `creating()`, such as the author, apply to copies there), and `duplicated($item, $copy, $request)` runs once it is saved with its relations. With Eloquent, all of it runs in one transaction: an exception rolls the copy back.
  - **`show` and `edit`** are links the app resolves to its routes. `EditAction` and `ShowAction` replace them: `EditAction::make()->url('/editor/{id}')`, `->route(...)`, `->label(...)`, `->placement(...)`, sent as `{ "id": "edit", "kind": "link", "scope": ["item"], … }`. A `show` with a URL would replace the link to the panel or to the page of the item, and only shows with `open()` returning `'panel'` or `'show'`: the page of the item on the site comes from `Resource::siteUrl()`, below. They don't run: `POST /resources/{resource}/actions/edit` is a `404`. The ids `show`, `edit` and `visit` are reserved for links: a server or client action that has one throws when the actions are resolved.
  - **`visit`** opens the page of the item on the site, in a new tab, on the items that have a `siteUrl` ([panneau-js decision 0131](https://github.com/folkloreinc/panneau-js/blob/v5.x/docs/decisions/0131-the-page-of-an-item-on-the-site.md)): the app adds it, and the resource only implements `siteUrl()`. A resource without pages returns null, and has no `visit`.
- **What opens an item** ([panneau-js decision 0082](https://github.com/folkloreinc/panneau-js/blob/v5.x/docs/decisions/0082-items-open-in-their-form.md)). `Resource::open()` returns `'edit'` (the default): the title of an item opens its form, the show route redirects there, and the app leaves out `show`. An item that can't be updated still opens in its panel. With `'panel'`, the title opens the item's details in a panel next to the list, with "View" and "Edit" in rows: for items read more than edited (orders, submissions), or shown with their preview. The definition always writes `open`, so that `@panneau/*` from before decision 0082, which reads a missing `open` as `panel`, opens items the same way. Another value throws when the definition is built.
- **An item that opens a page** ([panneau-js decision 0120](https://github.com/folkloreinc/panneau-js/blob/v5.x/docs/decisions/0120-dashboard-pages-with-params.md)). With `@panneau/*` 5.0.0-alpha.57 or later; earlier versions read `page:…` as a value they don't know, and open the form. `open()` can return `Open::page('content-stats')`, a page of `Panneau::pages()` with one param, which gets the item's id: `"open": "page:content-stats"`, which a client older than the decision reads as `edit`. The rows of its list, the global search, the recent items, the `list` widgets, the item just created and the links of `relation` fields go there, with the period of the list; "View" still opens its details in the panel, and the edit route the form. For a user who doesn't have the page, or can't view it, the items open with `otherwise()`: `edit` by default, or `panel`. A page that doesn't have exactly one param throws a `LogicException` when the definition is built.
- **An item with a page of its own** ([panneau-js decision 0123](https://github.com/folkloreinc/panneau-js/blob/v5.x/docs/decisions/0123-the-show-page-of-an-item.md)). With `@panneau/*` 5.0.0-alpha.63 or later; earlier versions read `show` as a value they don't know, and open the form. `open()` returns `'show'`: every link to an item goes to its page, at the show route, full width, which `Resource::show()` describes (widgets, a period, the fields or not; see [The page of an item](#dashboard)). The panel isn't used, and the edit route still opens the form. **`show` or `Open::page()`:** pick `show` when the page *is* the item's own page, the one its title, its search result and its recent entry should open; pick a page with params (`Open::page()`) for anything else, such as a page about something that isn't an item of a resource, or a second page about an item.
- **Selection:**
  - The controller resolves the selection through the resource's repository and `scope()`: it applies the ids, or the list filters and search of a query selection, then the exclusions.
  - A selection never reaches items outside the resource's scope.
  - The server holds to the action's `scope()`: an action without `item` nor `selection` refuses a selection, and an action with `item` but not `selection` refuses a query selection or more than one id, with a `422` on `selection`, before any item is read or the action runs ([#468](https://github.com/folkloreinc/laravel-panneau/issues/468)).
- **Authorization:**
  - `authorize()` runs for every item. By default it calls the Policy method named after the action (`publishPages`), and falls back to `update`.
  - Items that are not allowed are reported as `skipped` with the reason `forbidden`.
  - `authorizeResource()` decides whether the action appears at all.
  - Item abilities serialize the allowed actions.
- **Dry runs.** An action that returns `true` from `supportsDryRun()` declares `dryRun` in the definition. A request with `"dryRun": true` then resolves the selection and checks each item like a run, and answers the summary of the items it would run on and those it would skip, without calling `handle()` and without validating the parameters. Lists use it to say how many items of a query selection will be skipped ([panneau-js#44](https://github.com/folkloreinc/panneau-js/issues/44)).
  - It is opt-in, since a dry run only checks abilities: opt in when `handle()` doesn't skip or fail items for other reasons. `DeleteAction` does, though its dry run can't tell the items in use, which a run skips.
  - A dry run of an action that doesn't support them is a `400`, and nothing runs.
- **Reviews** ([panneau-js decision 0145](https://github.com/folkloreinc/panneau-js/blob/v5.x/docs/decisions/0145-reviewing-an-action-before-it-runs.md), [decisions/0043](decisions/0043-actions-answer-reviews.md)). An action that returns `true` from `supportsReview()` declares `review` in the definition, and its parameters dialog shows what it will do before it runs: an import says what it read. A request with `"review": true` validates the parameters as a run does, resolves the selection, and calls `review()` instead of `handle()`, with an `ActionReview` to fill; the answer is a `200` action result with its rows. Nothing must change in `review()`.

    ```php
    class ImportPages extends Action
    {
        public function supportsReview(): bool
        {
            return true;
        }

        public function review(Collection $items, ActionValues $values, ActionReview $review): ActionReview
        {
            $review->columns(['line' => 'Line', 'title' => 'Title']);
            foreach ($this->rows($values->file('file')) as $line => $title) {
                match (true) {
                    $title === '' => $review->failed(['line' => $line, 'title' => $title], 'The title is required.'),
                    $this->exists($title) => $review->skipped(['line' => $line, 'title' => $title], 'Already there.'),
                    default => $review->row(['line' => $line, 'title' => $title]),
                };
            }

            return $review->message('…');
        }
    }
    ```

  - **Rows.** `row()` for a row that will succeed, `failed($values, $message)` and `skipped($values, $message)` for the others, which the summary counts. Values are given by column id: a string, a number, a boolean or null; an enum, a date or a stringable object is written as a string, and anything else throws an `InvalidArgumentException`. Keys that aren't columns are left out.
  - **Limit.** A review sends the first `ActionReview::ROW_LIMIT` rows (500), and counts the others in `total` and the summary. Past them, it still sends the rows that will fail or be skipped, up to as many again, so that what to fix shows wherever it is in the file. Every value is checked, sent or not.
  - **Columns first.** Rows keep only the values of the columns set before them, and a review with rows and no columns throws a `LogicException`.
  - **`blocked()`**: the action won't run as reviewed, such as an import that a failed row stops. The app disables its button and shows `message()` next to it. `handle()` must refuse the same values: the app doesn't send the review again before the run.
  - **Refusing what a parameter holds.** `review()` and `handle()` throw a `ValidationException` keyed by the parameter (`file`), shown on its field, for a file that can't be read.
  - A review of an action that doesn't answer them, or a request with both `review` and `dryRun`, is a `400`, and nothing runs.
- **Validation.** Parameters are validated like resource fields, with portable rules and server-only rules. `handle()` receives only validated values.
- **Results.** `ActionResult` collects:
  - succeeded, failed and skipped items;
  - a message;
  - what to refresh;
  - an optional redirect;
  - an optional download, served through a temporary signed URL;
  - how to undo it (`undo()`), which the controller sets for an action with an inverse.
- **Undo** ([panneau-js decision 0063](https://github.com/folkloreinc/panneau-js/blob/v5.x/docs/decisions/0063-undo-instead-of-a-confirmation.md)). An action declares the action that undoes it, of the same resource: `undoneBy('unarchive')` on an instance, or `protected ?string $undoneBy = 'unarchive';` in its class (`inverse()` reads it). The definition then declares it `"undoable": true`: the app runs it without a confirmation, unless it sets one, and the result of a run carries `"undo": { "action": "unarchive", "items": [...], "params": {...} }` with the items that succeeded (not those it skipped or failed), and the parameters given to `undoneBy()`.

    ```php
    class ArchivePages extends Action
    {
        protected ?string $undoneBy = 'unarchive-pages';
        // handle(): skip the pages already archived, so that the undo leaves them alone
    }

    class UnarchivePages extends Action
    {
        protected bool $hidden = true; // offered nowhere: "placement": [], or ->hidden()
    }
    ```

  - The inverse is a normal action of the resource, checked by the same policies. `hidden()` (or `$hidden`) offers it nowhere; it still runs as an undo.
  - Only for an action whose inverse doesn't depend on each item's previous value: "Change the status" of items that each had their own is not undoable.
  - **The limit of the protocol:** a run on more than `Action::UNDO_LIMIT` items (100) carries no `undo`, nor one where nothing succeeded. The app confirms such runs before they start.
- **Queued actions** (**not built yet**: today a selection above the limit is refused, see [Action requests](#http-layer)):
  - An action that implements `ShouldQueue` runs on the queue. It does the same when the selection is larger than `config('panneau.actions.sync_limit')` (500 by default).
  - Items are processed in chunks (`chunkSize()`), through a job batch. This needs a repository with the `ChunkedQuery` capability.
  - Progress and results are stored in a `panneau_action_runs` table, and `ActionRunFinished` is dispatched at the end.
  - An action that can't be queued refuses selections above the limit with a `422`.
- **Built-in actions:** the item actions above (`delete`, which answers dry runs, and `duplicate`, for the resources that opt in), and `restore` (`RestoreAction`), the undo of `delete` on repositories that are `Restorable`; the others are **not built yet**.
  - `ExportAction`: CSV, or XLSX with an optional dependency; queued.
  - `ImportAction`: file field and column mapping; validates each row with the resource's rules; reviewed before it runs; queued. Until then, a project writes its import as an action with a `File` parameter and a `review()` (see Reviews, above).

  Resources enable them in `actions()`, and can extend them.

## Flows

A guided flow is a task in several steps, a wizard, that the server drives ([panneau-js decision 0132](https://github.com/folkloreinc/panneau-js/blob/v5.x/docs/decisions/0132-guided-flows.md), [decisions/0042](decisions/0042-guided-flows.md)): each step is a form that the server saves when it is submitted, and the next steps get what it saved. A flow belongs to no resource.

Flows are off by default. Turn them on, publish the migration of their runs, and schedule the expiry:

```php
// config/panneau.php
'flows' => ['enabled' => true, 'lifetime' => 30 * 86400],
```

```bash
php artisan vendor:publish --tag=panneau-flows-migrations && php artisan migrate
```

```php
// routes/console.php
Schedule::command('panneau:expire-flow-runs')->daily()->withoutOverlapping()->onOneServer();
```

A flow lists its steps. Its id comes from its class (`SetUpFestivalFlow` is `set-up-festival`):

```php
use Panneau\Flows\Flow;
use Panneau\Flows\FlowResult;
use Panneau\Flows\FlowRun;
use Panneau\Flows\ResourceStep;

class SetUpFestivalFlow extends Flow
{
    public function label(): string
    {
        return __('Set up a festival');
    }

    public function icon(): ?string
    {
        return 'calendar-plus';
    }

    public function steps(): array
    {
        return [
            // Creates an edition, with the rules, the hooks and the policy of its resource
            ResourceStep::create('edition', EditionsResource::class)->fields(['name', 'year']),
            // A selection of that edition: its title starts from the edition, and its edition
            // is set on the server
            ResourceStep::create('selection', SelectionsResource::class)
                ->fields(['title'])
                ->values(fn (FlowRun $run): array => ['title' => __('Official selection :year', ['year' => $run->item('edition')->year])])
                ->with(fn (FlowRun $run): array => ['edition' => $run->itemId('edition')]),
            AddFilmsStep::make('films')->optional(),
        ];
    }

    public function finished(FlowRun $run, FlowResult $result): FlowResult
    {
        return $result
            ->message(__(':name is ready.', ['name' => $run->item('edition')->name]))
            ->link(__('Open the selection'), $run->item('selection'));
    }
}

// In a service provider
Panneau::flows([SetUpFestivalFlow::class]);
```

- **`ResourceStep`** saves into a resource, through its operations: the same rules, repository, hooks and policy as its endpoints. `fields()` picks the resource's fields by name; the client can't set the others, and `with()` sets values on the server. The item goes in the run under the id of the step, or the key given as third argument.
  - `create()` creates the item. Submitted again after Back, it updates the item it created. Cancel can delete it.
  - `update()` updates the item that an earlier step put in the run under its key.
  - `collect()` validates its fields and keeps their values, without saving: the `create()` of the same item saves them with its own. Fill one long item a question at a time with `collect()` steps and a `create()` last.
  - `values()` gives the starting values of its form, from the run; once saved, the item's values come over them. `skipWhen()` passes over a step that has nothing to do.
- **`FlowStep`** is a step of the site's own: `fields()`, `layout()`, `values()`, and `handle(FlowValues $values, FlowRun $run)`, which saves what it wants and puts the items in the run with `$run->put('films', $films, FilmsResource::class)`. A `ValidationException` is a `422`, keyed by its fields. `skip()` passes over the step, `authorize()` says whether the user can do it, and `discard()` deletes what it saved, when the run is cancelled with "Delete them". `cancelled()` removes what it keeps outside the database for the run, such as a file it staged, whichever way the run ends without finishing: cancelled by the user, keeping or deleting what it saved, expired, or replaced by a new run of a flow that can't be resumed. It is called on every step that declares it, the last first, done or not, after the run is saved as cancelled; an exception is reported and the run stays cancelled. `component()` names a step drawn by a JS plugin instead of a form.
- **`FlowRun`** is what the steps read: `item()`, `items()` and `itemId()` give what earlier steps put in it, read again through their resource; `values()` the values a step was submitted with, and `remember()` keeps values for a later step without saving them.
- **Steps** have a `label()`, a `description()`, a `submitLabel()`, and can be `optional()`: the user can skip them. An optional step the user can't do is passed over; a required one keeps them from starting the flow (`abilities.start`).
- **`next()`** on the flow picks the step after a submitted one: the next one in order by default.
- **`resumable()`**, true by default: the user comes back to their open run. With false, starting again cancels it, keeping what it saved.
- **Where a flow starts:** a dashboard widget, `Widget::flow('festival', SetUpFestivalFlow::class)`, whose data is the user's open run; a menu entry, `MenuItem::flow(SetUpFestivalFlow::class)`; the create button of a resource, `createFlows()` on the resource; and an action in the header of a list, `FlowAction::make('set-up')->flow(SetUpFestivalFlow::class)`.
- **Runs** belong to their user: another user's run is a `404`. Each submission runs in a database transaction. A run expires after `panneau.flows.lifetime` from its last submission: an open run is then cancelled, keeping what it saved, when it is read or by `panneau:expire-flow-runs`. The command cancels the runs of the flows whose steps declare `cancelled()` one by one, in chunks, to call it (without a user: `$run->user()` is null), and the others in one update. The routes are under `/flows`: `POST /flows/{flow}/runs`, `GET /flows/{flow}/runs/{run}`, `POST /flows/{flow}/runs/{run}/steps/{step}`, `DELETE /flows/{flow}/runs/{run}` (`?discard=1`) and `GET /flows/runs?status=open&flow=`.

## Theme

`config('panneau.theme')` is sent as the definition's `theme`, the protocol's `DefinitionTheme` ([panneau-js decision 0024](https://github.com/folkloreinc/panneau-js/blob/v5.x/docs/decisions/0024-theme-model.md)). Its keys are the protocol's, as they appear in JSON:

```php
'theme' => [
    'extends' => 'brand',      // themes registered by JS plugins, by id: a string or a list
    'colorScheme' => 'auto',   // light, dark or auto
    'density' => 'comfortable', // compact, comfortable, touch or auto
    'palette' => ['blue' => '#0055ff'],
    'tokens' => ['panneau-color-accent' => 'var(--panneau-palette-blue)'],
    'dark' => ['panneau-color-surface' => '#101014'],
    'tones' => ['brand' => '#0055ff'],
    'components' => ['button' => ['variants' => ['pill' => ['panneau-button-radius' => '999px']]]],
    'densities' => ['compact' => ['panneau-control-height' => '1.75rem']],
    'fonts' => [['family' => 'Geist', 'src' => "url(/fonts/geist.woff2) format('woff2')"]],
],
```

- A theme defined in JS (`defineTheme()` of `@panneau/ui`) goes in the `themes` of a plugin, by id, in the project's entry, and the config names it in `extends`. The config only holds what changes per project or environment, such as the accent color.
- `resolveTheme()` of `@panneau/core` merges the extended themes, in order, then the config's own values.
- Null values and empty arrays are left out, so that an empty map isn't sent as a JSON list. Without `panneau.theme`, or when nothing is left, the definition has no `theme` and the app uses the default theme of `@panneau/ui`.
- The package sends the theme as configured. Token names and values, tone and variant names, and fonts follow the restrictions of the protocol's schema (no `{`, `}`, `;` or `<` in values, for example): a theme that breaks them makes the definition invalid.
- The tests check a definition with a theme against `definition.schema.json`.

## Pages and menus

The app shell of `@panneau/app` reads the definition's `pages` and `menus` (#33). A page is a component that a JS plugin registers (or a built-in page), at `{basePath}/pages/{id}`; the page `home` is the home page of the app. A menu is a list of entries; `main` is the sidebar.

```php
use Illuminate\Contracts\Auth\Authenticatable;
use Panneau\Navigation\MenuItem;
use Panneau\Navigation\Page;

// In a service provider
Panneau::pages([
    Page::make('reports', 'reports')        // id, and the component a JS plugin registers
        ->label(__('Reports'))
        ->props(['period' => 'month']),
    Page::make('post-stats', 'post-stats')->params(['id']) // {basePath}/pages/post-stats/{id}
        ->parent(resource: PostsResource::class),           // below the list of posts
]);

Panneau::menu('main', fn (?Authenticatable $user): array => [
    MenuItem::resources(),                                     // every resource, in their order
    MenuItem::resource(PostsResource::class)->label(__('Posts'))->icon('file-text'), // a class or an id
    MenuItem::page('reports'),
    MenuItem::link(__('Site'), url('/'))->external(),
    MenuItem::separator(),
    MenuItem::group(__('Content'), [MenuItem::resource('tags')])->icon('folder'),
    ...($user?->is_admin ? [MenuItem::resource(UsersResource::class)] : []), // by role
]);
```

- **Where they are declared.** **The builders are the canonical form:** `Page` and `MenuItem` in a service provider, with `Panneau::pages()` and `Panneau::menu()`, as above. They check what they are given when they are declared, and only they have what an array can't hold, such as the widgets of a dashboard page. Arrays in the protocol's shape are also accepted, by the same methods and in `config/panneau.php`, as `pages` (a map of id to page) and `menus` (a map of name to entries), for a config without code. `Panneau::pages()` adds pages; `Panneau::menu()` sets a whole menu. **The service provider wins:** a page declared there replaces the page of the config with the same id, and a menu the menu of the same name; a later call wins over an earlier one.
- **Closures.** `Panneau::pages()` and `Panneau::menu()` also take a closure that returns the pages or the entries. It is called each time the definition is built, through the container (`$app->call()`), with the user (or null) as `$user`: labels are translated in the request's locale, and a menu can depend on the user, such as their role, or on the current context, with a parameter of type `Panneau\Context\Context` (see [Current context](#current-context)). Arrays are evaluated once, when they are declared: `__()` in an array of a service provider gives the boot locale, and the config can't translate.
- **Pages.** `Page::make($id, $component)`, with `label()`, `path()` (a custom path), `props()` (the props of the component) and `params()` (the names of the path segments after the page, which the component gets as `params`). `can($ability)` shows the page only to the users who have a Gate ability (`'stats.view'`), or a closure that gets the user: for the others, the page has `"abilities": { "view": false }`, and the app leaves it out of menus and shows a forbidden page on its route ([panneau-js decision 0046](https://github.com/folkloreinc/panneau-js/blob/v5.x/docs/decisions/0046-abilities-in-the-ui.md)). It only hides the page: the endpoints its component calls check the user themselves. `Page::dashboard($id)` is a page of widgets drawn by the app, with `widgets()` and `period()`: see [Overviews](#dashboard-pages).
- **Parents** ([panneau-js decision 0093](https://github.com/folkloreinc/panneau-js/blob/v5.x/docs/decisions/0093-breadcrumbs-in-the-page-header.md)). What a page or the list of a resource belongs to, which the app shows above its title: one parent as a back link, two or more as breadcrumbs, and the nearest one current in the menus when the page or the resource isn't in them. `Page::parent('activity')` names another page, and `Page::parent(resource: JobsResource::class)` the list of a resource (a class or an id), such as the page of a job with params; in an array, `'parent' => 'activity'` or `'parent' => ['resource' => JobsResource::class]`. A resource names a page with its `parent()` method, such as the dashboard page that a log is reached from out of the menus:

  ```php
  final class EmailsResource extends Resource
  {
      public function parent(): ?string
      {
          return 'activity'; // "Activity › Emails sent › To Ada Lovelace"
      }
  }
  ```

  The definition writes `parent` only when it is set. The parent of a resource is a page; neither is `home` nor a page with `params`, which no link leads to. A page that the user can't view stays a parent: hide it with `can()`, not by leaving it out of a closure for some users, where it would be missing.
- **Entries.** `MenuItem::resources()`, `resource()`, `page()`, `link()`, `separator()` and `group()`, with `label()`, `icon()` (a Lucide name) and `external()`. A resource or a page without a label gets its own in the app. `MenuItem::make($type, [...])` makes an entry of a type a plugin provides, which is sent as it is.
- **Collapsible groups and emphasized entries** ([panneau-js decision 0079](https://github.com/folkloreinc/panneau-js/blob/v5.x/docs/decisions/0079-collapsible-groups-and-emphasized-entries.md)). `MenuItem::group(...)->collapsible()` lets the user show or hide the links of a group with a label, and the browser remembers it; `->collapsed()` starts it closed, unless it holds the current page. `->emphasis()` on a `resource`, `page` or `link` shows its label in bold, for the main entries. They are sent only when true, and other types refuse them with an `InvalidArgumentException`.
- **Languages of the interface** ([panneau-js decision 0083](https://github.com/folkloreinc/panneau-js/blob/v5.x/docs/decisions/0083-a-language-switcher-in-the-shell.md)). The app has a language switcher, not a menu entry, when `panneau.interface_locales` has two languages or more: labels by locale (`['fr' => 'Français', 'en' => 'English']`), or locales named in their own language by the intl extension. They aren't `panneau.locales`, the languages of the content. The definition lists them as `interfaceLocales`, each with the URL of `GET {api}/locale/{locale}` (route `panneau.api.locale`), which keeps the choice in the session (`panneau.locale`) and redirects to `next`, a local path under `{panneau.path}`, or to the app. A locale that isn't listed is a `404`. The `ApplyInterfaceLocale` middleware (alias `panneau.interface-locale`), after those of `panneau.middleware`, sets the locale of Panneau's routes to that choice, and of a project's own routes that add it; without one, the app's locale stays, as the site's middleware chose it. In the `external` mode, the choice applies to Panneau's routes only: the site's pages keep their own language.
- **Checked when the definition is built.** Resource classes become resource ids. An entry that names a resource that isn't registered, a page that isn't declared, or a page with `params` (a page about one thing, which the app leaves out of menus), and a link without a URL, throw a `LogicException`: the app would leave them out without a word. So does a `parent` that names a page that isn't declared, `home`, a page with `params`, a resource that isn't registered, or the page itself, and parents that come back to where they started, as the protocol's `lintDefinition()` checks them: the app would stop the trail there.
- **Left out when there are none**, so that definitions stay as they were. Without `menus.main`, the app lists every resource, then the pages without params. A menu declared empty is sent empty. Null values and empty `props` and `params` are left out, so that an empty map isn't sent as a JSON list.
- **Not filtered.** The app hides the resources the user can't list (`abilities.viewAny`). Pages and other entries are not filtered by abilities: a closure that gets the user builds a menu for their role.
- The tests check a definition with pages and menus against `definition.schema.json`, and the conformance app has a page and a `main` menu.

## Current context

The current context is what the admin works on, such as a client, then a contest ([panneau-js decision 0045](https://github.com/folkloreinc/panneau-js/blob/v5.x/docs/decisions/0045-current-context.md), #147, [decisions/0015](decisions/0015-current-context.md)). The request can fix a value, such as the client of its domain, and the user picks the others in the app. The app sends the values it has with every request, in a `Panneau-Context` header (`contest=12`), and keeps them in its URL (`/panneau/contest/12/resources/entries`). The API checks each value for the user, resources apply them in their scope, and the definition is built for them.

```php
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Panneau\Context\Context;
use Panneau\Context\ContextParam;

// In a service provider
Panneau::context(fn (?Authenticatable $user): array => [
    ContextParam::make('client')
        ->label(__('Client'))
        ->allLabel(__('All clients'))        // where the user picks it: the label of no value
        ->resource(ClientsResource::class)   // its items, within its scope, that the user can view
        // On a client's domain, the client of the domain: the user can't change it
        ->fixed(fn (Request $request): ?string => Client::idForDomain($request->getHost())),
    ContextParam::make('contest')
        ->label(__('Contest'))
        ->required()
        ->resource(ContestsResource::class)  // whose scope reads the client
        ->default(fn (?Authenticatable $user): ?string => $user?->last_contest_id), // without a value
    ContextParam::make('season')
        ->options(['2026' => __('Season 2026'), '2025' => __('Season 2025')]), // inline choices
]);

final class EntriesResource extends Resource
{
    public function scope(Request $request): array
    {
        return array_filter([
            'client_id' => $this->context()->get('client'),         // null: all clients
            'contest_id' => $this->context()->getOrFail('contest'), // a 403 context problem without one
        ], fn (mixed $value): bool => $value !== null);
    }
}

Panneau::menu('main', fn (Context $context): array => [
    MenuItem::resource(EntriesResource::class)->label(__('Entries of :contest', ['contest' => $context->label('contest')])),
]);
```

- **Params.** `ContextParam::make($name)`: a name that is an identifier, and not a first segment of the client routes (`resources`, `pages`, `media`, `search`, `account`, `auth`). `label()` (defaults to the name), `required()` (the app shows a page to pick a value until it has one), `allLabel()` for an optional param. The params are in order, and each one depends on those before it. `Panneau::context()` takes the params or a closure called through the container with `$user`; a later call replaces the params.
- **Choices**, one source per param:
  - `options()`: inline choices, sent in the definition. Labels keyed by value, or a list of `['value' => …, 'label' => …, 'description' => …]` (or `ContextOption`), or a closure that returns them.
  - `resource()`: the items of a registered resource, by class or id. A value is found with the repository's `find()`, within the resource's `scope()`, and the user must be allowed to `view` it. The choices are the first items of its `query()`, searched like its list (or by its title), filtered by `view`. The label is the item's title (`itemTitle()`), and `Context::item()` gives the item.
  - `search()` and `find()`, for anything else: `search` gets `$q` and returns choices, `find` gets `$value` and returns its label (or a choice), or null when the user can't use it.
- **Closures** (`options`, `search`, `find`, `default`, and `fixed`, which also gets `$request`) are called through the container with `$user` and the `Context` of the params before as `$context` (or any parameter of type `Context`). While a param's resource is queried, the current `Context` holds the values before it only: the resource's `scope()` reads what the param depends on.
- **Checked on every request.** The `ResolveContext` middleware (alias `panneau.context`) is on every route of the API, after the authentication, and in the groups of `Panneau::resourceRoutes()` and `uploadRoutes()`. It reads the header, checks each value in order, and fills `Panneau\Context\Context`. A value the user can't use is a `403` problem of type `urn:panneau:problem:context`, with its `param`. Names that aren't params are ignored. Responses get `Vary: Panneau-Context`, problems too.
- **Fixed by the request.** `fixed()` gives the value that the request fixes, such as the client of its domain, or null when it fixes none (the user then picks it, as any other param). It is checked like any other value: the user must be allowed it, or the request is the `403` context problem. The definition marks the param `fixed`, and the app shows it without a field and keeps it out of its path and of the header. Another value in the header is the `403` context problem of the param: a link from another admin, or a header, can't widen it.
- **Defaults.** A param without a value gets its `default()`, a value or null, checked like any other: a default the user can't use is left out. For a required param, that is the user's only contest, or the last one.
- **`Context`** is bound once per request: inject it, or call `$this->context()` in a resource. `get($name)` and `getOrFail($name)` (the `403` problem without a value, for a resource that needs one), `has()`, `all()`, `label()`, and `item()` for a param of a resource. It is empty without a context, and outside the routes of Panneau.
- **The definition** has `context.params`: each param's `name`, `label`, `required`, `fixed`, `allLabel`, inline `options`, and `value` and `valueLabel`, what it was built for. Menus and pages declared as closures get the current context (`Context $context`), so they can depend on it.
- **`GET /context/{param}/options?q=…`** (`panneau.api.context.options`) gives the first 20 choices that match `q`, for the values of the params before it. An unknown param is a `404`.
- **The page of the app** reads the values in the prefix of its path, and inlines the definition built for them, with the defaults. A value the user can't use leaves the definition out of the boot config: the app fetches it, and handles the `403`. `Panneau::bootConfig($user, path: 'contest/12/resources/entries')` does the same for a project's own page.
- **Without a context**, nothing changes: the middleware does nothing, the definition has no `context`, and responses don't vary.
- **Not filtered by roles.** The choices are what the resources, policies and closures allow.

## HTTP layer

- **Routes are opt-in.** Nothing is registered until the project calls `Panneau::routes()`, usually in `routes/panneau.php`. Every route gets the middleware from `config('panneau.middleware')`, `['web', 'panneau.auth']` by default. See [decisions/0002](decisions/0002-secure-by-default.md).
  - The API is under `{panneau.path}/api` (`/panneau/api` by default), with routes named `panneau.api.*`.
  - The routes can be mounted under a prefix with its own parameter, such as `tenants/{tenant}`: the controllers read their parameters by name.
  - `panneau.auth` requires a user on the guard of `panneau.auth.guard`, and the `viewPanneau` gate. Without that gate, nobody gets in.
  - `panneau.context` (`ResolveContext`) checks the values of `Panneau-Context`, on every route of the API but login and logout (see [Current context](#current-context)).
  - `panneau.interface-locale` (`ApplyInterfaceLocale`) sets the locale to the language of the interface the user chose (see "Languages of the interface" in [Pages and menus](#pages-and-menus)). Panneau's routes have it; a project adds it to its own admin routes, after `panneau.middleware`, so that they answer in the same language as the app.
  - Every other path under `{panneau.path}` serves the page of the app (route `panneau.app`), since the app routes on the client. The route is registered last: the project's own routes under that path go before `Panneau::routes()`. The project's routes registered before outside that path (with the prefix of the group that calls `Panneau::routes()`, such as `tenants/{tenant}`) are moved after Panneau's, so that a page route of the site, such as `/{page}`, doesn't catch `/panneau` when the site's routes are loaded first (a `RouteServiceProvider` listed before the provider that loads `routes/panneau.php`). Routes loaded after Panneau's never shadow them. `Panneau::routes(app: false)` registers only the API.
  - **Parts of the API.** A project with its own admin front can mount only what it uses, under its own group: `Panneau::uploadRoutes()` (nothing when uploads are not enabled) and `Panneau::resourceRoutes($resources, only: [...])`, where `$resources` are ids (null for all) and `only` picks among `index`, `store`, `show`, `update`, `destroy`, `duplicate`, `actions`, `check` (the field check endpoint) and `aggregate` (the aggregates of a list). The routes keep their `panneau.api.*` names, after the group's name, and render their errors as problems. They don't get `panneau.middleware`: the group authenticates. They get `ResolveContext`, after the group's middleware. Add `RenderProblems` first to the group's middleware so that its errors are problems too.

    ```php
    Route::prefix('workspaces/{workspace}')
        ->middleware([RenderProblems::class, 'web', 'auth', ResolveWorkspace::class])
        ->group(function (): void {
            Panneau::uploadRoutes();
            Panneau::resourceRoutes(['media'], only: ['store']);
        });
    ```
- **The page of the app** follows the entry contract of `@panneau/app` ([panneau-js decision 0019](https://github.com/folkloreinc/panneau-js/blob/v5.x/docs/decisions/0019-app-entry.md)):
  - a Blade view (`panneau::app`, or `panneau.app.view`) with the project's Vite entry (`panneau.app.entry`) and an empty `<div id="panneau">`;
  - `<meta property="csp-nonce">` with the CSP nonce of Vite, when the request has one (`Vite::useCspNonce()`, which also puts it on the scripts of the entry), for `@panneau/app` and React Aria. The view gets it as `$nonce`;
  - the boot config in `<script type="application/json" id="panneau-boot">`: `apiBaseUrl`, `basePath`, `locale`, `auth` (the `auth` of the definition, for the login page of the app), `loginUrl`, and the definition for the user unless `panneau.app.inline_definition` is off, so the app renders without fetching it. `Panneau::bootConfig()` builds it for projects that render the app in their own page. `GET /definition` has an `ETag`, a hash of the definition, the user, the `Panneau-Context` and the locale ([#246](https://github.com/folkloreinc/laravel-panneau/issues/246)); the protocol has no `304` for it yet, so the definition is always sent. The tests check it against the protocol's `boot.schema.json`;
  - in the `external` auth mode, guests are redirected to `panneau.auth.login_url`, with the intended URL kept in the session. In the `panneau` mode, they get the page without the definition, and the app shows its login page at the URL they asked for ([panneau-js decision 0037](https://github.com/folkloreinc/panneau-js/blob/v5.x/docs/decisions/0037-login-page-token-and-logout.md)). The API answers them with a `401` in both modes.
- **Generic controllers implement the protocol:**
  - definition, resources, field checks, actions and action runs;
  - uploads (media are resources) and search;
  - dashboard widgets;
  - auth and account, in the `panneau` mode (see [Auth](#auth));
  - **not built yet:** preview.
- **Operations.** What the controllers do lives in `Panneau\Operations`, so that the agent tools do exactly what the API does ([decisions/0022](decisions/0022-agents-on-laravel-mcp-and-laravel-ai.md)). An operation is resolved by the container, and its `handle()` takes the user, the resource (or its id) and its parameters as an array, with the request for the hooks of `Resource` that read it (the scope, the media). It authorizes, queries and serializes, and throws the exceptions that `RenderProblems` renders as problems. The controllers read the request, call the operation and answer. The reads are built: `ListItems`, `ShowItem` (which also takes `fields`, and gives the version of the `ETag`) and `Search`. **Not built yet:** the writes and the actions.
- **Authorization.** Every operation calls the Policy of the item, or of `itemClass()` for `viewAny` and `create`. Actions authorize each item (see [Actions](#actions)). A resource without a policy is denied, unless the project calls `Panneau::allowWithoutPolicies()`.
- **Validation.** Requests validate against the field rules, and only `validated()` data reaches the repository.
- **Query.** Filters, sorts and search only accept what the resource's list declares. The query string can't reach arbitrary columns.
  - **Sorts by default.** A list that doesn't call `sorts()` sorts by the fields of its columns (every field, without columns) whose values sort as they are stored: `Field::isSortable()`, true for text, numbers, dates, durations, amounts, booleans and a single choice, in one locale and not computed by `resolveUsing()`. Its repository has the last word when it implements `SortsFields`: `EloquentRepository` leaves out accessors and relations, which have no column of their name, and a range or an amount without its cast (`AsDateRange`, `AsMoney`). Their headers sort in the list. A column marked `sortable(false)` stays out, a column marked `sortable()` adds its field, also to declared sorts, and `sorts([])` turns sorting off.
- **Responses:**
  - Errors on Panneau routes are rendered as `application/problem+json`, including those of the other middleware. Other routes keep the app's error rendering.
  - Single items send an `ETag`.
  - Updates check `If-Match` and answer `412` on a version conflict, with the current item. Without `If-Match`, the update goes through.
- **Action requests:**
  - A selection of ids reports missing and forbidden items as `skipped`. When it has a single id, they are a `404` or `403` instead.
  - A query selection goes through the list's filters and search, and the resource's scope.
  - Selections above `panneau.actions.sync_limit` are refused with a `422` until queued actions exist.
  - A dry run (`"dryRun": true`) keeps the selection's rules, limit and errors, skips the validation of `values`, and changes nothing.
  - Parameter errors are keyed by their path inside `values` (`note`, not `values.note`), like the errors of a form.
- **Contract tests.** Feature tests validate every response against the protocol's OpenAPI document.

## Agents

See [decisions/0022](decisions/0022-agents-on-laravel-mcp-and-laravel-ai.md), amended by [decisions/0025](decisions/0025-five-tools-read-first.md), [decisions/0026](decisions/0026-agents-as-built.md), [decisions/0027](decisions/0027-token-lifetime-and-encrypted-confirmations.md), [decisions/0028](decisions/0028-oauth-for-the-mcp-server.md), [decisions/0029](decisions/0029-account-connections.md), [decisions/0030](decisions/0030-next-for-the-oauth-guest.md) and [decisions/0032](decisions/0032-upload-file-tool.md). Agents call tools as the signed-in user: `describe`, `find_items`, `get_item`, `save_item`, `run_action` and `upload_file` (`Panneau\Agents\Tools`), listed in `panneau.agents.tools`, run the same operations as the API. The steps to set it up in a project are in [mcp.md](mcp.md).

- **The MCP server** ([#267](https://github.com/folkloreinc/laravel-panneau/issues/267)), off by default, needs `laravel/mcp` (`^1.2`) and a token guard, `laravel/sanctum` by default:

  ```php
  // config/panneau.php: 'agents' => ['mcp' => ['enabled' => true]]
  Panneau::routes();
  Panneau::mcpRoutes(); // POST {path}/mcp, and {path}/mcp/{name}/{value}/… with a context
  ```

  `Panneau::mcpRoutes()` registers nothing while `panneau.agents.mcp.enabled` is false, and throws a `LogicException` when it is on without `laravel/mcp`. **The context is in the URL of the server**, as in the app ([#279](https://github.com/folkloreinc/laravel-panneau/issues/279)): `{path}/mcp/{name}/{value}/…`, one route whose last parameter, `panneauContext`, is optional and takes the rest of the path (the `GET` and `DELETE` that answer `405` too). `ResolveContext`, with its `path` parameter, reads the values from that prefix rather than from the `Panneau-Context` header, which the server ignores: a connection is made for one context. They are checked as the header's are, param by param, with the defaults and the fixed values, and a value the user can't use is the `403` context problem; a name that isn't a param, a param out of order or without a value is a `404`. Without a prefix, the params get their defaults, and a resource that needs a value answers its tools the `403` context problem. `describe` gives the `context` of the connection, the instructions of the server name it, a confirmation of `run_action` is made for its values, and `panneau:agent-token` prints the URL with the names of the params. The route has no session: a session cookie without a token is a `401`. The route has `auth:{panneau.agents.mcp.guard}`, `panneau.agents` (the `viewPanneau` gate, `usePanneauAgents` when the project defines it, and a token with the `mcp:use` ability, else a `403` problem), the language of the interface, and the `panneau-agents` rate limiter (`panneau.agents.rate_limit` calls a minute per user). A token lives longer than a session, so `panneau.agents` also repeats the checks of `panneau.auth` on the user, on every route, which answers the open question of [decisions/0026](decisions/0026-agents-as-built.md) ([#282](https://github.com/folkloreinc/laravel-panneau/issues/282)): an address that isn't verified is the `403` `urn:panneau:problem:email-unverified` problem, and two-factor authentication that must be set up and isn't the `403` `urn:panneau:problem:two-factor-required` problem. The user model needs `tokenCan()` and `createToken()`: Sanctum's `HasApiTokens`.
- **Tools.** `PanneauServer` serves an `McpTool` for each tool, with its own JSON Schema, a `readOnlyHint`, and for a tool that writes a `destructiveHint` from `Tool::destructive()`: false for `save_item`, which changes only the item it is given, true for `run_action` ([#277](https://github.com/folkloreinc/laravel-panneau/issues/277)). A result is structured content; a problem is an error whose text is the problem's JSON. A tool that writes is left out of a connection whose token doesn't have `panneau:write`: `laravel/mcp` answers a call of it by name with "tool not found". A call carries the connection as an `AgentCaller` (for a personal token, its id and name).
- **Lighter lists** ([#277](https://github.com/folkloreinc/laravel-panneau/issues/277)). The items of `find_items` come without their `abilities`, in both modes, and `get_item` gives them. Without `fields`, they have the fields of the list's columns (every field for a list without columns): the list of a resource sends them as `fields` to `ListItems`, and the global search passes them to `Search::handle()`, whose optional last argument picks the fields of each resource. The tool strips the abilities: the API doesn't change.
- **Examples of values** ([#277](https://github.com/folkloreinc/laravel-panneau/issues/277)). `describe` gives the `example` of a field whose value isn't a plain scalar, exactly what `save_item` accepts: `Field::example()`, null by default, and set on `money`, `daterange`, `address`, `link`, `location`, `media` (and `image`), `embed`, `duration`, `relation`, `tags`, `json`, `credits` and `sessions`. The definition of the app doesn't carry it: `Describe` finds each field by name among the fields of the resource, of its types and of their groups, and adds `example` to the definition it gives `ResourceDescription`. Ids in examples are `"1"`.
- **`save_item`** ([#272](https://github.com/folkloreinc/laravel-panneau/issues/272)) creates an item with `CreateItem` (its `type` merged into the values, as in the body of `POST`), or changes one with `UpdateItem` when it has an `id`. Its `version` is the `If-Match`, quoted, so that it matches only that version: a stale one is the `412` problem with the current item, as the API answers. A `version` of `null` is the empty tag, which only an item without a version matches: an item of a repository with versions is never saved without its check. `id` without `version`, `version` without `id`, and `type` with `id` are `422` problems by argument. The result is the item as `get_item` gives it, with its new `version`.
- **`run_action`** ([#275](https://github.com/folkloreinc/laravel-panneau/issues/275)) runs an action with the `RunAction` operation, `delete` and `restore` included. The built-in `duplicate`, which isn't an action of the registry, copies one item with `DuplicateItem` (a selection of one id, else a `422`) and answers the copy as `get_item` gives it. `dryRun` answers the dry run of the operation, never a confirmation.
- **Confirmations.** An action needs one when `ResourceDescription` says so (`confirmation`: it declares `confirm`, or it is destructive and not undoable, as the built-in `delete` of a resource without a trash), and when the user can't run it, so that the operation refuses it first. Called without `confirmation`, it runs nothing and answers `{status: 'confirmation_required', message, preview, confirmation}`: `preview` is the operation's dry run when the action answers dry runs, else the `count` of the selection (`RunAction::count()`: the number of ids, or the total of the query, checked as a run checks the payload and the values); `message` is the action's own `Confirm` message, formatted with `{count}`, else a sentence with its label, which says when the action is destructive and not undoable (`Delete 2 items? This can't be undone.` for the built-in `delete`). `Panneau\Agents\Confirmation` makes the token: a JSON payload (the user's id, the connection's id, the context, the resource, the action, a SHA-256 of the canonical JSON of the selection and the values, keys sorted at every depth, and an expiry 5 minutes later) encrypted by Laravel's encrypter (`StringEncrypter::encryptString()`) with the key of the app, so the agent can't read it ([decisions/0027](decisions/0027-token-lifetime-and-encrypted-confirmations.md)). Nothing is stored: the call with `confirmation` decrypts it, compares the claims and runs; a token that doesn't decrypt is refused, and any other user, connection, resource, action, selection or values, an expired or changed token, or a `confirmation` for an action that needs none, is a `422` problem on `confirmation`. A token can be sent again within its 5 minutes: the action then runs on what is left of its selection.
- **`upload_file`** ([#303](https://github.com/folkloreinc/laravel-panneau/issues/303), [decisions/0032](decisions/0032-upload-file-tool.md)) adds a file to a media library without the file going through the model. The tool checks that the resource is a library the user may create in and answers a URL from `Agents\FileUpload`: a temporary signed route of Laravel, `PUT {path}/mcp/upload`, whose `upload` parameter is the encrypted user, connection, library, name, values and context. The route is registered by `Panneau::mcpRoutes()` with `ValidateSignature`, `AuthorizeAgentUpload` (which makes the user of the URL the user of the request, checks them as `AuthorizeAgents` checks the user of a token, and resolves the context) and the rate limiter of the agents, and needs no token. `AgentUploadController` copies the body to a temporary file as a stream, within `panneau.agents.uploads.max_size`, runs `CreateItem` with the `file` field of the library set to it, answers the media as `get_item` does, and dispatches `AgentToolCalled`. The URL is valid for `panneau.agents.uploads.url_ttl` seconds and isn't used up. Direct uploads aren't involved.
- **Who called.** `SaveContext::$agent` is the `AgentCaller` of a save through a tool, null through the API, for the fields, hooks and revisions that record it (`CreateItem` and `UpdateItem` take it as their last argument), and `ActionContext::$agent` that of an action (`RunAction` takes it as its last argument). After each call of a tool that writes that succeeds, the base tool dispatches `Panneau\Events\AgentToolCalled`, with the user, the agent, the tool, the resource and the ids of the items (for `run_action`, those the action succeeded on, or the copy): Panneau keeps no log of its own. A dry run or a `confirmation_required` answer wrote nothing, and dispatches nothing.
- **Personal tokens.** `Panneau\Agents\Connections::createToken()` makes them, for the command and the account. `php artisan panneau:agent-token {user} {--write} {--name=} {--days=}` finds the user (an id or an email) on the provider of `panneau.auth.guard`, creates a token with `mcp:use` (and `panneau:write` with `--write`) through `createToken()`, and shows it once with the URL of the server and when it expires. It expires `--days` days later, else after `panneau.agents.mcp.token_lifetime` days (`null`: never); `--days=0` is never, and anything but a whole number of days is refused. Sanctum's guard refuses an expired token, and `sanctum.expiration` applies on top. Passport's `createToken()` takes no expiry (`Passport::personalAccessTokensExpireIn()` sets it): with such a model, a lifetime is refused. A model whose `HasApiTokens` is the other package's than the guard of the server (Passport's on a `sanctum` guard, Sanctum's on a `passport` guard) makes no token, which the server would refuse, and without Passport's personal access client the error names the `passport:client` command that makes it ([#300](https://github.com/folkloreinc/laravel-panneau/issues/300)). It refuses a user whose address isn't verified, or who must set up two-factor authentication and hasn't: they fix it in Panneau first.
- **OAuth** ([#286](https://github.com/folkloreinc/laravel-panneau/issues/286), [decisions/0028](decisions/0028-oauth-for-the-mcp-server.md)), for clients that can't take a pasted token, beside personal tokens. A project installs `laravel/passport` (`^13.0`), its migrations and keys (`php artisan passport:keys`), puts Passport's `HasApiTokens` (and `OAuthenticatable`) on the user model, defines a `passport` guard on the users of `panneau.auth.guard` and names it in `panneau.agents.mcp.guard`, sets `passport.guard` to the session guard of Panneau's users, and turns on `panneau.agents.mcp.oauth.enabled`. `Panneau::mcpRoutes()` then calls `Mcp::oauthRoutes()` (the metadata, and `POST /oauth/register` for clients), registers its own metadata routes over the package's, with the same URIs and names and `scopes_supported: ['mcp:use', 'panneau:write']` (`Agents\Mcp\OAuthMetadata`), and throws a `LogicException` without Passport, and one that names the missing piece when `panneau.agents.mcp.guard` isn't a `passport` guard, when the model of its Eloquent provider doesn't implement Passport's `OAuthenticatable`, or when `passport.guard` isn't the guard of Panneau's users (both resolved to the default guard when null), whose login Passport's authorization would never see ([#300](https://github.com/folkloreinc/laravel-panneau/issues/300)). Once the providers have booted, `Agents\Mcp\OAuth` adds both scopes to `Passport::$scopes`, sets `oauth.access_token_lifetime` (minutes; 60 recommended) and `oauth.refresh_token_lifetime` (days) when they aren't null (Passport's own is a year), and sets the consent view, `panneau::oauth.authorize`, unless something is bound to Passport's `AuthorizationViewResponse`: a project keeps its own by calling `Passport::authorizationView()` in a provider. The view names the Panneau, the client and the user, says "read your content" or "read and change your content" (with `panneau:write`), lists the project's other scopes by their description, and refuses or authorizes as Passport expects. It is in the language of the interface the user chose (`ApplyInterfaceLocale` on Passport's authorization route), with the package's translations, `panneau::oauth` in `en` and `fr`, which a project overrides in `lang/vendor/panneau/{locale}/oauth.php` (`php artisan vendor:publish --tag=panneau-lang`) ([#298](https://github.com/folkloreinc/laravel-panneau/issues/298)). It is the only guard of `panneau:write`: Passport grants any scope a client asks for. A token with `panneau:write` can use the server without `mcp:use`. A guest at Passport's authorization (`RedirectGuestsToLogin` on its route) is sent to `panneau.auth.login_url` in the `external` mode, and to the app's page in the `panneau` mode with a `next` query parameter, the path and query of the authorization, which the app follows with a full page load once logged in ([decisions/0030](decisions/0030-next-for-the-oauth-guest.md)); the authorization is also the intended URL of the session.
- **Connections of the account** ([#288](https://github.com/folkloreinc/laravel-panneau/issues/288), [decisions/0029](decisions/0029-account-connections.md)). `Panneau\Agents\Connections` lists, finds and revokes the connections of a user (`Connection`: an opaque `id`, `token:{id}` or `client:{id}`, its `type`, `name`, `write`, `createdAt`, `lastUsedAt` and `expiresAt`), through the package of the driver of `panneau.agents.mcp.guard`, with its own models, and makes personal tokens (`createToken()`, with `expiry()` from `panneau.agents.mcp.token_lifetime`). With Sanctum, a connection is a personal access token with `mcp:use` or `panneau:write` that hasn't expired, and revoking deletes it. With Passport, it is an OAuth client for which the user holds a working token with one of those scopes, one per client (revoking revokes the user's access tokens, refresh tokens and authorization codes for it), or a personal access token with one of them. The tokens are those of the user's id from the clients of the user's provider or of none, as Passport's guard accepts them, queried with Passport's models: not with `$user->tokens()`, which drops the clients without a provider, those of `POST /oauth/register`, unless the provider of an `api` guard is the user's ([#298](https://github.com/folkloreinc/laravel-panneau/issues/298)). Personal tokens with Passport need its personal access client for the users' provider (`php artisan passport:client --personal --provider=users`): without it, the account can't make a token, and the definition says so (`tokens: false`), as it does for a model whose `HasApiTokens` is the other package's. Tokens with other abilities, `*` included, are the project's and aren't listed. In the `panneau` auth mode with `panneau.agents.mcp.enabled`, `Panneau::routes()` registers `GET /account/connections`, `POST /account/connections/tokens` (`{ name, write }`, `201` with the plain text `token`, once, and the `connection`; a `409` problem when `Connections::canCreateTokens()` is false: no `createToken()`, or with Passport no personal access client or a lifetime in the config) and `DELETE /account/connections/{id}` (`204`, or a `404` for an id that isn't the user's), without the context; creating and revoking need a recent password (`423`), and the user passes `usePanneauAgents` when it is defined (`403`). The protocol documents them (panneau-js decision 0113), and the conformance app lists the connections of its user.
- **The `agents` key of the definition** is `{ mcp: { url, tokens } }`: the absolute URL of the server without a context, and whether the account can make a personal token for the user (`canCreateTokens()`, one query with Passport). It is there when `panneau.agents.mcp.enabled` is on, the `panneau.mcp` route is registered, and the user passes `usePanneauAgents` when it is defined (`DefinitionBuilder::agents()`). Otherwise there is no key. The `ETag` of the definition follows its content.
- **Not built yet:** queued actions through a tool, the assistant inside Panneau, and its `agents.assistant` key.

## Panels

An app serves one panel by default, the one of `config/panneau.php` and of the `Panneau` facade. `Panneau::panel('stats')` declares another one, configured under `panneau.panels.stats`, with its own path or domain, resources, pages, menus, dashboard, context, routes (`panneau.stats.*`) and door (`viewPanneau:stats`). The MCP server, direct uploads and the console stay on the default panel. See [panels.md](panels.md) and [decision 0033](decisions/0033-several-panels.md).

## Auth

See [decisions/0005](decisions/0005-auth.md) and the [shared decision](https://github.com/folkloreinc/panneau-js/blob/v5.x/docs/decisions/0012-authentication.md).

- **`panneau` mode.** The package registers its own auth routes, on the guard set in `config('panneau.auth.guard')`, which can be a separate `panneau` guard and user provider. It must be a session guard.
  - **Built:** the login page of the app ([panneau-js decision 0037](https://github.com/folkloreinc/panneau-js/blob/v5.x/docs/decisions/0037-login-page-token-and-logout.md)), served to guests at any path of the app; `POST /auth/login` with an email and a password (`remember` optional), throttled to 5 failed attempts a minute per email and IP address; `POST /auth/logout` (`204`), which invalidates the session. A user that the `viewPanneau` gate refuses can't log in, and gets the error of wrong credentials. Logout skips the gate, so that a refused user can still log out.
  - **Built**, each off by default (5.0.0-alpha.10): password reset and email verification, with Panneau's own emails to pages of the app ([decisions/0016](decisions/0016-password-reset-and-email-verification.md)); two-factor authentication on Fortify, with a password confirmation for its changes, required by config, ability or role ([decisions/0017](decisions/0017-two-factor-authentication.md)); the account of the current user ([decisions/0018](decisions/0018-account-endpoints.md)); passkeys on `laravel/passkeys` ([decisions/0019](decisions/0019-passkeys.md)); OAuth providers with Socialite ([decisions/0020](decisions/0020-oauth-providers.md)). The [CHANGELOG](../CHANGELOG.md) lists their routes and config.
  - **Turning passkeys on:** `php artisan panneau:install --passkeys`, or yes to the question of the interactive install in the `panneau` mode ([decisions/0040](decisions/0040-install-passkeys.md)). It adds `Laravel\Passkeys\Contracts\PasskeyUser` and the `PasskeyAuthenticatable` trait to the user model of `panneau.auth.guard` (an Eloquent model of the project; otherwise it says what to add), publishes the migration of the `passkeys` table when the table doesn't exist, and sets `panneau.auth.passkeys` to `true` in `config/panneau.php`. It then shows `passkeys.relying_party_id` (the domain of the admin, without scheme or port) and `passkeys.allowed_origins` (its HTTPS origin), which default to `APP_URL`, and says when an origin isn't HTTPS. Run again, it changes nothing. Passkeys stay off by default.
  - **Not built yet:** the login with a token (`auth.token`).
- **`external` mode.** The site keeps its own login. Panneau only checks the session on the site's guard and the `viewPanneau` gate.
  - Guests are sent to `panneau.auth.login_url`.
  - `panneau.auth.logout_url` is where the browser goes to log out (`auth.logoutUrl`), the site's own logout. It has to accept a `GET` navigation: Laravel's default logout route is a `POST`, so the site needs a route that logs out and redirects. Without it, the app has no "Log out" button.
- **The user of the definition.** `user` has the id of `getAuthIdentifier()`, and the `name` and `email` of the user: its attributes (an Eloquent model, `GenericUser`), or else its public methods `name()` and `email()`, for users that are entities (laravel-folklore's `Folklore\Entities\User`). Without a name, the email is the name.
- **Isolation.** Panneau never changes the site's Fortify configuration, views or guards.
- **Panneau's emails** (the reset, the verification and the invitations) go through the site's default mailer, from its `mail.from` ([decisions/0037](decisions/0037-mailer-of-panneaus-emails.md)). A project without an email service of its own points `panneau.auth.mailer` to a shared mailer, and `panneau.auth.mail_from` to its sender; the site's own emails are left alone:

  ```php
  // config/mail.php
  'mailers' => [
      // …
      'panneau' => [
          'transport' => 'mailgun',
          'domain' => env('PANNEAU_MAILGUN_DOMAIN'), // a shared domain, mg.example.org
          'secret' => env('PANNEAU_MAILGUN_SECRET'),
      ],
  ],

  // config/panneau.php
  'auth' => [
      // …
      'mailer' => 'panneau',
      'mail_from' => ['address' => 'noreply@mg.example.org', 'name' => env('APP_NAME')],
  ],
  ```

  (The `mailgun` transport needs `symfony/mailgun-mailer` and `symfony/http-client`, and takes its `domain` and `secret` from `services.mailgun` unless the mailer has its own.) Outside the `local` and `testing` environments, with the reset, the verification or the invitations on, a mailer that doesn't exist, or whose transport is `log` or `array`, sends nothing: the first email of a process logs a warning, and `php artisan panneau:user reset {user} --send`, the test of a site's email, fails and says which mailer and why.
- **Invitations** ([decisions/0038](decisions/0038-invitations.md)): with `panneau.auth.invitations`, in the `panneau` mode, a user is created with a random password nobody knows and gets Panneau's email (`Panneau\Auth\Notifications\Invitation`, changed with `Invitation::toMailUsing()`), whose link opens `{path}/auth/invitation`. There they choose their password, and the app sends it to `POST {path}/api/auth/invitation` with the token and the email of the link: the password is set by the action of `reset_password_using`, the address is marked as verified, and the user is logged in. The definition has `auth.invitations`.
  - A link lasts `panneau.auth.invitation_expire` minutes (7 days), and works once. Inviting a user that hasn't accepted sends a new link; the earlier ones work until they expire or one is accepted.
  - A user that hasn't accepted is one whose address isn't verified: the user model must implement `MustVerifyEmail`, with Laravel's `email_verified_at` column. On a site without email verification, users whose address was never verified count as not having accepted.
  - An expired, used or wrong link, or a user the `viewPanneau` gate refuses, is a `422` on `email`, as an invalid token of the reset.
  - Who invites: `panneau:user create --invite` and `reset --send`, and from the app the users the `invitePanneauUsers` gate allows. The project defines it (`Gate::define('invitePanneauUsers', …)`); the roles module gives it to the roles with that permission, or `*`; otherwise nobody can.
- **Users from the command line:** `php artisan panneau:user` ([decisions/0036](decisions/0036-user-command.md)). Without an action, a menu; with one, it runs without interaction when its arguments and options are given.

  ```bash
  php artisan panneau:user list
  php artisan panneau:user create ada@example.com --name=Ada --role=admin --generate
  php artisan panneau:user create ada@example.com --name=Ada --role=admin --invite   # emails an invitation
  php artisan panneau:user edit ada@example.com --email=lovelace@example.com --password
  php artisan panneau:user delete ada@example.com --force
  php artisan panneau:user reset ada@example.com          # prints a link to the reset page of the app
  php artisan panneau:user reset ada@example.com --send   # emails it: a test of the site's email
  ```

  - `{user}` is an id, or an email. Users are read through the user provider of `panneau.auth.guard`, so a separate guard with its own model works; `list` and `delete` go through the `UserStore` of `panneau.auth.user_store`, whose default needs an Eloquent provider.
  - Users are saved by Fortify's actions: `panneau.auth.create_user_using` (`CreatesNewUsers`) creates them, with a `name`, an `email`, a `password` and its `password_confirmation`; `update_profile_using` saves a new name or email; `reset_password_using` sets a new password. The defaults save Eloquent users, follow `Password::defaults()`, and create users with their address verified. A site whose users have more to fill points `create_user_using` to its own action, and a site whose users aren't Eloquent models points all four to its own (see below).
  - `--password` asks for the password, hidden; `--generate` makes one and shows it once, and is the way without interaction. `--role` and `--grant` replace the roles and grants of the user, with the roles module, and are checked before anything is saved.
  - `reset` needs the `panneau` mode with `password_reset`: its link opens `{path}/auth/reset-password` with a token of the broker of `panneau.auth.passwords`, and replaces the user's earlier links. It is the way in when the site's email is broken. In the `external` mode, set a password with `edit --password`. With invitations, `reset --send` on a user that hasn't accepted sends a new invitation.
  - `create --invite` needs `panneau.auth.invitations`, and says when the `viewPanneau` gate refuses the invited user: they can accept once it allows them.
- **Users that aren't Eloquent models** ([decisions/0041](decisions/0041-users-that-are-not-eloquent-models.md)): a guard whose user provider returns entities of a repository, or any other `Authenticatable`, works with the `panneau` mode, `panneau:user`, the reset, the account page and the invitations, once the site gives what Panneau's defaults do on Eloquent models:
  - **Its Fortify actions,** in `panneau.auth.create_user_using`, `update_profile_using`, `update_password_using` and `reset_password_using`. Panneau gives them the user of the provider as it is, whatever its class, and reads it again from the provider (`retrieveById()`) after they saved it. The remember token is renewed by the provider's `updateRememberToken()`.
  - **A `Panneau\Contracts\Auth\UserStore`,** in `panneau.auth.user_store`, for what a `UserProvider` can't do: list the users (`panneau:user list`), delete one (`panneau:user delete`; the roles module forgets their roles afterwards), and read their name and their email (the app, the command and the invitations show them). The default, `Panneau\Auth\EloquentUserStore`, lists and deletes Eloquent models, and reads `name` and `email` as an attribute or a public method without parameters.
  - **For invitations,** users that implement `MustVerifyEmail` with `markEmailAsUnverified()` (in the contract from Laravel 13, in Laravel's trait from 12.x): an invitation unmarks the address of the user it creates, and accepting marks it.

  For users that are entities of a repository, as laravel-folklore's `repository` user provider returns them:

  ```php
  namespace App\Panneau;

  use App\Contracts\Repositories\Users;
  use Illuminate\Contracts\Auth\Authenticatable;
  use Illuminate\Contracts\Auth\UserProvider;
  use Panneau\Contracts\Auth\UserStore;

  class UsersStore implements UserStore
  {
      public function all(UserProvider $provider): iterable
      {
          // The provider of the guard is the repository, a page at a time
          $users = $provider instanceof Users ? $provider : app(Users::class);
          for ($page = 1; count($items = $users->get([], $page, 100)) > 0; $page++) {
              yield from $items;
          }
      }

      public function delete(UserProvider $provider, Authenticatable $user): void
      {
          app(Users::class)->destroy((string) $user->getAuthIdentifier());
      }

      public function name(Authenticatable $user): ?string
      {
          return $user->name();
      }

      public function email(Authenticatable $user): ?string
      {
          return $user->email();
      }
  }
  ```

  ```php
  // config/panneau.php
  'auth' => [
      'mode' => 'panneau',
      'user_store' => App\Panneau\UsersStore::class,
      'create_user_using' => App\Actions\Fortify\CreateNewUser::class,
      'update_profile_using' => App\Actions\Fortify\UpdateUserProfileInformation::class,
      'update_password_using' => App\Actions\Fortify\UpdateUserPassword::class,
      'reset_password_using' => App\Actions\Fortify\ResetUserPassword::class,
  ],
  ```

  Each action saves through the repository, as `$users->update($user->id(), ['password' => $input['password']])`. The resource of users reads and saves them through its own repository. Two-factor authentication still needs Eloquent users.
- **Users from the admin:** `php artisan panneau:install --users` (or yes to its question) writes a resource of the users of `panneau.auth.guard`, which needs an Eloquent user provider ([decisions/0039](decisions/0039-users-resource.md)). It is the site's file afterwards.
  - Its list has the name, the email, the roles with the roles module, when the address was verified (a `MustVerifyEmail` model) and the last login (a `last_login_at` column); its form the name, the email (unique), and the `Roles` and `Grants` fields with the roles module. No password is shown or set: users are invited, or created with `panneau:user`. Deleting a user forgets their roles and grants (`RoleManager::forget()`, from its `deleted()` hook).
  - Its policy, `app/Policies/UserPolicy.php` (kept when it exists), refuses `create()`, and the deletion of oneself. With the roles module it extends `ResourcePolicy` (`users.viewAny`, `users.update`, `users.send-password-reset-link`, `users.*`…), and leaves the invitations to their own permission.
  - **Nobody changes their own roles or grants:** the `Roles` and `Grants` fields refuse it with a `422`, on any resource; saving the ones they have is accepted.
  - **The actions are classes of the package,** which a site with its own resource of users lists in `actions()`:

    ```php
    use Panneau\Auth\Actions\InviteUser;
    use Panneau\Auth\Actions\ResendInvitation;
    use Panneau\Auth\Actions\SendPasswordResetLink;

    public function actions(): array
    {
        return [InviteUser::class, ResendInvitation::class, SendPasswordResetLink::class];
    }
    ```

    - `InviteUser` (`invite`, on the resource): a name, an email and, with the roles module, roles, and `Invitations::invite()`, as `panneau:user create --invite`. Offered to the users the `invitePanneauUsers` gate allows, with `panneau.auth.invitations`; choosing roles also needs `roles.assign`. An address that has accepted is a `422` on `email`.
    - `ResendInvitation` (`resend-invitation`, on a user who hasn't accepted): a new link, by `Invitations::send()`. Same gate.
    - `SendPasswordResetLink` (`send-password-reset-link`, on a user): Panneau's reset email, by `PasswordResetLinks::send()`, with `panneau.auth.password_reset`, as `panneau:user reset --send`. Not on a user who hasn't accepted while invitations are on; a user the `viewPanneau` gate refuses fails.
    - On each user, the policy answers as for any action: the method named after the action, `runAction()`, or `update()`. Off features keep the action in the definition with `"abilities": { "run": false }`.
- **Roles module (optional).** See [decisions/0014](decisions/0014-roles-module.md). Off by default (`panneau.roles.enabled`): projects with their own policies or roles leave it off.
  - **Roles are config.** `panneau.roles.roles` defines each role: a `label`, `permissions`, and `owned` for a role that reaches only the items its users own. A permission is `{resource}.{ability}` (`contests.viewAny`, `contests.update`, `contests.export` for an action), `{resource}.*`, `*`, or a name listed in `panneau.roles.permissions` (`stats.view`), for pages, fields and the project's own checks. `panneau.roles.grantable` lists the permissions that can be given to one user on top of their roles.
  - **Users get roles and grants** from a `RoleStore`: `DatabaseRoleStore` by default, on `panneau_role_user` and `panneau_permission_user` (a morph type and an id, so any user model works; the migrations load when the module is on, and publish with the `panneau-roles-migrations` tag). The `Roles` and `Grants` fields (`Panneau\Roles\Fields`) assign them on the project's resource of users: they are kept by the store, not on the item, only users with `roles.assign` can change them, and nobody changes their own. `php artisan panneau:user edit {user} --role=… --grant=…` sets them from the command line, for the first admin.
  - **The Gate answers the permissions of Panneau.** A `Gate::before()` allows a permission the user has through a role or a grant, and answers nothing otherwise, nor for abilities that aren't Panneau's: `$user->can('contests.export')` works anywhere, and the project's own gates still apply. Without a `viewPanneau` gate of the project, users with a role can open the admin.
  - **`ResourcePolicy`** is the base of the policy of a resource that uses roles: it names its resource (`protected string $resource = 'contests'`) and checks `viewAny`, `view`, `create`, `update`, `delete`, `deleteAny` and `runAction()` against the permissions. `panneau:install` generates such a policy when the module is on.
  - **Ownership.** A user whose roles are all `owned` reaches only the items they own. A resource says which with `OwnedResource::ownerScope($user)`, a scope (`['client_id' => $user->client_id]`, or a list of accepted values), which joins `repositoryScope()`, so lists, items, updates, deletes, duplicates, actions, checks and the search stay within it: an item outside it is a `404`. `ResourcePolicy` checks it again on the item, and refuses an owned user on a resource that doesn't implement `OwnedResource` (one owned users see in full returns `[]`).

## Uploads

See [decisions/0007](decisions/0007-direct-uploads.md) and the [shared decision](https://github.com/folkloreinc/panneau-js/blob/v5.x/docs/decisions/0025-presigned-uploads.md). The browser sends files to an S3-compatible disk itself, in parts for large ones, with URLs that Panneau signs. An upload is not a media: values reference it.

```php
// config/panneau.php
'uploads' => [
    'enabled' => true,
    'disk' => 's3',            // a disk with the s3 driver, and league/flysystem-aws-s3-v3
    'path' => 'panneau-uploads',
    'url_ttl' => 900,          // seconds a signed URL lives
    'lifetime' => 86400,       // seconds an upload lives
    'max_size' => null,        // bytes, checked at completion
],

// AppServiceProvider
Gate::define('uploadPanneauFiles', fn (User $user): bool => $user->isEditor());

// routes/console.php
Schedule::command('panneau:prune-uploads')->hourly();
```

- **Routes.** `POST uploads/sign` signs the requests of Uppy 6, and `POST uploads/{upload}/complete` checks the file on the disk and answers the upload. The definition announces `"uploads": { "mode": "presigned" }`. Without `enabled`, neither exists.
- **Signing.** The first request of a file starts an upload, with a key Panneau chooses (`{path}/upl_…`). Later requests are signed only for the user's open uploads, by key, and for the multipart upload recorded first.
- **Authorization.** The `uploadPanneauFiles` gate. Without it, uploads are denied, unless the project calls `Panneau::allowWithoutPolicies()`.
- **Values.** A [`File` field](#file) takes `{ "upload": "upl_…" }` and copies the upload's file to its own disk when the item is saved. A [library on the mediatheque](#on-laravel-mediatheque) ingests it instead. In an action, `$values->file('file')` reads the file of a parameter, from a completed upload of the same user or from the request, and `$values->upload('file')` gives the completed upload that the parameter references, or null. `$upload->readStream()` reads its file, and `$upload->disk` and `$upload->path` locate it.
- **Lifetime.** Uploads are temporary. `panneau:prune-uploads` deletes the expired ones, completed or not, with their files, and aborts their multipart uploads. Copy or move a file you keep: file fields copy it.
- **Table.** `panneau_uploads`. The package loads its migration when uploads are enabled; `vendor:publish --tag=panneau-migrations` copies it into the project instead.
- **Storage.** The `UploadStorage` contract signs, stats and deletes. `S3UploadStorage` is bound by default; bind another implementation for a different storage.

## Media

See [decisions/0009](decisions/0009-media-libraries.md) and the [shared decision](https://github.com/folkloreinc/panneau-js/blob/v5.x/docs/decisions/0026-media-libraries.md). A media library is a resource of kind `media`: listing, search, filters, scope, policies, actions, trash and restore are those of resources. A `media` field references the media of a library.

### Libraries

A library extends `MediaResource`. Panneau adds its `file` field, the original, before the fields of `fields()`; `file()` configures it. Its items get a read-only `media`, the protocol's `MediaInfo`, and its list a `type` filter.

```php
final class ImagesResource extends MediathequeResource
{
    public function mediaTypes(): array
    {
        return ['image'];                        // the scope, and the default `accept` of the file
    }

    protected function file(File $file): File
    {
        return $file->maxSize(50_000_000);       // required by default; never in fields()
    }

    public function fields(): array
    {
        return [Text::make('name'), Text::make('alt')->localized(), Text::make('credit')];
    }

    public function list(ResourceList $list): ResourceList
    {
        return $list->search(['name'])->layouts(['gallery', 'table']); // the type filter is added
    }

    public function scope(Request $request): array
    {
        return ['workspace_id' => $request->user()->workspace_id];    // given to the media it makes
    }
}
```

- **Making a media** is `POST /resources/{library}` with `{ "file": { "upload": "upl_…" } }`, or the file in `multipart/form-data`. Replacing its file is a `PATCH` with a new `file` (Eloquent libraries only, see below). `media` is computed by the backend: what the client sends there is ignored.
- **Media types.** `mediaTypes()` lists the types of the library: `image`, `video`, `audio`, `document`, `font`, `other`, or a type of the mediatheque. Empty, the default: every type. They are part of the scope (under the `type` key), so lists, items and `media` fields only reach media of those types, and a file of another type is refused with a `422` on `file`. They also give the file's default `accept`; an explicit `accept()` replaces it, and should stay within the types. The file's default `maxSize` is `maxFileSize()`: none on a `MediaResource`, the mediatheque's limit on a `MediathequeResource`; an explicit `maxSize()` replaces it.
- **The items that use a media.** `MediaFilter::make()->resource(MediasResource::class)` on the list of a resource whose model uses `HasMedias` of laravel-mediatheque is a `relation` filter on the library, with the id `medias`: `EloquentRepository` applies it by the model's `medias()` relation, on `medias_pivot`, whatever the handle the media is attached under (a form's field, the sync of a JSON column). Its value is the public ids of the media (`filter[medias]=med_…`, or a list with `multiple()`). Its picker is the one of any `relation` filter: it searches the library's items by their title, without thumbnails; `withoutControl()` leaves it out of the toolbar when only links set it.
- **The `type` filter** (`filter[type]=image`, or a list) is added before the filters of `list()`, unless it declares one. Its options are the library's types. A type the library doesn't hold gives no media.
- **Scope.** `scope()` works as for any resource, and its values are set on the media the library makes: a tenant column, or a column that splits a table into several libraries.
- **Labels.** In `media` values, a media's `label` is its `itemTitle` (the first text field by default), in the current locale for a localized field, or else the name of its file.
- **Reserved names.** `fields()` can't declare `file` or `media`.

### On `laravel-mediatheque`

`MediathequeResource` is a library on [`folklore/laravel-mediatheque`](https://github.com/folkloreinc/laravel-mediatheque) 2 (`^2.0@alpha`, 2.0.0-alpha.8 or later, suggested, not required). Its repository, `MediathequeRepository`, works with the model of `mediatheque.models.media`.

- **Ingest.** A direct upload is ingested with `Mediatheque::ingest(Source::disk($upload->disk, $upload->path, $name), name: …, attributes: $scope)`: the mediatheque copies it on the storage, detects its type from its content, and processes it in its queue. A file of the request is ingested the same way. A file the mediatheque refuses, or of a type outside the library, is a `422` on `file`, and leaves neither a row nor a file.
- **Size limit.** The file's `maxSize` defaults to the largest file the mediatheque ingests for the library's types: the largest of their `max_size` (`mediatheque.types.{type}.max_size`, or `ingest.max_size`), and none when one of them has no limit. So the app refuses a file before sending it, instead of the mediatheque after. An explicit `maxSize()` in `file()` wins.
- **Fields** are attributes of the media: `name`, and the columns the application adds to the media table. The values other than `file` and `name` are set after the ingest, like `EloquentRepository` does.
- **`media`** comes from the mediatheque: `type`, `status` (`pending` until it is probed and processed), `error` for a failed media (`{ code, message }`, from its latest failed run or the rendition of it that failed), the original's MIME type and size, `url` (the main rendition, or the original; temporary for a private media), `thumbnailUrl`, `variants` (the main renditions, such as `h264`), `width`, `height`, `duration`, `metadata`, and `transform`, the media's own transform (`$media->transform()`, `laravel-mediatheque` 2.0.0-alpha.8 or later).
- **Thumbnails.** With [`folklore/laravel-image`](https://github.com/folkloreinc/laravel-image) 2, the thumbnail of an image, or of a video's poster, is an image URL of its `media` resolver: a signed URL 480 pixels wide, or the preset of `thumbnailPreset()`. Without it, or before the mediatheque knows the image's checksum, it is the URL of the original image, or of the poster or first thumbnail of other types.
- **Replacing the file.** A new `file` (a direct upload, or a file of the request) replaces the media's original with `Mediatheque::replaceOriginal()` (`laravel-mediatheque` 2.0.0-alpha.5 or later). The media keeps its id, so its references keep working; its renditions are made again, and its `media.status` is `pending` until then. A file the mediatheque refuses, of another type than the media's, or outside the library's types, is a `422` on `file`, and the media and its files stay as they were. The original sent back as the item gave it, or left out, is kept.
- **Ingest and replace options.** Extend `MediathequeRepository` and override `ingest()` to choose the visibility or the pipeline of the media, or `replace()` to choose the options of a new original or to allow a file of another type (`replaceOriginal($media, $source, allowTypeChange: true)`); return the subclass from the library's `repository()`.
- **Media in use.** The mediatheque refuses to delete a media that a model uses (`MediaInUse`, `laravel-mediatheque` decision 0020): `MediathequeRepository` throws `ItemInUseException` instead, so `delete` skips it with the reason `in_use`, and deletes the other media of the selection.
- **Policies** are registered on the media model: `Gate::policy(config('mediatheque.models.media'), MediaPolicy::class)`.
- **Ids** are the mediatheque's uids (`med_…`).
- **Tests.** A library stores its media in the database, and `Mediatheque::fake()` keeps them in memory: a library refuses the fake's media with an explanation. Test a library with a real ingest, on a fake disk, without its jobs, and check the media's row, its file, and the mediatheque's events and jobs:

  ```php
  Storage::fake(config('mediatheque.source'));
  Bus::fake();
  Event::fake([MediaCreated::class]);

  $this->postJson('/panneau/api/resources/media', ['file' => ['upload' => $upload], 'name' => 'Portrait'])
      ->assertCreated();

  Event::assertDispatched(MediaCreated::class, fn (MediaCreated $event) => $event->media->name() === 'Portrait');
  Bus::assertDispatched(ProbeMedia::class);
  $this->assertDatabaseHas('medias', ['name' => 'Portrait', 'type' => 'image']);
  ```

### Two libraries on one backend

Libraries on the same model, or on the mediatheque, keep apart by their types and their scope:

```php
final class ImagesResource extends MediathequeResource
{
    public function mediaTypes(): array
    {
        return ['image'];
    }

    public function fields(): array
    {
        return [Text::make('name'), Text::make('alt')->localized()];
    }
}

final class PressKitResource extends MediathequeResource
{
    public function mediaTypes(): array
    {
        return ['image', 'document'];
    }

    public function fields(): array
    {
        return [Text::make('name')];
    }

    public function scope(Request $request): array
    {
        return ['library' => 'press'];            // a column of the media table, set on its media
    }
}
```

An image of the press kit is also an image of `ImagesResource`, which isn't scoped by `library`; scope both libraries by the column to keep them apart.

### Without the mediatheque

A library on an Eloquent model returns it from `model()`, and gets an `EloquentMediaRepository`. The `file` field stores the file like any [`File` field](#file); the repository fills the `type` column from its MIME type.

```php
final class DocumentsResource extends MediaResource
{
    public function model(): string
    {
        return Asset::class;                     // casts: 'file' => 'array'
    }

    public function mediaTypes(): array
    {
        return ['document'];
    }

    protected function file(File $file): File
    {
        return $file->disk('s3')->directory('documents');   // private by default
    }

    public function fields(): array
    {
        return [Text::make('name')];
    }
}

// The migration
Schema::create('assets', function (Blueprint $table) {
    $table->id();
    $table->json('file')->nullable();
    $table->string('type')->index();
    $table->string('name')->nullable();
    $table->timestamps();
    $table->softDeletes();                       // optional: deleted media can be restored
});
```

- **`media`** is computed from the stored file: `type` (the `type` column, or the MIME type's), `mime`, `size`, `url` (the disk's URL, or a temporary URL for a private file), and `thumbnailUrl`, the same URL for an image. There is no status: the media is ready. Its `transform` is the value of the library's `transform` field, when it declares one (a `Json` field on a JSON column, for example).
- **Replacing the file** with a `PATCH` stores the new file and deletes the old one once the item is saved, like a `File` field. Its type follows the new file: keep `accept` within the library's types.
- Override `media()` to add what the project knows, such as image sizes from its own image service.

### The `media` field

```php
Media::make('cover')->resource(ImagesResource::class)->accept(['image/png', 'image/jpeg']),
Media::make('gallery')->resource(ImagesResource::class)->multiple()->max(12),
Media::make('attachment')->resource(DocumentsResource::class)->transforms(false), // a column of ids
Media::make('files')->resource([ImagesResource::class, DocumentsResource::class]), // several libraries
Media::make('image'),                                                              // every library
```

- **The libraries** are named by `resource()`, by class or id: one, or several (a list, or several arguments) in the order the picker's switcher shows them ([panneau-js decision 0027](https://github.com/folkloreinc/panneau-js/blob/v5.x/docs/decisions/0027-media-picker.md)). The definition gives the id of one library, or the list of ids. Without `resource()`, the field allows every library of the definition. `libraries()` gives the libraries as named, and `ResourceRegistry::mediaLibraries()` the ones a field allows.
- **Requests** send an id (`"med_01H…"`), or `{ "id", "resource", "transform" }` with the media's library and the edits of the image for this use (the protocol's `MediaTransform`: `crop`, `rotate`, `flipX`, `flipY`, `focalPoint`). The references the item gave can be sent back.
  - **One library:** an id, or `{ "id", "transform" }`. A `resource` naming that library is accepted.
  - **Several libraries:** ids are unique only within their library, so each media needs a `resource` among the field's libraries. A missing or unknown `resource` is a `422` on the value's path (`The cover allows several libraries: name the library.`).
- **Validation.** Ids are found through the repository of their library, within its scope and its types: an unknown id, a deleted media, one of another tenant or of another type, or one the user may not view (the policy of the library, see **Saving references** in [Fields](#fields)) is a `422` on the value's path (`cover`, `gallery.2`, `blocks.1.image`). An invalid transform is a `422` too. `accept` and `maxSize` are checked on the MIME type and size of the media found, never on what the client sends.
- **Values.** The repository receives `{ "id": "…" }`, with the media's `resource` when the field allows several libraries, and a `transform` when the value has one (only the protocol's properties), or a list of them with `multiple()`. With Eloquent, the attribute needs a JSON column with the `array` cast. With `transforms(false)`, it receives the id only, or a list of ids, and transforms are ignored: the field can't keep the library of each media, so it allows one library only. Naming several throws a `LogicException`, and so does validating such a field without `resource()` when the definition has several libraries.
- **Items** give `MediaReference`s: `{ "id", "resource", "label", "media", "transform" }`, where `resource` is the media's library, and `label` and `media` come from it. Each value is resolved in its own library: the `resource` it keeps, or the field's library when it allows one only. A value saved without a `resource` in a field that now allows several libraries is not resolved: migrate such values to `{ "id", "resource" }`. A media that left its library keeps its id, library and transform. The media of a page of items are found in one query per library. Values in groups and blocks, at any depth and in each locale, are `MediaReference`s too; a media given as an item of its library (a model) is referenced by the id its library finds it with.
- **From a relation.** An attribute or `resolveUsing()` that gives media items (models of the mediatheque through `HasMedias`, for example) is turned into references too, of the first of the field's libraries whose items are of their class (`itemClass()`, the model by default), or of its only library when it doesn't say the class of its items. An object of none of them gives its `id` only, or null without one.
- **Media items with their transform.** `toItem()` or `resolveUsing()` can give a media item with the edits of the image for this use, as a cast that resolves the media of a stored reference gives it: `{ "id": <media item>, "transform": {…} }`, with the `resource` of the media if it has it. It becomes a `MediaReference` with its transform, normalized (`MediaTransform::normalize()`), when the field keeps transforms (`keepsTransforms()`), and without it otherwise (`transforms(false)`, or `panneau.media.transforms` false). `{ "id": null }` is a media that is gone: null, left out of a multiple value. This holds at every level, in groups, blocks and each locale, and saving the item back as it was read stores `{ "id", "transform" }` again.
- **Objects of the app** (`Panneau\Contracts\MediaValueReader`). Each media of a value read from an item goes through the `MediaValueReader` of the container, whose `read(mixed $value): ?MediaValue` gives the media item or its id, its transform and its library (`Panneau\Media\MediaValue`), or null for a value it leaves to the field (an id, a stored reference). The default, `DefaultMediaValueReader`, reads an object as a media item and the `{ "id": <item|null>, "transform" }` above. A site whose values hold objects that aren't media items, such as an entity that keeps a media and its transform, decorates it in a service provider, so that no `toItem()` converts them:

  ```php
  $this->app->extend(MediaValueReader::class, fn (MediaValueReader $reader): MediaValueReader => new ImageEntityReader($reader));
  ```

  where `ImageEntityReader::read()` returns `new MediaValue($image->getModel(), $image->transform())` for its entities, and `$reader->read($value)` for the rest.

  A media given as an object, by `toItem()`, `resolveUsing()` or the reader, is trusted as in the scope of its library, like the models of a relation: its `MediaInfo` comes from the object, without a query through `repositoryScope()`. It belongs to the field's library whose items are of its class (`itemClass()`); a `resource` that names a library of another class is ignored. The reader runs for each media of each item, and again on what it returned: `read()` must be idempotent (a media item it gets back reads as itself), and an object of the app should hold its media already rather than query it in `read()`, which would make one query per media. Validation reads what the item stores through the reader too, so that an object of the app keeps the media it holds without the `view` check, never one named by the object's own `id`.
- **Image edits** are rendered by `folklore/laravel-image` 2 URLs, from the media and the transform.

### The `image` field

`Image` extends `Media`: a `media` field for images, with the image editor of `@panneau/media` ([panneau-js decision 0031](https://github.com/folkloreinc/panneau-js/blob/v5.x/docs/decisions/0031-image-editor-and-image-field.md)). Its libraries, requests, values and references are those of `Media`, and its `accept` defaults to `image/*`.

```php
Image::make('cover')
    ->resource(ImagesResource::class)
    ->ratios(['16:9', '4:3'])                       // the ratios the editor suggests
    ->rotate(false)                                 // no rotation and flips (true by default)
    ->focalPoint()                                  // the focal point (true by default)
    ->transformBase('choose')                       // media (the default), original, or choose
    ->crop(['16:9', '1:1'], required: true),        // the crop rule
```

- **Options.** `ratios()`, `rotate()`, `focalPoint()` and `transformBase()` are given in the definition when they are set. A ratio is `width:height` in whole numbers, and an invalid one, or another base, throws an `InvalidArgumentException`.
- **Without transforms.** `transforms(false)` gives `"transforms": false` in the definition, on `media` and `image` fields alike, and clients then send no transform: an `image` field has no editor (panneau-js decision 0087). Its definition leaves out `rotate()`, `focalPoint()` and `transformBase()`, and `ratios()` throws a `LogicException`, in either order, since there is no editor to suggest them to.
- **The `crop` rule** is a portable rule of `media` and `image` fields alike: `crop(ratios: [...], required: true)` gives `{ "rule": "crop", "value": { "ratios": [...], "required": true } }`. The server checks the transform of each media, as it checks `accept` and `maxSize`, with a `422` on the entry's path (`cover`, `gallery.2`):
  - with `required`, each media needs a crop for this use: an id alone, or `{ "id" }`, has none;
  - with `ratios`, a crop must have one of them once rendered: a quarter turn swaps its width and its height. A crop has a ratio when its height is within one pixel of its width divided by the ratio, so a 1601×900 crop is 16:9.

  A field with `transforms(false)` keeps no crop, so it can't have the rule (`LogicException`).
- **Without transforms by default.** `panneau.media.transforms` (true by default) is what the `media` and `image` fields without `transforms()` do. False, for a site whose public pages don't render the edits of an image (crop, rotation, flips, focal point), those fields give `"transforms": false` and have no editor, as above, but their values keep their shape: `{ "id" }`, with the `resource` when the field allows several libraries, so they still allow several. A transform stored before is left out of the items and dropped on the next save. Their `crop()` rule and their `ratios()` are ignored rather than refused: left out of the definition, never checked, so that the same fields serve sites in both modes. A field's own `transforms()` wins over the config, and `transforms(false)` with a crop rule or ratios still throws.
- **Transforms** (`Panneau\Media\MediaTransform`) are the protocol's `MediaTransform`, checked and normalized before they reach the repository:
  - `crop`, `rotate`, `flipX`, `flipY` and `focalPoint`, as above. A rotation of 0 and false flips are dropped;
  - `base`: without it, a transform for one use starts from the original file. With `media`, it applies over the media's own transform, and its crop and focal point are in pixels of the media's version. `original` is kept as sent;
  - `baseTransform`: with `base: "media"`, the media's own transform it was made on, itself a valid transform without `base` or `baseTransform` (one level deep);
  - other keys, which editor tools add, are kept as they are, through save and read. Renderers ignore the ones they don't know.

  An invalid `crop`, `rotate`, flip, `focalPoint`, `base` or `baseTransform` is a `422`.
- **The media's own transform.** `MediaResource::media()` gives `transform`, from `mediaTransform()`: the library's `transform` field, or the mediatheque's `transform` on a `MediathequeResource`. References carry it in their `media`, so the editor draws a transform made over it, and sees that it changed since `baseTransform`. A value that isn't a valid transform gives none. An Eloquent library that declares a `transform` field edits it with a `PATCH` of that field; editing it in the app (the picker's details, an editor on a library's pages) is not decided yet (decision 0031).

## Search and dashboard

See [decisions/0010](decisions/0010-global-search.md) and the [shared decision](https://github.com/folkloreinc/panneau-js/blob/v5.x/docs/decisions/0029-go-to-palette.md).

```php
// config/panneau.php
'search' => [
    'enabled' => true,   // false: no route, and "search": { "enabled": false } in the definition
    'rate_limit' => 60,  // searches per minute for a user (or an IP address); null or 0: no limit
],
```

- **Global search.** `GET {path}/api/search?q=&limit=&resources=` searches the resources in the global search, in the order of the definition, and answers the ones with results: at most `limit` items each (5 by default, 20 at most), and 20 in all. Once 20 items are found, the other resources are not searched.
  - **Which resources.** `search` of a resource's `features()` when set, or else whether its list has a search (`$list->search([...])`). Its repository must be `Searchable`, and the user must be allowed `viewAny`, as for its list. The definition's `features.search` says the same.
  - **Like the list.** Each resource is searched through its repository's `query()`: the list's search fields and default sort, the resource's scope, page 1. Items are serialized as in the list, with their abilities, and `total` is the total of the page.
  - **Parameters.** They are read like `readSearchQuery()` of `@panneau/protocol`: `q` trimmed, from 2 to 255 characters; `limit` an integer from 1 to 20; `resources` ids of resources the user can search. An invalid parameter is a `422` problem, with `errors` keyed by parameter. A resource the user can't list is refused like one that doesn't exist.
  - **Rate limit.** The route uses the `panneau-search` rate limiter: `panneau.search.rate_limit` searches per minute for a user, or an IP address without one. Over it, a `429` problem with `Retry-After`. A project changes the limit, or its key, by defining its own `panneau-search` limiter with `RateLimiter::for()`. The limiter counts in the app's cache.
- **`EloquentRepository`** finds the items that have every word of the search, each in any of the search fields, whatever its case and its accents ([decisions/0031](decisions/0031-search-words.md)). A search with no search fields finds nothing.
  - **Words.** `q` is split on whitespace: `black dog` finds an item whose title has "dog" and whose description has "black". A word is found anywhere in a value (`LIKE '%word%'`); `%` and `_` are literal. At most 8 words are searched, and the others are ignored.
  - **Case and accents,** with nothing to install: the `utf8mb4_unicode_ci` collation on MySQL and MariaDB; on PostgreSQL and SQLite, the accented Latin letters of `Panneau\Query\SearchTerms` (a base letter with a diacritic: `é`, `ç`, `ñ`, `ü`, `š`…) are read as their base letter, in the column and in the word. `etude` finds "Étude", and `étude` finds "Etude". A JSON path (`title->fr`) is searched the same way.
  - **Limits.** On PostgreSQL and SQLite, the letters that aren't in that list keep their accents, `œ` and `æ` aren't `oe` and `ae`, and the case of non-ASCII letters without an accent is the database's. No index serves the search: every row of the query is read.
  - **More.** Override `searchedColumn(string $driver, string $column)` to compare a field another way (`unaccent()` on PostgreSQL, a column kept without accents and indexed), or search through Scout.
- **Laravel Scout** (optional, `laravel/scout` 11). When the model uses `Laravel\Scout\Searchable`, `EloquentRepository` searches through Scout instead, for the global search, the list's `q` and the query selections of actions:
  - the engine searches the model's searchable data (`toSearchableArray()`), not the list's search fields;
  - the rest of the query is Scout's `query()` callback: the scope, ids, exclusions, filters and sorts, applied by the database as without Scout;
  - the `database` and `collection` engines run that callback before paginating, so pages and totals are exact. Engines with their own index (Meilisearch, Algolia, Typesense) run it only on the items of the page they found. The scope is also given to the engine as `where` clauses (`whereIn` for a list), so **the scope's columns must be filterable attributes of the index**. The callback still keeps the items outside the scope out. Filters, ids and exclusions can make such pages shorter, and the order is the engine's;
  - override `scoutSearch()` to give the engine more of the query, and `searchesWithScout()` to keep `LIKE` queries for a searchable model;
  - in a list paged with cursors, Scout pages by number behind the cursors, since it has none.
- **Dashboard widgets.** See [Dashboard](#dashboard) and [Overviews](#overviews).

## Dashboard

The home page is a dashboard of widgets (#178, [panneau-js decision 0064](https://github.com/folkloreinc/panneau-js/blob/v5.x/docs/decisions/0064-dashboard-widgets.md)): numbers, lines, breakdowns and short lists that the app draws, and widgets of JS plugins. Dashboard pages, summaries above lists and a shared period make the [overviews](#overviews) of a resource or of several.

```php
use Illuminate\Contracts\Auth\Authenticatable;
use Panneau\Dashboard\Widget;

// In a service provider
Panneau::dashboard(fn (?Authenticatable $user): array => [
    // On the list of a resource: no endpoint, no cache, as fresh as the list
    Widget::stat('to-judge')->label(__('Entries to judge'))
        ->resource(EntriesResource::class, ['filter[status]' => 'to-judge']),
    Widget::list('latest')->label(__('Latest entries'))->width(4)
        ->resource(EntriesResource::class, ['sort' => '-created_at']),
    // On the aggregates of a resource (see Overviews)
    Widget::series('submitted')->label(__('Entries per day'))->resource(EntriesResource::class)->per('day', 'created_at'),
    // Data of its own, from a class or a closure
    Widget::stat('revenue')->label(__('Revenue'))->using(RevenueWidget::class)->cache(300),
    Widget::series('per-day')->label(__('Visits per day'))->width(8)->using(VisitsPerDay::class),
    Widget::make('weather', 'weather')->settings(['city' => 'Montréal'])->using(WeatherWidget::class), // a plugin's
    ...($user?->is_admin ? [Widget::stat('overdue')->using(OverdueWidget::class)] : []), // by role
]);
```

- **Types.** `Widget::stat()`, a number with a line of help; `Widget::series()`, a line of values per day, week or month, with its total, or several lines; `Widget::list()`, at most 5 items, the most useful first; `Widget::breakdown()`, the parts of a total as horizontal bars, at most 10, the largest first; `Widget::metric()`, a number with its change from the previous period, its trend and its parts, and `Widget::table()`, rows of numbers, one per subject (see [Combined widgets](#combined-widgets)); `Widget::make($id, $type)`, a type that a JS plugin draws, with its `settings()`. `label()` and `width()` (columns of a grid of 12: 3 for a `stat`, 4 for a `metric` and 6 for the others by default) go with each.
- **Builders of their type.** Each named constructor returns the builder of its type, `StatWidget`, `SeriesWidget`, `BreakdownWidget`, `ListWidget`, `MetricWidget` or `TableWidget` (in `Panneau\Dashboard`), which has only the methods that apply to it: `per()`, `split()`, `sources()` and `stacked()` on a series, `wrap()` on a list, `by()` on a breakdown and a metric, `points()` and `goodWhen()` on a metric and a table, `target()` on a stat and a metric, `rows()` on a table, `resource()` on all but a table, `count()` and `sum()` on all but a list and a table, and the format (`format()`, `currency()`, `unit()`, `percent()`, `hideEmpty()`) on all of them. `Widget::make()` returns the builder of a built-in type, and a `Widget` for a type of a plugin, with the methods all widgets share. Larastan and the IDE only offer what applies.
- **On a resource.** A `stat` or a `list` can read the list of a resource (a class or an id), with a query written as its query parameters. The app reads the list itself, as the user: a `stat` shows its total, a `list` its first items with their title and the badge of their first `select` column, and both link to the list with that query. A `series`, a `breakdown` and a `stat` that sums read its [aggregates](#aggregates-of-a-resource) instead. The definition checks that the resource is registered, that the filters of the query are filters of its list, and that a `stat` that counts doesn't count a list paged with cursors, which has no total. `page`, `perPage` and `cursor` are the app's.
- **Data of its own.** `using()` takes a class that implements `Panneau\Contracts\WidgetData`, built from the container for each request (its constructor can ask for the request, the context, or the `WidgetRequest`), or a closure called through the container with the user as `$user` (and a `WidgetRequest` parameter, if it has one). It returns the data in the shape of the type, with its texts translated:
  - `stat`: `['value' => 12, 'help' => __('3 more than last week'), 'tone' => 'warning', 'url' => '…', 'target' => 20]`. A `tone` only when the number calls for attention, never at 0; a `target` draws a meter under the number;
  - `series`: `['period' => 'day', 'points' => [['date' => '2026-10-05', 'value' => 4], …], 'total' => 12]`, the first day of each period, going up, one point per period;
  - `list`: `['items' => [['title' => '…', 'description' => null, 'meta' => __('12 answers'), 'url' => '…', 'badge' => ['label' => __('Open'), 'tone' => 'success']]], 'empty' => __('No open contests.'), 'url' => '…']`;
  - `breakdown`: `['items' => [['label' => __('Failed'), 'value' => 3, 'tone' => 'danger', 'url' => '…']], 'total' => 42, 'other' => 5]`;
  - `metric`: `['value' => 40, 'previous' => 32, 'points' => [['date' => '2026-10-05', 'value' => 4], …], 'period' => 'day', 'parts' => [['label' => __('Failed'), 'value' => 3, 'tone' => 'danger']], 'other' => 1]`, and the keys of a `stat`. Only `value` is required; `parts` has at most 10 items, shaped as those of a `breakdown`;
  - `table`: `['columns' => [['key' => 'cost', 'label' => __('Cost'), 'align' => 'end', 'format' => [...]]], 'rows' => [['label' => __('Summaries'), 'url' => '…', 'cells' => ['cost' => 9.08, 'calls' => ['value' => 6, 'tone' => 'danger', 'help' => __('failed')]], 'points' => [...]]], 'period' => 'day', 'empty' => '…', 'url' => '…']`: 1 to 6 columns with unique keys, at most 8 rows (`maxRows()` of the widget). A cell is a number, `null` ("—"), or a number with a tone, a word and a format; a cell missing is empty, and a row without cells is sent with `{}`;
  - a `series` can have several lines: `'series' => [['key' => 'emails', 'label' => __('Emails'), 'points' => [...], 'total' => 32, 'tone' => 'info', 'help' => '…', 'url' => '…', 'alert' => ['value' => 4, 'label' => __('failed'), 'tone' => 'danger']]]`, at most 6, drawn instead of `points`, which stays required: their total per period, or `[]`;
  - the data of every type but `list` can have a `format`, the options of `format()` below; the settings win key by key.
- **A dashboard page about one item** ([panneau-js decision 0120](https://github.com/folkloreinc/panneau-js/blob/v5.x/docs/decisions/0120-dashboard-pages-with-params.md)). With `@panneau/*` 5.0.0-alpha.57 or later: earlier versions draw such a page without asking for it, and ask for its widgets without the params, which this package answers with a `404`. A dashboard page with `params()` is at `{basePath}/pages/{id}/{value}`, and its params reach everything it loads. For an item of a resource, the recommended form:

  ```php
  // The page: its param, an integer, is the id of a content
  Page::dashboard('content-stats')->label(__('Content'))->params(['content' => 'integer'])->period(['7d', '30d'])
      ->resolveItem(ContentsResource::class)
      ->title(fn (PageParams $params): string => __('Stats: :title', ['title' => $params->resolved()->title]))
      ->widgets([
          Widget::metric('views')->using(fn (WidgetRequest $request): array => [
              'value' => $request->resolved()->views($request->period),
          ]),
      ]);

  // The resource: its items open the page
  public function open(): string|Open
  {
      return Open::page('content-stats');
  }
  ```

  - **`resolveItem($resource)`** finds the item as `GET /resources/{resource}/{id}` does: through the repository, within `scope()` (with the current context), with `viewAny` on the resource (else a `404`) and `view` on the item (else a `403`). A page that a resource opens with `Open::page()`, without a resolver, resolves the items of that resource this way.
  - **One resolver per page, or `unresolved()`.** A dashboard page with params needs `resolveItem()`, `resolve()`, the one resource that opens it, or `unresolved()`, which lets the values reach `title()`, `can()` and the widgets as they are (`$params->resolved()` null), after their formats. Building the definition throws a `LogicException` naming the page for: a page with none of them; `resolve()` and `resolveItem()` together; two resources that open the page with `Open::page()` while it has neither (give it the `resolveItem()` of one); `resolveItem()` on a page with several params without naming its param, `resolveItem(PostsResource::class, 'post')`.
  - **`resolve(Closure)`** is for anything that isn't an item of a resource: it is called through the container with `$params` and `$user`, returns what the params name or null (a `404`), and nothing else is applied, not a scope, a policy nor the context. Check them yourself.
  - **Formats.** `params(['content' => 'integer'])` (`integer`, `uuid` or `slug`): another value is a `404` before anything looks it up. A value has at most 255 characters and each param is given once, else a `422`.
  - **The order of the checks**, so that a user who can't view the page learns nothing of its items: the page is a dashboard page of the user with exactly these params, of their formats; `can()` with `$params` null, whether the user can view such pages at all; then the resolver (null: `404`); then `can()` with the resolved params (false: `403`). All but the last are a `404`. A `can()` closure takes `?PageParams $params` and answers both cases:

    ```php
    ->can(fn (?Authenticatable $user, ?PageParams $params): bool => $params === null
        ? $user?->can('viewAny', Content::class) === true
        : $user?->can('viewStats', $params->resolved()) === true)
    ```

  - `GET {api}/dashboard/pages/{id}?params[content]=42`, which the app asks for first, runs these checks and answers `{ "title": … }` from `title()`, or null for the label.
  - The data of its widgets is asked for with the same `params[content]=42`, checked the same way: `$request->param('content')`, `$request->resolved()` and `$request->params` (`get()`, `all()`, `resolved()`). Each widget is a request of its own, so each one resolves the item once; the pages are evaluated once per request. The cache of a widget is kept per params.
  - **A widget for some items only.** The ability of a widget (`Widget::can()`) gets the `PageParams` too, once resolved: a closure takes `?PageParams $params` (null while the definition is built), a Gate ability gets them as its argument. Refused, the widget's data is a `404` for that item, and the app hides it.
  - The widgets are those of `widgets()`, for every item: the definition is built once, before any params. Widgets on a resource (`resource()`, `sources()`, `rows()`) read the resource without the params: what is about the item comes from widgets with data of their own.
  - **From a param of the context.** A project that put the item in the context for such a page moves it to the page: `params(['content' => 'integer'])` and `resolveItem()` on the page, `$request->param('content')` or `$request->resolved()` in the widgets instead of `$context->get('content')`, links to `{basePath}/pages/content-stats/{id}` (or `Open::page()`), and the param leaves `Panneau::context()`.
- **The page of an item** ([panneau-js decision 0123](https://github.com/folkloreinc/panneau-js/blob/v5.x/docs/decisions/0123-the-show-page-of-an-item.md)). With `@panneau/*` 5.0.0-alpha.63 or later. A resource whose `open()` returns `'show'` describes the page of its items in `show()`, as it describes its list in `list()`:

  ```php
  public function open(): string|Open
  {
      return 'show';
  }

  public function show(ResourceShow $show): ResourceShow
  {
      return $show
          ->widgets(fn () => [
              Widget::metric('views')->cache(300)->using(fn (WidgetRequest $request): array => [
                  'value' => $this->stats->views($request->itemId, $request->period),
              ]),
              Widget::breakdown('sources')->can(fn (?Authenticatable $user, ?Content $item): bool => $item?->isPublished() ?? true)
                  ->using(fn (WidgetRequest $request): array => $this->stats->sources($request->item, $request->period)),
          ])
          ->period(['7d', '30d', '90d', 'year'], '30d')
          ->fields(false);
  }
  ```

  - **The definition** writes `"open": "show"` and the `show` object of the user: `widgets` (those whose ability the user has, checked as the widgets of a dashboard), `period` (`options`, `default`) and `fields: false`. Untouched, `show()` is the read-only page of the item's fields, and the definition has no `show`. **Checked when the definition is built**, a `LogicException`: a `show()` configured on a resource whose items don't open their page; a widget without data, that follows a list (`followsList()`) or a period the page doesn't have; two widgets of the same id; and items that open their page while no route of the panel reads them (`Panneau::resourceRoutes(only: [...])` without `show` for the resource). `Open::page()->otherwise()` can't be `show`.
  - **`GET {api}/resources/{resource}/{id}/widgets/{widget}`**, with the period of the page (`period[option]`, `period[from]`, `period[to]`), answers the data of a widget with data of its own. The item is found and authorized as below, then the widget among those of `show()` for the user and the item: `404` for an item that doesn't exist or is out of the scope, a widget that isn't on the page for the user, that is refused for the item, or that reads a resource, and on a resource whose items don't open their page; `403` for an item the user can't view, when they can list the resource; `422` for a wrong period; `503` when a source fails; `500` for data in the wrong shape.
  - **`GET {api}/resources/{resource}/{id}/header`** answers the header of an item, which the page reads instead of the item with `fields(false)`: only its `id`, `version`, `abilities`, its `type`, the field of `itemTitle()`, and the fields that the URLs of the resource's link actions name (`/posts/{slug}`), without those the user can't see. It answers on every resource, found and authorized as below.
  - **Found and authorized as the item:** through the repository, within `scope()` (with the current context), and with `view` on the item. A user who can't view the item gets a `403` when they can list the resource (`viewAny`), and a `404` otherwise, as for an item that doesn't exist: a user who can't view the resource at all learns nothing of its items. The page doesn't need `viewAny`: the item's own `view` decides.
  - **A light read.** Both routes find the item with the repository's `findHeader($id, $scope, $fields)` when it implements `Panneau\Contracts\Repositories\FindsItemHeaders`, and with `find()` otherwise: for a repository whose `find()` is costly (several queries to an analytics store for one record). `$fields` are the fields of the header. What it returns goes through the same checks as the whole item (the policy's `view`, the abilities), so it starts from the scope, as `find()` does, and loads what the policies read. An `EloquentRepository` does both with `findWithout($id, $scope, ['body', 'blocks'])`, which loads every column but the heavy ones it names, on its scoped query: a policy only misses a column named there. The key and the route key can't be left out. While such an item is checked (the policies, the abilities of the widgets, the values of the header), only a plain read of a column that wasn't loaded throws, `$post->body` or `$post['body']` (a raw column, a primitive or enum cast, a relation through its foreign key), with `Model::preventAccessingMissingAttributes()`, without the app's `handleMissingAttributeViolationUsing()` handler, both put back after. Read as null, `! $post->is_private` would let it through: the request fails with a `LogicException` that names it. Any other read may see the column as missing, without throwing: `isset()`, `??`, `empty()`, `data_get()`, `getAttributes()`, `toArray()`, `getOriginal()`, a class cast (`AsMoney` with `price_cents` left out), an accessor that reads `$attributes`. The data of the widgets (`using()`) gets the partial item outside these checks. So never leave out a column that a policy, an ability or the data of a widget reads. Another kind of item must hold every value its policies read. The header of an item read by `findWithout()` has no `version`, which it can't compute. `GET {api}/resources/{resource}/{id}` still reads the whole item with `find()`.
  - **The widgets get the item**: `$request->item`, the object found (by `findHeader()` when the repository has it), `$request->itemId`, and `$request->resource`, its resource. The ability of a widget gets it too:
    - a method of the policy of the resource's items (`->can('viewStats')`, with `viewStats($user, Post $post)`) decides per item: the definition lists the widget, and its data is a `404` for an item the method refuses;
    - a closure takes `$item`, a Gate ability gets it as its argument. While the definition is built they are checked without the item, so it must be optional: `?Post $item` in a closure, `Gate::define('see-stats', fn ($user, ?Post $post = null) => ...)`, answering for null. One that requires it (or a closure that takes the item under another name than `$item`) fails the definition with a `LogicException` that says so, for every user, whatever `Gate::before()` answers for them. Refused, the widget's data is a `404` for that item, and the app hides it. Widgets on a resource (`resource()`, `sources()`, `rows()`) read it as on any page: the item doesn't filter them.
  - **A source that fails** throws `Panneau\Exceptions\SourceUnavailableException`, from the data of a widget or from `find()`/`findHeader()`: a `503` problem, "A source of data is unavailable for now.", without its message outside debug mode. The page says once that its numbers are unavailable for now.
  - **Cache.** `cache($seconds)` keeps the data of a widget of the page per item and period, with the user, the locale and the context.
  - **Routes.** The `show` resource route registers the item, its header and the data of its widgets (`panneau.api.resources.show`, `.header` and `.widgets.show`).
  - **From a page with params.** A project that opens the items of a resource on a dashboard page with one param (`Open::page()`) only to show that item's statistics moves to `show()`: the widgets and the period of the page go in `show()`, `open()` returns `'show'`, the widgets read `$request->item` or `$request->itemId` instead of `$request->resolved()` or `$request->param(...)`, an ability that took `?PageParams $params` takes `?object $item`, and the page, its param and its resolver are removed from `Panneau::pages()`. Links to `{basePath}/pages/{page}/{id}` stop working with the page: keep it until no link to it is left, or redirect them. A repository whose `find()` is costly implements `FindsItemHeaders`, and the page uses `fields(false)`.
- **`WidgetRequest`.** Where the widget is asked for: `$request->page` (its dashboard page, `home` for the home page), or `$request->resource` and `$request->query` in a summary (the `ResourceQuery` of the list, with its filters and search in the scope of the resource, to give to its repository; `filter($id)` and `search()` read it), `$request->period`, a `WidgetPeriod` (`option`, `from`, `to`, `start()`, `end()`, `range()`, `previous()`) when its overview has a period, on a dashboard page with params, `$request->params` (`PageParams`), `param('content')` and `resolved()` (see below), and on the page of an item, `$request->item` and `$request->itemId` (see above). `WidgetData::data(?Authenticatable $user)` keeps its signature: the request comes from the container, so existing classes don't change.
- **`GET {path}/api/dashboard/widgets/{id}`** answers a widget of the user's dashboard only, as the user: a widget that isn't on it, or that reads resources (a `resource()`, the `sources()` of a series, the `rows()` of a table), is a `404`. An `AuthorizationException` is a `403`, and the app hides the widget. Data that doesn't have the shape of its type is a `500` problem: the `WidgetDataException` reported in the log names the wrong keys, and the data is never sent.
- **Per user.** The closure of `Panneau::dashboard()` builds the widgets of each user, as for menus, and `can()` keeps a widget for the users who have a Gate ability, or a closure that gets the user. The others don't get it in the definition, and its data is a `404`.
- **Home page.** With widgets, the definition has `dashboard.widgets`, and `pages.home` is the built-in `dashboard`, unless the project declares a page `home`. A user without widgets gets the cards of the resources. `Page::dashboard('home')->widgets([...])` can declare them instead (`pages.home.widgets`), but not with `Panneau::dashboard()`: both throw a `LogicException`.
- **Cache.** `cache($seconds)` keeps a successful answer per widget, user, locale, context, page or summary, query of the list and period, in the app's cache: for widgets that call another service or compute something heavy. Errors are never kept. **Don't cache a widget about the resource's own items**: the user expects to see them as soon as they change. A widget on a resource has nothing to cache.
- The tests check a definition with widgets against `definition.schema.json` and the endpoint against `openapi.json`, and the conformance app has a dashboard.

## Overviews

An overview answers the questions asked of one or more resources, such as logs, with numbers, curves and breakdowns rather than rows ([#215](https://github.com/folkloreinc/laravel-panneau/issues/215), [panneau-js decision 0084](https://github.com/folkloreinc/panneau-js/blob/v5.x/docs/decisions/0084-overviews.md)): a dashboard page, or the summary above the list of a resource. Its widgets can count and sum a resource without code, and it can share one period.

```php
use Panneau\Dashboard\Summary;
use Panneau\Dashboard\Widget;
use Panneau\Lists\Filters\DateRangeFilter;
use Panneau\Lists\Filters\SelectFilter;
use Panneau\Lists\ResourceList;
use Panneau\Navigation\Page;

class EmailsResource extends Resource
{
    public function list(ResourceList $list): ResourceList
    {
        return $list
            ->filters([SelectFilter::make('status')->options(EmailStatus::class), DateRangeFilter::make('sent_at')])
            // What can be summed, grouped by, and grouped by period: nothing else
            ->aggregates(sum: ['cost'], groupBy: ['status', 'tool'], dates: ['sent_at']);
    }

    // Above the list, following its filters and its search
    public function summary(): Summary
    {
        return Summary::make([
            Widget::stat('failed')->label(__('Failed'))->resource(self::class, ['filter[status]' => 'failed']),
            Widget::series('per-day')->label(__('Emails per day'))->resource(self::class)->per('day', 'sent_at'),
            Widget::breakdown('by-status')->label(__('By status'))->resource(self::class)->by('status'),
            Widget::stat('cost')->label(__('Cost'))->resource(self::class)->sum('cost')->target(10000),
            Widget::stat('all')->label(__('All emails'))->resource(self::class)->followsList(false),
            Widget::stat('bounce-rate')->label(__('Bounce rate'))->using(BounceRate::class),
        ])->listCollapsed()->period(['7d', '30d', '90d', 'month', 'year'], default: '30d', filter: 'sent_at');
    }
}

// A dashboard page, linked from a menu with MenuItem::page('activity')
Panneau::pages([
    Page::dashboard('activity')->label(__('Activity'))
        ->period(['7d', '30d', 'month'], default: '7d')
        ->widgets(fn (?Authenticatable $user): array => [
            Widget::series('emails')->resource(EmailsResource::class)->per('day', 'sent_at')->period('sent_at'),
            Widget::breakdown('costs')->resource(CallsResource::class)->by('service')->sum('cost')->period('called_at'),
            Widget::stat('jobs')->using(FailedJobs::class), // gets the period in its WidgetRequest
        ]),
]);
```

### Dashboard pages

- `Page::dashboard($id)` is a page drawn by the app's built-in `dashboard`, at `{basePath}/pages/{id}`, with its label above its widgets: `widgets()` takes `Widget` builders or a closure that gets the user, as `Panneau::dashboard()`. The definition has them in `pages.{id}.widgets`, per user, checked as those of the home page. `widgets()` on another page throws an `InvalidArgumentException`; a page declared as an array can't have widgets (a `LogicException`): their data would have no source.
- `GET {api}/dashboard/widgets/{widget}?page={id}` answers its widgets with data of their own. A widget that isn't on that page of the user (an unknown page, a page that isn't a dashboard, a widget of another page, a page the user can't view with `can()`) is a `404`; an empty `page` a `422`. The same id on two pages is two widgets, cached apart.

### Aggregates of a resource

- **Declared.** `$list->aggregates(sum: [...], groupBy: [...], dates: [...])` declares what can be summed (`number`, `range`, `duration`, and `money` of one `currency()`), grouped by (fields whose values aren't structures: a `select`, a `relation`, a `boolean`, text…), and grouped by the day, week or month of (`date` and `datetime`). The definition checks the fields and their types when it is built, and that the repository implements `Panneau\Contracts\Repositories\Aggregates`, with a `LogicException`; it writes `list.aggregates` without the fields the user can't see.
- **In memory, opt-in** ([decisions/0024](decisions/0024-bounded-aggregates.md)). A repository that implements `ReportsInMemoryAggregates` tells which aggregates it computes over every matching item in memory rather than in its data store (`aggregatesInMemory($measure, $group)`). The definition refuses those fields with a `LogicException` when it is built, unless the list names them in `aggregates(inMemory: [...])`. They read at most `panneau.aggregates.max_in_memory` items (10,000; null or 0: no limit): over it, the repository throws a `Panneau\Exceptions\TooManyItemsToAggregateException` before reading them, and the route answers a `422` with the message in `errors.measure` or `errors.group`.
- **`GET {api}/resources/{resource}/aggregate`** (route `panneau.api.resources.aggregate`, before the item's route; `aggregate` of `resourceRoutes(only: [...])`): authorized as the list, `viewAny` (`403`) and the scope of the resource, with the list's `filter[…]` and `q`, read as the list reads them; `page`, `perPage`, `cursor`, `sort` and `fields` are ignored. `measure` is `count` (the default) or `sum:{field}`, `group` is `{day|week|month}:{date field}` or a field of `groupBy`. A resource without aggregates for the user is a `404`, and a measure or a group in another format, or on a field that isn't declared (or that the user can't see), a `422` problem with `errors` keyed by `measure` or `group`. Rate-limited by the `panneau-aggregates` limiter: `panneau.aggregates.rate_limit` requests per minute for a user (or an IP address), 300 by default, then a `429` with `Retry-After`; define your own `panneau-aggregates` limiter to limit differently.
- **Answers,** in the shape of a widget, as `aggregateItems()` of `@panneau/protocol`:
  - without a group, a `stat`: `{ "value": 12 }`;
  - by a period, a `series`: a point per period, at 0 without items, each on the first day of its period (the Monday of a week), from the period of the `from` bound of the `date-range` filter whose id is the date field to the period of its `to` bound, or without a bound, of the first or the last item; at most 366 points, the latest. Items without a date are left out, and `total` is the sum of the points;
  - by a field, a `breakdown`: a part per value, the largest first (equal parts in the order of the options of the field, then of their labels), at most 10, and the rest in `other`. Each part has its `key`, the value as the list filters by it (the id of a related item for a `relation`, `null` for the items without a value, labeled "None"), its `label` (the label of its option for a `select`, with its `tone`; the title of the related item for a `relation`, found within the scope of its resource; "Yes" or "No" for a boolean), and an item with several values counts in each of its parts, once in `total`.
  - A sum of `money` is in minor units.
- **Repositories.** `Aggregates::aggregate(ResourceQuery $query, Measure $measure, ?Group $group = null): AggregateResult` measures the items of the query (its scope, ids, exclusions, filters and search) and returns the total, the measure of each period keyed by its first day (`Interval::startOf()`), or of each value (`['key' => …, 'value' => …]`); Panneau fills the empty periods, labels, sorts and cuts the parts. `Measure`, `Group`, `Interval` and `AggregateResult` are in `Panneau\Aggregates`. A repository without it can't declare aggregates.
- **`EloquentRepository`** groups in SQL, with a `GROUP BY` on the column of a field (with no cast, a scalar cast or an enum), the foreign key of a `BelongsTo` (mapped to the related route keys when they differ), or a truncated date: `substr()`/`date()` on SQLite, `date_format()` on MySQL and MariaDB, `date_trunc()` on PostgreSQL. It sums the column of a field, or the amount column of an `AsMoney` attribute. **In PHP, over the matching rows read 500 at a time:** values of several items (a `BelongsToMany` relation, a column cast to an array), accessors and relations, and the dates of other databases (SQL Server), which the list must allow with `inMemory`. It first counts them (at most `maxAggregatedInMemory()`), then reads the key and the columns the fields read (`aggregatedColumns()`: every column for an accessor or a cast class of the project). Override `aggregateColumn()`, `aggregatedColumns()` and `truncatedDate()` to change them.
  - **Time zone.** The day of a date is the one stored in its column. Eloquent writes and reads dates in `app.timezone`, as items serialize them and as `date-range` filters compare them (`whereDate()`), so they agree. A PostgreSQL `timestamp with time zone` column is truncated in the time zone of the connection: set the connection's `timezone` to `app.timezone`.
- **Widgets on aggregates.** `Widget::series()->resource($r, $query)->per('day', 'created_at')`, `Widget::breakdown()->resource($r, $query)->by('status')`, and `Widget::stat()->resource($r)->sum('cost')`, each with `count()` (the default) or `sum($field)`; `target($n)` on a `stat` (in the unit of its value, minor units for `money`). They write `settings.measure`, `settings.group` and `settings.target`, and the app reads the aggregate endpoint with the widget's query. The definition checks them against the aggregates of the list (a `LogicException`), and leaves out for a user a widget on a field they can't see. A `stat` that counts keeps reading the total of the list.

### Summaries above lists

- `Resource::summary()` returns a `Summary::make([...])`, the canonical form, with its widgets (or a closure that gets the user) and its options. A list of widgets is accepted as the short form of a summary without options. The definition writes `summary.widgets` per user, checked as those of a dashboard, and `summary.list: "collapsed"` with `listCollapsed()`: the resource opens on its summary, its list folded under it. A user who can't list the resource gets no summary.
- **It follows the list.** The widgets on the resource of the summary get the list's filters and search from the app; `followsList(false)` keeps a widget on the whole resource. `followsList()` out of a summary, or on a widget of another resource, throws a `LogicException`.
- **Data of its own.** `GET {api}/dashboard/widgets/{widget}?resource={resource}` with the list's `filter[…]` and `q`: the `WidgetRequest` has the `ResourceQuery` of the list (without its filters and search for a widget with `followsList(false)`). A widget that isn't in the summary of that resource for the user is a `404`, a resource the user can't list a `403`, and `page` and `resource` together, or an empty `resource`, a `422`.

### Period

- `Page::dashboard()->period($options, default:)` and `Summary::period($options, default:, filter:)` declare one period, among `7d`, `30d`, `90d`, `month` and `year`, `default` or the first option when the overview opens (`Panneau\Dashboard\Period`, which refuses other options, an option twice, or a default that isn't one, with an `InvalidArgumentException`). `Page::dashboard('home')->period()` is the period of the home page, also with the widgets of `Panneau::dashboard()`. The browser computes its days: the last 7, 30 or 90 days, today included; the month so far; the last 12 months from the first day of the month 11 months ago.
- **A summary's period** is the list's own `date-range` filter: `filter`, or the first one of the list, which must exist (a `LogicException` otherwise).
- **Widgets on a resource** follow it with `period('created_at')`, the id of a `date-range` filter of their list, which the app sets to the days of the period; in a summary, those that follow the list follow it too. The backend needs nothing more: the list and the aggregates read the filter.
- **Widgets with data of their own** get `period[option]`, `period[from]` and `period[to]`, read as `readWidgetDataQuery()` reads them: an option that isn't one of the five, days that are missing or aren't days, or `from` after `to`, are a `422` with `errors.period`. Their `WidgetRequest` has it as `$request->period` when their overview has a period, unless they have `period(false)`.
- `period()` on a widget of an overview without a period, or a filter name on a widget without a resource, or that isn't a `date-range` filter of its list, throws a `LogicException`.
- The tests check definitions with dashboard pages, aggregates, summaries and periods against `definition.schema.json` and a port of the overview checks of `lintDefinition()`, and the endpoints against `openapi.json`; the conformance app has a dashboard page with a period, and a resource of runs with aggregates and a summary with a period.

### Combined widgets

A combined widget answers several questions about one subject in one card ([panneau-js decision 0089](https://github.com/folkloreinc/panneau-js/blob/v5.x/docs/decisions/0089-combined-widgets.md)): a `metric` (a number, its change from the previous period, its trend and its parts), a `series` of several lines, and a `table` with a row per subject. On resources, the app reads their aggregates several times, with no code; with `using()`, their data is the project's.

```php
use Panneau\Dashboard\Row;
use Panneau\Dashboard\Source;
use Panneau\Dashboard\Widget;

Page::dashboard('activity')->label(__('Activity'))->period(['7d', '30d', 'month'], default: '30d')->widgets([
    // The cost of the AI: its total over the period, its change, a point per day, and its largest services
    Widget::metric('ai-cost')->label(__('AI cost'))
        ->resource(AiCallsResource::class)->sum('cost')->points('day', 'called_at')->by('service')
        ->period('called_at')->goodWhen('down')->currency('USD'),
    // Emails and text messages per day, one line each, with their failures
    Widget::series('messages')->label(__('Messages sent'))->width(8)
        ->per('day', 'sent_at')->period('sent_at')
        ->sources([
            Source::make(EmailsResource::class, __('Emails'))->alert(['filter[status]' => 'failed'], __('failed')),
            Source::make(TextMessagesResource::class, __('Text messages'))->alert(['filter[status]' => 'failed'], __('failed')),
        ]),
    // A row per log: its count, its change, its failures, and its trend
    Widget::table('logs')->label(__('Logs'))->width(12)->points('day', 'sent_at')->period('sent_at')->goodWhen('down')->rows([
        Row::make(EmailsResource::class, __('Emails'))->alert(['filter[status]' => 'failed'], __('failed')),
        Row::make(TextMessagesResource::class, __('Text messages'))->alert(['filter[status]' => 'failed'], __('failed')),
        Row::make(JobsResource::class, __('Jobs'))->points('day', 'ran_at')->period('ran_at')->alert(['filter[status]' => 'failed'], __('failed')),
    ]),
    // Data of its own: a number with its change, computed over the previous range
    Widget::metric('storage')->label(__('Storage'))->unit('megabyte')->hideEmpty()->using(StorageWidget::class),
]);
```

- **`Widget::metric()`** on a resource reads its aggregates: `count()` or `sum()`, `points($period, $date)` for its trend (a date of `dates`), `by($field)` for its parts (a field of `groupBy`), and `target()`, as a `stat`. With `period()`, the app also reads the value over the previous range, for its change.
- **`Widget::series()`** has two ways to draw several lines, exclusive: `split($field)` with `resource()` and `per()`, a line per value of a field of `groupBy` that the list also filters by (the 5 largest, and the rest as "Other"); or `sources([...])` without `resource()`, a line per `Source`, at most 5, possibly on different resources. `stacked()` stacks them.
- **`Widget::table()`** with `rows([...])`: a `Row` per subject, at most 8, the count or the sum of a resource over the period, with its change, its alert, and its trend (`points()` of the row, or of the table).
- **`maxRows()`** sets the most rows of a `table`, on resources (`rows()`) or in its data (`using()`) ([panneau-js decision 0128](https://github.com/folkloreinc/panneau-js/blob/v5.x/docs/decisions/0128-the-row-limit-of-a-table.md)): `Widget::TABLE_MAX_ROWS` (8) without it, a positive number to raise or lower it, `null` for no limit. With `null`, nothing keeps the table short: its author alone answers for its size, and a table on resources reads its aggregates for each row. The rows of `rows()` are counted when the definition is built, so `rows()` and `maxRows()` go in any order; the data of its own is checked against it as against the shape of its type (a `500` past it). 0 and negative numbers throw an `InvalidArgumentException`. The definition has `"maxRows"` in the settings of the table, left out at 8. **Raise it only once the app is on `@panneau/*` 5.0.0-alpha.71 or later:** an earlier one refuses a whole definition with a table of more than 8 `rows`, and the admin doesn't load; it draws the error of a table whose data has more than 8 rows. `maxRows()` at 8 or below is safe with any version.
- **Text and no data** ([panneau-js decision 0119](https://github.com/folkloreinc/panneau-js/blob/v5.x/docs/decisions/0119-text-and-no-data-in-widgets.md)). With `@panneau/*` 5.0.0-alpha.57 or later; earlier versions show the descriptions on one line, and refuse the data of a text column or of a `metric` without a value as data in the wrong shape. `Widget::list()->wrap()` shows the whole description of each item, wrapped, instead of one line cut with an ellipsis; an item whose `url` is on another site opens in a new tab. In the data of a `table` of its own, a column `['key' => 'contract', 'label' => __('Contract'), 'type' => 'text']` holds strings (or `null`, drawn "—"), written as they are and aligned to the start; it counts in the 6 columns. In the data of a `metric`, `'value' => null` says there is no data: the app draws "—" with the help, without change, trend, target or parts, and `hideEmpty()` hides it. Send `null` rather than 0 when nothing was measured: 0 is a real zero. A `stat` keeps a number.
- **`Source` and `Row`** take the resource (a class or an id) and a label, then `query()`, `count()` or `sum()`, `period()` (the `period()` of the widget by default; `false` to ignore the period), and `alert($query, $label, $tone)`: the items of the source with the filters of `$query` on top, counted over the same period and shown as "4 failed" when there are some, in `$tone` (`danger` by default). A `Source` has `per()` (the `per()` of the series by default), `help()` and `tone()`; a `Row` has `points()`.
- **How numbers are written**, on every built-in type: `format([...])` takes options of `Intl.NumberFormat`, checked as the protocol checks them (`style`, `currency`, an ISO 4217 code, `currencyDisplay`, `unit`, a unit of ECMA-402 or two joined by `-per-`, `unitDisplay`, `minimumFractionDigits` and `maximumFractionDigits` from 0 to 20, `notation` and `signDisplay`), merged over the options set before; `currency('USD')`, `unit('megabyte')` and `percent()` set the style. A value is never converted: a size in megabytes is written in megabytes. Without a format, a sum of `money` on a resource is written in its currency, as before.
- **`goodWhen('up')`** (or `'down'`), on a `metric` or a `table`: a change that way is good news (`success`), the other way `danger`; neutral without it. **`hideEmpty()`** hides a built-in widget whose data has nothing to show (a `stat` at 0, a `metric` at 0 that was 0 or without a value, a `series` all at 0, a `list` or a `table` without items or rows), as a `403` does.
- **Checked when the definition is built,** as `lintDefinition()` checks them, with a `LogicException`: the resource of each source is registered and declares aggregates; its sum is in their `sum`, its periods in their `dates` (required for a line of a series), `by()` and `split()` in their `groupBy`, and `split()` is a filter of the list; its period is a `date-range` filter of its list, in an overview with a period; the filters of its query and of its alert are filters of its list; the lines of a series, and the trends of a table, share one period. A combined widget that reads a field the user can't see is left out for them.
- **The previous range.** A `metric` with data of its own gets the period in its `WidgetRequest`, and gives its `previous` over `$request->period->previous()`, the days it is compared with, as `getPreviousRange()` computes them: for `7d`, `30d` and `90d`, the same number of days just before; for `month`, the same days of the month before, to its last day when it is shorter (March 31 is compared with February 28); for `year`, the same days a year before.

  ```php
  final class StorageWidget implements WidgetData
  {
      public function __construct(private WidgetRequest $request, private Storage $storage) {}

      public function data(?Authenticatable $user): array
      {
          $period = $this->request->period;

          return [
              'value' => $this->storage->megabytes($period?->end()),
              'previous' => $period !== null ? $this->storage->megabytes($period->previous()->end()) : null,
          ];
      }
  }
  ```

## Public API

What 5.x keeps stable, as decided for [#345](https://github.com/folkloreinc/laravel-panneau/issues/345) and [decisions/0035](decisions/0035-capped-upgrade-and-small-public-api.md). **The public API is as small as possible:** what a site writes or configures, and what the protocol requires. A member is public only when these docs or a stub tell a site or a plugin to use it, or when a known consumer needs it outside its tests. Everything else is marked `@internal`, or is `private` or `final`, until a real project needs it: a member becomes public when a project asks, not in advance. Promoting a member later is additive; the reverse needs a major release. The member-by-member list, with the reasons, is in [`public-api-proposal.md`](public-api-proposal.md).

### Field types

A field type of a plugin or a site extends `Field`, or a built-in type:

- **Its definition:** override `typeDefinition()`, the only way to add to a definition. Its properties replace the common ones of the same name, except `settings`, which go under those set with `settings()`. `toDefinition()` is `final`.
- **Its configuration:** read it through the getters, and set it through the setters, in the constructor if needed. Protected properties are `@internal`, except `Field::$name`. A `Slug` that is unique by default turns that off with `notUnique()`.
- **Its value:** override `readValue(object $item)` to read the raw value elsewhere in the item. `resolve()` serializes it, and the checks of stored references read it. The closure of `resolveUsing()` is `@internal`.
- **A list:** a type whose value is a list (blocks, several values) overrides `holdsList()`, so that its `null` is stored as `[]` (#387).
- **The hooks of its rules:** `valueRules()` (rules of one value), `rule()`, `hasRule()` and `removeRule()` (portable rules), and `toLaravelRule()` (its own portable rules).
- **The hooks of compound fields:** a subclass of `Group` or `Repeater` calls `fields()` in its constructor and reads `getFields()`. `$fields` is `@internal`.
- **Tests:** the constructors of `ValidationContext` and `SaveContext`, and `Form::validate()`, are `@internal`. `Panneau\Testing\SubmitsFields::submit($fields, $input, $mode, $item, $locales, $partial)` validates and prepares values as an operation does.

- **A field that holds fields** implements `Panneau\Contracts\Fields\NestsFields` ([Fields that hold fields](#fields-that-hold-fields)), and one whose values reference items `Panneau\Contracts\Fields\ReferencesItems`. Neither needs to extend a built-in type.
- **The hooks for one value:** `serializeValue()`, `valueRules()` and `collectNestedRules()`, `extractValue()`, `prepareValue()` and `prepareAbsent()`. Each gets one value: one locale of a localized field, and, for a field that holds fields, the value rebuilt from them. `serialize()`, `collectRules()`, `extract()` and `prepare()` are `final`: they run the traversal.
- **Internal:** the traversal and its visitors (`Panneau\Fields\Traversal\Traversal`, `Visitor`, `FieldNode`, `PathStep`), `Form::rules()`, `extract()` and `prepare()`, and `ValidationContext::nested()`. A field never calls them for the fields it holds. `FieldSet` and `FieldLevel`, which the contract returns, are public.

### Other classes

- **`ItemSerializer`** is `@internal` and `final`: operations serialize items through it. A service that gives the reference to a related item will be added when a site needs one.
- **`EloquentRepository`:** a site extends it and returns the subclass from `repository()`, or gets it with `EloquentRepository::for()`. Its public methods are those of its contracts, with `slugQuery()`. A subclass overrides `fill()`, `searchedColumn()`, `scoutSearch()`, `searchesWithScout()`, `maxAggregatedInMemory()`, `aggregateColumn()`, `aggregatedColumns()` and `truncatedDate()`. Its other protected methods, and `model()`, are `@internal`.
- **`MediathequeRepository`:** a subclass overrides `ingest()` and `replace()`. The rest is as in `EloquentRepository`.
- **`ResourceRegistry`:** `all()`, `find()`, `resolve()`, `repository()` and `mediaLibraries()`. Its other methods are `@internal`; resources are registered with `Panneau::resources()`.
- **`Filter`:** the builders, `make()`, `label()`, `default()`, `primary()`, `column()` and `withoutControl()`, with those of each built-in filter. Its properties, `id()`, `type()`, `normalize()`, `toDefinition()` and `typeDefinition()` are `@internal`: a filter type of a site isn't supported yet.
- **`ResourcePolicy`:** a policy sets `$resource`, and overrides its abilities or falls back on `permits()`. `$roles` and `$resources` are `@internal`.
- **The page of an item:** `Resource::show()` and the builders of `ResourceShow` (`widgets()`, `period()`, `fields()`), the contract `FindsItemHeaders`, `EloquentRepository::findWithout()`, `SourceUnavailableException`, and `WidgetRequest::$item` and `$itemId`. The getters of `ResourceShow`, `ShowItemHeader`, `ItemWidgetController` and `ResourceRoutes` are `@internal`.
- **The actions of the users:** `Panneau\Auth\Actions\InviteUser`, `ResendInvitation` and `SendPasswordResetLink`, listed by class in `actions()`. They are `final`: their ids, parameters and gates are the API. `RoleManager::forget()`, which the resource of users of `panneau:install --users` calls, is public; the rest of `RoleManager`, and `Invitations`, `PasswordResetLinks` and `AdminUsers`, stay `@internal`.
- **Flows:** `Flow`, `FlowStep`, `ResourceStep`, `FlowRun`, `FlowResult` and `FlowValues`, with `FlowAction`, `MenuItem::flow()`, `Widget::flow()` and `Resource::createFlows()`. The methods of `FlowRun` and `ResourceStep` marked `@internal`, `FlowRuns`, `FlowRegistry`, `FlowAbilities` and `StoredFlowRun` are `@internal`.
- **Helpers** are `@internal`: `Media::idOf()`, `Select::normalizeOptions()`, `Slug::copyValue()` and `Field::regex()`.

## laravel-folklore

- **Entities and repositories stay.** They remain the way Folklore projects access data. Only their contracts stop extending Panneau's: `Entity` keeps its own `id()`, and `Entities` no longer extends `Panneau\Contracts\Repository`.
- **Plugin**, built in `laravel-folklore` 2, in PHP only ([its decision 0018](https://github.com/folkloreinc/laravel-folklore/blob/v2.x/docs/decisions/0018-panneau-plugin-php-only.md)), in `laravel-folklore` since 2.0.0-alpha.6, behind the `site.modules.panneau` module. It registers:
  - the `ResourceRepository` adapter for `Folklore\Contracts\Repositories\QueriesEntities`, on its typed query ([Adapters](#repositories)), which implements `ChecksSlugs` for unique slugs;
  - the `Page`, `Pages`, `Blocks` and `PageSlug` fields, PHP classes that configure the built-in types: `Page` and `Pages` are relations to the pages resource, `Blocks` a repeater whose types come from the block type registry, and `PageSlug` a `Slug` with `unique()`, whose `url()` the pages module gives (the page's URL, which follows its parent), and `disabledWhen()` for the home page ([panneau-js decision 0032](https://github.com/folkloreinc/panneau-js/blob/v5.x/docs/decisions/0032-field-checks-and-slugs.md));
  - what its Entities need to reference media of a library;
  - the policies' base class for Entity contracts, if useful.

  No JS: projects stop copying the `PageSlug` components.

## Supported versions

5.x requires PHP 8.3+ and Laravel 12+ (see [decisions/0006](decisions/0006-supported-versions.md)). The CI tests every supported PHP × Laravel combination.

`folklore/laravel-mediatheque` is suggested, not required. 1.x stays allowed, since a project can use it without `MediathequeResource`. Of the 2.0 alphas, `composer.json` declares a `conflict` with those before 2.0.0-alpha.8 (`>=2.0.0-alpha.1 <2.0.0-alpha.8`): `MediathequeResource` replaces a media's file with `Mediatheque::replaceOriginal()` (2.0.0-alpha.5) and gives the media's `transform` (2.0.0-alpha.8), so an earlier alpha would fail at runtime.
