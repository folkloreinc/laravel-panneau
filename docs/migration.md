# Migration (Laravel)

The migration strategy, order and v1 → 5 mapping are in [`panneau-js/docs/migration.md`](https://github.com/folkloreinc/panneau-js/blob/v5.x/docs/migration.md). This page adds the Laravel steps, for a project on 1.3 or 1.4. The tools never run the project's code: they read its files, since its 1.x classes extend classes that 5.x no longer has. See [decisions/0013](decisions/0013-upgrade-from-1x.md).

## 1. Before

- **Commit everything.** The upgrade keeps a backup of what it replaces, but the diff is the best review.
- **Upgrade the project's versions first.** It needs PHP 8.3+ and Laravel 12+ (see [decisions/0006](decisions/0006-supported-versions.md)), and Node 20.19+ or 22.12+ for Vite 8.
- **Leave the rest of the 1.x code where it is until the audit.** While `panneau:install --upgrade` (or `--check`) runs, and in the `package:discover` of `composer require` as long as `config/panneau.php` is a 1.x config, the package declares the 1.x contracts (`Panneau\Contracts\ResourceItem`, `Repository`…) as empty interfaces, and the 1.x methods of the facade (`Panneau::router()`, `Panneau::serving()`) do nothing: a class resolved at boot that implements a 1.x contract, or a `routes/panneau.php` that `bootstrap/app.php` loads itself, no longer stops `artisan`. The site, the queue workers and the other commands still can't load them: `--check` lists them under "Uses of 1.x contracts" and "Routes".
- **Take the 1.x service provider out of the providers** (`config/app.php` or `bootstrap/providers.php`): comment its line, and keep the file. It calls 1.x classes at boot (`LocalizedField::setLocalesResolver()`, `Upload::setEndpoint()`), so the app, and `artisan`, can't start with it once 5.x is installed. `--upgrade` puts the 5.x provider on that line.

## 2. Require the new versions

```bash
composer require folklore/laravel-panneau:^5.0@alpha folklore/laravel-folklore:^2.0@alpha
```

Require them in the same command: `composer require` runs `package:discover`, which boots the app, and the app can't boot with `laravel-panneau` 5 and `laravel-folklore` 1.1 together. `laravel-folklore` 2's Panneau adapter maps resources to their repositories; projects without it leave it out.

## 3. Audit the project: `--check`

```bash
php artisan panneau:install --upgrade --check
```

It writes nothing, and works at every step of the migration. It lists what the project has and what each part becomes in 5.x, with its file and line, or `manual` when it is moved by hand:

| Section | What it reads |
|---|---|
| Packages | `folklore/laravel-panneau` and `laravel-folklore` in `composer.json`; the `@panneau/*` 4 packages in `package.json`, which `@panneau/app` 5 replaces, and the files of `resources/js` or `resources/assets/js` that import them: the site's bundle stops building once `@panneau/app` is 5, until the JS codemods move them. Once `package.json` has only `@panneau/*` 5, only the files that still import 4.x modules (`@panneau/core/contexts`, `@panneau/element-*`…) are listed. The project's JS directory, when it is `resources/assets/js` |
| Config | Each key of `config/panneau.php`: `name`, `intl.locales` → `locales`, `routes.prefix` → `path`, `routes.middleware` → `middleware`; keys 5.x drops (`intl.translations`, `routes.map`, `only_declared_fields`…); keys that aren't 1.x keys, kept |
| Resources | Those of the config, and other subclasses of `Panneau\Support\Resource`: their static properties (`$repository` → `repository()`, `$jsonResource` → `toItem()`, which resolves it (`jsonResource()` is not built yet), `$types`, `$settings`…), their methods, and their `index()`: columns, sorts, filters and actions → `list()` and `actions()`. The 1.x id is camel case (`jobListings`), the 5.x id kebab case (`job-listings`): keep the 1.x one with `id()` if URLs or fields name it. On a resource that already extends a 5.x resource (by hand or by the Rector rules), only what is left of 1.x is listed: its static properties, and the 1.x methods that 5.x never calls (`index()`, `makeRepository()`…) |
| Resource types | Subclasses of `Panneau\Support\ResourceType`, with the resources that list them: block types become `BlockType`s of a `Repeater`; other types become subclasses of `Panneau\Resources\ResourceType`, which the Rector rules convert. A concrete base of other types (shared fields, a placements resolver) is listed as a 1.x base class |
| Field classes | The project's fields, grouped by the 1.x class they extend, with the component they send to the JS: `Items` → `Repeater`, `Fields` → `Group`, `ResourceItem(s)` → `Relation`, `*Localized` → `->localized()`, built-in fields, the fields of `laravel-folklore` 1.1. A group whose fields are a URL and a label (and a new tab toggle) → `Link`, one whose fields are a street, a city and a postal code → `Address`, and a subclass of `Url` that accepts `mailto:` or turns off its `url` rule → `Link` with the `email` type: `manual`, since their values change shape (see [Links and addresses](#6-move-the-rest-by-hand)). A direct subclass of `Field`, or a component that only the project's JS knows, is `manual`: a built-in type, or a field type with a JS plugin |
| Fields used | How many times each 1.x field class is used, and what it becomes. Classes that 5.x has under the same name (`Text`, `Select`, `Image`…) are left out, but their chains that still call 1.x methods (`Text::make('x')->withTransLabel('…')`) are listed, as `manual`, in every PSR-4 file: before the Rector rules, those of `app/Panneau` too; after, those the rules didn't reach. The 5.x getter `isRequired()`, given a `FormMode` or in a chain that already calls 5.x methods, isn't listed. So are the `Tel` fields whose column `panneau.phones.columns` doesn't name |
| Resource controllers | Subclasses of `ResourceController`, the resources that use them, and their methods: `getIndexQueryFromRequest()` → `scope()` or list filters, `getStoreDataFromRequest()` → `creating()`, other public methods → actions or plugin pages |
| Routes | `routes/panneau.php`: `Panneau::router()->resources()` → `Panneau::routes()`, the generated routes (home, upload, account) the package provides, custom routes (`manual`), the guard of the `auth` middleware, `can:view` → the `viewPanneau` gate, other middleware, and Panneau's own login (`Panneau::router()->auth()`). A line that loads `routes/panneau.php` outside the project's Panneau provider (`bootstrap/app.php`, a route provider, another routes file) is `manual`: the 5.x provider loads the routes, and a domain the line mounts them on (`Route::domain()`, `'domain' =>`) goes to `panneau.domain` |
| Route names | `route('panneau.…')`, `to_route()`, `redirect()->route()` and `URL::route()` calls in PHP and Blade: 5.x routes are `panneau.app` and `panneau.api.*`. Names that the project's routes files declare (`->name()`, `Route::name('panneau.ai.')`, `'as' =>`) are left out, except those of a 1.x `routes/panneau.php`, which `--upgrade` replaces |
| Service providers | The 1.x provider and where it is registered; static resolvers (`LocalizedField::setLocalesResolver()`, `Upload::setEndpoint()`, `PageSlug::setRoutesResolver()`), `Panneau::serving()`. A `setLocalesResolver()` overrides `intl.locales`: it is `manual`, with what its closure returns when it returns one expression, and `intl.locales` is marked as overridden, the `Panneau::class` policy, composers of `panneau::app` |
| Files to delete | What the package now provides: `HomeController`, `AccountController`, `UploadController` and their requests, `PanneauPolicy`, the overridden views and translations of `vendor/panneau`. `AppComposer`, `PanneauComposer` and definition classes are `manual`: what they add to the page (props, menus, a home component) moves by hand |
| Request macros | `isPanneau()`, `isPanneauIndex()`, `isInPanneau()`…, `resourceRoute()` on the URL generator (`url()`, `URL::`, `app('url')`, a `$url` variable), `resource()` without arguments on the framework's request or route (a parameter typed `Request`, a form request or `Route`, `request()`, `Request::`, `app('request')`, `->route()` of a request, `Route::current()`; not another package's request class), and `panneau_route()`, usually in API resources, auth controllers and middleware, read in the PSR-4 directories, `bootstrap/app.php` (`withExceptions()`, `withMiddleware()`) and `routes/*.php`. They are `manual`: 5.x has no such macros, so each call throws until it becomes `$request->routeIs('panneau.*')` |
| 1.x contracts | Every reference to a contract of 1.x that 5.x doesn't have (`Panneau\Contracts\ResourceItem`, `Repository`, `Resource`, `Field`…) in the project's PSR-4 directories, not only in `app/Panneau`: each `extends` or `implements`, and the other uses (types, `instanceof`) once by file and contract, under the class of the file that extends or implements one, if any: a helper is one finding. Files that the resource types, controllers and files to delete list are left out. They are `manual`, and they break the site too: a class that implements one can't be loaded once 5.x is installed. See [step 6](#6-move-the-rest-by-hand) |
| Build and deployment | The site's bundler, the `build` script, `Envoy.blade.php` (the built files it copies need `public/build/`), Node versions in `.github/workflows` (not the `branches:` and `tags:` of their triggers), `.nvmrc` and `engines`, composer scripts, workflow and Envoy lines that name Panneau, `.gitignore` |

