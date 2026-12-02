# Public API of the field classes and `ItemSerializer` before 5.0 (proposal for #345)

This is a proposal for [#345](https://github.com/folkloreinc/laravel-panneau/issues/345). Nothing is marked in the code yet. It lists every public and protected member of the classes that a site or a plugin extends or calls directly in the field tree, and proposes what 5.0 freezes. Once the maintainer has decided, the decisions go into `docs/architecture.md` and the code (`@internal`, `final`, `private`) in one pull request, coordinated with [#341](https://github.com/folkloreinc/laravel-panneau/issues/341).

Read at `v5.x` 42c44b3a (2026-12-02). The issue was written at 8eacca9d; see [Claims of the issue, checked](#claims-of-the-issue-checked).

## Legend

| Status | Meaning |
|---|---|
| **API** | Public, frozen in 5.x: callable, and overridable unless the class or the method is `final`. |
| **API for subclasses** | Protected, frozen in 5.x: a subclass may override it or call it. |
| **@internal** | Not frozen: marked `@internal`, or made `private`/`final` where nothing outside the class needs it. Wording says which. |
| **hold** | Not decided here: [#341](https://github.com/folkloreinc/laravel-panneau/issues/341) (one traversal of nested fields) is expected to change it. It must not be frozen before #341 lands; see [Question 1](#questions-for-the-maintainer). |

The **#341** column says whether the traversal is expected to change the member: **hold** (it is), **check** (it might change its signature or callers), or blank.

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

Proposed rule: **protected properties are `@internal`**. Subclasses read the configuration through the public getters and set it through the fluent setters, in their constructor if needed. `$name` is the only exception. This avoids freezing about 20 names and types. It costs laravel-folklore a few lines (`PageSlug`, `Page`, `Pages` assign properties in their constructors), and needs two accessors that don't exist yet (`readValue()` below, and a way to turn off `Slug::unique()`).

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
| `$resolveUsing` | protected | @internal, with a new protected accessor | Subclasses call the closure today; propose `readValue(object $item): mixed` (the raw value, before `serialize()`), which `resolve()` and `storesReference()` use too | LF `Blocks` (`valueOfItem`, `idsOfItem`), `PageSlug::resolve()` | check |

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
| `isRequiredInAny()` | protected | @internal (`private`) | Helper of the localized branch of `collectRules()` | — | hold |
| `rule()` | protected | API for subclasses | How a type adds a portable rule | SRC `Email`, `Url`, `Text`, `Media`, `Embed`, `AcceptsFiles` | |
| `removeRule()`, `hasRule()` | protected | API for subclasses | Companions of `rule()` | SRC `Password`, `Range`, `Tel`, `Media`, `AcceptsFiles` | |
| `appliesIn()` | protected static | @internal (`private`) | Only `Field` calls it | — | |
| `isEditable()` | public | API | Getter | SRC `Form` | |
| `resolve(object $item)` | public | API to call; overriding: hold | Called by `Resource::toItem()` and `ItemSerializer`. #341 names it among the overrides it changes | LF `Blocks`, `PageSlug` override; SRC `Text`, `Password`, `MediathequeFile` override | hold |
| `serialize(mixed $value)` | public | hold | Wraps the locale branch that #341 moves into the traversal | LF `Blocks` overrides; SRC `Group`, `Repeater` call it on children | hold |
| `serializeValue(mixed $value)` | protected | hold (then API for subclasses) | The per-value hook; whether it survives as a visitor callback is #341's call | LF `Page`; SRC 10 types | hold |
| `example()` | public | API | The value example of `describe`; per value, overridable | SRC 13 types | check |
| `toDefinition()` | public | API (call); see Question 3 for `final` | Protocol shape; types should extend `typeDefinition()` instead | SRC `Password`, `Tel` override; FX `CountedTextarea` overrides; LF tests call it | |
| `typeDefinition()` | protected | API for subclasses | How every type adds its definition properties; compound fields rely on it (Docs, Compound fields) | LF `Blocks` overrides (only to fill `$types` first); SRC 12 types | |
| `hasCheck()`, `check(FieldCheck)` | public | API | Field checks (decision 0011), overridable | SRC `Slug` | |
| `collectRules(...)` (6 params) | public | hold | The localized branch and the call to `collectNestedRules()` are what #341 replaces; likely `@internal` after it | SRC `Relation`, `Slug` override; `Form::rules()` calls it | hold |
| `valueRules(ValidationContext)` | protected | API for subclasses | Rules of one value; 27 types override it | SRC 27 types; FX `LocalizedNestedRulesTest` | check |
| `collectNestedRules(...)` | protected | hold | The nested walk #341 replaces | LF `Blocks`; SRC 12 types; FX `LocalizedNestedRulesTest` | hold |
| `storesReference(...)` | protected | @internal (already) | Implementation detail of reference checks | SRC `Relation`, `Media`, `Link` | check |
| `portableLaravelRules(...)` | protected | @internal (`private`) | Only `collectRules()` calls it; nothing overrides it | — | check |
| `toLaravelRule(array $rule, string $prefix)` | protected | API for subclasses | How a type maps its own portable rules (`accept`, `crop`…) | SRC `Embed`, `File`, `Media`, `Money` | |
| `regex()` | protected static | @internal | JS-to-PCRE helper | SRC `Link` | |
| `omits(mixed, ValidationContext)` | public | API | Overridable (write-only values) | SRC `Text`, `Password` | check |
| `extract(mixed, ValidationContext)` | public | hold | Locale branch moves into the traversal | `Form::extract()` | hold |
| `extractValue(mixed, ValidationContext)` | protected | hold | Per-value hook of extraction | LF `Blocks`; SRC 11 types | hold |
| `isStored()` | public | API | Overridable: a field kept elsewhere | SRC `Roles` | |
| `prepare(mixed, string, SaveContext)` | public | hold | Documented in decision 0008, but its locale branch moves into the traversal | Docs (0008, architecture); `Form::prepare()` | hold |
| `prepareValue(mixed, string, SaveContext)` | protected | hold (then API for subclasses) | Documented as the extension point in decision 0008 | LF `Blocks`; SRC 8 types; FX `RecordingText`, `FormTest` | hold |
| `prepareAbsent(string, SaveContext)` | public | hold | Called by containers on their children | LF `Blocks` (only to fill `$types`); SRC `File`, `Group`, `Repeater`, `MediathequeFile`; FX `FormTest` | hold |
| `filled(mixed)` | protected static | @internal (`private`, or remove) | Wrapper of the `@internal` `Values::filled()`, with no callers | — | |

## `Panneau\Fields\Repeater`

`src/Panneau/Fields/Repeater.php`, 217 lines.

| Member | Visibility | Proposed | Reason | Used by today | #341 |
|---|---|---|---|---|---|
| `$fields` | protected | API for subclasses (see Question 11) | The compound-field pattern assigns it | SRC `Credits`, `Sessions` write it; LF `Blocks::itemFields()` reads another instance's | |
| `$types` | protected | @internal, then `private` once `blockTypes()` exists | Read as is by six methods; a lazy subclass has to fill it first | LF `Blocks` writes `null` to reset it, reads it, and reads another instance's in `itemFields()` | |
| `type()` | public | API | | FX `CompoundFieldsTest` overrides | |
| `getFields()`, `fields()` | public | API | Documented | SRC `Describe`; LF tests | |
| `types(array)` | public | API | Documented setter; overridable | LF `Blocks` overrides it | |
| `blockTypes()` *(new)* | protected | API for subclasses | Proposed accessor: `?list<BlockType>`, null without types; every read of `$types` goes through it | (would be LF `Blocks`, which already has a public `blockTypes()`) | |
| `typeDefinition()` | protected | API for subclasses | Inherited contract | LF `Blocks` (to fill `$types`) | |
| `valueRules()` | protected | API for subclasses | Inherited contract | | check |
| `collectNestedRules()` | protected | hold | Nested walk | LF `Blocks` (fills `$types`, adds `.*.id`) | hold |
| `extractValue()` | protected | hold | Nested walk | LF `Blocks` (fills `$types`, keeps block ids) | hold |
| `prepareValue()` | protected | hold | Nested walk | LF `Blocks` (fills `$types`, keeps block ids) | hold |
| `prepareAbsent()` | public | hold | Nested walk | LF `Blocks` (only fills `$types`) | hold |
| `serializeValue()` | protected | hold | Nested walk | LF `Blocks` via `serialize()` | hold |
| `fieldsOfBlock(array $block)` | public | hold | #341 calls it "a sketch" of `childFields()`. It stays public until #341 decides, and reads `blockTypes()` | SRC `ItemSerializer::mapContainer()`, `Describe::blockTypeExamples()` | hold |
| `blockFields()`, `allFields()`, `prepareAbsentAt()` | private | stay private | Read through `blockTypes()` | — | |

### `Repeater::$types` and `fieldsOfBlock()`

What the code does at 42c44b3a:

- `$types` is `protected ?array` (line 32). `blockFields()` (private, line 204) returns `$this->fields` when `$types` is null, otherwise the fields of the matching type, otherwise `[]`. `fieldsOfBlock()` (public, lines 195-198) only delegates to it.
- `$types` is read directly in **six** places, not only in `blockFields()`: `typeDefinition()` (whether to emit `types` or `fields`), `collectNestedRules()` (the `.*.type` rule), `extractValue()` and `serializeValue()` (whether a block keeps its `type`), `allFields()`, and `blockFields()`.
- laravel-folklore's `Blocks` computes its types lazily, in its public `blockTypes()`, and caches them in `$this->types`. It resets the cache with `$this->types = null` in `types()`, `onlyTypes()`, `exceptTypes()`, `maxDepth()` and `nestedIn()`. It calls `$this->blockTypes()` at the top of every override (`serialize`, `typeDefinition`, `collectNestedRules`, `extractValue`, `prepareValue`, `prepareAbsent`): two of those overrides (`typeDefinition`, `prepareAbsent`) exist only for that. Its static `itemFields()` also reads `$field->types` and `$field->fields` of any `Repeater`, a copy of `blockFields()`.
- A `Blocks` whose cache is empty looks like a repeater **without types** with no fields. `fieldsOfBlock()` then returns `[]`, and `ItemSerializer` converts nothing in its blocks. Today the same instance is usually resolved first, which fills the cache (`Resource::toItem()` calls `resolve()`, then `ItemSerializer` calls `fieldsOfBlock()` on the field instances that `allFields()` remembers). It breaks silently when the value doesn't come from that instance's `resolve()`, for example from a resource's own `toItem()`.

Proposal (not implemented):

```php
/**
 * The types of the blocks, or null for a repeater whose blocks have the same fields. A subclass
 * that computes them (lazily, from a registry) overrides this method.
 *
 * @return list<BlockType>|null
 */
protected function blockTypes(): ?array
{
    return $this->types;
}
```

- All six reads of `$types` go through `$this->blockTypes()`. Then `$types` can become `private`: `types()` stays the setter.
- `Blocks::blockTypes(): array` is a valid override: PHP allows a subclass to widen visibility (protected to public), and `array` is covariant with `?array`. laravel-folklore's tests call `$blocks->blockTypes()` publicly, so the name fits. `Blocks` keeps its cache in a property of its own.
- `Blocks` then drops its `typeDefinition()` and `prepareAbsent()` overrides and the `blockTypes()` calls at the top of the others, and `itemFields()` becomes `$field->fieldsOfBlock($item)`.
- Regression test for the "Done when" of #345: a `Repeater` subclass that returns its types from `blockTypes()` only, never calling `types()`, gets them in `fieldsOfBlock()`, its definition, its rules, `extract()` and `serialize()`, and `ItemSerializer` converts a relation in one of its blocks.

## `Panneau\Fields\Group`

`src/Panneau/Fields/Group.php`, 108 lines.

| Member | Visibility | Proposed | Reason | Used by today | #341 |
|---|---|---|---|---|---|
| `$fields` | protected | API for subclasses (see Question 11) | Same pattern as `Repeater::$fields` | — | |
| `type()` | public | API | | FX `CompoundFieldsTest` overrides | |
| `fields()`, `getFields()` | public | API | Documented | LF `Blocks::mapMedia()`; SRC `ItemSerializer`, `Describe` | |
| `typeDefinition()`, `valueRules()` | protected | API for subclasses | Inherited contract | | |
| `collectNestedRules()`, `extractValue()`, `prepareValue()`, `serializeValue()` | protected | hold | Nested walk | | hold |
| `prepareAbsent()` | public | hold | Nested walk | | hold |
| `prepareAbsentAt()` | private | stays private | | | |

## `Panneau\Fields\BlockType` (final)

`src/Panneau/Fields/BlockType.php`, 121 lines. `final`, all members public, properties private. Nothing to mark.

| Member | Visibility | Proposed | Reason | Used by today | #341 |
|---|---|---|---|---|---|
| class | `final` | keep `final` | Built once per request (#246); no override needed | | |
| `__construct(string $id, string $label, array $fields = [])` | public | API | Same arguments as `make()` | | |
| `make()` | public static | API | Documented | LF `BlockTypes`; FX resources | |
| `id()` | public | API | | LF `Blocks`, `BlockTypes` | |
| `fields()`, `getFields()` | public | API | `fields()` mutates the instance and forgets its cached definition (see Question 12) | LF `Blocks::blockTypes()` (on a clone), `idsOf()`, `withReferences()` | check |
| `icon()`, `description()`, `itemTitle()` | public | API | Documented (Docs, Shared block types) | LF `BlockTypes` | |
| `toDefinition()` | public | API | Protocol shape, cached per request; like `Field::toDefinition()` | SRC `Repeater::typeDefinition()` | |

There is no getter for the label, the icon, the description or the item title. Nothing needs one today.

## `Panneau\Resources\ItemSerializer` (final)

`src/Panneau/Resources/ItemSerializer.php`, 617 lines. `final`, not `@internal`. One instance per panel (decision 0033): `ServiceProvider` binds it with the panel's registries.

| Member | Visibility | Proposed | Reason | Used by today | #341 |
|---|---|---|---|---|---|
| class | `final` | `@internal`, keep `final` | Its public signatures take `MediaReferences`, which is already `@internal` | | hold |
| `__construct(ResourceRegistry)` | public | @internal | Built by the container, per panel | SRC `ServiceProvider` | |
| `preload(Resource, array $items, ?array $fields, MediaReferences)` | public | @internal | Called by operations; takes an `@internal` type | SRC `ListItems`, `Search` | hold |
| `serialize(Resource, object, ?array $fields, array $abilities, ?MediaReferences, array $hidden)` | public | @internal | Six positional parameters, one an `@internal` type; #341 changes how references are found | SRC `ListItems`, `ShowItem`, `Search`, `SerializesItems`, `FieldChecks` | hold |
| `reference(?Resource $related, object $item)` | public | moves to a small public service; `@internal` here | The shape is the protocol's relation reference (`{ id, label, description }`), stable | LF `Blocks::withReferences()` (via `app(ItemSerializer::class)`); SRC `ContextResolver`, `ResourceAggregates` | |

### Recommendation: `@internal`, and a small public service for references

The two options of the issue, compared:

- **Public with named parameters** freezes the six parameter names and their order, because PHP named arguments make names part of the API. It also freezes `MediaReferences` (`@internal`, final) in a public signature, and the split between `preload()` and `serialize()`, which #341 is likely to change (one traversal, one preload). Nothing outside `src/` calls `serialize()` or `preload()` today.
- **`@internal`, plus a small service** freezes only what consumers use: the reference to a related item. It's a protocol shape that doesn't move with #341.

Recommended: the second. A sketch, for discussion:

```php
namespace Panneau\Resources;

/**
 * References to related items, as items give them: `{ "id", "label", "description" }`. One per
 * panel, from the container.
 */
final class ItemReferences
{
    /**
     * @param  Resource|string|null  $related  The related resource, its class or its id. Null:
     *                                         the reference has the item's `id` only.
     * @return array{id: string, label?: mixed, description?: string}|null
     */
    public function reference(Resource|string|null $related, object $item): ?array;
}
```

`ItemSerializer::reference()` delegates to it until it's removed. Accepting a class or an id saves callers a `ResourceRegistry::resolve()`, which is what `Blocks` does today. After #341, `Blocks` shouldn't need the service: the traversal converts the relations in its blocks if it implements the container contract. The service stays for sites whose own `toItem()` or actions build references.

### Would laravel-folklore's `Blocks` then use only API?

**Not before #341**. With the proposals above:

| What `Blocks` uses | After this proposal |
|---|---|
| `$this->types` (cache, reset, read) | Its own property, and `blockTypes()` overrides the new accessor |
| `$field->types` / `$field->fields` in `itemFields()` | `$field->fieldsOfBlock($item)` (hold, still public) |
| `typeDefinition()`, `prepareAbsent()` overrides that only fill `$types` | Removed |
| `$this->resolveUsing` | `readValue($item)` (Question 4) |
| `$this->name` | API for subclasses |
| `ItemSerializer::reference()` | `ItemReferences::reference()` |
| `Media::idOf()` | Its own `idOf()` (it already has one; see the `Media` table) |
| `resolve()`, `serialize()`, `collectNestedRules()`, `extractValue()`, `prepareValue()` overrides | **hold**: these are what #341 decides |
| ~500 lines of nested reference conversion (`withReferences`, `withMediaReferences`, `withMediaIds`, `mapMedia`, `BlockLookups`) | Replaced by #341's traversal, if it delegates conversion to `Relation`/`Media`/`Link` and `Blocks` implements the container contract |
| `BlockLookups::find()` calls `Resource::repositoryScope()` | Already `@internal` (see [Outside this list](#outside-this-list)) |

So `Blocks` can use only API once #341 defines the hooks that replace the held methods. #341 must keep three things `Blocks` really needs, beyond the walk itself:

1. A container can add its own keys to each child value: the block `id` (rule `.*.id`, kept on extract, filtered on prepare, added on serialize).
2. A container can say where its value comes from: `blocks()` of the item, not `data_get()`.
3. A container can compute its children lazily: `blockTypes()`.

## `Panneau\Fields\Relation`

`src/Panneau/Fields/Relation.php`, 171 lines. Extended by LF `Page` and `Pages`.

| Member | Visibility | Proposed | Reason | Used by today | #341 |
|---|---|---|---|---|---|
| `$resource`, `$multiple` | protected | @internal | `resource()` and `multiple()` set them | LF `Page` writes `$resource`, `Pages` writes `$multiple` in their constructors; they can call the setters instead | |
| `type()` | public | API | | | |
| `resource()`, `relatedResource()`, `multiple()`, `isMultiple()` | public | API | Documented | LF `Blocks`; SRC `ItemSerializer`, `ResourceAggregates` | |
| `example()` | public | API | | | check |
| `typeDefinition()`, `valueRules()` | protected | API for subclasses | Inherited contract | | |
| `collectRules()` | public | hold | Queues ids before the rules; part of the walk | | hold |
| `collectNestedRules()`, `extractValue()` | protected | hold | Walk | | hold |
| `serializeValue()` | protected | hold | #341 delegates the conversion to references to the field: this is where it would land | LF `Page` overrides it (entities from models) | hold |

## `Panneau\Fields\Select`

`src/Panneau/Fields/Select.php`, 123 lines. Extended by LF `Role` and SRC `Roles`.

| Member | Visibility | Proposed | Reason | Used by today | #341 |
|---|---|---|---|---|---|
| `$options`, `$multiple` | protected | @internal | `options()`, `multiple()` | — | |
| `type()`, `options()`, `multiple()`, `values()` | public | API | Documented | LF `Role` calls `options()` | |
| `normalizeOptions()` | public static | @internal | Helper shared by `Tags` and `SelectFilter`; the options format is API, the normaliser isn't | SRC `Tags`, `SelectFilter` | |
| `typeDefinition()`, `valueRules()`, `sortsByValue()` | protected | API for subclasses | Inherited contract | | |
| `collectNestedRules()` | protected | hold | Walk | | hold |

## `Panneau\Fields\Text` and `Panneau\Fields\Slug`

`Text` (73 lines) is extended by `Slug`, `RichText`, `Textarea`, `Email`, `Url`, `Password`, `Tel` and `Color` in SRC, and by FX `RecordingText`. `Slug` (242 lines) is extended by LF `PageSlug`.

| Member | Visibility | Proposed | Reason | Used by today | #341 |
|---|---|---|---|---|---|
| `Text::$writeOnly` | protected | @internal | `writeOnly()` | — | |
| `Text::type()`, `secret()`, `writeOnly()`, `postalCode()` | public | API | Documented | Docs | |
| `Text::resolve()` | public | as `Field::resolve()` | Override for write-only | | hold |
| `Text::omits()` | public | API | | | check |
| `Text::valueRules()`, `sortsByValue()` | protected | API for subclasses | | SRC `Color`, `Tel` call `parent::valueRules()` | |
| `Slug::SUGGESTIONS` | public const | API | Read through `static::`, so a subclass can change it | | |
| `Slug::$from`, `$unique`, `$uniqueScope`, `$url`, `$disabledWhen` | protected | @internal | Setters exist, except to turn uniqueness off (Question 5) | LF `PageSlug` writes all five in its constructor and in `notUnique()` | |
| `Slug::type()`, `from()`, `unique()`, `isUnique()`, `uniqueScope()`, `url()`, `disabledWhen()` | public | API | Documented (decision 0011) | Docs | |
| `Slug::hasCheck()`, `check()` | public | API | Overridable check | | |
| `Slug::suggest()` | protected | @internal (`private`) | No override anywhere; a suggestion strategy isn't documented | — | |
| `Slug::copyValue()` | public | @internal | Called by `DuplicateItem` only | SRC `DuplicateItem` | |
| `Slug::collectRules()` | public | hold | Adds the uniqueness rule per locale: the locale expansion #341 moves | | hold |
| `Slug::typeDefinition()` | protected | API for subclasses | | | |

## `Panneau\Fields\Media` (with `Concerns\AcceptsFiles`)

`src/Panneau/Fields/Media.php`, 495 lines. Extended by SRC `Image`. Called by LF `Blocks`.

| Member | Visibility | Proposed | Reason | Used by today | #341 |
|---|---|---|---|---|---|
| `$resources`, `$transforms`, `$multiple`, `$accept` | protected | @internal | Setters exist | — | |
| `type()`, `resource()`, `libraries()`, `relatedResource()`, `transforms()`, `crop()`, `keepsTransforms()` | public | API | Documented (Docs, The `media` field) | LF `Blocks` (`libraries()`); SRC `MediaReferences`, `Image` | |
| `multiple()`, `isMultiple()`, `accept()`, `hasAccept()`, `maxSize()`, `hasMaxSize()` (trait) | public | API | Documented | LF `Blocks` (`isMultiple()`) | |
| `example()` | public | API | | | check |
| `idOf(mixed $value)` | public static | @internal | A generic "id of a value" helper that happens to live on `Media` | LF `Blocks`; SRC `ItemSerializer`, `Link`, `MediaReferences` | check |
| `typeDefinition()`, `valueRules()`, `toLaravelRule()` | protected | API for subclasses | Inherited contract | SRC `Image` | |
| `filesTypeDefinition()` (trait alias), `matchesMime()`, `ratioList()` | protected | @internal | Helpers | SRC `File`, `Image` | |
| `collectNestedRules()`, `extractValue()`, `serializeValue()` | protected | hold | Walk and reference conversion | | hold |

## Hook parameter types: `RuleSet`, `ValidationContext`, `SaveContext`, `Form`

All four are `final`. They're the types the hooks above receive, so a hook that becomes API for subclasses freezes what it reads from them.

| Member | Visibility | Proposed | Reason | Used by today | #341 |
|---|---|---|---|---|---|
| `RuleSet::add()`, `message()`, `attribute()` | public | API | What hooks call | LF `Blocks`; SRC types | |
| `RuleSet::rules()`, `messages()`, `attributes()` | public | @internal | Read by `Form` | SRC `Form` | |
| `ValidationContext::$mode`, `$locales`, `$partial`, `$item` | public readonly | API | Read by hooks | LF `Blocks` (`$item`) | check |
| `ValidationContext::$relationExists`, `$uploads`, `$media`, `$valueExists`, `$libraries`, `$resourceId`, `$queueRelation` | public readonly | @internal | Wired by Panneau for built-in types | SRC `Relation`, `Media`, `Slug`, `File`, `Link` | check |
| `ValidationContext::__construct()` | public | @internal | Built by operations; tests construct it | FX unit tests | check |
| `ValidationContext::nested()` | public | hold | Containers call it to validate children | SRC `Group`, `Repeater` | hold |
| `SaveContext::$mode`, `$item`, `$agent` | public readonly | API | Read by hooks (decision 0008) | LF `Blocks` (`$item`); FX `RecordingText` (`$agent`) | |
| `SaveContext::upload()`, `previous()`, `afterSave()`, `afterFailure()`, `shared()` | public | API | Decision 0008 | LF `Blocks` (`shared()`); SRC `File`, `Embed`, `Roles` | |
| `SaveContext::readWith()`, `saved()`, `failed()` | public | @internal (already) | | | |
| `SaveContext::__construct()` | public | @internal | Built by operations | FX unit tests | |
| `Form::rules()`, `extract()`, `prepare()` | public static | hold | How a container walks its children today; #341 replaces it | SRC `Group`, `Repeater` | hold |
| `Form::validate()` | public static | @internal | Called by operations | SRC operations | |

`MediaReferences` is already `@internal` (final). It's consistent once `ItemSerializer` is `@internal` too.

## `Panneau\Roles\ResourcePolicy` (abstract)

`src/Panneau/Roles/ResourcePolicy.php`, 91 lines. Extended by LF `PagePolicy`, `MediaPolicy`, `UserPolicy`, and FX `AuthorPolicy`, `ContestPolicy`, `PrizePolicy`, `UserPolicy`.

| Member | Visibility | Proposed | Reason | Used by today | #341 |
|---|---|---|---|---|---|
| `$resource` | protected | API for subclasses | The documented way to name the resource of a policy | LF and FX policies set it | |
| `$roles`, `$resources` | protected readonly | API for subclasses | Constructor dependencies a subclass may read | — | |
| `__construct(RoleManager, ResourceRegistry)` | public | API | Resolved by the container; a subclass that adds dependencies calls it | — | |
| `viewAny()`, `view()`, `create()`, `update()`, `delete()`, `deleteAny()`, `runAction()` | public | API | Policy abilities, overridable | — | |
| `permits()` | protected | API for subclasses | The check an override falls back on | — | |
| `resourceInstance()` | protected | @internal | Helper | — | |

## Outside this list

For a follow-up issue, not decided here.

- **`Resource`** already marks its internals. laravel-folklore uses two of them:
  - `Folklore\Panneau\Resources\Pages` overrides `allFields()` (`@internal`: "Declare fields in `fields()`") to add a `notInForm()` URL field. Its override also bypasses the per-request cache of `allFields()` for that field.
  - `Folklore\Panneau\Fields\BlockLookups::find()` calls `Resource::repositoryScope()` (`@internal`: "Override `scope()`") to find items within their scope.

  Either these become API, or laravel-folklore moves to alternatives: the URL field in `fields()`, already `notInForm()`; a public "find these ids within the scope" on the registry, or #341's preload.
- **`ResourceRegistry`** (final, not marked): LF calls `resolve()`, `find()`, `repository()` and `mediaLibraries()`.
- **`EloquentRepository`**: 28 protected methods, none marked. `docs/architecture.md` documents overriding `fill()`. FX overrides `aggregateColumn()` and `truncatedDate()`, and calls `scoutSearch()`. `MediathequeRepository` documents `ingest()` and `replace()`.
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

## Questions for the maintainer

1. **Order with #341.** If #341 hasn't landed when 5.0 is tagged, do we mark every **hold** member `@internal` for 5.0? Those are `resolve()` overriding, `serialize()`, `serializeValue()`, `collectRules()`, `collectNestedRules()`, `extract()`, `extractValue()`, `prepare()`, `prepareValue()`, `prepareAbsent()`, `fieldsOfBlock()`, `Form::rules()`/`extract()`/`prepare()` and `ValidationContext::nested()`. laravel-folklore keeps overriding them knowingly, and the hooks #341 settles on are promoted in 5.1, which is additive. The other option is to block 5.0 on #341. `prepare()`/`prepareValue()` are documented in decision 0008 as the way fields from other packages keep data elsewhere: does that make them API regardless?
2. **Protected properties.** Do we adopt the rule "protected properties are `@internal`, except `Field::$name`, `Group::$fields`, `Repeater::$fields` and `ResourcePolicy::$resource`/`$roles`/`$resources`"? laravel-folklore's `Page`, `Pages` and `PageSlug` would then call setters in their constructors instead of assigning properties.
3. **Definition hooks.** Is `typeDefinition()` API for subclasses, and the only way a type adds to its definition? If so, should `toDefinition()` become `final`? `Password` and `Tel` override it today and would move their changes into `typeDefinition()`.
4. **Raw value.** Do we add a protected `readValue(object $item): mixed` on `Field` (the closure of `resolveUsing()`, or `data_get()`), used by `resolve()` and `storesReference()`, so that `Blocks` and `PageSlug` stop calling `$this->resolveUsing` themselves? Or is `$resolveUsing` API for subclasses?
5. **`Slug` uniqueness off.** Do we give `Slug` a public way to turn uniqueness off once a subclass turned it on, so that `PageSlug::notUnique()` doesn't write `$unique` and `$uniqueScope`? For example `unique(?Closure $scope = null, bool $unique = true)`, or a `notUnique()` on `Slug`.
6. **`Repeater::blockTypes()`.** Is the accessor protected `blockTypes(): ?array` (null for a repeater without types), read by all six places that read `$types` today, with `$types` then `private`? Is the name right, given that `Blocks::blockTypes()` already exists as a public method returning `list<BlockType>` (a valid override)?
7. **`fieldsOfBlock()` after #341.** Does it stay public API, become a deprecated alias of the container contract's `childFields()`, or become `@internal`?
8. **`ItemSerializer`.** Do we mark it `@internal` and add a public `ItemReferences::reference(Resource|string|null $related, object $item)`, one per panel? Or keep `reference()` on `ItemSerializer` as its only public method? Is the name `ItemReferences` right?
9. **`valueRules()`.** API for subclasses now (27 types override it, and its signature looks independent of the walk), or hold with the rest of validation?
10. **Helpers.** Are these `@internal` or API: `Media::idOf()`, `Select::normalizeOptions()`, `Slug::copyValue()`, `Slug::suggest()`, `Field::regex()`, and `Field::filled()` (remove it)?
11. **Compound fields.** `Credits` and `Sessions` assign `$this->fields` directly. Is `$fields` API for subclasses of `Group` and `Repeater`, or should compound fields go through `fields()` and `getFields()` only?
12. **`BlockType::fields()`** mutates a block type that may be shared by several repeaters (`Blocks` clones first). Do we add a non-mutating `withFields()` before freezing it, or leave it as is?
13. **Hook parameter types.** Are the constructors of `ValidationContext` and `SaveContext` `@internal`? Unit tests of a plugin's field would need them, and FX constructs them. Are the closure properties of `ValidationContext` (`relationExists`, `uploads`, `media`, `valueExists`, `libraries`, `resourceId`, `queueRelation`) `@internal`?
14. **laravel-folklore on `@internal` `Resource` members.** `Pages` overrides `Resource::allFields()`, and `BlockLookups` calls `Resource::repositoryScope()`. Do these become API, or does laravel-folklore move to alternatives before 5.0?
15. **Follow-up.** Do we open one issue for the same exercise on `EloquentRepository` (and `MediathequeRepository`), `ResourceRegistry` and `Filter`, which no rule-4 pass has covered?
