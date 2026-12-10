# Public API of the field classes and `ItemSerializer` before 5.0 (decided for #345)

> **Note (2026-12-10).** Implemented in 5.0.0-alpha.35 and 5.0.0-alpha.36, with [decision 0034](decisions/0034-one-traversal-of-nested-fields.md). The reference is now [Public API](architecture.md#public-api) in `docs/architecture.md`. This page records [#345](https://github.com/folkloreinc/laravel-panneau/issues/345) as decided on 2026-12-02: "nothing is marked yet" and "proposed" below are as of that date.

This is the public API of 5.0 for [#345](https://github.com/folkloreinc/laravel-panneau/issues/345), as the maintainer decided it on 2026-12-02 ([Decided](#decided)). Nothing is marked in the code yet. It lists every public and protected member of the classes that a site or a plugin extends or calls directly in the field tree, and what 5.0 freezes. The decisions go into `docs/architecture.md` and the code (`@internal`, `final`, `private`) with the traversal of [#341](https://github.com/folkloreinc/laravel-panneau/issues/341) (decision 0034, proposed in #371).

**The rule: the public API is as small as possible.** A member is public only when the docs or a stub tell a site or a plugin to use it, or when a known consumer needs it outside its tests. Everything else is `@internal`. Promoting a member later is additive; the reverse is a major release.

Read at `v5.x` 42c44b3a (2026-12-02). The issue was written at 8eacca9d; see [Claims of the issue, checked](#claims-of-the-issue-checked).

## Legend

| Status | Meaning |
|---|---|
| **API** | Public, frozen in 5.x: callable, and overridable unless the class or the method is `final`. |
| **API for subclasses** | Protected, frozen in 5.x: a subclass may override it or call it. |
| **@internal** | Not frozen: marked `@internal`, or made `private`/`final` where nothing outside the class needs it. Wording says which. |
| **(0034)** | The status that decision 0034 (one traversal of nested fields, #341) gives it. 5.0 waits for the traversal, so there's no interim marking. |
| **(N)** | Decision N of [Decided](#decided). |

The **#341** column says whether the traversal changes the member: **0034** (it does, see that decision), **check** (it might change its signature or callers), or blank.

**Used by today:**

- **LF**: laravel-folklore, branch `v2.x`. The local checkout is at 946c19bf, 45 commits behind; this list reads `origin/v2.x` at 22203825 (2026-12-01), through `git archive`, without switching branches. The Panneau code differs only slightly between the two.
- **FX**: this repository's tests: the fixture app `tests/fixture` (`TestApp`) and the classes declared in `tests/`.
- **SRC**: classes in `src/` that override or call the member, outside the class itself.
- **Docs**: `docs/architecture.md` or a decision documents it.

## How the set was chosen

- The five classes of #345: `Field`, `Repeater`, `Group`, `BlockType`, `ItemSerializer`.
- Every Panneau class that laravel-folklore extends in its field code: `Relation` (`Page`, `Pages`), `Select` (`Role`), `Slug` and `Text` (`PageSlug`), and `Repeater` (`Blocks`).
- The classes `Blocks` calls into while it reimplements the nested walk: `Media` (with the `AcceptsFiles` trait), and the hook parameter types `RuleSet`, `ValidationContext`, `SaveContext`, `Form`. If a protected hook is API for subclasses, the types it receives are API too.
- `ResourcePolicy`, because laravel-folklore's three policies extend it, and it's small.
- **Left out**, for a follow-up: `Resource`, `ResourceType`, `MediaResource`, `MediathequeResource`, `Action` and `Widget` already mark their internals with `@internal` (rule 4 is applied there). `EloquentRepository` (28 protected methods, none marked), `MediathequeRepository`, `ResourceRegistry` and `Filter` aren't marked, but they aren't part of the field tree that #341 changes. They're summarised in [Outside this list](#outside-this-list), with two places where laravel-folklore already uses `@internal` members.
- Field types that nothing outside `src/` extends (`Image`, `File`, `Link`, `Address`…) inherit the decisions on `Field`. Their own members aren't listed.

## `Panneau\Fields\Field` (abstract)

`src/Panneau/Fields/Field.php`, 1030 lines. Three members are already `@internal`: `seeAbility()`, `updateAbility()`, `storesReference()`.

### Properties

Decided (2): **protected properties are `@internal`**, with `Field::$name` and `ResourcePolicy::$resource` as the only exceptions. Subclasses read the configuration through the public getters and set it through the fluent setters, in their constructor if needed. The accessors this needs, `readValue()` (4) and `Slug::notUnique()` (5), land in the same pull request as the marking. laravel-folklore's `PageSlug`, `Page` and `Pages` then call setters instead of assigning properties.

| Member | Visibility | Proposed | Reason | Used by today | #341 |
|---|---|---|---|---|---|
| `$name` | protected | API for subclasses (read) | Promoted constructor parameter; every type reads it | LF `Blocks`, `PageSlug`, `Role`; SRC most types | |
| `$label`, `$help`, `$placeholder`, `$display` | protected | @internal | Set by setters, read by `toDefinition()`/`collectRules()` | — | |
| `$hasDefault`, `$default` | protected | @internal | Set by `default()` | — | |
| `$localized` | protected | @internal | `localized()` / `isLocalized()` | LF `PageSlug` writes and reads it; SRC many | check |
| `$readOnly`, `$createOnly`, `$updateOnly`, `$notInForm` | protected | @internal | Setters and `isEditable()` / `isNotInForm()` | — | |
| `$visibleWhen` | protected | @internal | `visibleWhen()` / `getVisibleWhen()` | — | |
| `$onlyForTypes`, `$exceptForTypes` | protected | @internal | Setters and getters exist | — | |
| `$seeAbility`, `$updateAbility` | protected | @internal | `canSee()` / `canUpdate()` | — | |
| `$portableRules` | protected | @internal | `rule()`, `hasRule()`, `removeRule()` | — | |
| `$serverRules` | protected | @internal | `rules()` | — | |
| `$settings` | protected | @internal | `settings()` | — | |
| `$resolveUsing` | protected | @internal, with a new protected accessor (4) | Subclasses add `readValue(object $item): mixed`, the raw value before `serialize()` (the closure of `resolveUsing()`, or `data_get()`), which `resolve()` and `storesReference()` use too | LF `Blocks` (`valueOfItem`, `idsOfItem`), `PageSlug::resolve()` | |

### Methods

| Member | Visibility | Proposed | Reason | Used by today | #341 |
|---|---|---|---|---|---|
| `__construct(string $name)` | public | API | `make()` calls `new static($name)` (`@phpstan-consistent-constructor`): the signature is a contract | LF `Page`, `Pages`, `PageSlug`, `Role`; SRC `Image`, `Credits`, `Sessions` | |
| `make(string $name)` | public static | API | Documented entry point | SRC `Roles`, `Grants` override it | |
| `type()` | public abstract | API | The protocol type | every type; FX anonymous subclasses | |
| `name()` | public | API | Getter | everywhere | |
| `label()`, `help()`, `placeholder()`, `default()`, `display()`, `settings()` | public | API | Documented modifiers | Docs (architecture, Fields) | |
| `localized()`, `isLocalized()` | public | API | Documented modifier and getter | Docs; SRC `ItemSerializer` | |
| `isSortable()` | public | API | Read by lists | SRC lists | |
| `sortsByValue()` | protected | API for subclasses | A type declares whether it sorts | SRC 15 types override | |
| `readOnly()`, `createOnly()`, `updateOnly()`, `notInForm()`, `isNotInForm()` | public | API | Documented modifiers and getter | Docs | |
| `canSee()`, `canUpdate()` | public | API | Documented (panneau-js decision 0046) | LF `Role` | |
| `seeAbility()`, `updateAbility()` | public | @internal (already) | Read by the `Authorizer` | SRC `Authorizer` | |
| `onlyForTypes()`, `exceptForTypes()`, `getOnlyForTypes()`, `getExceptForTypes()` | public | API | Documented modifiers and getters | SRC `Resource` | |
| `visibleWhen()`, `getVisibleWhen()`, `isVisible()` | public | API | Documented modifier, getters | SRC `Form` | |
| `resolveUsing()`, `isComputed()` | public | API | Documented modifier and getter | LF `Pages`, `Users`, `Role` | |
| `required()`, `requiredLocales()`, `min()`, `max()`, `pattern()`, `in()`, `before()`, `after()`, `rules()` | public | API | Documented portable and server rules | Docs; LF `Pages`, `Users` | |
| `isRequired()` | public | API | Documented getter | Docs | |
| `isRequiredIn()` | public | API | Getter of `requiredLocales()` | SRC `Describe` | check |
| `isRequiredInAny()` | protected | @internal (`private`) | Helper of the localized branch of `collectRules()` | — | 0034 |
| `rule()` | protected | API for subclasses | How a type adds a portable rule | SRC `Email`, `Url`, `Text`, `Media`, `Embed`, `AcceptsFiles` | |
| `removeRule()`, `hasRule()` | protected | API for subclasses | Companions of `rule()` | SRC `Password`, `Range`, `Tel`, `Media`, `AcceptsFiles` | |
| `appliesIn()` | protected static | @internal (`private`) | Only `Field` calls it | — | |
| `isEditable()` | public | API | Getter | SRC `Form` | |
| `resolve(object $item)` | public | API, overridable | Called by `Resource::toItem()` and `ItemSerializer`. 0034 keeps it overridable; with `readValue()` (4), a subclass that only reads its value another way overrides `readValue()` instead | LF `Blocks`, `PageSlug` override; SRC `Text`, `Password`, `MediathequeFile` override | 0034 |
| `serialize(mixed $value)` | public | API to call, `final` (0034) | Runs the traversal on the field | LF `Blocks` overrides; SRC `Group`, `Repeater` call it on children | 0034 |
| `serializeValue(mixed $value)` | protected | API for subclasses (0034) | The hook for one value; on a container, it gets the value rebuilt from its levels | LF `Page`; SRC 10 types | 0034 |
| `example()` | public | API | The value example of `describe`; per value, overridable | SRC 13 types | check |
| `toDefinition()` | public | API to call; `final` (3) in the pull request that moves the three overrides into `typeDefinition()` | Protocol shape; types add to it through `typeDefinition()` only. See [Notes on the decisions](#notes-on-the-decisions) for `settings` | SRC `Password`, `Tel` override; FX `CountedTextarea` overrides; LF tests call it | |
| `typeDefinition()` | protected | API for subclasses (3) | The only way a type adds to its definition; compound fields rely on it (Docs, Compound fields) | LF `Blocks` overrides (only to fill `$types` first); SRC 12 types | |
| `hasCheck()`, `check(FieldCheck)` | public | API | Field checks (decision 0011), overridable | SRC `Slug` | |
| `collectRules(...)` (6 params) | public | `final` (0034) | Adds the rules of one value; the object of locales is the traversal's. `Relation` and `Slug` move their overrides to `collectNestedRules()` | SRC `Relation`, `Slug` override; `Form::rules()` calls it | 0034 |
| `valueRules(ValidationContext)` | protected | API for subclasses (9) | Rules of one value; 27 types override it; 0034 leaves it unchanged | SRC 27 types; FX `LocalizedNestedRulesTest` | |
| `collectNestedRules(...)` | protected | API for subclasses (0034) | Rules of the parts of one value (`{path}.*`, `{path}.city`); the rules of nested fields are the traversal's | LF `Blocks`; SRC 12 types; FX `LocalizedNestedRulesTest` | 0034 |
| `storesReference(...)` | protected | @internal (already) | Implementation detail of reference checks | SRC `Relation`, `Media`, `Link` | check |
| `portableLaravelRules(...)` | protected | @internal (`private`) | Only `collectRules()` calls it; nothing overrides it | — | check |
| `toLaravelRule(array $rule, string $prefix)` | protected | API for subclasses | How a type maps its own portable rules (`accept`, `crop`…) | SRC `Embed`, `File`, `Media`, `Money` | |
| `regex()` | protected static | @internal (10) | JS-to-PCRE helper | SRC `Link` | |
| `omits(mixed, ValidationContext)` | public | API | Overridable (write-only values) | SRC `Text`, `Password` | check |
| `extract(mixed, ValidationContext)` | public | `final` (0034) | The locale branch moves into the traversal | `Form::extract()` | 0034 |
| `extractValue(mixed, ValidationContext)` | protected | API for subclasses (0034) | Hook for one value; on a container, rebuilt from its levels | LF `Blocks`; SRC 11 types | 0034 |
| `isStored()` | public | API | Overridable: a field kept elsewhere | SRC `Roles` | |
| `prepare(mixed, string, SaveContext)` | public | `final` (0034) | The locale branch moves into the traversal | Docs (0008, architecture); `Form::prepare()` | 0034 |
| `prepareValue(mixed, string, SaveContext)` | protected | API for subclasses (0034) | The extension point of decision 0008, for one value | LF `Blocks`; SRC 8 types; FX `RecordingText`, `FormTest` | 0034 |
| `prepareAbsent(string, SaveContext)` | public | API for subclasses (0034; see [Notes](#notes-on-the-decisions)) | 0034 keeps it as the hook the traversal calls on each field under an absent value; containers no longer define it | LF `Blocks` (only to fill `$types`); SRC `File`, `Group`, `Repeater`, `MediathequeFile`; FX `FormTest` | 0034 |
| `filled(mixed)` | protected static | removed (10) | Wrapper of the `@internal` `Values::filled()`, with no callers | — | |

## `Panneau\Fields\Repeater`

`src/Panneau/Fields/Repeater.php`, 217 lines.

| Member | Visibility | Proposed | Reason | Used by today | #341 |
|---|---|---|---|---|---|
| `$fields` | protected | @internal (11) | Compound fields call `fields()` in their constructor and read `getFields()` | SRC `Credits`, `Sessions` write it; LF `Blocks::itemFields()` reads another instance's | |
| `$types` | protected | @internal, `private` with 0034's `fieldSets()`/`levels()` (6) | A container describes its children through `NestsFields::fieldSets()` and `levels()` only | LF `Blocks` writes `null` to reset it, reads it, and reads another instance's in `itemFields()` | 0034 |
| `type()` | public | API | | FX `CompoundFieldsTest` overrides | |
| `getFields()`, `fields()` | public | API | Documented | SRC `Describe`; LF tests | |
| `types(array)` | public | API | Documented setter; overridable | LF `Blocks` overrides it | |
| `typeDefinition()` | protected | API for subclasses | Inherited contract | LF `Blocks` (to fill `$types`) | |
| `valueRules()` | protected | API for subclasses | Inherited contract | | |
| `collectNestedRules()` | protected | API for subclasses (0034) | Keeps `{path}.*` and `{path}.*.type` | LF `Blocks` (fills `$types`, adds `.*.id`) | 0034 |
| `extractValue()` | protected | API for subclasses (0034) | The value rebuilt from its levels | LF `Blocks` (fills `$types`, keeps block ids) | 0034 |
| `prepareValue()` | protected | API for subclasses (0034) | After its levels are prepared | LF `Blocks` (fills `$types`, keeps block ids) | 0034 |
| `prepareAbsent()` | public | no longer defined by `Repeater` (0034) | The traversal calls it on the fields under the value | LF `Blocks` (only fills `$types`) | 0034 |
| `serializeValue()` | protected | no longer defined by `Repeater` (0034) | The traversal rebuilds the value | LF `Blocks` via `serialize()` | 0034 |
| `fieldsOfBlock(array $block)` | public | @internal now, removed with the traversal (7) | Unreleased; `levels()` replaces it. No deprecated alias | SRC `ItemSerializer::mapContainer()`, `Describe::blockTypeExamples()` | 0034 |
| `blockFields()`, `allFields()`, `prepareAbsentAt()` | private | stay private | | — | |

### `Repeater::$types` and `fieldsOfBlock()`

What the code does at 42c44b3a:

- `$types` is `protected ?array` (line 32), read directly in six places: `typeDefinition()`, `collectNestedRules()`, `extractValue()`, `serializeValue()`, `allFields()` and `blockFields()`. `fieldsOfBlock()` (public, lines 195-198) only delegates to `blockFields()`.
- laravel-folklore's `Blocks` computes its types lazily in its public `blockTypes()`, caches them in `$this->types`, resets the cache in five setters, and overrides `typeDefinition()` and `prepareAbsent()` only to fill it. Its static `itemFields()` reads `$types` and `$fields` of other `Repeater` instances. A `Blocks` whose cache is empty looks like a repeater without types and without fields, so `ItemSerializer` converts nothing in its blocks.

Decided (6, 7): **no `Repeater::blockTypes()` accessor.** 0034's `NestsFields::fieldSets()` and `levels()` are the single way a container describes its children:

- `fieldSets()` gives the sets of fields the definition declares; `levels()` gives the fields of each block of a value. `Blocks` builds its types lazily in `fieldSets()`, puts the block `id` in `keeps`, and reads entities in `levels()` (0034, F1).
- `$types` becomes `private` with that change. It can't be earlier: `Blocks` writes and reads it until it moves to the contract (see [Notes](#notes-on-the-decisions)).
- `fieldsOfBlock()` is `@internal` now and removed when the traversal lands, without a deprecated alias: it isn't released, and `levels()` replaces it.
- The regression test of #345 ("Done when") becomes 0034's: a `Repeater` subclass that gives its types from `fieldSets()` only, never calling `types()`, gets them in its definition, its rules, `extract()` and `serialize()`, and the traversal converts a relation in one of its blocks.

## `Panneau\Fields\Group`

`src/Panneau/Fields/Group.php`, 108 lines.

| Member | Visibility | Proposed | Reason | Used by today | #341 |
|---|---|---|---|---|---|
| `$fields` | protected | @internal (11) | Same as `Repeater::$fields` | — | |
| `type()` | public | API | | FX `CompoundFieldsTest` overrides | |
| `fields()`, `getFields()` | public | API | Documented | LF `Blocks::mapMedia()`; SRC `ItemSerializer`, `Describe` | |
| `typeDefinition()`, `valueRules()` | protected | API for subclasses | Inherited contract | | |
| `collectNestedRules()`, `extractValue()`, `prepareValue()` | protected | API for subclasses (0034) | Hooks for one value; no longer call `Form::rules()` | | 0034 |
| `serializeValue()` | protected | no longer defined by `Group` (0034) | | | 0034 |
| `prepareAbsent()` | public | no longer defined by `Group` (0034) | | | 0034 |
| `prepareAbsentAt()` | private | stays private | | | |

## `Panneau\Fields\BlockType` (final)

`src/Panneau/Fields/BlockType.php`, 121 lines. `final`, all members public, properties private. Nothing to mark.

| Member | Visibility | Proposed | Reason | Used by today | #341 |
|---|---|---|---|---|---|
| class | `final` | keep `final` | Built once per request (#246); no override needed | | |
| `__construct(string $id, string $label, array $fields = [])` | public | API | Same arguments as `make()` | | |
| `make()` | public static | API | Documented | LF `BlockTypes`; FX resources | |
| `id()` | public | API | | LF `Blocks`, `BlockTypes` | |
| `fields()`, `getFields()` | public | API | `fields()` mutates the instance and forgets its cached definition; left as is, no `withFields()` (12) | LF `Blocks::blockTypes()` (on a clone), `idsOf()`, `withReferences()` | check |
| `icon()`, `description()`, `itemTitle()` | public | API | Documented (Docs, Shared block types) | LF `BlockTypes` | |
| `toDefinition()` | public | API | Protocol shape, cached per request; like `Field::toDefinition()` | SRC `Repeater::typeDefinition()` | |

There is no getter for the label, the icon, the description or the item title. Nothing needs one today.

## `Panneau\Resources\ItemSerializer` (final)

`src/Panneau/Resources/ItemSerializer.php`, 617 lines. `final`, not `@internal`. One instance per panel (decision 0033): `ServiceProvider` binds it with the panel's registries.

| Member | Visibility | Proposed | Reason | Used by today | #341 |
|---|---|---|---|---|---|
| class | `final` | `@internal`, keep `final` (8) | Its public signatures take `MediaReferences`, which is already `@internal` | | 0034 |
| `__construct(ResourceRegistry)` | public | @internal | Built by the container, per panel | SRC `ServiceProvider` | |
| `preload(Resource, array $items, ?array $fields, MediaReferences)` | public | @internal | Called by operations; takes an `@internal` type | SRC `ListItems`, `Search` | 0034 |
| `serialize(Resource, object, ?array $fields, array $abilities, ?MediaReferences, array $hidden)` | public | @internal | Six positional parameters, one an `@internal` type; #341 changes how references are found | SRC `ListItems`, `ShowItem`, `Search`, `SerializesItems`, `FieldChecks` | 0034 |
| `reference(?Resource $related, object $item)` | public | @internal (8) | The shape is the protocol's relation reference (`{ id, label, description }`), stable | LF `Blocks::withReferences()` (via `app(ItemSerializer::class)`); SRC `ContextResolver`, `ResourceAggregates` | |

### Decided: `@internal`, and no service for references yet (8)

- Public with named parameters would freeze six parameter names and their order, `MediaReferences` (`@internal`) in a public signature, and the split between `preload()` and `serialize()`. Nothing outside `src/` calls `serialize()` or `preload()`.
- **No `ItemReferences` service.** After 0034, `Blocks` doesn't need one: `Relation`, `Media` and `Link` convert their references at every level, and `Blocks` drops `withReferences()` (F1). No site need is known. **Add it when a site asks**, which is additive.

### Would laravel-folklore's `Blocks` then use only API?

**Once it moves to 0034's contract (F1):**

| What `Blocks` uses | After |
|---|---|
| `$this->types` (cache, reset, read) | Its own property; its types are built in `fieldSets()` |
| `$field->types` / `$field->fields` in `itemFields()` | `levels()` |
| `typeDefinition()`, `prepareAbsent()` overrides that only fill `$types` | Removed |
| `$this->resolveUsing` | `readValue($item)` (4) |
| `$this->name` | API for subclasses (2) |
| `ItemSerializer::reference()`, `Media::idOf()` | Removed with the conversion of references; `Blocks` keeps its own `idOf()` |
| `serialize()` override | Removed: `final` (0034) |
| `collectNestedRules()`, `extractValue()`, `prepareValue()` overrides | API for subclasses (0034); `prepareValue()` keeps the block ids |
| ~500 lines of nested reference conversion (`withReferences`, `withMediaReferences`, `withMediaIds`, `mapMedia`, `BlockLookups`) | Removed: the traversal and `ReferencesItems` (0034) |
| `BlockLookups::find()` calls `Resource::repositoryScope()` | Removed: the traversal's preload (14) |

## `Panneau\Fields\Relation`

`src/Panneau/Fields/Relation.php`, 171 lines. Extended by LF `Page` and `Pages`.

| Member | Visibility | Proposed | Reason | Used by today | #341 |
|---|---|---|---|---|---|
| `$resource`, `$multiple` | protected | @internal (2) | `resource()` and `multiple()` set them | LF `Page` writes `$resource`, `Pages` writes `$multiple` in their constructors; they can call the setters instead | |
| `type()` | public | API | | | |
| `resource()`, `relatedResource()`, `multiple()`, `isMultiple()` | public | API | Documented | LF `Blocks`; SRC `ItemSerializer`, `ResourceAggregates` | |
| `example()` | public | API | | | check |
| `typeDefinition()`, `valueRules()` | protected | API for subclasses | Inherited contract | | |
| `collectRules()` | public | override moves to `collectNestedRules()` (0034) | `collectRules()` is `final` | | 0034 |
| `collectNestedRules()`, `extractValue()` | protected | API for subclasses (0034) | Hooks for one value | | 0034 |
| `serializeValue()` | protected | API for subclasses (0034) | The conversion of references moves to `ReferencesItems`, which `Relation` implements | LF `Page` overrides it (entities from models) | 0034 |

## `Panneau\Fields\Select`

`src/Panneau/Fields/Select.php`, 123 lines. Extended by LF `Role` and SRC `Roles`.

| Member | Visibility | Proposed | Reason | Used by today | #341 |
|---|---|---|---|---|---|
| `$options`, `$multiple` | protected | @internal | `options()`, `multiple()` | — | |
| `type()`, `options()`, `multiple()`, `values()` | public | API | Documented | LF `Role` calls `options()` | |
| `normalizeOptions()` | public static | @internal (10) | Helper shared by `Tags` and `SelectFilter`; the options format is API, the normaliser isn't | SRC `Tags`, `SelectFilter` | |
| `typeDefinition()`, `valueRules()`, `sortsByValue()` | protected | API for subclasses | Inherited contract | | |
| `collectNestedRules()` | protected | API for subclasses (0034) | Hook for one value | | 0034 |

## `Panneau\Fields\Text` and `Panneau\Fields\Slug`

`Text` (73 lines) is extended by `Slug`, `RichText`, `Textarea`, `Email`, `Url`, `Password`, `Tel` and `Color` in SRC, and by FX `RecordingText`. `Slug` (242 lines) is extended by LF `PageSlug`.

| Member | Visibility | Proposed | Reason | Used by today | #341 |
|---|---|---|---|---|---|
| `Text::$writeOnly` | protected | @internal | `writeOnly()` | — | |
| `Text::type()`, `secret()`, `writeOnly()`, `postalCode()` | public | API | Documented | Docs | |
| `Text::resolve()` | public | as `Field::resolve()` | Override for write-only | | 0034 |
| `Text::omits()` | public | API | | | check |
| `Text::valueRules()`, `sortsByValue()` | protected | API for subclasses | | SRC `Color`, `Tel` call `parent::valueRules()` | |
| `Slug::SUGGESTIONS` | public const | API | Read through `static::`, so a subclass can change it | | |
| `Slug::$from`, `$unique`, `$uniqueScope`, `$url`, `$disabledWhen` | protected | @internal (2) | Setters exist; `notUnique()` turns uniqueness off (5) | LF `PageSlug` writes all five in its constructor and in `notUnique()` | |
| `Slug::type()`, `from()`, `unique()`, `isUnique()`, `uniqueScope()`, `url()`, `disabledWhen()` | public | API | Documented (decision 0011) | Docs | |
| `Slug::notUnique()` *(new)* | public | API (5) | Turns uniqueness off and forgets its scope; `unique()` gets no extra parameter | (would be LF `PageSlug::notUnique()`, which writes `$unique` and `$uniqueScope`) | |
| `Slug::hasCheck()`, `check()` | public | API | Overridable check | | |
| `Slug::suggest()` | protected | `private` (10) | No override anywhere; a suggestion strategy isn't documented | — | |
| `Slug::copyValue()` | public | @internal (10) | Called by `DuplicateItem` only | SRC `DuplicateItem` | |
| `Slug::collectRules()` | public | override moves to `collectNestedRules()`, with `$context->locale` (0034) | `collectRules()` is `final` | | 0034 |
| `Slug::typeDefinition()` | protected | API for subclasses | | | |

## `Panneau\Fields\Media` (with `Concerns\AcceptsFiles`)

`src/Panneau/Fields/Media.php`, 495 lines. Extended by SRC `Image`. Called by LF `Blocks`.

| Member | Visibility | Proposed | Reason | Used by today | #341 |
|---|---|---|---|---|---|
| `$resources`, `$transforms`, `$multiple`, `$accept` | protected | @internal | Setters exist | — | |
| `type()`, `resource()`, `libraries()`, `relatedResource()`, `transforms()`, `crop()`, `keepsTransforms()` | public | API | Documented (Docs, The `media` field) | LF `Blocks` (`libraries()`); SRC `MediaReferences`, `Image` | |
| `multiple()`, `isMultiple()`, `accept()`, `hasAccept()`, `maxSize()`, `hasMaxSize()` (trait) | public | API | Documented | LF `Blocks` (`isMultiple()`) | |
| `example()` | public | API | | | check |
| `idOf(mixed $value)` | public static | @internal (10) | A generic "id of a value" helper that happens to live on `Media` | LF `Blocks`; SRC `ItemSerializer`, `Link`, `MediaReferences` | check |
| `typeDefinition()`, `valueRules()`, `toLaravelRule()` | protected | API for subclasses | Inherited contract | SRC `Image` | |
| `filesTypeDefinition()` (trait alias), `matchesMime()`, `ratioList()` | protected | @internal | Helpers | SRC `File`, `Image` | |
| `collectNestedRules()`, `extractValue()`, `serializeValue()` | protected | API for subclasses (0034) | Hooks for one value; the conversion of references moves to `ReferencesItems` | | 0034 |

## Hook parameter types: `RuleSet`, `ValidationContext`, `SaveContext`, `Form`

All four are `final`. They're the types the hooks above receive, so a hook that becomes API for subclasses freezes what it reads from them.

| Member | Visibility | Proposed | Reason | Used by today | #341 |
|---|---|---|---|---|---|
| `RuleSet::add()`, `message()`, `attribute()` | public | API | What hooks call | LF `Blocks`; SRC types | |
| `RuleSet::rules()`, `messages()`, `attributes()` | public | @internal | Read by `Form` | SRC `Form` | |
| `ValidationContext::$mode`, `$locales`, `$partial`, `$item` | public readonly | API | Read by hooks | LF `Blocks` (`$item`) | check |
| `ValidationContext::$relationExists`, `$uploads`, `$media`, `$valueExists`, `$libraries`, `$resourceId`, `$queueRelation` | public readonly | @internal (13) | Wired by Panneau for built-in types | SRC `Relation`, `Media`, `Slug`, `File`, `Link` | check |
| `ValidationContext::__construct()` | public | @internal (13) | Built by operations | FX unit tests; LF `BlocksFieldIdsTest` | check |
| `ValidationContext::nested()` | public | @internal (1) | The traversal calls it; containers no longer do. It keeps 0034's `$locale` | SRC `Group`, `Repeater` | 0034 |
| `SaveContext::$mode`, `$item`, `$agent` | public readonly | API | Read by hooks (decision 0008) | LF `Blocks` (`$item`); FX `RecordingText` (`$agent`) | |
| `SaveContext::upload()`, `previous()`, `afterSave()`, `afterFailure()`, `shared()` | public | API | Decision 0008 | LF `Blocks` (`shared()`); SRC `File`, `Embed`, `Roles` | |
| `SaveContext::readWith()`, `saved()`, `failed()` | public | @internal (already) | | | |
| `SaveContext::__construct()` | public | @internal (13) | Built by operations | FX unit tests; LF `BlocksFieldIdsTest` | |
| `Form::rules()`, `extract()`, `prepare()` | public static | @internal (1) | Each runs its visitor of the traversal; containers no longer call them | SRC `Group`, `Repeater`; LF `BlocksFieldIdsTest` (`prepare()`) | 0034 |
| `Form::validate()` | public static | @internal | Called by operations | SRC operations; LF `BlocksFieldIdsTest` | |

`MediaReferences` is already `@internal` (final). It's consistent once `ItemSerializer` is `@internal` too.

## `Panneau\Roles\ResourcePolicy` (abstract)

`src/Panneau/Roles/ResourcePolicy.php`, 91 lines. Extended by LF `PagePolicy`, `MediaPolicy`, `UserPolicy`, and FX `AuthorPolicy`, `ContestPolicy`, `PrizePolicy`, `UserPolicy`.

| Member | Visibility | Proposed | Reason | Used by today | #341 |
|---|---|---|---|---|---|
| `$resource` | protected | API for subclasses | The documented way to name the resource of a policy | LF and FX policies set it | |
| `$roles`, `$resources` | protected readonly | @internal (2) | `permits()` is the hook a subclass falls back on | — | |
| `__construct(RoleManager, ResourceRegistry)` | public | API | Resolved by the container; a subclass that adds dependencies calls it | — | |
| `viewAny()`, `view()`, `create()`, `update()`, `delete()`, `deleteAny()`, `runAction()` | public | API | Policy abilities, overridable | — | |
| `permits()` | protected | API for subclasses | The check an override falls back on | — | |
| `resourceInstance()` | protected | @internal | Helper | — | |

## Outside this list

Decided: one follow-up issue (15), with the same rule. laravel-folklore moves off the two `@internal` `Resource` members it uses, and nothing is promoted (14).

- **`Resource`** already marks its internals. laravel-folklore uses two of them:
  - `Folklore\Panneau\Resources\Pages` overrides `allFields()` (`@internal`: "Declare fields in `fields()`") to add a `notInForm()` URL field. Its override also bypasses the per-request cache of `allFields()` for that field.
  - `Folklore\Panneau\Fields\BlockLookups::find()` calls `Resource::repositoryScope()` (`@internal`: "Override `scope()`") to find items within their scope.

  Both stay `@internal` (14): `Pages` declares its URL field in `fields()`, already `notInForm()`, and `BlockLookups` goes with the traversal's preload (0034, F1).
- **`ResourceRegistry`** (final, not marked): LF calls `resolve()`, `find()`, `repository()` and `mediaLibraries()`.
- **`EloquentRepository`**: 28 protected methods, none marked. `docs/architecture.md` documents overriding `fill()`. FX overrides `aggregateColumn()` and `truncatedDate()`, and calls `scoutSearch()`. `MediathequeRepository` documents `ingest()` and `replace()`. With the rule, everything is `@internal` by default; the documented `fill()`, `ingest()` and `replace()` stay API (15).
- **`MediaTransform::normalize()`** (final, static): called by LF `Blocks::withMediaIds()`.
- **`Filter`** (abstract, not marked).

## Claims of the issue, checked

Against 42c44b3a:

- **"`Field` … 962 lines"**: it was at 8eacca9d. It's now **1030** lines.
- **The listed protected methods** (`serializeValue`, `collectNestedRules`, `valueRules`, `portableLaravelRules`, `toLaravelRule`, `extractValue`, `prepareValue`, `typeDefinition`), **the public ones** (`resolve`, `serialize`, `collectRules`, `extract`, `prepare`, `prepareAbsent`), and **"none is marked"**: correct. `Field` marks three other members `@internal` (`seeAbility()`, `updateAbility()`, `storesReference()`). The issue also leaves out protected members that are worth deciding: `rule()`, `removeRule()`, `hasRule()`, `appliesIn()`, `sortsByValue()`, `isRequiredInAny()`, `regex()`, `filled()`, and every protected property.
- **"`Blocks` overrides `resolve`, `serialize`, `collectNestedRules`, `extractValue`, `prepareValue`, `prepareAbsent` and `typeDefinition`"**: correct. It also overrides `types()` (public), and reads `$this->resolveUsing` and `$this->name`.
- **"`Repeater::$types` (`Repeater.php:34`)"**: now **line 32** (35 at 8eacca9d).
- **"`Blocks` sets itself (`$this->types = null`)"**: correct, in five places. It also reads `$field->types` and `$field->fields` of *other* `Repeater` instances in its static `itemFields()`, which the issue doesn't mention.
- **"`fieldsOfBlock()` (`Repeater.php:198-201`) … delegates to the private `blockFields()`, which reads `$types` as it is"**: correct, now at **lines 195-198** and **204**. But `$types` is also read directly by `typeDefinition()`, `collectNestedRules()`, `extractValue()`, `serializeValue()` and `allFields()`. An accessor that only `blockFields()` calls, as the issue suggests, wouldn't spare `Blocks` its pre-filling overrides.
- **"silently: `ItemSerializer` then converts nothing in them"**: correct. An unfilled `Blocks` reads as a repeater without types and without fields, so `fieldsOfBlock()` returns `[]`. In practice the cache is usually filled first (see above).
- **"`ItemSerializer` is `final` but not `@internal`. Consumers call `reference()`"**: correct (LF `Blocks::withReferences()`). **"`serialize()` takes six positional parameters (`ItemSerializer.php:97`)"**: correct, same line.

#341, which #345 depends on, is partly outdated at 42c44b3a:

- `ValidatesEachLocale` is gone. `Field::collectRules()` calls `collectNestedRules()` for each locale (aa1f0c97, "Apply nested rules to each locale of a localized field").
- `ItemSerializer::references()` is gone. Top-level relations go through `mapNested()` like nested ones (608714de, #349).
- `MediaReferences::preload()` is gone (#366).
- `describe` examples go into repeaters and are keyed by locale (#353).

The single traversal itself, the container contract, and delegating the conversion to the fields are still open.

## Decided

The maintainer decided on 2026-12-02. Each decision replaces the question of the same number.

1. **Order with #341.** 5.0 waits for the traversal (decision 0034: before 5.0, on both sides). There's no interim marking. Every member that was on hold takes the status 0034 gives it:
   - `serialize()`, `collectRules()`, `extract()` and `prepare()` become `final`.
   - The hooks for one value are API for subclasses: `serializeValue()`, `extractValue()`, `prepareValue()` and `valueRules()`, and `collectNestedRules()` and `prepareAbsent()`, which 0034 also keeps as hooks (see [Notes](#notes-on-the-decisions)). `resolve()` stays overridable.
   - `Form::rules()`/`extract()`/`prepare()`, `ValidationContext::nested()` and `fieldsOfBlock()` are `@internal`.
2. **Protected properties** are `@internal`. The only exceptions are `Field::$name` and `ResourcePolicy::$resource`. `ResourcePolicy::$roles` and `$resources` are `@internal`, and `permits()` is the hook. The accessors this needs land in the same pull request as the marking, not after.
3. **Definitions.** `typeDefinition()` is API for subclasses and the only way to add to a definition. `toDefinition()` becomes `final` in the pull request that moves the three overrides (`Password`, `Tel`, the `CountedTextarea` fixture) and shows that `typeDefinition()` covers them.
4. **Raw value.** Add a protected `readValue(object $item): mixed`. `$resolveUsing` stays `@internal`.
5. **`Slug` uniqueness off.** `Slug::notUnique()`, with no extra parameter on `unique()`.
6. **No `Repeater::blockTypes()` accessor.** 0034's `NestsFields::fieldSets()`/`levels()` is the single way a container describes its children. `$types` becomes `private` with that change.
7. **`fieldsOfBlock()`** is `@internal` now and removed when the traversal lands. There's no deprecated alias.
8. **`ItemSerializer`** is `@internal` and `final`. There's no `ItemReferences` service: after 0034 `Blocks` doesn't need one, and no site need is known. Add it when a site asks.
9. **`valueRules()`** is API for subclasses now.
10. **Helpers.** `Media::idOf()`, `Select::normalizeOptions()`, `Slug::copyValue()` and `Field::regex()` are `@internal`. `Slug::suggest()` becomes `private`. `Field::filled()` is removed.
11. **Compound fields.** `Group::$fields` and `Repeater::$fields` are `@internal`. Compound fields call `fields()` in their constructor and read `getFields()`.
12. **`BlockType::fields()`** stays as it is, with no `withFields()`.
13. **Hook parameter types.** The constructors of `ValidationContext` and `SaveContext`, and the closure properties of `ValidationContext`, are `@internal`. laravel-folklore's tests do build these contexts, so a testing helper is proposed in [Notes](#notes-on-the-decisions).
14. **laravel-folklore** moves off the `@internal` `Resource` members: `allFields()` becomes the URL field in `fields()`, and `repositoryScope()` becomes the traversal's preload. Nothing is promoted.
15. **Follow-up.** One issue covers `EloquentRepository`, `MediathequeRepository`, `ResourceRegistry` and `Filter`, with the same rule: `@internal` by default, and the documented `fill()`, `ingest()` and `replace()` stay API.

## Notes on the decisions

Where a decision and the code at `v5.x` f9071740, or 0034 as proposed in #371, don't say the same thing:

- **`collectNestedRules()` and `prepareAbsent()` stay hooks in 0034.** Decision 1 names four hooks for one value. 0034 keeps two more, so by "the status 0034 gives it" they are API for subclasses:
  - `collectNestedRules()` takes the rules of the parts of one value. `Slug` and `Relation` move their `collectRules()` overrides into it, and 0034 counts it among the methods sites override most.
  - `prepareAbsent()` is what the traversal calls on each field under an absent value. `File` and `MediathequeFile` implement it. It's public today. If it's meant to be `@internal`, 0034 needs another way for a leaf to clean up after an absent value.
- **`ItemSerializer::reference()`:** 0034's table still says "Public, kept, calls `References::reference()`". With decision 8 that row should say `@internal`. laravel-folklore's `Blocks::withReferences()` calls it until it moves to the contract (F1).
- **`toDefinition()` final (3):** `typeDefinition()` doesn't cover the three overrides as the code stands.
  - `toDefinition()` merges `typeDefinition()` *before* it sets `settings`, so a site's `settings()` replaces a `settings` key that `typeDefinition()` returns. `Password` would lose `secret: true`, and `Tel` would lose its default `country`. `Password` also appends to `rules`.
  - The pull request that makes `toDefinition()` final merges the `settings` of `typeDefinition()` under the site's (the site's win, as `Password` and `Tel` do today). `Password` returns the complete `rules`.
  - `CountedTextarea` counts definitions; it counts calls of `typeDefinition()` instead.
- **`$types` private (6) can't come before laravel-folklore's `Blocks` moves to `fieldSets()` (0034, F1).** `Blocks` writes `$this->types = null` and reads `$types` of other instances. It has the same constraint as `serialize()` becoming `final`, and goes in the same release.
- **A testing helper (13).** laravel-folklore's `tests/Feature/Panneau/BlocksFieldIdsTest.php` (`v2.x` 284b8aa) builds `new ValidationContext(FormMode::Update, ['fr', 'en'], true, $item)` and `new SaveContext(…)`, and calls `Form::validate()` and `Form::prepare()`. All four are `@internal`. One helper covers it, and Panneau's own tests can use it too:

  ```php
  namespace Panneau\Testing;

  /** Saves values through fields as an operation does: validated, then prepared for the repository. */
  final class SubmitsFields
  {
      /**
       * @param  list<Field>  $fields
       * @param  array<string, mixed>  $input
       * @param  list<string>  $locales
       * @return array<string, mixed>  the prepared values
       *
       * @throws ValidationException
       */
      public static function submit(array $fields, array $input, FormMode $mode = FormMode::Create, ?object $item = null, array $locales = ['en'], bool $partial = false): array;
  }
  ```

- **The follow-up of 15** isn't opened here. Its text:
  - **Title:** "Mark the internals of `EloquentRepository`, `MediathequeRepository`, `ResourceRegistry` and `Filter`".
  - **Body:** the rule of #345 (a member is public only when the docs or a stub tell a site or a plugin to use it, or when a known consumer needs it outside its tests); the lists of [Outside this list](#outside-this-list); and the fixture's `aggregateColumn()`, `truncatedDate()` and `scoutSearch()`, which a test isn't enough to keep public.