## 4. Upgrade: `--upgrade`

```bash
php artisan panneau:install --upgrade
```

It writes:

- **`config/panneau.php`**, the 5.x config with the 1.x values that have a 5.x key, written as the code they were (`env()` calls stay calls). Keys that aren't 1.x keys are kept at the end. The project's own middleware of the 1.x routes and config is kept; the session, auth and gate middleware (`web`, `auth`, `can:view`) is replaced by `['web', 'panneau.auth']`. Auth is `external`, on the guard of the 1.x `auth:{guard}` middleware.
- **`app/Providers/PanneauServiceProvider.php`**, which registers the resources of the 1.x config with `Panneau::resources()`, defines the `viewPanneau` gate (closed: nobody gets in until the project opens it) and loads the routes. It replaces the 1.x provider's line in `config/app.php` or `bootstrap/providers.php` (by its full name, or its short name when the file imports it), commented or not, or is added to `bootstrap/providers.php`. Once the config is 5.x, the provider isn't written again.
- **`routes/panneau.php`**: `Panneau::routes()`.
- **The page.** A 1.x override of `resources/views/vendor/panneau/app.blade.php` would shadow the package's page: it is moved to `app.blade.php.1x.bak`. Move what it added (fonts, scripts) by hand, in a view of the project named in `panneau.app.view`.
- **The JS entry** (`panneau.tsx`) and Vite. The entry goes in the project's JS directory, `resources/js` or `resources/assets/js`: the one that already has the 5.x entry (a `panneau.tsx`, named exactly so, that calls `createPanneauApp`), else the one with the most files that import `@panneau/*`, else the one that `package.json` or `tsconfig.json` names, else the only one there is, else `resources/js`. The Vite config and `app.entry` in `config/panneau.php` get the same path. A project that builds its site with another bundler (`@folklore/cli`, webpack, Mix) keeps it: `vite.config.mjs` builds the admin only, into `public/build`, and `package.json` gets `vite`, `laravel-vite-plugin`, the `build:panneau` and `dev:panneau` scripts, and `npm run build:panneau` at the end of `build`. A project on Vite gets the entry in its config. `@panneau/app` 4 becomes 5; the other `@panneau/*` 4 packages stay until the JS codemods move their imports. `--no-js` skips this part.

**It never loses a file.** A file it changes (the config, the routes, the provider at the same path, the view, the provider list, `package.json`, the Vite config) is kept next to it as `{file}.1x.bak`. A file it doesn't recognize as 1.x is kept, unless `--force`. When `{file}.1x.bak` is already there with other contents, it keeps the file, or with `--force` backs it up again as `{file}.1x.bak.2`: a backup is never overwritten. Running it again changes nothing.

It then lists what is left to move by hand (the `manual` findings of `--check`), and the 1.x files the package replaces: the base `Controller` of the generated controllers is one of them only when no other controller of the project extends it. It asks before deleting them, without a backup; without a terminal (`--no-interaction`), it keeps them.

## 5. Run the Rector rules

```bash
composer require --dev rector/rector
vendor/bin/rector process app/Panneau --config vendor/folklore/laravel-panneau/rector.php
vendor/bin/pint app/Panneau
```

Run them on the directories that hold the resources and fields (`app/Panneau` usually), and review the diff: they import the class names they write and remove unused imports in every file they process, so other directories would change too. Like the audit, they read the project's parents from its files: run them from the project's root. They change nothing on a second run. Each run gets a cache of its own, so a run after a fix by hand, or with a newer release of the rules, processes every file again (with 5.0.0-alpha.7 and earlier, add `--clear-cache`).

| Rule | 1.x | 5.x |
|---|---|---|
| `ResourcePropertiesRector` | `extends Panneau\Support\Resource` | `extends Panneau\Resources\Resource` |
| | No `id()` | `id()` returning the 1.x id (`pageCategories` for `PageCategories`), which its URLs, permissions and the fields that name it use, when the 5.x one differs (`page-categories`) |
| | `$repository` | `repository()` |
| | `$jsonResource` | `toItem()`, which resolves the `JsonResource`, with a TODO: it shaped items for the 1.x admin, and 5.x reads each field's value without it. With a `toItem()` of its own, lists read every value, and a nested `JsonResource` (a relation, a media) can't be serialized: keep it for computed values only, returning the stored values |
| | `$types` | `types()`; a TODO when it lists block types, or types that aren't classes |
| | `$settings` | Defaults removed; `canCreate` false and `hideInNavbar` true become TODOs; other keys go to `settings()` |
| | `$controller`, `$index`, `$attributes`, `$components`, `$forms` | TODOs |
| | A property that `makeRepository()`, `makeJsonResource()` or `makeJsonCollection()` overrides, or that the class reads (`static::$repository`) | Kept next to the 5.x method, with a TODO on both and on the override: 5.x never calls the override |
| | `$jsonCollection`, `$onlyDeclaredFields` | Removed: lists serialize each item with `toItem()`, and only declared fields are saved |
| | `name()` | `pluralLabel()` |
| | `translationsNamespace()` | Removed, with a TODO that names its keys: their name, plural and singular go to `pluralLabel()` and `singularLabel()`. When another method of the resource calls it, it stays, with the TODO |
| `ResourceIndexRector` | `index()` returning an array | `list()` with the columns that are fields and the sortable ones, `itemActions()` with the `show`, `edit`, `duplicate` and `delete` buttons of the `actions` column, in their order, (`[]` with `withoutActionsColumn`; nothing for what the 5.x default shows, `show`, `edit` and `delete` with or without `duplicate`, nor without an `actions` column; a TODO when the buttons aren't a literal list, when the resource already has `itemActions()`, and one to opt in with `duplication()` with a duplicate button). `index()` stays, with a TODO listing what's left (filters, search, other actions and columns), or is removed when nothing is left |
| `FieldCallsRector` | `TextLocalized::make('title')`, and the other `*Localized` fields | `Text::make('title')->localized()` |
| | `Text` and `TextLocalized` with `isTextarea()` | `Textarea` |
| | `Html`, `Toggle`, `Telephone`, `Radios` | `RichText`, `Boolean`, `Tel`, `Select`. `Tel` values are in E.164 (`+15145550199`): list the columns of the numbers kept as typed in `panneau.phones.columns`, and run `php artisan panneau:convert-phones` (`--dry-run -v` first), or their forms refuse them: Rector leaves a TODO on each `Tel` it converts, and `--check` lists the `Tel` fields whose column `panneau.phones.columns` doesn't name. An extension kept in its own field: `extension()` on the `Tel` field, and `'table.phone' => ['extension' => 'its_column']` to merge it |
| | `Upload`, `Media`, `Image`, `ImageUpload`, `Video`, `Audio`, `Document` and their plurals | `Media` or `Image`, with `accept(['video/*'])`, `accept(['audio/*'])` or `multiple()`; documents get a TODO to name their library |
| | `Items`, `Fields`, `Item`, `ResourceItem`, `ResourceItems` | `Repeater`, `Group`, `Relation`, `Relation->multiple()` |
| | `Password` | `Password->hashed(false)`, with a TODO: 1.x never hashed, the repository did. A `Password` that already says `hashed()` or `hashed(false)`, or in a file of 5.x code, is left as is; one in a file without 1.x code (a trait) whose chain isn't 1.x gets a TODO asking for `hashed()` or `hashed(false)` |
| | `PageSlugLocalized` of `laravel-folklore` 1.1 | `PageSlug->localized()`, the default of `laravel-folklore` 2, said so that a later run doesn't take it for a 1.x `PageSlug` |
| | `PageSlug` of `laravel-folklore` 1.1, not localized | `PageSlug->localized(false)`: the `PageSlug` of `laravel-folklore` 2 is localized. Only in a file that still has 1.x code (a class of `Panneau\Support` other than the `Facade`, a 1.x field class, or a class that extends a 1.x resource or type), since the name is the same in 2.x. In a file that is neither 1.x nor 5.x code (a trait), a TODO asks for `localized(false)` or `localized()`, and `--check` lists it |
| | `Block` of `laravel-folklore` 1.1 | `Relation->resource('blocks')`, with a TODO: `laravel-folklore` 2 has no `Block`; a relation to the blocks resource (check its id; a `withResource()` is kept), or a block type of its `Blocks` field |
| | `make('name', 'Label')`, `new Text('name')` | `Text::make('name')->label('Label')` |
| | `withTransLabel()`, `withLabel()`, `withTransHelpText()`, `withHelpText()` | `label(__())`, `label()`, `help(__())`, `help()` |
| | `isRequired()`, `isDisabled()`, `withFields()`, `withDefaultValue()`, `withOptions()`, `withRules()`, `withSettings()`, `withResource()` | `required()`, `readOnly()`, `fields()`, `default()`, `options()`, `rules()`, `settings()`, `resource()`. `isRequired()` on a field of a group or a block gets a TODO: 1.x only validated the fields at the top of a resource, so existing items may have no value there. A closure given to `withRules()` gets a TODO: 1.x called it with the request, 5.x with a `Panneau\Forms\ValidationContext`, whose `item` is the item being updated (`->ignore($context->item?->id)`) |
| | `onlyForTypes()`, `exceptForTypes()` | Kept: 5.x fields have them, with the same type ids |
| | `onlyTypes()`, `exceptTypes()` | Removed, with a TODO: `onlyForTypes()`, `exceptForTypes()` |
| | `hideInForm()` | `notInForm()`: in lists and details, left out of forms. In a group or a block, with a TODO: `notInForm()` only applies to the fields at the top of a resource |
| | `isRequired(['fr'])`, with locales | `requiredLocales(['fr'])`: required in those locales only. Another argument, which 1.x ignored (`isRequired(true)`), is dropped: `required()`, with a TODO when it isn't a literal (`isRequired($locales)`) |
| | `withAttributes()`, `withComponents()`, `withSiblingFields()`, `withQuery()`, `withTypes()`, `withoutType()` | Removed, with a TODO |
| | `withButton()`, `withoutReset()`, `uploadOnly()`, `withEndpoint()`, `isNullable()`, `isEnabled()`, `isText()`, `showInForm()` | Removed: they only changed the 1.x UI, or were defaults |
| `ResourceTypesRector` | `extends Panneau\Support\ResourceType` (not a block type) | `extends Panneau\Resources\ResourceType` |
| | No `id()` | `id()` returning the 1.x id (`eventType` for `EventType`), which items store, when the 5.x one differs (`event`) |
| | `name()` | `label()` |
| | `$settings['canCreate']` false | `canCreate()` returning false; other settings become TODOs |
| | `$jsonResource` | `toItem()` of the type, which resolves the `JsonResource`, with the same TODO |
| | `$jsonCollection` | Removed: lists serialize each item like a single item |
| | `$repository`, a constructor or `$this->resource` | A TODO: the resource saves every type, and types don't get their resource |
| `ClassesToMoveByHandRector` | Block types (subclasses of `ResourceType` whose short name starts with the word `Block` or ends in `Block`, `BlockType` or `BlockResourceType`, or of `BlockWithBlocks`), subclasses of 1.x fields, and of `ResourceController` | A TODO on the class: they keep their 1.x parent until they're moved by hand |

The field rules apply to chains that make a 1.x field, or a field of the project that extends one; a method that the project's field class declares itself is kept. On a 1.x field class that becomes a 5.x class, a method the 5.x class doesn't have (`withFieldAttributes()`, `asItem()`, `isMultiple()`…) is removed with a TODO, since it would throw. Where a rule can't convert, it leaves a `// TODO(panneau-5): …` comment, and `--check` lists them under "Left by the Rector rules".

## 6. Move the rest by hand

`--check` lists it; run it again as you go.

- **The 1.x contracts, in the whole project.** Entity contracts and classes of the site that extend or implement `Panneau\Contracts\ResourceItem` (or another 1.x contract) can't be loaded once 5.x is installed: the public pages break too, not only the admin. The Rector rules don't see them, since they run on `app/Panneau`; `--check` lists them under "Uses of 1.x contracts". Fix them before the site is deployed with 5.x: remove `ResourceItem` where the contract also extends `Folklore\Contracts\Entities\Entity`, which declares `id()`, or replace it with `Entity`; 5.x items are any object. In Folklore projects, the Rector set of `laravel-folklore` 2 replaces these contracts in types and `instanceof` (see its upgrade guide).
- **Resources:** Folklore projects point each resource to its repository contract (`repository()`), and the `laravel-folklore` adapter does the rest; static `$repository` and `$jsonResource` become `repository()` and `toItem()`.
- **The buttons of the rows.** In 5.x, `show`, `edit`, `duplicate` and `delete` are built-in item actions ([panneau-js decision 0040](https://github.com/folkloreinc/panneau-js/blob/v5.x/docs/decisions/0040-row-links-and-open-mode.md)): every resource has them without declaring them, and the app shows each one by the abilities of each item (`view`, `update`, `duplicate`, `delete`), from the policy. `itemActions()` keeps a list to what it showed in 1.x: the Rector rules write it from the `actions` column of `index()`. A list without an `actions` column, or a resource without `index()`, shows the four by abilities. `duplicate` only appears on the resources that opt in with `duplication()`, which lists what a copy includes (its relations: tags, blocks, children): a 1.x resource that had a duplicate button, the duplicate route of `actionsProps`, or a duplicate method in its controller gets a TODO from the rules, or a `manual` finding of `--check`. A resource converted by an earlier release of the rules (before 5.0.0-alpha.8) has a `DeleteAction` in `actions()` that it no longer needs, and no `itemActions()`. The title of an item opens its form ([panneau-js decision 0082](https://github.com/folkloreinc/panneau-js/blob/v5.x/docs/decisions/0082-items-open-in-their-form.md)); for a resource whose items are read more than edited (orders, submissions), `open()` returning `'panel'` opens their details in a panel next to the list instead.

  ```php
  public function open(): string
  {
      return 'panel';
  }

  public function itemActions(): array
  {
      return ['edit', 'delete'];
  }
  ```

- **Resource types** ([Resource types](architecture.md#resource-types)). The Rector rules convert the 1.x types: check what 5.x does differently.
  - Items read their type from their `type` attribute (`typeOf()`). A model that implemented `HasResourceType::resourceType()` on another column: override `typeOf()`, and map `type` to that column in `creating()`.
  - A type's fields are named apart from the resource's, and none is named `type`: 1.x merged both lists, so a field declared in both now throws when the admin loads. Keep it in one place. `onlyForTypes()` and `exceptForTypes()` stay as they are, with the 1.x ids that the converted types keep; a class name works too. A field for some types keeps its place in the forms, as in 1.x.
  - A type that extends another (`Home extends Page`) stays a subclass: it inherits `canCreate()` and the rest as in 1.x, and `[...parent::fields(), …]` adds its fields to those of its parent.
  - The resource gets a `type` field and filter on its own: remove a 1.x `type` column of `index()`, or declare the field yourself, with `notInForm()`.
  - The `$jsonResource` of a type becomes its `toItem()`, which replaces the values of the resource, as in 1.x. To keep them, return `[...$values, ...]` instead.
  - Creating asks for the type first in the app (`/resources/{resource}/create/{type}`), and a type whose `canCreate()` is false, such as the home page, is only edited.
- **Custom controllers** become hooks and `Action` classes: exports and imports `ExportAction` and `ImportAction`, other operations on items custom actions.
- **Custom routes** of `routes/panneau.php` (kept in its backup) become actions or plugin pages.
- **The gate.** Port the `view()` of the 1.x `PanneauPolicy` to the `viewPanneau` gate of the new provider.
- **Passwords.** The 1.x `Password` field keeps its name: `Panneau\Fields\Password` is a 5.x field, write-only, and required to create the user only (`{ "rule": "required", "mode": "create" }`, which needs `@panneau/*` 5.0.0-alpha.10 or later: an older admin requires the password on update too, and blocks editing a user). 1.x never hashed the password, the repository did, so the Rector rules write `hashed(false)`: once neither the repository nor the model hashes, replace it with `hashed()`, and the field hashes once. The 1.x confirmation (`password_confirmation` and `confirmed`) is gone. Then a project's own password field and its JS plugin entry can go (see [Passwords](architecture.md#passwords)). `--check` lists the `Password` fields that say neither `hashed()` nor `hashed(false)`, outside `app/Panneau` too, where the Rector rules don't run.
- **Date ranges and amounts of money.** 1.x had neither: sites typed a period in two date fields, and a price in a `Number` field with a currency suffix, kept in dollars as floats or decimals. 5.x has `DateRange` and `Money` ([Date ranges and money](architecture.md#date-ranges-and-money)), and neither change is automatic. Two date fields named as a start and an end (`starts_at` and `ends_at`) become one `DateRange`, with the `AsDateRange` cast on the same two columns: no data to convert. A `Number` for an amount becomes a `Money` with the `AsMoney` cast, whose amounts are in minor units (cents): add an integer column by migration, list `table.column:target_column` (or `table.column:path.in.json`) in `panneau.money.columns` with the currency in `panneau.money.currency`, and run `php artisan panneau:convert-money` (`--dry-run -v` first). `--check` lists the pairs of date fields, and the `Number` fields with a currency in their strings.
- **Links and addresses.** 5.x has built-in `link` and `address` types, which replace the groups that projects built for them ([Links](architecture.md#links), [Addresses](architecture.md#addresses)). `--check` points to them, as `manual`, since their values change shape:
  - a group of a label, a URL and a new tab toggle becomes a `Link`, whose value is `{ "type": "url", "url", "label", "newTab" }`: convert the values (a migration that rewrites the JSON). A URL per locale makes a `Link->localized()`, whose label is then a string. A group that also picks a page becomes a link with the `page` type (`pages()`), whose page is `{ "id", "resource" }`;
  - a subclass of `Url` that accepts `mailto:` links, or checks nothing, becomes a `Link` with the `email` type (`types(['url', 'email'])`), whose values are `{ "type": "email", "url": "mailto:…" }`;
  - a group of a street, a city and a postal code becomes an `Address`, and so do the parts of addresses kept in separate columns: list them in `panneau.addresses.columns`, with `column:path.in.json` sources for the parts of a JSON group, and run `php artisan panneau:convert-addresses` (`--dry-run -v` first). It writes the address in a JSON column, turns the names of countries and of the provinces and states of Canada and the United States into codes, and normalizes postal codes.
- **The login page.** 1.x served its own (`Panneau::router()->auth()`, at `{prefix}/login`). 5.x's own login is the `panneau` auth mode, with an email and a password for now (no reset, two-factor or OAuth providers yet): the app shows its login page to guests. Or keep the site's login with the `external` mode and `auth.login_url`, and `auth.logout_url` for the "Log out" button.
- **Locales.** A `setLocalesResolver()` becomes `locales` in `config/panneau.php`. Its closure isn't run, so `--upgrade` leaves `locales` null, with a `// TODO(panneau-5)` naming the resolver and what it returns, rather than the `intl.locales` it overrode: set the locales the 1.x admin had.
- **Request macros and route names:** `$request->routeIs('panneau.*')`, and the 5.x route names.
- **Deployment:** deploy `public/build/` with the other built files (an Envoy task that copies `public/static/` copies `public/build/` too), and ignore `/public/build` and `/public/hot` in git.

## 7. Check

1. **Write a Policy for every item class** exposed as a resource: the Entity contract in Folklore projects, or the model. Nothing is reachable without one.
2. **Check the public ids.** The repository's `id()` decides them. Folklore repositories keep their current ids.
3. **Delete the backups** (`*.1x.bak`) once the project works.
4. **Run the project's tests,** and check every resource page in the browser.

## Extensions of the upgrade (for packages)

A package that had its own Panneau 1.x classes (fields, base classes of block types, static setters) converts them itself, through an extension of the upgrade ([#348](https://github.com/folkloreinc/laravel-panneau/issues/348)). `--check` and the Rector rules then treat its classes as they treat those of 1.x, and this package doesn't name them.

**Experimental in 5.0.** The shape of extensions may change in a 5.x minor release, until a package has used one for a real upgrade.

1. Extend `Panneau\Upgrade\Extension`. `name()` is required. The other methods return nothing by default:

    | Method | What it gives | Read by |
    |---|---|---|
    | `fields()` | The package's 1.x field classes, as `FieldConversion`s (below) | `--check` (field classes and their uses), `FieldCallsRector`, `ClassesToMoveByHandRector` |
    | `namespaces()` | The namespaces of its classes (`Acme\Widgets`): the rule doesn't treat them as the project's own classes, and `--check` reports their static setters | both |
    | `blockTypeBases()`, `blockTypeTarget()` | Its 1.x base classes of block types, and what a block type that extends one of them becomes (a block type that only its name tells apart keeps the default: a `BlockType` of the `Repeater` of the blocks) | `--check`, `ResourceTypesRector`, `ClassesToMoveByHandRector` |
    | `staticSetters()` | Its static setters that configure 1.x classes at boot (`Class::method`), and what replaces each | `--check` |
    | `requires()` | Packages the project must require, with their constraint (`'acme/laravel-widgets' => '^2.0'`): `--check` lists one that `composer.json` requires at another major version | `--check` |

    A `FieldConversion` names its arguments:

    ```php
    new FieldConversion(
        class: 'Acme\Widgets\Fields\Gallery',          // the 1.x class
        component: 'gallery',                          // its 1.x component
        target: 'the Images field of acme/laravel-widgets 2', // what --check says; "manual: …" to move by hand
        convertTo: 'Acme\Widgets\Fields\Images',       // the 5.x class Rector writes; null keeps the name
        calls: ['multiple' => [], 'accept' => [['image/*']], 'localized' => [false]],
        todo: 'a gallery: check its slides',           // a TODO after the name of the field
        keeps: ['withSettings'],                       // 5.x methods named like a 1.x builder method
    );
    ```

    - **`calls`** are the calls Rector adds, by method name, with their arguments: `'multiple' => []` writes `->multiple()`, `'localized' => [false]` writes `->localized(false)`, `'accept' => [['image/*']]` writes `->accept(['image/*'])`. Arguments are literals only: `null`, booleans, numbers, strings, and arrays of them. A call the chain already has is not added again.
    - **A class that keeps its name** (no `convertTo`, or the same class) gets its `calls` and its `todo` in 1.x code only: a file that names a class of `Panneau\Support`, or a 1.x field class that 5.x renames, or that has a class extending a 1.x resource, a 1.x type or a base of block types of an extension through the project's classes; or a chain that is 1.x on its own (`make()` with a label, `new`, a 1.x builder method). 5.x code that already uses the class is written for 5.x, so a second run, or a file written for 5.x, is left as it is.

2. Declare it in the package's `composer.json`:

    ```json
    "extra": { "panneau": { "upgrade": ["Acme\\Widgets\\Upgrade\\PanneauExtension"] } }
    ```

    Composer copies it to the project's `vendor/composer/installed.json`, where the upgrade reads it: the Rector rules run outside the app, so extensions don't go through the container. A project can declare its own in its `composer.json` too. Extensions are read in the order of the packages in `installed.json`, then the project's: when two of them give the same field class, the first one's conversion is used, and `--check` lists the class under Packages. The class is built with `new`, without arguments, and must load with the project's autoloader (not `autoload-dev` of the package).

3. **What is checked.** Each extension is read once and checked: a class that doesn't load or isn't an `Extension`, a constructor or a method that throws, a list of the wrong shape, a field class without a namespace or in `Panneau\` (the rules would take 5.x code that names it for 1.x), a call that isn't a method name, or an argument that isn't a literal. Such an extension is left out. `--check` lists it under Packages, with the reason, and goes on; the Rector rules stop with the same list, since the classes of its package would otherwise stay unconverted without a word.

Until `folklore/laravel-folklore` declares an extension that can be used, the upgrade converts the Panneau classes of laravel-folklore 1.1 itself (`Panneau\Upgrade\Legacy\LaravelFolklore`), as the `FieldCallsRector` rows above say. A block type that only its name tells apart (`TextBlock extends ResourceType`) becomes a block type of laravel-folklore 2 (`BlockTypes::register()`) in a project that requires `folklore/laravel-folklore`, and the default elsewhere; an extension of laravel-folklore can't say so yet, since `blockTypeTarget()` only applies to the block types that extend its `blockTypeBases()`.
